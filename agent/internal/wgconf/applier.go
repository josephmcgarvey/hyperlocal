package wgconf

import (
	"context"
	"fmt"
	"io"
	"os"
	"os/exec"
	"strconv"
	"strings"
)

// Applier installs configuration on the machine.
type Applier interface {
	Apply(ctx context.Context, cfg Config, addresses Addresses) error
	Close(ctx context.Context) error
}

// Addresses is this device's own addressing on the tunnel interface.
type Addresses struct {
	IPv4     string
	IPv6     string
	IPv4CIDR string
	IPv6CIDR string
}

// Runner executes a command. Injectable so the applier can be tested without
// touching the host's network configuration.
type Runner func(ctx context.Context, name string, args ...string) ([]byte, error)

// ExecRunner runs commands for real.
func ExecRunner(ctx context.Context, name string, args ...string) ([]byte, error) {
	cmd := exec.CommandContext(ctx, name, args...)

	output, err := cmd.CombinedOutput()
	if err != nil {
		return output, fmt.Errorf("%s %s: %w: %s", name, strings.Join(args, " "), err, strings.TrimSpace(string(output)))
	}

	return output, nil
}

// WireGuardApplier configures a real WireGuard interface using wg(8) and ip(8).
type WireGuardApplier struct {
	Interface string
	Run       Runner
}

// NewWireGuardApplier builds an applier for the named interface.
func NewWireGuardApplier(name string) *WireGuardApplier {
	return &WireGuardApplier{Interface: name, Run: ExecRunner}
}

// Apply reconciles the interface with the given configuration.
//
// `wg syncconf` is what makes this atomic in the way that matters: it computes
// the difference between the running configuration and the supplied one and
// applies it in a single netlink transaction, so peers are never dropped and
// re-added. `setconf` would tear the peer set down and rebuild it, breaking
// live sessions on every poll.
func (a *WireGuardApplier) Apply(ctx context.Context, cfg Config, addresses Addresses) error {
	if err := a.ensureLink(ctx); err != nil {
		return err
	}

	path, cleanup, err := writeTempConfig(cfg)
	if err != nil {
		return err
	}
	defer cleanup()

	if _, err := a.Run(ctx, "wg", "syncconf", a.Interface, path); err != nil {
		return fmt.Errorf("syncing wireguard configuration: %w", err)
	}

	if err := a.applyAddress(ctx, addresses.IPv4, addresses.IPv4CIDR); err != nil {
		return err
	}

	if err := a.applyAddress(ctx, addresses.IPv6, addresses.IPv6CIDR); err != nil {
		return err
	}

	if err := a.applyMTU(ctx, cfg.MTU); err != nil {
		return err
	}

	if _, err := a.Run(ctx, "ip", "link", "set", "up", "dev", a.Interface); err != nil {
		return fmt.Errorf("bringing up %s: %w", a.Interface, err)
	}

	return nil
}

// applyMTU sizes the tunnel so a relayed packet still fits on the wire.
//
// Setting it every poll rather than only at creation is deliberate: the
// interface outlives the agent, so a tunnel left behind by an older build
// would otherwise keep the platform default forever.
func (a *WireGuardApplier) applyMTU(ctx context.Context, mtu int) error {
	if mtu <= 0 {
		return nil
	}

	if _, err := a.Run(ctx, "ip", "link", "set", "mtu", strconv.Itoa(mtu), "dev", a.Interface); err != nil {
		return fmt.Errorf("setting the %s MTU to %d: %w", a.Interface, mtu, err)
	}

	return nil
}

// Close removes the interface.
func (a *WireGuardApplier) Close(ctx context.Context) error {
	_, err := a.Run(ctx, "ip", "link", "delete", "dev", a.Interface)

	return err
}

// ensureLink creates the interface if it is not already present.
//
// A kernel WireGuard device is tried first and userspace wireguard-go is the
// fallback, because the kernel module is absent in many containers and VMs.
func (a *WireGuardApplier) ensureLink(ctx context.Context) error {
	if _, err := a.Run(ctx, "ip", "link", "show", "dev", a.Interface); err == nil {
		return nil
	}

	if _, err := a.Run(ctx, "ip", "link", "add", "dev", a.Interface, "type", "wireguard"); err == nil {
		return nil
	}

	if _, err := exec.LookPath("wireguard-go"); err != nil {
		return fmt.Errorf(
			"cannot create %s: the kernel wireguard module is unavailable and wireguard-go is not installed",
			a.Interface,
		)
	}

	if _, err := a.Run(ctx, "wireguard-go", a.Interface); err != nil {
		return fmt.Errorf("starting userspace wireguard on %s: %w", a.Interface, err)
	}

	return nil
}

// applyAddress installs one address, using `replace` so reapplying is a no-op
// rather than an error.
//
// The prefix comes from the network's pool, not /32, so the kernel installs a
// route covering every peer in the hyperlocal.
func (a *WireGuardApplier) applyAddress(ctx context.Context, address, poolCIDR string) error {
	if address == "" {
		return nil
	}

	prefix := prefixLengthOf(poolCIDR)
	if prefix == "" {
		prefix = defaultPrefixFor(address)
	}

	if _, err := a.Run(ctx, "ip", "address", "replace", address+"/"+prefix, "dev", a.Interface); err != nil {
		return fmt.Errorf("assigning %s to %s: %w", address, a.Interface, err)
	}

	return nil
}

func prefixLengthOf(cidr string) string {
	_, suffix, found := strings.Cut(cidr, "/")
	if !found {
		return ""
	}

	if _, err := strconv.Atoi(suffix); err != nil {
		return ""
	}

	return suffix
}

func defaultPrefixFor(address string) string {
	if strings.Contains(address, ":") {
		return "128"
	}

	return "32"
}

// writeTempConfig writes the configuration to an owner-only temporary file.
//
// The file holds the private key, so it is created with 0600 from the start
// rather than being chmodded after the fact, and removed as soon as wg has read
// it.
func writeTempConfig(cfg Config) (string, func(), error) {
	file, err := os.CreateTemp("", "hyperlocal-wg-*.conf")
	if err != nil {
		return "", func() {}, fmt.Errorf("creating temporary configuration: %w", err)
	}

	path := file.Name()
	cleanup := func() {
		file.Close()
		os.Remove(path)
	}

	if err := file.Chmod(0o600); err != nil {
		cleanup()

		return "", func() {}, fmt.Errorf("securing temporary configuration: %w", err)
	}

	if _, err := file.WriteString(cfg.Render()); err != nil {
		cleanup()

		return "", func() {}, fmt.Errorf("writing temporary configuration: %w", err)
	}

	if err := file.Close(); err != nil {
		cleanup()

		return "", func() {}, fmt.Errorf("closing temporary configuration: %w", err)
	}

	return path, cleanup, nil
}

// DryRunApplier prints what would be applied and changes nothing.
//
// This is the default, so running the agent on a workstation cannot
// accidentally reconfigure its networking.
type DryRunApplier struct {
	Out io.Writer
}

// Apply writes the configuration that would have been installed.
func (d *DryRunApplier) Apply(_ context.Context, cfg Config, addresses Addresses) error {
	fmt.Fprintf(d.Out, "[dry-run] would assign %s / %s and apply:\n%s\n",
		orNone(addresses.IPv4), orNone(addresses.IPv6), cfg.Redacted())

	return nil
}

// Close does nothing.
func (d *DryRunApplier) Close(context.Context) error {
	return nil
}

func orNone(value string) string {
	if value == "" {
		return "(none)"
	}

	return value
}
