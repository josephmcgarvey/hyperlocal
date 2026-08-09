package wgconf

import (
	"context"
	"os"
	"path/filepath"
	"strings"
	"testing"
)

// darwinRunner records commands and simulates wireguard-go claiming a utun.
type darwinRunner struct {
	calls      []string
	deviceUp   bool
	assignName string
	namePath   string
	startFail  bool
}

func (r *darwinRunner) run(_ context.Context, name string, args ...string) ([]byte, error) {
	r.calls = append(r.calls, name+" "+strings.Join(args, " "))

	if name == "ifconfig" && len(args) == 1 {
		if !r.deviceUp {
			return nil, os.ErrNotExist
		}

		return nil, nil
	}

	// wireguard-go reports the device it was given by writing the name file.
	if name == "env" {
		if r.startFail {
			return nil, os.ErrPermission
		}

		if r.assignName != "" && r.namePath != "" {
			os.WriteFile(r.namePath, []byte(r.assignName+"\n"), 0o600)
			r.deviceUp = true
		}
	}

	return nil, nil
}

func (r *darwinRunner) joined() string {
	return strings.Join(r.calls, "\n")
}

func darwinApplier(t *testing.T, runner *darwinRunner) *DarwinApplier {
	t.Helper()

	dir := t.TempDir()
	runner.namePath = filepath.Join(dir, "wg0.name")

	return &DarwinApplier{Interface: "wg0", RunDir: dir, Run: runner.run}
}

func darwinAddresses() Addresses {
	return Addresses{
		IPv4:     "100.100.0.1",
		IPv4CIDR: "100.100.0.0/24",
		IPv6:     "fd7a::1",
		IPv6CIDR: "fd7a:115c:a1e0::/48",
	}
}

func TestDarwinStartsWireguardGoAndLearnsTheUtunName(t *testing.T) {
	runner := &darwinRunner{assignName: "utun4"}
	applier := darwinApplier(t, runner)

	if err := applier.Apply(context.Background(), windowsConfig(), darwinAddresses()); err != nil {
		t.Fatalf("Apply() error = %v", err)
	}

	joined := runner.joined()

	if !strings.Contains(joined, "wireguard-go utun") {
		t.Errorf("expected wireguard-go to be started:\n%s", joined)
	}

	// The kernel picks the utun number, so everything afterwards must use the
	// name wireguard-go reported rather than the one we asked for.
	if !strings.Contains(joined, "wg syncconf utun4") {
		t.Errorf("configuration was not applied to the reported device:\n%s", joined)
	}

	if strings.Contains(joined, "wg syncconf wg0") {
		t.Errorf("configuration was applied to the logical name, not the real device:\n%s", joined)
	}
}

func TestDarwinReusesARunningTunnel(t *testing.T) {
	runner := &darwinRunner{assignName: "utun4"}
	applier := darwinApplier(t, runner)

	// First pass starts it.
	if err := applier.Apply(context.Background(), windowsConfig(), darwinAddresses()); err != nil {
		t.Fatalf("Apply() error = %v", err)
	}

	runner.calls = nil

	if err := applier.Apply(context.Background(), windowsConfig(), darwinAddresses()); err != nil {
		t.Fatalf("Apply() error = %v", err)
	}

	// Starting a second wireguard-go would leave an orphaned tunnel and drop
	// every established session.
	if strings.Contains(runner.joined(), "wireguard-go") {
		t.Errorf("a running tunnel should be reused:\n%s", runner.joined())
	}
}

func TestDarwinAssignsAddressesPointToPoint(t *testing.T) {
	runner := &darwinRunner{assignName: "utun4"}

	if err := darwinApplier(t, runner).Apply(context.Background(), windowsConfig(), darwinAddresses()); err != nil {
		t.Fatalf("Apply() error = %v", err)
	}

	joined := runner.joined()

	// A utun is point-to-point, so the IPv4 form names the address twice.
	// Omitting the peer end leaves an interface that configures but cannot
	// carry traffic.
	if !strings.Contains(joined, "ifconfig utun4 inet 100.100.0.1 100.100.0.1 alias") {
		t.Errorf("IPv4 address not assigned point-to-point:\n%s", joined)
	}

	if !strings.Contains(joined, "ifconfig utun4 inet6 fd7a::1 prefixlen 48 alias") {
		t.Errorf("IPv6 address not assigned with its prefix:\n%s", joined)
	}
}

