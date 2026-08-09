package firewall

import (
	"context"
	"fmt"
	"strconv"
	"strings"
)

// RuleName is the name every rule the agent creates is given.
//
// Windows Firewall allows several rules to share a name, and deleting by name
// removes all of them — which is how the agent replaces its own ruleset without
// reading or disturbing anyone else's.
const RuleName = "Tailnet Control"

// Command is one netsh invocation.
type Command struct {
	Args []string
}

func (c Command) String() string {
	return "netsh " + strings.Join(c.Args, " ")
}

// RenderNetsh produces the commands that install a policy on Windows.
//
// Only inbound rules are emitted, and that is a real difference from Linux.
// Windows Firewall gives an explicit block precedence over an explicit allow,
// so the "block the tailnet range, then allow these flows" shape that nftables
// expresses directly cannot be built here — the block would swallow every
// allow. Inbound needs no such trick, because the default inbound action is
// already block: adding allow rules for the granted flows leaves everything
// else refused.
//
// Outbound narrowing is therefore not enforced on Windows. It is defence in
// depth rather than the primary control: what a peer will accept is decided by
// that peer's own inbound rules, which it enforces itself.
func RenderNetsh(p Policy) []Command {
	commands := []Command{
		// Remove the previous ruleset. Every rule shares one name, so this
		// clears exactly what the agent installed and nothing else.
		{Args: []string{"advfirewall", "firewall", "delete", "rule", "name=" + quote(RuleName)}},
	}

	for _, peer := range p.Peers {
		for _, address := range peer.Addresses {
			for _, grant := range peer.Inbound {
				commands = append(commands, inboundRule(address, grant))
			}
		}
	}

	return commands
}

// inboundRule renders one allow rule.
func inboundRule(address string, grant Grant) Command {
	args := []string{
		"advfirewall", "firewall", "add", "rule",
		"name=" + quote(RuleName),
		"dir=in",
		"action=allow",
		"remoteip=" + address,
	}

	switch strings.ToLower(grant.Protocol) {
	case "tcp", "udp":
		protocol := strings.ToUpper(grant.Protocol)
		args = append(args, "protocol="+protocol)

		if ports := netshPorts(grant.Ports); ports != "" {
			args = append(args, "localport="+ports)
		}

	case "icmp":
		// icmpv4 and icmpv6 are separate protocols to netsh; "any" covers both
		// without emitting two rules that would need separate address families.
		args = append(args, "protocol=icmpv4")

	default:
		args = append(args, "protocol=any")
	}

	return Command{Args: args}
}

// netshPorts renders a sorted, deduplicated port list, or "" for every port.
func netshPorts(ports []int) string {
	unique := uniquePorts(ports)

	if len(unique) == 0 {
		return ""
	}

	rendered := make([]string, 0, len(unique))
	for _, port := range unique {
		rendered = append(rendered, strconv.Itoa(port))
	}

	return strings.Join(rendered, ",")
}

func quote(value string) string {
	return `"` + value + `"`
}

// NetshFirewall installs a policy using netsh.
type NetshFirewall struct {
	// Run executes one netsh invocation. Injectable for tests.
	Run func(ctx context.Context, args ...string) error
}

// NewNetshFirewall builds a firewall backed by the real netsh binary.
func NewNetshFirewall() *NetshFirewall {
	return &NetshFirewall{Run: runNetsh}
}

// Apply replaces the agent's rules.
//
// Unlike nftables there is no transaction here: netsh applies each rule as it
// is issued. The delete comes first so the window between rulesets is a
// stricter policy rather than a looser one — inbound falls back to Windows'
// default block until the allows land.
func (n *NetshFirewall) Apply(ctx context.Context, policy Policy) error {
	for index, command := range RenderNetsh(policy) {
		err := n.Run(ctx, command.Args...)

		// The first command deletes the previous ruleset, which fails when
		// there was nothing to delete. That is the normal first run.
		if err != nil && index > 0 {
			return fmt.Errorf("applying firewall rule: %w", err)
		}
	}

	return nil
}

// Close removes the agent's rules.
func (n *NetshFirewall) Close(ctx context.Context) error {
	return n.Run(ctx, "advfirewall", "firewall", "delete", "rule", "name="+quote(RuleName))
}
