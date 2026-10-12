package agent

import (
	"bytes"
	"log/slog"
	"strings"
	"testing"

	"github.com/josephmcgarvey/hyperlocal-control/agent/internal/api"
	"github.com/josephmcgarvey/hyperlocal-control/agent/internal/state"
)

// agentWithLog returns an agent whose log output can be read back.
func agentWithLog(t *testing.T) (*Agent, *bytes.Buffer) {
	t.Helper()

	store, err := state.NewStore(t.TempDir())
	if err != nil {
		t.Fatalf("NewStore() error = %v", err)
	}

	var captured bytes.Buffer

	instance, err := New(store, Options{
		Logger: slog.New(slog.NewTextHandler(&captured, &slog.HandlerOptions{Level: slog.LevelWarn})),
	})
	if err != nil {
		t.Fatalf("New() error = %v", err)
	}

	return instance, &captured
}

// There is no self-update, so saying so to whoever has a shell on the machine
// is the only thing the agent can usefully do about being out of date.
func TestAnOutdatedAgentSaysSo(t *testing.T) {
	instance, captured := agentWithLog(t)

	instance.noteVersion(api.HeartbeatResult{LatestVersion: "0.5.3", Outdated: true})

	logged := captured.String()

	if !strings.Contains(logged, "behind the version the control plane is serving") {
		t.Errorf("nothing was logged about being out of date:\n%s", logged)
	}

	if !strings.Contains(logged, "available=0.5.3") {
		t.Errorf("the available version was not named:\n%s", logged)
	}
}

// A warning every poll about something only a person can fix is noise, and
// noise is how the warning that matters gets missed.
func TestAnOutdatedAgentSaysSoOnlyOnce(t *testing.T) {
	instance, captured := agentWithLog(t)

	result := api.HeartbeatResult{LatestVersion: "0.5.3", Outdated: true}

	for range 5 {
		instance.noteVersion(result)
	}

	if count := strings.Count(captured.String(), "behind the version"); count != 1 {
		t.Errorf("logged %d times, want once", count)
	}
}

// A further release is worth hearing about, even having already complained.
func TestANewerReleaseIsWorthSayingAgain(t *testing.T) {
	instance, captured := agentWithLog(t)

	instance.noteVersion(api.HeartbeatResult{LatestVersion: "0.5.3", Outdated: true})
	instance.noteVersion(api.HeartbeatResult{LatestVersion: "0.6.0", Outdated: true})

	if count := strings.Count(captured.String(), "behind the version"); count != 2 {
		t.Errorf("logged %d times, want one per version", count)
	}
}

func TestACurrentAgentSaysNothing(t *testing.T) {
	instance, captured := agentWithLog(t)

	instance.noteVersion(api.HeartbeatResult{LatestVersion: "0.5.3", Outdated: false})

	if captured.Len() != 0 {
		t.Errorf("a current agent logged something:\n%s", captured.String())
	}
}
