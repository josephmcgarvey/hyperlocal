package wgconf

import (
	"context"
	"strings"
	"testing"
)

func mtuConfig() Config {
	return Config{PrivateKey: "cHJpdmF0ZQ==", ListenPort: DefaultListenPort, MTU: DefaultMTU}
}

// `wg setconf` and `wg syncconf` accept only keys, ports and peers. An MTU
// line in what they are handed is not ignored — it fails the whole sync, which
// would leave the tunnel unconfigured rather than merely the wrong size.
func TestRenderDoesNotCarryTheMTU(t *testing.T) {
	rendered := mtuConfig().Render()

	if strings.Contains(rendered, "MTU") {
		t.Errorf("Render() emitted an MTU, which wg syncconf would reject:\n%s", rendered)
	}
}

// The Windows tunnel service reads a wg-quick-style file, so for that platform
// alone the MTU travels in the configuration.
func TestTheWindowsConfigurationCarriesTheMTU(t *testing.T) {
	rendered := mtuConfig().RenderWithAddresses(Addresses{IPv4: "10.99.0.3", IPv4CIDR: "10.99.0.0/24"})

	if !strings.Contains(rendered, "MTU = 1280") {
		t.Errorf("the Windows configuration has no MTU:\n%s", rendered)
	}

	// Both belong under [Interface], before the first peer.
	interfaceSection := rendered
	if peer := strings.Index(rendered, "[Peer]"); peer >= 0 {
		interfaceSection = rendered[:peer]
	}

	for _, want := range []string{"Address = 10.99.0.3/24", "MTU = 1280"} {
		if !strings.Contains(interfaceSection, want) {
			t.Errorf("[Interface] section is missing %q:\n%s", want, interfaceSection)
		}
	}
}

func TestTheWindowsConfigurationOmitsAnUnsetMTU(t *testing.T) {
	cfg := mtuConfig()
	cfg.MTU = 0

	if rendered := cfg.RenderWithAddresses(Addresses{IPv4: "10.99.0.3"}); strings.Contains(rendered, "MTU") {
		t.Errorf("an unset MTU was still rendered:\n%s", rendered)
	}
}

// Without this the tunnel keeps the platform default of 1420, and a full-size
// packet through the relay comes to 1513 bytes on a 1500-byte path: small
// packets cross, large ones vanish, and nothing reports it.
func TestTheLinuxApplierSizesTheInterface(t *testing.T) {
	runner := &recordingRunner{}

	if err := applierWith(runner).Apply(context.Background(), mtuConfig(), Addresses{IPv4: "10.99.0.3", IPv4CIDR: "10.99.0.0/24"}); err != nil {
		t.Fatalf("Apply() error = %v", err)
	}

	if !containsCommand(runner.commands(), "ip link set mtu 1280 dev wg-test") {
		t.Errorf("the MTU was never set:\n%s", strings.Join(runner.commands(), "\n"))
	}
}

func TestTheLinuxApplierLeavesAnUnsetMTUAlone(t *testing.T) {
	runner := &recordingRunner{}

	cfg := mtuConfig()
	cfg.MTU = 0

	if err := applierWith(runner).Apply(context.Background(), cfg, Addresses{IPv4: "10.99.0.3"}); err != nil {
		t.Fatalf("Apply() error = %v", err)
	}

	for _, command := range runner.commands() {
		if strings.Contains(command, "mtu") {
			t.Errorf("an unset MTU was still applied: %q", command)
		}
	}
}

func containsCommand(commands []string, want string) bool {
	for _, command := range commands {
		if command == want {
			return true
		}
	}

	return false
}

// macOS has no equivalent of a wg-quick file, so the size is set with a
// command there as it is on Linux.
func TestTheDarwinApplierSizesTheInterface(t *testing.T) {
	runner := &darwinRunner{assignName: "utun4"}

	cfg := windowsConfig()
	cfg.MTU = DefaultMTU

	if err := darwinApplier(t, runner).Apply(context.Background(), cfg, darwinAddresses()); err != nil {
		t.Fatalf("Apply() error = %v", err)
	}

	if !strings.Contains(runner.joined(), "ifconfig utun4 mtu 1280") {
		t.Errorf("the MTU was never set:\n%s", runner.joined())
	}
}

func TestTheDarwinApplierLeavesAnUnsetMTUAlone(t *testing.T) {
	runner := &darwinRunner{assignName: "utun4"}

	cfg := windowsConfig()
	cfg.MTU = 0

	if err := darwinApplier(t, runner).Apply(context.Background(), cfg, darwinAddresses()); err != nil {
		t.Fatalf("Apply() error = %v", err)
	}

	if strings.Contains(runner.joined(), "mtu") {
		t.Errorf("an unset MTU was still applied:\n%s", runner.joined())
	}
}
