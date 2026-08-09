package firewall

import (
	"context"
	"errors"
	"strings"
	"testing"
)

// renderNetsh flattens the commands for a policy into inspectable lines.
func renderNetsh(peers ...PeerPolicy) []string {
	commands := RenderNetsh(policyWith(peers...))
	lines := make([]string, 0, len(commands))

	for _, command := range commands {
		lines = append(lines, command.String())
	}

	return lines
}

func TestNetshClearsThePreviousRulesetFirst(t *testing.T) {
	lines := renderNetsh()

	if len(lines) == 0 {
		t.Fatal("expected at least the delete command")
	}

	// Every rule shares one name, so deleting by name removes exactly what the
	// agent installed and leaves the rest of the firewall alone.
	if !strings.Contains(lines[0], "delete rule") || !strings.Contains(lines[0], RuleName) {
		t.Errorf("first command should clear the agent's own rules, got %q", lines[0])
	}
}

func TestNetshEmitsInboundAllowsForGrantedFlows(t *testing.T) {
	lines := renderNetsh(PeerPolicy{
		Addresses: []string{"100.100.0.7"},
		Inbound:   []Grant{{Protocol: "tcp", Ports: []int{22}}},
	})

	joined := strings.Join(lines, "\n")

	for _, want := range []string{"dir=in", "action=allow", "remoteip=100.100.0.7", "protocol=TCP", "localport=22"} {
		if !strings.Contains(joined, want) {
			t.Errorf("missing %q in:\n%s", want, joined)
		}
	}
}

func TestNetshEmitsNoOutboundRules(t *testing.T) {
	joined := strings.Join(renderNetsh(PeerPolicy{
		Addresses: []string{"100.100.0.7"},
		Outbound:  []Grant{{Protocol: "tcp", Ports: []int{22}}},
	}), "\n")

	// Windows Firewall gives an explicit block precedence over an explicit
	// allow, so the "block the range, allow these" shape nftables uses cannot
	// be expressed. Emitting a blanket outbound block would swallow every
	// allow and cut the tunnel off entirely.
	if strings.Contains(joined, "dir=out") {
		t.Errorf("outbound rules cannot be enforced correctly on Windows:\n%s", joined)
	}
}

func TestNetshRelisOnTheDefaultInboundBlock(t *testing.T) {
	joined := strings.Join(renderNetsh(PeerPolicy{
		Addresses: []string{"100.100.0.7"},
		Inbound:   []Grant{{Protocol: "tcp", Ports: []int{22}}},
	}), "\n")

	// Windows already blocks unsolicited inbound by default, so adding allows
	// is sufficient — and a block rule would override them.
	if strings.Contains(joined, "action=block") {
		t.Errorf("no block rule should be needed inbound:\n%s", joined)
	}
}

func TestNetshRendersSeveralPortsAsAList(t *testing.T) {
	joined := strings.Join(renderNetsh(PeerPolicy{
		Addresses: []string{"100.100.0.7"},
		Inbound:   []Grant{{Protocol: "tcp", Ports: []int{443, 22, 22}}},
	}), "\n")

	if !strings.Contains(joined, "localport=22,443") {
		t.Errorf("expected a sorted, deduplicated port list in:\n%s", joined)
	}
}

func TestNetshOmitsPortsWhenEveryPortIsGranted(t *testing.T) {
	joined := strings.Join(renderNetsh(PeerPolicy{
		Addresses: []string{"100.100.0.7"},
		Inbound:   []Grant{{Protocol: "tcp"}},
	}), "\n")

	if strings.Contains(joined, "localport=") {
		t.Errorf("a protocol-wide grant should not name ports:\n%s", joined)
	}

	if !strings.Contains(joined, "protocol=TCP") {
		t.Errorf("expected the protocol to still be narrowed:\n%s", joined)
	}
}

func TestNetshMapsAnyProtocolToAny(t *testing.T) {
	joined := strings.Join(renderNetsh(PeerPolicy{
		Addresses: []string{"100.100.0.7"},
		Inbound:   []Grant{{Protocol: "any"}},
	}), "\n")

	if !strings.Contains(joined, "protocol=any") {
		t.Errorf("expected protocol=any in:\n%s", joined)
	}
}

func TestNetshCoversEveryPeerAddress(t *testing.T) {
	joined := strings.Join(renderNetsh(PeerPolicy{
		Addresses: []string{"100.100.0.7", "fd7a:115c:a1e0::4"},
		Inbound:   []Grant{{Protocol: "any"}},
	}), "\n")

	for _, want := range []string{"remoteip=100.100.0.7", "remoteip=fd7a:115c:a1e0::4"} {
		if !strings.Contains(joined, want) {
			t.Errorf("missing %q in:\n%s", want, joined)
		}
	}
}

func TestNetshRenderIsStable(t *testing.T) {
	build := func() string {
		return strings.Join(renderNetsh(PeerPolicy{
			Addresses: []string{"100.100.0.7"},
			Inbound:   []Grant{{Protocol: "tcp", Ports: []int{443, 22}}},
		}), "\n")
	}

	if build() != build() {
		t.Error("rendering the same policy twice produced different output")
	}
}

func TestNetshApplyToleratesTheFirstDeleteFailing(t *testing.T) {
	calls := 0

	fw := &NetshFirewall{Run: func(_ context.Context, args ...string) error {
		calls++

		// Nothing to delete on a first run, which netsh reports as an error.
		if calls == 1 {
			return errors.New("No rules match the specified criteria")
		}

		return nil
	}}

	err := fw.Apply(context.Background(), policyWith(PeerPolicy{
		Addresses: []string{"100.100.0.7"},
		Inbound:   []Grant{{Protocol: "tcp", Ports: []int{22}}},
	}))
	if err != nil {
		t.Errorf("Apply() error = %v, want the first delete to be tolerated", err)
	}

	if calls < 2 {
		t.Error("Apply stopped after the delete instead of installing rules")
	}
}

func TestNetshApplyReportsARuleThatFails(t *testing.T) {
	calls := 0

	fw := &NetshFirewall{Run: func(_ context.Context, args ...string) error {
		calls++

		// The delete succeeds; a real rule then fails.
		if calls > 1 {
			return errors.New("access denied")
		}

		return nil
	}}

	err := fw.Apply(context.Background(), policyWith(PeerPolicy{
		Addresses: []string{"100.100.0.7"},
		Inbound:   []Grant{{Protocol: "tcp", Ports: []int{22}}},
	}))

	// A device that cannot install its policy must report failure, not go
	// quiet while unprotected.
	if err == nil {
		t.Error("Apply() = nil, want the failure reported")
	}
}

func TestUnsupportedPlatformFailsLoudly(t *testing.T) {
	fw := &Unsupported{OS: "plan9"}

	if err := fw.Apply(context.Background(), policyWith()); err == nil {
		t.Error("an unsupported platform must not report success")
	}
}
