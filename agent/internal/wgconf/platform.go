package wgconf

import (
	"context"
	"fmt"
	"runtime"
)

// NewPlatformApplier returns the applier for the machine the agent is running on.
//
// Chosen at runtime rather than with build tags so every implementation
// compiles, and is testable, on any host. The implementations only shell out to
// platform tools; nothing in them is tied to the build target.
func NewPlatformApplier(iface string) Applier {
	switch runtime.GOOS {
	case "linux":
		return NewWireGuardApplier(iface)

	case "windows":
		return NewWindowsApplier(iface)

	case "darwin":
		return NewDarwinApplier(iface)

	default:
		return &UnsupportedApplier{OS: runtime.GOOS}
	}
}

// UnsupportedApplier stands in on platforms the agent cannot configure.
//
// It fails loudly on the first apply rather than pretending to work. Running
// without --apply still works everywhere, which is enough to enrol a machine
// and inspect what would be installed.
type UnsupportedApplier struct {
	OS string
}

// Apply always fails, explaining what is missing.
func (u *UnsupportedApplier) Apply(context.Context, Config, Addresses) error {
	return fmt.Errorf(
		"configuring WireGuard is not supported on %s yet; the agent runs in dry-run on this platform",
		u.OS,
	)
}

// Close does nothing.
func (u *UnsupportedApplier) Close(context.Context) error {
	return nil
}
