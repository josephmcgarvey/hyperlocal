package wgconf

import (
	"context"
	"fmt"
	"os"
	"path/filepath"
	"strings"
)

// WindowsApplier configures WireGuard through the official WireGuard for
// Windows package.
//
// Windows has no `ip` command and no way to create a WireGuard device from the
// shell. What it has is a signed kernel driver and a tunnel service manager:
// `wireguard.exe /installtunnelservice <conf>` creates and starts a tunnel from
// a wg-quick-style configuration, and the service applies the addressing that
// `ip address` would handle on Linux.
//
// Once a tunnel is running, `wg.exe syncconf` reconciles its peer set exactly as
// on Linux — so steady-state updates keep live sessions rather than rebuilding
// the tunnel on every poll. Only a change of addressing needs the service
// reinstalled, because addressing lives in the conf the service was installed
// from.
type WindowsApplier struct {
	// Interface is the tunnel name. WireGuard for Windows derives it from the
	// configuration file's basename.
	Interface string

	// ConfigDir is where the tunnel configuration is kept.
	ConfigDir string

	Run Runner

	// addresses is what the installed tunnel service was built with, so a
	// change can be detected and the service reinstalled.
	addresses Addresses
}

// NewWindowsApplier builds an applier for the named tunnel.
func NewWindowsApplier(name string) *WindowsApplier {
	return &WindowsApplier{
		Interface: name,
		ConfigDir: defaultWindowsConfigDir(),
		Run:       ExecRunner,
	}
}

// Apply installs or reconciles the tunnel.
func (a *WindowsApplier) Apply(ctx context.Context, cfg Config, addresses Addresses) error {
	running := a.tunnelRunning(ctx)

	// Addressing is baked into the configuration the service was installed
	// from, so it cannot be changed with syncconf.
	if !running || addresses != a.addresses {
		if err := a.install(ctx, cfg, addresses); err != nil {
			return err
		}

		a.addresses = addresses

		return nil
	}

	return a.sync(ctx, cfg)
}

// Close removes the tunnel service.
func (a *WindowsApplier) Close(ctx context.Context) error {
	_, err := a.Run(ctx, "wireguard.exe", "/uninstalltunnelservice", a.Interface)

	return err
}

// install writes a full configuration and hands it to the tunnel service.
func (a *WindowsApplier) install(ctx context.Context, cfg Config, addresses Addresses) error {
	path, err := a.writeConfig(cfg.RenderWithAddresses(addresses))
	if err != nil {
		return err
	}

	// Removing any previous service first, because installing over a running
	// tunnel of the same name fails. A tunnel that was not there is not an
	// error worth reporting.
	_, _ = a.Run(ctx, "wireguard.exe", "/uninstalltunnelservice", a.Interface)

	if _, err := a.Run(ctx, "wireguard.exe", "/installtunnelservice", path); err != nil {
		return fmt.Errorf("installing the %s tunnel service: %w", a.Interface, err)
	}

	return nil
}

// sync reconciles a running tunnel's peers without disturbing it.
func (a *WindowsApplier) sync(ctx context.Context, cfg Config) error {
	// syncconf takes the stripped form, without the Address lines the tunnel
	// service understands.
	path, err := a.writeStripped(cfg.Render())
	if err != nil {
		return err
	}

	if _, err := a.Run(ctx, "wg.exe", "syncconf", a.Interface, path); err != nil {
		return fmt.Errorf("syncing the %s tunnel: %w", a.Interface, err)
	}

	return nil
}

// tunnelRunning reports whether the tunnel service is up.
func (a *WindowsApplier) tunnelRunning(ctx context.Context) bool {
	_, err := a.Run(ctx, "wg.exe", "show", a.Interface)

	return err == nil
}

func (a *WindowsApplier) writeConfig(contents string) (string, error) {
	return a.write(a.Interface+".conf", contents)
}

func (a *WindowsApplier) writeStripped(contents string) (string, error) {
	return a.write(a.Interface+".sync.conf", contents)
}

// write stores a configuration file readable only by its owner.
//
// It holds the private key, so it is created restricted rather than tightened
// afterwards. On Windows the mode is advisory — the directory is under
// ProgramData, which is not world-readable — but it costs nothing to be
// explicit and keeps the behaviour identical when tested on other platforms.
func (a *WindowsApplier) write(name, contents string) (string, error) {
	if err := os.MkdirAll(a.ConfigDir, 0o700); err != nil {
		return "", fmt.Errorf("creating %s: %w", a.ConfigDir, err)
	}

	path := filepath.Join(a.ConfigDir, name)

	if err := os.WriteFile(path, []byte(contents), 0o600); err != nil {
		return "", fmt.Errorf("writing %s: %w", path, err)
	}

	return path, nil
}

// defaultWindowsConfigDir is where the tunnel configuration lives.
func defaultWindowsConfigDir() string {
	if data := os.Getenv("ProgramData"); data != "" {
		return filepath.Join(data, "hyperlocal-agent")
	}

	return filepath.Join("C:\\", "ProgramData", "hyperlocal-agent")
}

// RenderWithAddresses produces a wg-quick-style configuration, including the
// interface addressing that the Windows tunnel service applies for us.
//
// `wg` itself rejects the Address key, so this form is only for installing a
// tunnel — reconciling a running one uses Render.
func (c Config) RenderWithAddresses(addresses Addresses) string {
	rendered := c.Render()

	// Inserted immediately after the [Interface] header, where wg-quick and the
	// Windows tunnel service expect them. Render itself cannot carry either,
	// because `wg syncconf` on the other platforms would reject them.
	var header strings.Builder

	if addressLine := strings.Join(addressesWithPrefixes(addresses), ", "); addressLine != "" {
		fmt.Fprintf(&header, "Address = %s\n", addressLine)
	}

	if c.MTU > 0 {
		fmt.Fprintf(&header, "MTU = %d\n", c.MTU)
	}

	if header.Len() == 0 {
		return rendered
	}

	return strings.Replace(rendered, "[Interface]\n", "[Interface]\n"+header.String(), 1)
}

// addressesWithPrefixes renders this device's addresses with the network's
// prefix, so the tunnel carries a route for the whole hyperlocal.
func addressesWithPrefixes(addresses Addresses) []string {
	out := []string{}

	for _, pair := range [][2]string{
		{addresses.IPv4, addresses.IPv4CIDR},
		{addresses.IPv6, addresses.IPv6CIDR},
	} {
		address, pool := pair[0], pair[1]

		if address == "" {
			continue
		}

		prefix := prefixLengthOf(pool)
		if prefix == "" {
			prefix = defaultPrefixFor(address)
		}

		out = append(out, address+"/"+prefix)
	}

	return out
}
