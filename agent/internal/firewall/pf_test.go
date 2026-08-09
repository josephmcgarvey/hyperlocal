package firewall

import (
	"context"
	"errors"
	"strings"
	"testing"
)

func renderPf(peers ...PeerPolicy) string {
	return RenderPf(policyWith(peers...))
}

func TestPfBlocksTheTunnelBeforeAnythingElse(t *testing.T) {
	got := renderPf()

	// pf is last-match-wins, so the blanket block has to come first for the
	// passes below it to be the exceptions.
	if !strings.HasPrefix(got, "block on wg0 all\n") {
		t.Errorf("expected a leading block rule in:\n%s", got)
	}
}

func TestPfLeavesOtherInterfacesAlone(t *testing.T) {
	got := renderPf(PeerPolicy{
		Addresses: []string{"100.100.0.7"},
		Inbound:   []Grant{{Protocol: "any"}},
	})

	// Every rule names the tunnel, so nothing here can affect the machine's
	// other networking.
	for _, line := range strings.Split(strings.TrimSpace(got), "\n") {
		if line != "" && !strings.Contains(line, "wg0") {
			t.Errorf("rule does not name the tunnel interface: %q", line)
		}
	}
}

func TestPfEnforcesBothDirections(t *testing.T) {
	got := renderPf(PeerPolicy{
		Addresses: []string{"100.100.0.7"},
		Inbound:   []Grant{{Protocol: "tcp", Ports: []int{443}}},
		Outbound:  []Grant{{Protocol: "tcp", Ports: []int{22}}},
	})

	// Unlike Windows, pf's ordering lets outbound be narrowed too.
	if !strings.Contains(got, "pass in on wg0 inet proto tcp from 100.100.0.7 to any port 443 keep state") {
		t.Errorf("missing the inbound rule in:\n%s", got)
	}

	if !strings.Contains(got, "pass out on wg0 inet proto tcp from any to 100.100.0.7 port 22 keep state") {
		t.Errorf("missing the outbound rule in:\n%s", got)
	}
}

func TestPfKeepsStateSoRepliesGetBack(t *testing.T) {
	got := renderPf(PeerPolicy{
		Addresses: []string{"100.100.0.7"},
		Outbound:  []Grant{{Protocol: "tcp", Ports: []int{22}}},
	})

	// Without state tracking the blanket block would swallow every reply to a
	// permitted connection.
	if !strings.Contains(got, "keep state") {
		t.Errorf("pass rules must keep state:\n%s", got)
	}
}

func TestPfRendersSeveralPortsAsAList(t *testing.T) {
	got := renderPf(PeerPolicy{
		Addresses: []string{"100.100.0.7"},
		Outbound:  []Grant{{Protocol: "tcp", Ports: []int{443, 22, 22}}},
	})

	if !strings.Contains(got, "port { 22, 443 }") {
		t.Errorf("expected a sorted, deduplicated port list in:\n%s", got)
	}
}

func TestPfOmitsPortsWhenEveryPortIsGranted(t *testing.T) {
	got := renderPf(PeerPolicy{
		Addresses: []string{"100.100.0.7"},
		Outbound:  []Grant{{Protocol: "tcp"}},
	})

	if strings.Contains(got, "port") {
		t.Errorf("a protocol-wide grant should not name ports:\n%s", got)
	}

	if !strings.Contains(got, "proto tcp") {
		t.Errorf("expected the protocol to still be narrowed:\n%s", got)
	}
}

func TestPfUsesTheRightAddressFamily(t *testing.T) {
	got := renderPf(PeerPolicy{
		Addresses: []string{"100.100.0.7", "fd7a:115c:a1e0::4"},
		Outbound:  []Grant{{Protocol: "any"}},
	})

	if !strings.Contains(got, "inet from any to 100.100.0.7") {
		t.Errorf("IPv4 peer should use inet:\n%s", got)
	}

	if !strings.Contains(got, "inet6 from any to fd7a:115c:a1e0::4") {
		t.Errorf("IPv6 peer should use inet6:\n%s", got)
	}
}

func TestPfPicksIcmpVersionPerFamily(t *testing.T) {
	got := renderPf(PeerPolicy{
		Addresses: []string{"100.100.0.7", "fd7a:115c:a1e0::4"},
		Outbound:  []Grant{{Protocol: "icmp"}},
	})

	// pf treats icmp and icmp6 as different protocols, and a mismatch is a
	// rule that silently never matches.
	if !strings.Contains(got, "inet proto icmp ") {
		t.Errorf("IPv4 should use proto icmp:\n%s", got)
	}

	if !strings.Contains(got, "inet6 proto icmp6 ") {
		t.Errorf("IPv6 should use proto icmp6:\n%s", got)
	}
}

func TestPfRenderIsStable(t *testing.T) {
	build := func() string {
		return renderPf(PeerPolicy{
			Addresses: []string{"100.100.0.7"},
			Outbound:  []Grant{{Protocol: "tcp", Ports: []int{443, 22}}},
		})
	}

	if build() != build() {
		t.Error("rendering the same policy twice produced different output")
	}
}

func TestPfLoadsIntoItsOwnAnchor(t *testing.T) {
	var gotAnchor, gotRules string

	fw := &PfFirewall{Run: func(_ context.Context, anchor, ruleset string) error {
		gotAnchor = anchor
		gotRules = ruleset

		return nil
	}}

	err := fw.Apply(context.Background(), policyWith(PeerPolicy{
		Addresses: []string{"100.100.0.7"},
		Outbound:  []Grant{{Protocol: "tcp", Ports: []int{22}}},
	}))
	if err != nil {
		t.Fatalf("Apply() error = %v", err)
	}

	// Confined to the agent's anchor so the machine's own pf rules are never
	// read or rewritten.
	if gotAnchor != AnchorName {
		t.Errorf("anchor = %q, want %q", gotAnchor, AnchorName)
	}

	if !strings.Contains(gotRules, "pass out on wg0") {
		t.Errorf("ruleset did not reach pfctl:\n%s", gotRules)
	}
}

func TestPfApplyFailureMentionsTheAnchorSetup(t *testing.T) {
	fw := &PfFirewall{Run: func(context.Context, string, string) error {
		return errors.New("no such anchor")
	}}

	err := fw.Apply(context.Background(), policyWith())

	if err == nil {
		t.Fatal("Apply() = nil, want the failure reported")
	}

	// The usual cause is /etc/pf.conf not referencing the anchor, which is
	// worth saying rather than leaving someone to guess.
	if !strings.Contains(err.Error(), "pf.conf") {
		t.Errorf("error should point at the anchor setup, got: %v", err)
	}
}

func TestPfCloseEmptiesTheAnchor(t *testing.T) {
	var gotRules string

	fw := &PfFirewall{Run: func(_ context.Context, _, ruleset string) error {
		gotRules = ruleset

		return nil
	}}

	if err := fw.Close(context.Background()); err != nil {
		t.Fatalf("Close() error = %v", err)
	}

	if gotRules != "" {
		t.Errorf("Close should clear the anchor, got:\n%s", gotRules)
	}
}
