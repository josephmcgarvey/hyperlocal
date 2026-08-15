package wgconf

import (
	"context"
	"os"
	"path/filepath"
	"strings"
	"testing"
)

// windowsRunner records commands and can be told which ones fail.
type windowsRunner struct {
	calls       []string
	tunnelUp    bool
	installFail bool
}

func (r *windowsRunner) run(_ context.Context, name string, args ...string) ([]byte, error) {
	r.calls = append(r.calls, name+" "+strings.Join(args, " "))

	if name == "wg.exe" && len(args) > 0 && args[0] == "show" {
		if !r.tunnelUp {
			return nil, os.ErrNotExist
		}

		return nil, nil
	}

	if r.installFail && strings.Contains(strings.Join(args, " "), "/installtunnelservice") {
		return nil, os.ErrPermission
	}

	return nil, nil
}

func (r *windowsRunner) joined() string {
	return strings.Join(r.calls, "\n")
}

func windowsApplier(t *testing.T, runner *windowsRunner) *WindowsApplier {
	t.Helper()

	return &WindowsApplier{
		Interface: "hyperlocal",
		ConfigDir: t.TempDir(),
		Run:       runner.run,
	}
}

func windowsConfig() Config {
	return Config{
		PrivateKey: "PRIVATE",
		ListenPort: 41641,
		Peers:      []Peer{{PublicKey: "AAAA", AllowedIPs: []string{"100.100.0.2/32"}}},
	}
}

func windowsAddresses() Addresses {
	return Addresses{IPv4: "100.100.0.1", IPv4CIDR: "100.100.0.0/24"}
}

func TestWindowsInstallsTheTunnelServiceWhenNoneIsRunning(t *testing.T) {
	runner := &windowsRunner{tunnelUp: false}

	if err := windowsApplier(t, runner).Apply(context.Background(), windowsConfig(), windowsAddresses()); err != nil {
		t.Fatalf("Apply() error = %v", err)
	}

	if !strings.Contains(runner.joined(), "/installtunnelservice") {
		t.Errorf("expected the tunnel service to be installed:\n%s", runner.joined())
	}
}

func TestWindowsSyncsAnAlreadyRunningTunnel(t *testing.T) {
	runner := &windowsRunner{tunnelUp: true}
	applier := windowsApplier(t, runner)
	applier.addresses = windowsAddresses()

	if err := applier.Apply(context.Background(), windowsConfig(), windowsAddresses()); err != nil {
		t.Fatalf("Apply() error = %v", err)
	}

	joined := runner.joined()

	// Reinstalling the service on every poll would tear the tunnel down and
	// drop every live session, exactly as setconf does on Linux.
	if strings.Contains(joined, "/installtunnelservice") {
		t.Errorf("a running tunnel should be synced, not reinstalled:\n%s", joined)
	}

	if !strings.Contains(joined, "wg.exe syncconf hyperlocal") {
		t.Errorf("expected syncconf on the running tunnel:\n%s", joined)
	}
}

func TestWindowsReinstallsWhenAddressingChanges(t *testing.T) {
	runner := &windowsRunner{tunnelUp: true}
	applier := windowsApplier(t, runner)
	applier.addresses = windowsAddresses()

	moved := Addresses{IPv4: "100.100.0.9", IPv4CIDR: "100.100.0.0/24"}

	if err := applier.Apply(context.Background(), windowsConfig(), moved); err != nil {
		t.Fatalf("Apply() error = %v", err)
	}

	// Addressing lives in the configuration the service was installed from, so
	// syncconf cannot change it.
	if !strings.Contains(runner.joined(), "/installtunnelservice") {
		t.Errorf("changed addressing should reinstall the service:\n%s", runner.joined())
	}
}

func TestWindowsRemovesAnyPreviousServiceBeforeInstalling(t *testing.T) {
	runner := &windowsRunner{tunnelUp: false}

	windowsApplier(t, runner).Apply(context.Background(), windowsConfig(), windowsAddresses())

	joined := runner.joined()
	uninstall := strings.Index(joined, "/uninstalltunnelservice")
	install := strings.Index(joined, "/installtunnelservice")

	if uninstall < 0 || install < 0 || uninstall > install {
		t.Errorf("expected an uninstall before the install:\n%s", joined)
	}
}

func TestWindowsInstallFailureIsReported(t *testing.T) {
	runner := &windowsRunner{tunnelUp: false, installFail: true}

	if err := windowsApplier(t, runner).Apply(context.Background(), windowsConfig(), windowsAddresses()); err == nil {
		t.Error("Apply() = nil, want the install failure reported")
	}
}

func TestWindowsWritesAnOwnerOnlyConfig(t *testing.T) {
	runner := &windowsRunner{tunnelUp: false}
	applier := windowsApplier(t, runner)

	if err := applier.Apply(context.Background(), windowsConfig(), windowsAddresses()); err != nil {
		t.Fatalf("Apply() error = %v", err)
	}

	path := filepath.Join(applier.ConfigDir, "hyperlocal.conf")

	info, err := os.Stat(path)
	if err != nil {
		t.Fatalf("configuration was not written: %v", err)
	}

	// It holds the private key.
	if perm := info.Mode().Perm(); perm != 0o600 {
		t.Errorf("config mode = %v, want 0600", perm)
	}

	contents, _ := os.ReadFile(path)

	if !strings.Contains(string(contents), "PrivateKey = PRIVATE") {
		t.Errorf("configuration is missing the interface key:\n%s", contents)
	}
}

func TestInstalledConfigCarriesTheAddress(t *testing.T) {
	got := windowsConfig().RenderWithAddresses(Addresses{
		IPv4:     "100.100.0.1",
		IPv4CIDR: "100.100.0.0/24",
		IPv6:     "fd7a::1",
		IPv6CIDR: "fd7a:115c:a1e0::/48",
	})

	// The Windows tunnel service does the addressing that `ip address` does on
	// Linux, and reads it from this line.
	if !strings.Contains(got, "Address = 100.100.0.1/24, fd7a::1/48") {
		t.Errorf("expected an Address line with pool prefixes:\n%s", got)
	}

	if !strings.HasPrefix(got, "[Interface]\nAddress =") {
		t.Errorf("Address must sit inside the [Interface] section:\n%s", got)
	}
}

func TestSyncConfigOmitsTheAddress(t *testing.T) {
	// wg itself rejects the Address key, so the synced form must not carry it.
	if strings.Contains(windowsConfig().Render(), "Address =") {
		t.Error("the stripped configuration must not contain an Address line")
	}
}

func TestUnsupportedApplierFailsLoudly(t *testing.T) {
	applier := &UnsupportedApplier{OS: "plan9"}

	if err := applier.Apply(context.Background(), windowsConfig(), windowsAddresses()); err == nil {
		t.Error("an unsupported platform must not report success")
	}
}

func TestPlatformApplierIsChosenForThisHost(t *testing.T) {
	// Whatever it picks must satisfy the interface; on Linux this is the wg
	// applier, on Windows the tunnel-service one.
	var applier Applier = NewPlatformApplier("wg0")

	if applier == nil {
		t.Fatal("NewPlatformApplier returned nil")
	}
}