func TestDarwinAddsTheSubnetRoute(t *testing.T) {
	runner := &darwinRunner{assignName: "utun4"}

	if err := darwinApplier(t, runner).Apply(context.Background(), windowsConfig(), darwinAddresses()); err != nil {
		t.Fatalf("Apply() error = %v", err)
	}

	joined := runner.joined()

	// A point-to-point utun only gets a host route, so without this no peer
	// but our own address is reachable.
	if !strings.Contains(joined, "route -q -n add -inet 100.100.0.0/24 -interface utun4") {
		t.Errorf("IPv4 subnet route missing:\n%s", joined)
	}

	if !strings.Contains(joined, "route -q -n add -inet6 fd7a:115c:a1e0::/48 -interface utun4") {
		t.Errorf("IPv6 subnet route missing:\n%s", joined)
	}
}

func TestDarwinBringsTheInterfaceUp(t *testing.T) {
	runner := &darwinRunner{assignName: "utun4"}

	if err := darwinApplier(t, runner).Apply(context.Background(), windowsConfig(), darwinAddresses()); err != nil {
		t.Fatalf("Apply() error = %v", err)
	}

	if !strings.Contains(runner.joined(), "ifconfig utun4 up") {
		t.Errorf("interface was not brought up:\n%s", runner.joined())
	}
}

func TestDarwinReportsAFailureToStart(t *testing.T) {
	runner := &darwinRunner{startFail: true}

	err := darwinApplier(t, runner).Apply(context.Background(), windowsConfig(), darwinAddresses())

	if err == nil {
		t.Fatal("Apply() = nil, want the start failure reported")
	}

	// wireguard-go missing is the common cause and worth naming.
	if !strings.Contains(err.Error(), "wireguard-go") {
		t.Errorf("error should mention wireguard-go, got: %v", err)
	}
}

func TestDarwinFailsWhenNoNameIsReported(t *testing.T) {
	// Started, but nothing wrote the name file — there is no device to
	// configure and pressing on would silently do nothing.
	runner := &darwinRunner{}

	if err := darwinApplier(t, runner).Apply(context.Background(), windowsConfig(), darwinAddresses()); err == nil {
		t.Error("Apply() = nil, want an error when no interface name was reported")
	}
}

func TestDarwinSkipsAddressesThatAreNotSet(t *testing.T) {
	runner := &darwinRunner{assignName: "utun4"}

	err := darwinApplier(t, runner).Apply(context.Background(), windowsConfig(), Addresses{
		IPv4:     "100.100.0.1",
		IPv4CIDR: "100.100.0.0/24",
	})
	if err != nil {
		t.Fatalf("Apply() error = %v", err)
	}

	if strings.Contains(runner.joined(), "inet6") {
		t.Errorf("no IPv6 address was configured, so none should be assigned:\n%s", runner.joined())
	}
}

func TestDarwinCloseStopsAndCleansUp(t *testing.T) {
	runner := &darwinRunner{assignName: "utun4"}
	applier := darwinApplier(t, runner)

	if err := applier.Apply(context.Background(), windowsConfig(), darwinAddresses()); err != nil {
		t.Fatalf("Apply() error = %v", err)
	}

	if err := applier.Close(context.Background()); err != nil {
		t.Fatalf("Close() error = %v", err)
	}

	if !strings.Contains(runner.joined(), "ifconfig utun4 down") {
		t.Errorf("Close should bring the interface down:\n%s", runner.joined())
	}

	if _, err := os.Stat(applier.namePath()); !os.IsNotExist(err) {
		t.Error("Close should remove the interface name file")
	}
}
