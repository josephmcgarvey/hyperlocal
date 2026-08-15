package firewall

import (
	"strings"
	"testing"
)

func policyWith(peers ...PeerPolicy) Policy {
	return Policy{Interface: "wg0", Peers: peers}
}

// render is the nftables ruleset for a policy built from these peers.
func render(peers ...PeerPolicy) string {
	return RenderNftables(policyWith(peers...))
}

func TestRenderReplacesTheTableAtomically(t *testing.T) {
	got := render()

	// Create, delete, recreate: the bare table line makes the delete safe when
	// nothing is installed yet, and nft applies the file as one transaction.
	wantOrder := []string{
		"table inet hyperlocal\n",
		"delete table inet hyperlocal\n",
		"table inet hyperlocal {\n",
	}

	position := 0

	for _, want := range wantOrder {
		index := strings.Index(got[position:], want)
		if index < 0 {
			t.Fatalf("missing or out-of-order %q in:\n%s", want, got)
		}

		position += index + len(want)
	}
}

func TestRenderLeavesNonTunnelTrafficAlone(t *testing.T) {
	got := render()

	// Policing anything but the tunnel would silently break the machine's
	// other networking.
	for _, want := range []string{
		`iifname != "wg0" accept`,
		`oifname != "wg0" accept`,
	} {
		if !strings.Contains(got, want) {
			t.Errorf("missing %q in:\n%s", want, got)
		}
	}
}

func TestRenderDropsUngrantedTunnelTraffic(t *testing.T) {
	got := render()

	for _, want := range []string{
		`iifname "wg0" drop`,
		`oifname "wg0" drop`,
	} {
		if !strings.Contains(got, want) {
			t.Errorf("a peer with no grants must be dropped; missing %q in:\n%s", want, got)
		}
	}
}

func TestRenderNarrowsToGrantedPorts(t *testing.T) {
	got := render(PeerPolicy{
		Addresses: []string{"100.100.0.7"},
		Outbound:  []Grant{{Protocol: "tcp", Ports: []int{22}}},
	})

	if !strings.Contains(got, "ip daddr 100.100.0.7 tcp dport 22 accept") {
		t.Errorf("missing the granted port rule in:\n%s", got)
	}

	// Nothing grants inbound, so the peer must not be able to initiate.
	if strings.Contains(got, "ip saddr 100.100.0.7") {
		t.Errorf("an ungranted direction produced a rule:\n%s", got)
	}
}

func TestDirectionsMapToTheRightChains(t *testing.T) {
	got := render(PeerPolicy{
		Addresses: []string{"100.100.0.7"},
		Outbound:  []Grant{{Protocol: "tcp", Ports: []int{22}}},
		Inbound:   []Grant{{Protocol: "tcp", Ports: []int{443}}},
	})

	input := section(got, "chain input")
	output := section(got, "chain output")

	if !strings.Contains(output, "daddr 100.100.0.7 tcp dport 22") {
		t.Errorf("outbound grant missing from the output chain:\n%s", output)
	}

	if !strings.Contains(input, "saddr 100.100.0.7 tcp dport 443") {
		t.Errorf("inbound grant missing from the input chain:\n%s", input)
	}

	if strings.Contains(input, "dport 22") {
		t.Errorf("outbound grant leaked into the input chain:\n%s", input)
	}
}

func TestRenderAcceptsEstablishedFlows(t *testing.T) {
	got := render()

	// Without this a permitted outbound connection could never receive replies.
	if strings.Count(got, "ct state established,related accept") != 2 {
		t.Errorf("both chains must accept established flows:\n%s", got)
	}
}

func TestMultiplePortsRenderAsASet(t *testing.T) {
	got := render(PeerPolicy{
		Addresses: []string{"100.100.0.7"},
		Outbound:  []Grant{{Protocol: "tcp", Ports: []int{443, 22, 22}}},
	})

	// Sorted and deduplicated, so an unchanged policy renders identically.
	if !strings.Contains(got, "tcp dport { 22, 443 } accept") {
		t.Errorf("expected a sorted, deduplicated port set in:\n%s", got)
	}
}

func TestProtocolWithoutPortsAllowsThatProtocolOnly(t *testing.T) {
	got := render(PeerPolicy{
		Addresses: []string{"100.100.0.7"},
		Outbound:  []Grant{{Protocol: "tcp"}},
	})

	if !strings.Contains(got, "meta l4proto tcp accept") {
		t.Errorf("expected a protocol-only rule in:\n%s", got)
	}
}

func TestAnyProtocolAllowsEverythingToThatPeer(t *testing.T) {
	got := render(PeerPolicy{
		Addresses: []string{"100.100.0.7"},
		Outbound:  []Grant{{Protocol: "any"}},
	})

	if !strings.Contains(got, "ip daddr 100.100.0.7 accept") {
		t.Errorf("an unrestricted grant must accept everything to that peer:\n%s", got)
	}
}

func TestIcmpCoversBothFamilies(t *testing.T) {
	got := render(PeerPolicy{
		Addresses: []string{"100.100.0.7"},
		Outbound:  []Grant{{Protocol: "icmp"}},
	})

	if !strings.Contains(got, "meta l4proto { icmp, ipv6-icmp } accept") {
		t.Errorf("ICMP rule should cover ICMPv6 too:\n%s", got)
	}
}

func TestIPv6AddressesUseTheIp6Matcher(t *testing.T) {
	got := render(PeerPolicy{
		Addresses: []string{"100.100.0.7", "fd7a:115c:a1e0::4"},
		Outbound:  []Grant{{Protocol: "any"}},
	})

	if !strings.Contains(got, "ip daddr 100.100.0.7 accept") {
		t.Errorf("IPv4 peer address should use the ip matcher:\n%s", got)
	}

	if !strings.Contains(got, "ip6 daddr fd7a:115c:a1e0::4 accept") {
		t.Errorf("IPv6 peer address should use the ip6 matcher:\n%s", got)
	}
}

func TestRenderIsStable(t *testing.T) {
	build := func() string {
		return render(PeerPolicy{
			Addresses: []string{"100.100.0.7"},
			Outbound:  []Grant{{Protocol: "tcp", Ports: []int{443, 22}}},
		})
	}

	if build() != build() {
		t.Error("rendering the same policy twice produced different output")
	}
}

// section returns the text of a named chain.
func section(ruleset, chain string) string {
	start := strings.Index(ruleset, chain)
	if start < 0 {
		return ""
	}

	end := strings.Index(ruleset[start:], "\n  }")
	if end < 0 {
		return ruleset[start:]
	}

	return ruleset[start : start+end]
}
