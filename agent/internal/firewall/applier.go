package firewall

import (
	"context"
	"fmt"
	"io"
	"os/exec"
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
}

// Apply writes the rendered policy.
func (d *DryRun) Apply(_ context.Context, policy Policy) error {
	fmt.Fprintf(d.Out, "[dry-run] would install firewall policy:\n%s\n", RenderNftables(policy))

	return nil
}

// Close does nothing.
func (d *DryRun) Close(context.Context) error {
	return nil
}
