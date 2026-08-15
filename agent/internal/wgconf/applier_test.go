package wgconf

import (
	"context"
	"os"
	"strings"
	"testing"
)

// recordingRunner captures commands instead of running them.
type recordingRunner struct {
	calls   [][]string
	fail    map[string]bool
	configs []string
}

func (r *recordingRunner) run(_ context.Context, name string, args ...string) ([]byte, error) {
	r.calls = append(r.calls, append([]string{name}, args...))

	// `wg syncconf <iface> <path>` — capture the file before it is cleaned up.
	if name == "wg" && len(args) == 3 && args[0] == "syncconf" {
		if contents, err := os.ReadFile(args[2]); err == nil {
			r.configs = append(r.configs, string(contents))
		}
	}

	if r.fail[name+" "+strings.Join(args, " ")] {
		return nil, os.ErrPermission
	}

	return nil, nil
}

func (r *recordingRunner) commands() []string {
	out := make([]string, 0, len(r.calls))

	for _, call := range r.calls {
		out = append(out, strings.Join(call, " "))
	}

	return out
}

func applierWith(runner *recordingRunner) *WireGuardApplier {
	return &WireGuardApplier{Interface: "wg-test", Run: runner.run}
}

func sampleConfig() Config {
	return Config{
		PrivateKey: "PRIVATE",
		ListenPort: 41641,
		Peers:      []Peer{{PublicKey: "AAAA", AllowedIPs: []string{"100.100.0.2/32"}}},
	}
}

func TestApplyUsesSyncconfRatherThanSetconf(t *testing.T) {
	runner := &recordingRunner{}

	err := applierWith(runner).Apply(context.Background(), sampleConfig(), Addresses{
		IPv4:     "100.100.0.1",
		IPv4CIDR: "100.100.0.0/24",
	})
	if err != nil {
		t.Fatalf("Apply() error = %v", err)
	}

	joined := strings.Join(runner.commands(), "\n")

	// setconf tears the peer set down and rebuilds it, dropping live sessions
	// on every poll; syncconf reconciles in place.
	if strings.Contains(joined, "wg setconf") {
		t.Errorf("Apply used setconf instead of syncconf:\n%s", joined)
	}

	if !strings.Contains(joined, "wg syncconf wg-test") {
		t.Errorf("Apply did not sync the configuration:\n%s", joined)
	}
}

func TestApplyAssignsTheAddressWithThePoolPrefix(t *testing.T) {
	runner := &recordingRunner{}

	err := applierWith(runner).Apply(context.Background(), sampleConfig(), Addresses{
		IPv4:     "100.100.0.1",
		IPv4CIDR: "100.100.0.0/24",
		IPv6:     "fd7a::1",
		IPv6CIDR: "fd7a:115c:a1e0::/48",
	})
	if err != nil {
		t.Fatalf("Apply() error = %v", err)
	}

	joined := strings.Join(runner.commands(), "\n")

	// The pool prefix, not /32, so the kernel routes the whole hyperlocal over the
	// interface rather than just this device's own address.
	if !strings.Contains(joined, "ip address replace 100.100.0.1/24 dev wg-test") {
		t.Errorf("IPv4 address was not assigned with the pool prefix:\n%s", joined)
	}

	if !strings.Contains(joined, "ip address replace fd7a::1/48 dev wg-test") {
		t.Errorf("IPv6 address was not assigned with the pool prefix:\n%s", joined)
	}

	if !strings.Contains(joined, "ip link set up dev wg-test") {
		t.Errorf("interface was not brought up:\n%s", joined)
	}
}

func TestApplyFallsBackToHostPrefixWithoutAPool(t *testing.T) {
	runner := &recordingRunner{}

	err := applierWith(runner).Apply(context.Background(), sampleConfig(), Addresses{IPv4: "100.100.0.1"})
	if err != nil {
		t.Fatalf("Apply() error = %v", err)
	}

	if !strings.Contains(strings.Join(runner.commands(), "\n"), "100.100.0.1/32") {
		t.Errorf("expected a /32 fallback:\n%s", strings.Join(runner.commands(), "\n"))
	}
}

func TestApplySkipsMissingAddresses(t *testing.T) {
	runner := &recordingRunner{}

	err := applierWith(runner).Apply(context.Background(), sampleConfig(), Addresses{IPv4: "100.100.0.1"})
	if err != nil {
		t.Fatalf("Apply() error = %v", err)
	}

	for _, command := range runner.commands() {
		if strings.Contains(command, "ip address replace  ") {
			t.Errorf("attempted to assign an empty address: %q", command)
		}
	}
}

func TestApplyReusesAnExistingInterface(t *testing.T) {
	runner := &recordingRunner{}

	err := applierWith(runner).Apply(context.Background(), sampleConfig(), Addresses{IPv4: "100.100.0.1"})
	if err != nil {
		t.Fatalf("Apply() error = %v", err)
	}

	joined := strings.Join(runner.commands(), "\n")

	// `ip link show` succeeds in this fake, so the interface must not be
	// recreated — doing so would drop every established session.
	if strings.Contains(joined, "ip link add") {
		t.Errorf("Apply recreated an interface that already exists:\n%s", joined)
	}
}

func TestTemporaryConfigIsOwnerOnlyAndRemoved(t *testing.T) {
	var capturedPath string

	runner := &recordingRunner{}
	applier := applierWith(runner)

	applier.Run = func(ctx context.Context, name string, args ...string) ([]byte, error) {
		if name == "wg" && len(args) == 3 && args[0] == "syncconf" {
			capturedPath = args[2]

			info, err := os.Stat(capturedPath)
			if err != nil {
				t.Fatalf("temporary config is missing: %v", err)
			}

			// It holds the private key, so nothing but the owner may read it.
			if perm := info.Mode().Perm(); perm != 0o600 {
				t.Errorf("temporary config mode = %v, want 0600", perm)
			}
		}

		return runner.run(ctx, name, args...)
	}

	if err := applier.Apply(context.Background(), sampleConfig(), Addresses{IPv4: "100.100.0.1"}); err != nil {
		t.Fatalf("Apply() error = %v", err)
	}

	if capturedPath == "" {
		t.Fatal("syncconf was never called")
	}

	if _, err := os.Stat(capturedPath); !os.IsNotExist(err) {
		t.Errorf("temporary config was left behind at %s", capturedPath)
	}
}

func TestDryRunApplierChangesNothingAndHidesTheKey(t *testing.T) {
	var out strings.Builder

	applier := &DryRunApplier{Out: &out}

	err := applier.Apply(context.Background(), sampleConfig(), Addresses{IPv4: "100.100.0.1"})
	if err != nil {
		t.Fatalf("Apply() error = %v", err)
	}

	if strings.Contains(out.String(), "PRIVATE") {
		t.Errorf("dry run leaked the private key:\n%s", out.String())
	}

	if !strings.Contains(out.String(), "100.100.0.1") {
		t.Errorf("dry run should report the address it would assign:\n%s", out.String())
	}
}
