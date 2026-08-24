package firewall

import (
	"context"
	"strings"
	"testing"
)

// A dry run that prints nftables on Windows sends the reader hunting for a
// fault that is not there: the real apply path picks netsh correctly, and only
// the preview was ever wrong.
func TestDryRunRendersThePlatformThatWouldApplyIt(t *testing.T) {
	policy := Policy{
		Interface: "wg0",
		Peers: []PeerPolicy{{
			Addresses: []string{"100.100.0.3"},
			Inbound:   []Grant{{Protocol: "tcp", Ports: []int{22}}},
		}},
	}

	for _, tc := range []struct {
		goos    string
		wants   string
		rejects string
	}{
		{goos: "windows", wants: "netsh", rejects: "table inet"},
		{goos: "linux", wants: "table inet", rejects: "netsh"},
		{goos: "darwin", wants: "block on wg0", rejects: "table inet"},
	} {
		t.Run(tc.goos, func(t *testing.T) {
			var out strings.Builder

			dry := &DryRun{Out: &out, OS: tc.goos}
			if err := dry.Apply(context.Background(), policy); err != nil {
				t.Fatalf("Apply: %v", err)
			}

			if !strings.Contains(out.String(), tc.wants) {
				t.Errorf("dry run for %s should render its own backend (%q):\n%s", tc.goos, tc.wants, out.String())
			}

			if strings.Contains(out.String(), tc.rejects) {
				t.Errorf("dry run for %s rendered another platform's backend (%q):\n%s", tc.goos, tc.rejects, out.String())
			}
		})
	}
}

// The platform is named in the output, so a pasted dry run is self-describing.
func TestDryRunNamesThePlatform(t *testing.T) {
	var out strings.Builder

	dry := &DryRun{Out: &out, OS: "windows"}
	if err := dry.Apply(context.Background(), Policy{Interface: "wg0"}); err != nil {
		t.Fatalf("Apply: %v", err)
	}

	if !strings.Contains(out.String(), "(windows)") {
		t.Errorf("dry run should name the platform it rendered for:\n%s", out.String())
	}
}
