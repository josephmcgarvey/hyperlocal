// Package nft turns compiled ACL grants into nftables rules.
//
// WireGuard already decides *which* devices can exchange traffic at all — a
// peer without a key in the interface simply cannot be reached. What it cannot
// express is the narrowing the control plane compiles: "this peer, but only
// TCP 22". That is what these rules enforce.
package firewall

import (
	"fmt"
	"strconv"
	"strings"
)

// TableName is the nftables table the agent owns.
//
// Everything lives in its own table so the agent can replace its entire
// ruleset without reading, understanding or disturbing whatever else the
// machine's firewall is doing.
const TableName = "hyperlocal"

// Grant is one permitted class of traffic.
type Grant struct {
	Protocol string
	Ports    []int
}

// PeerPolicy is what a single peer may send and receive.
type PeerPolicy struct {
	// Addresses are the peer's tunnel addresses, IPv4 and/or IPv6.
	Addresses []string

	// Outbound is what this device may send to the peer.
	Outbound []Grant

	// Inbound is what the peer may send to this device.
	Inbound []Grant
}

// Policy is the complete ruleset for the tunnel interface.
type Policy struct {
	Interface string
	Peers     []PeerPolicy
}

// Render produces an nftables script that atomically replaces the agent's table.
//
// The create/delete/create dance at the top is the standard idiom for an
// idempotent replace: the bare `table` line creates it when absent so the
// delete cannot fail, and `nft -f` applies the whole file as one transaction —
// so the machine is never briefly running a half-installed policy.
func RenderNftables(p Policy) string {
	var out strings.Builder

	fmt.Fprintf(&out, "table inet %s\n", TableName)
	fmt.Fprintf(&out, "delete table inet %s\n", TableName)
	fmt.Fprintf(&out, "table inet %s {\n", TableName)

	p.renderChain(&out, "input", "saddr", "iifname", func(peer PeerPolicy) []Grant {
		return peer.Inbound
	})

	p.renderChain(&out, "output", "daddr", "oifname", func(peer PeerPolicy) []Grant {
		return peer.Outbound
	})

	out.WriteString("}\n")

	return out.String()
}

func (p Policy) renderChain(out *strings.Builder, chain, direction, ifKeyword string, grants func(PeerPolicy) []Grant) {
	hook := chain

	fmt.Fprintf(out, "  chain %s {\n", chain)
	fmt.Fprintf(out, "    type filter hook %s priority filter; policy accept;\n", hook)

	// Only traffic on the tunnel is policed. Everything else on the machine is
	// none of the agent's business, and silently filtering it would be a
	// hostile surprise.
	fmt.Fprintf(out, "    %s != \"%s\" accept\n", ifKeyword, p.Interface)

	// Replies to a flow that was already permitted, so a granted outbound
	// connection can actually receive its answers.
	out.WriteString("    ct state established,related accept\n")

	for _, peer := range p.Peers {
		for _, address := range peer.Addresses {
			for _, grant := range grants(peer) {
				fmt.Fprintf(out, "    %s\n", rule(address, direction, grant))
			}
		}
	}

	// Anything on the tunnel that no grant covered.
	fmt.Fprintf(out, "    %s \"%s\" drop\n", ifKeyword, p.Interface)
	out.WriteString("  }\n")
}

// rule renders a single match.
func rule(address, direction string, grant Grant) string {
	family := "ip"
	if strings.Contains(address, ":") {
		family = "ip6"
	}

	match := fmt.Sprintf("%s %s %s", family, direction, address)

	switch strings.ToLower(grant.Protocol) {
	case "tcp", "udp":
		protocol := strings.ToLower(grant.Protocol)

		if ports := portSet(grant.Ports); ports != "" {
			return fmt.Sprintf("%s %s dport %s accept", match, protocol, ports)
		}

		return fmt.Sprintf("%s meta l4proto %s accept", match, protocol)

	case "icmp":
		// One rule covers both families; the table is `inet`, and ICMPv6 is a
		// different protocol number from ICMP.
		return fmt.Sprintf("%s meta l4proto { icmp, ipv6-icmp } accept", match)

	default:
		// "any", or a protocol this agent does not know how to narrow. The
		// control plane already decided the peer is permitted; declining to
		// add a rule would deny traffic policy says is allowed.
		return fmt.Sprintf("%s accept", match)
	}
}

// portSet renders a sorted, deduplicated nftables set, or "" for every port.
func portSet(ports []int) string {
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
