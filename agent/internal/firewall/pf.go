package firewall

import (
	"context"
	"fmt"
	"os/exec"
	"strconv"
	"strings"
)

// AnchorName is the pf anchor the agent owns.
//
// Everything is loaded into this anchor so the agent can replace its whole
// ruleset without reading or disturbing the machine's main pf configuration.
const AnchorName = "hyperlocal"

// RenderPf produces a pf ruleset for the tunnel.
//
// pf is last-match-wins unless a rule says `quick`, which is the opposite of
// Windows Firewall and conveniently the same shape as nftables: block the
// interface outright, then let the passes that follow override it. Both
// directions can therefore be enforced, as on Linux.
func RenderPf(p Policy) string {
	var out strings.Builder

	// Only the tunnel is policed; pf leaves every other interface alone
	// because no rule here mentions one.
	fmt.Fprintf(&out, "block on %s all\n", p.Interface)

	for _, peer := range p.Peers {
		for _, address := range peer.Addresses {
			for _, grant := range peer.Inbound {
				fmt.Fprintf(&out, "%s\n", pfRule(p.Interface, "in", address, grant))
			}

			for _, grant := range peer.Outbound {
				fmt.Fprintf(&out, "%s\n", pfRule(p.Interface, "out", address, grant))
			}
		}
	}

	return out.String()
}

// pfRule renders one pass rule.
//
// `keep state` is what lets the replies to a permitted flow back through the
// blanket block, the same job `ct state established` does in nftables.
func pfRule(iface, direction, address string, grant Grant) string {
	family := "inet"
	if strings.Contains(address, ":") {
		family = "inet6"
	}

	// A peer is the source of what it sends us and the destination of what we
	// send it.
	endpoints := fmt.Sprintf("from %s to any", address)
	if direction == "out" {
		endpoints = fmt.Sprintf("from any to %s", address)
	}

	rule := fmt.Sprintf("pass %s on %s %s", direction, iface, family)

	switch strings.ToLower(grant.Protocol) {
	case "tcp", "udp":
		rule += " proto " + strings.ToLower(grant.Protocol)
		rule += " " + endpoints

		if ports := pfPorts(grant.Ports); ports != "" {
			rule += " port " + ports
		}

	case "icmp":
		// icmp and icmp6 are separate protocols to pf, and the address family
		// already tells us which one applies.
		protocol := "icmp"
		if family == "inet6" {
			protocol = "icmp6"
		}

		rule += " proto " + protocol + " " + endpoints

	default:
		rule += " " + endpoints
	}

	return rule + " keep state"
}

// pfPorts renders a sorted, deduplicated port list, or "" for every port.
func pfPorts(ports []int) string {
	unique := uniquePorts(ports)

	if len(unique) == 0 {
		return ""
	}

	rendered := make([]string, 0, len(unique))
	for _, port := range unique {
		rendered = append(rendered, strconv.Itoa(port))
	}

	if len(rendered) == 1 {
		return rendered[0]
	}

	return "{ " + strings.Join(rendered, ", ") + " }"
}

// PfFirewall loads the agent's ruleset into its pf anchor.
type PfFirewall struct {
	// Run loads a ruleset into the named anchor. Injectable for tests.
	Run func(ctx context.Context, anchor, ruleset string) error
}

// NewPfFirewall builds a firewall backed by pfctl.
func NewPfFirewall() *PfFirewall {
	return &PfFirewall{Run: runPfctl}
}

// Apply replaces the anchor's contents.
//
// pfctl loads an anchor atomically, so the machine is never briefly running a
// half-installed policy.
func (p *PfFirewall) Apply(ctx context.Context, policy Policy) error {
	if err := p.Run(ctx, AnchorName, RenderPf(policy)); err != nil {
		return fmt.Errorf(
			"loading the %s pf anchor: %w (does /etc/pf.conf reference it? see docs/install.md)",
			AnchorName, err,
		)
	}

	return nil
}

// Close empties the anchor, leaving the rest of pf alone.
func (p *PfFirewall) Close(ctx context.Context) error {
	return p.Run(ctx, AnchorName, "")
}

func runPfctl(ctx context.Context, anchor, ruleset string) error {
	cmd := exec.CommandContext(ctx, "pfctl", "-a", anchor, "-f", "-")
	cmd.Stdin = strings.NewReader(ruleset)

	output, err := cmd.CombinedOutput()
	if err != nil {
		return fmt.Errorf("pfctl -a %s -f -: %w: %s", anchor, err, strings.TrimSpace(string(output)))
	}

	return nil
}
