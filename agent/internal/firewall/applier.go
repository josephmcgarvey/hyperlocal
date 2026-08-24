package firewall

import (
	"context"
	"fmt"
	"io"
	"os/exec"
	"runtime"
	"strings"
)

// Firewall installs a policy on the machine.
type Firewall interface {
	Apply(ctx context.Context, policy Policy) error
	Close(ctx context.Context) error
}

// Applier drives nft(8).
type Applier struct {
	// Run executes nft with the given script on stdin. Injectable for tests.
	Run func(ctx context.Context, script string) error
}

// NewApplier builds a firewall backed by the real nft binary.
func NewApplier() *Applier {
	return &Applier{Run: runNft}
}

// Apply replaces the agent's table with the given policy.
func (a *Applier) Apply(ctx context.Context, policy Policy) error {
	if err := a.Run(ctx, RenderNftables(policy)); err != nil {
		return fmt.Errorf("applying firewall policy: %w", err)
	}

	return nil
}

// Close removes the agent's table, leaving the rest of the firewall alone.
func (a *Applier) Close(ctx context.Context) error {
	script := fmt.Sprintf("table inet %s\ndelete table inet %s\n", TableName, TableName)

	return a.Run(ctx, script)
}

func runNft(ctx context.Context, script string) error {
	cmd := exec.CommandContext(ctx, "nft", "-f", "-")
	cmd.Stdin = strings.NewReader(script)

	output, err := cmd.CombinedOutput()
	if err != nil {
		return fmt.Errorf("nft -f: %w: %s", err, strings.TrimSpace(string(output)))
	}

	return nil
}

// DryRun prints the ruleset that would be installed and changes nothing.
type DryRun struct {
	Out io.Writer

	// OS names the platform to render for. Empty means the one we are running
	// on, which is what a person diagnosing their own machine wants.
	OS string
}

// Apply writes the rendered policy.
//
// Rendered for the platform that would actually apply it. Printing one backend
// everywhere is worse than printing nothing: someone reading nftables output on
// Windows reasonably concludes the agent is driving the wrong firewall, and
// goes looking for a fault that is not there.
func (d *DryRun) Apply(_ context.Context, policy Policy) error {
	goos := d.OS
	if goos == "" {
		goos = runtime.GOOS
	}

	fmt.Fprintf(d.Out, "[dry-run] would install firewall policy (%s):\n%s\n", goos, RenderFor(goos, policy))

	return nil
}

// RenderFor produces the human-readable ruleset for one platform.
func RenderFor(goos string, policy Policy) string {
	switch goos {
	case "linux":
		return RenderNftables(policy)

	case "windows":
		var out strings.Builder
		for _, command := range RenderNetsh(policy) {
			out.WriteString(command.String())
			out.WriteByte('\n')
		}

		return out.String()

	case "darwin":
		return RenderPf(policy)

	default:
		return fmt.Sprintf("enforcing network policy is not supported on %s yet\n", goos)
	}
}

// Close does nothing.
func (d *DryRun) Close(context.Context) error {
	return nil
}
