package wgconf

import (
	"context"
	"fmt"
	"os"
	"path/filepath"
	"strconv"
	"strings"
)

// DarwinRunDir is where wireguard-go keeps its name and socket files.
//
// This is the path wg(8) scans to find userspace interfaces, so it is not
// arbitrary — putting the files anywhere else would leave `wg` unable to see
// the tunnel.
const DarwinRunDir = "/var/run/wireguard"

// DarwinApplier configures WireGuard on macOS.
//
// macOS has no kernel WireGuard and no `ip` command. Tunnels are userspace
// `wireguard-go` processes on `utun` devices, and the kernel picks the utun
// number — so the interface the agent asked for and the one it gets are not the
// same thing. wireguard-go writes the real name to a file, which is how this
// applier learns it, and everything afterwards is addressed with ifconfig and
// route rather than ip.
type DarwinApplier struct {
	// Interface is the logical name used for the name and socket files.
	Interface string

	// RunDir holds those files.
	RunDir string

	Run Runner

	// resolved is the utun device the kernel actually handed us.
	resolved string
}

// NewDarwinApplier builds an applier for the named tunnel.
func NewDarwinApplier(name string) *DarwinApplier {
	return &DarwinApplier{
		Interface: name,
		RunDir:    DarwinRunDir,
		Run:       ExecRunner,
	}
}

// Apply reconciles the tunnel with the given configuration.
func (a *DarwinApplier) Apply(ctx context.Context, cfg Config, addresses Addresses) error {
	device, err := a.ensureDevice(ctx)
	if err != nil {
		return err
	}

	path, cleanup, err := writeTempConfig(cfg)
	if err != nil {
		return err
	}
	defer cleanup()

	// syncconf reconciles in place, exactly as on Linux, so live sessions
	// survive a poll that changed nothing.
	if _, err := a.Run(ctx, "wg", "syncconf", device, path); err != nil {
		return fmt.Errorf("syncing wireguard configuration: %w", err)
	}

	if err := a.applyAddresses(ctx, device, addresses); err != nil {
		return err
	}

	if cfg.MTU > 0 {
		if _, err := a.Run(ctx, "ifconfig", device, "mtu", strconv.Itoa(cfg.MTU)); err != nil {
			return fmt.Errorf("setting the %s MTU to %d: %w", device, cfg.MTU, err)
		}
	}

	if _, err := a.Run(ctx, "ifconfig", device, "up"); err != nil {
		return fmt.Errorf("bringing up %s: %w", device, err)
	}

	return a.applyRoutes(ctx, device, addresses)
}

// Close stops the tunnel and removes its files.
func (a *DarwinApplier) Close(ctx context.Context) error {
	device := a.deviceName()

	if device != "" {
		_, _ = a.Run(ctx, "ifconfig", device, "down")
	}

	os.Remove(a.namePath())
	os.Remove(filepath.Join(a.RunDir, a.Interface+".sock"))

	a.resolved = ""

	return nil
}

// ensureDevice returns the running utun device, starting one if needed.
func (a *DarwinApplier) ensureDevice(ctx context.Context) (string, error) {
	if device := a.deviceName(); device != "" && a.deviceExists(ctx, device) {
		a.resolved = device

		return device, nil
	}

	if err := os.MkdirAll(a.RunDir, 0o700); err != nil {
		return "", fmt.Errorf("creating %s: %w", a.RunDir, err)
	}

	// wireguard-go reports the utun number it was given by writing it here.
	// Passing the variable through env(1) keeps this a plain command, which is
	// what makes the applier testable without a real process.
	if _, err := a.Run(ctx, "env",
		"WG_TUN_NAME_FILE="+a.namePath(),
		"wireguard-go", "utun",
	); err != nil {
		return "", fmt.Errorf("starting wireguard-go: %w (is it installed? brew install wireguard-tools)", err)
	}

	device := a.deviceName()
	if device == "" {
		return "", fmt.Errorf("wireguard-go did not report an interface name in %s", a.namePath())
	}

	a.resolved = device

	return device, nil
}

// deviceName reads the utun name wireguard-go chose.
func (a *DarwinApplier) deviceName() string {
	if a.resolved != "" {
		return a.resolved
	}

	raw, err := os.ReadFile(a.namePath())
	if err != nil {
		return ""
	}

	return strings.TrimSpace(string(raw))
}

func (a *DarwinApplier) deviceExists(ctx context.Context, device string) bool {
	_, err := a.Run(ctx, "ifconfig", device)

	return err == nil
}

func (a *DarwinApplier) namePath() string {
	return filepath.Join(a.RunDir, a.Interface+".name")
}

// applyAddresses assigns this device's tunnel addresses.
//
// A utun is a point-to-point device, so the IPv4 form names the address twice:
// once as the local end and once as the peer. Omitting the second is the usual
// way to end up with an interface that is configured but cannot be used.
func (a *DarwinApplier) applyAddresses(ctx context.Context, device string, addresses Addresses) error {
	if addresses.IPv4 != "" {
		if _, err := a.Run(ctx, "ifconfig", device, "inet", addresses.IPv4, addresses.IPv4, "alias"); err != nil {
			return fmt.Errorf("assigning %s to %s: %w", addresses.IPv4, device, err)
		}
	}

	if addresses.IPv6 != "" {
		prefix := prefixLengthOf(addresses.IPv6CIDR)
		if prefix == "" {
			prefix = "128"
		}

		if _, err := a.Run(ctx, "ifconfig", device, "inet6", addresses.IPv6, "prefixlen", prefix, "alias"); err != nil {
			return fmt.Errorf("assigning %s to %s: %w", addresses.IPv6, device, err)
		}
	}

	return nil
}

// applyRoutes points the hyperlocal at the tunnel.
//
// On Linux the pool prefix on the address is enough for the kernel to install
// this route. A point-to-point utun gets only a host route, so the subnet has
// to be added explicitly or no peer but the local address is reachable.
func (a *DarwinApplier) applyRoutes(ctx context.Context, device string, addresses Addresses) error {
	for _, route := range []struct{ family, cidr string }{
		{"-inet", addresses.IPv4CIDR},
		{"-inet6", addresses.IPv6CIDR},
	} {
		if route.cidr == "" {
			continue
		}

		// -q keeps it quiet, and a route that is already present is not a
		// failure worth reporting on every poll.
		_, _ = a.Run(ctx, "route", "-q", "-n", "add", route.family, route.cidr, "-interface", device)
	}

	return nil
}
