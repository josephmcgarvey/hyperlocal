package firewall

import (
	"context"
	"fmt"
	"os/exec"
	"runtime"
	"sort"
	"strings"
)

// NewPlatformFirewall returns the firewall for the machine the agent is running
// on.
//
// Chosen at runtime rather than with build tags, so both renderers compile and
// are tested on every host regardless of build target.
func NewPlatformFirewall() Firewall {
	switch runtime.GOOS {
	case "linux":
		return NewApplier()

	case "windows":
		return NewNetshFirewall()

	case "darwin":
		return NewPfFirewall()

	default:
		return &Unsupported{OS: runtime.GOOS}
	}
}

// Unsupported stands in on platforms whose firewall the agent cannot drive.
type Unsupported struct {
	OS string
}

// Apply always fails, rather than quietly leaving a device unprotected while
// reporting success to the control plane.
func (u *Unsupported) Apply(context.Context, Policy) error {
	return fmt.Errorf("enforcing network policy is not supported on %s yet", u.OS)
}

// Close does nothing.
func (u *Unsupported) Close(context.Context) error {
	return nil
}

// uniquePorts returns the valid ports, sorted and deduplicated, so an unchanged
// policy always renders identically.
func uniquePorts(ports []int) []int {
	seen := map[int]bool{}
	unique := make([]int, 0, len(ports))

	for _, port := range ports {
		if port < 1 || port > 65535 || seen[port] {
			continue
		}

		seen[port] = true
		unique = append(unique, port)
	}

	sort.Ints(unique)

	return unique
}

func runNetsh(ctx context.Context, args ...string) error {
	cmd := exec.CommandContext(ctx, "netsh", args...)

	output, err := cmd.CombinedOutput()
	if err != nil {
		return fmt.Errorf("netsh %s: %w: %s", strings.Join(args, " "), err, strings.TrimSpace(string(output)))
	}

	return nil
}
