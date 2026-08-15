// Package tmux reports the persistent sessions on this machine.
package tmux

import (
	"context"
	"errors"
	"fmt"
	"os/exec"
	"strconv"
	"strings"
	"time"

	"github.com/josephmcgarvey/hyperlocal-control/agent/internal/api"
)

// delimiter separates fields in the format string.
//
// Deliberately NOT a tab: tmux sanitises control characters when expanding a
// format, silently rewriting every tab to an underscore, which makes a
// tab-delimited format parse as a single field.
const delimiter = "|"

// fieldCount is the number of fields format produces.
const fieldCount = 5

// format asks tmux for exactly the fields the control plane stores.
//
// session_path comes last on purpose. A path may legitimately contain the
// delimiter, and parsing with a bounded split means anything after the fourth
// delimiter is treated as part of the path rather than shifting the fields.
const format = "#{session_name}" + delimiter +
	"#{session_windows}" + delimiter +
	"#{session_attached}" + delimiter +
	"#{session_activity}" + delimiter +
	"#{session_path}"

// List returns the current tmux sessions.
//
// A missing tmux binary and a machine with no tmux server running are both
// normal, and reported as an empty list rather than an error. Anything else is
// returned so it can be logged instead of vanishing.
func List(ctx context.Context) ([]api.TmuxSession, error) {
	binary, err := exec.LookPath("tmux")
	if err != nil {
		return []api.TmuxSession{}, nil
	}

	cmd := exec.CommandContext(ctx, binary, "list-sessions", "-F", format)

	output, err := cmd.Output()
	if err != nil {
		var exitErr *exec.ExitError

		if errors.As(err, &exitErr) && noServerRunning(exitErr.Stderr) {
			return []api.TmuxSession{}, nil
		}

		return []api.TmuxSession{}, fmt.Errorf("listing tmux sessions: %w", err)
	}

	return parse(string(output)), nil
}

// noServerRunning reports whether tmux failed simply because nothing is running.
//
// tmux words this differently depending on how it fails to reach a server: it
// says "no server running" when the socket directory exists, and "error
// connecting to <socket> (No such file or directory)" when it does not. Both
// mean the same thing — this machine has no tmux sessions — and neither is
// worth logging as a failure.
func noServerRunning(stderr []byte) bool {
	message := strings.ToLower(string(stderr))

	if strings.TrimSpace(message) == "" {
		return true
	}

	for _, pattern := range []string{
		"no server running",
		"no sessions",
		"error connecting to",
	} {
		if strings.Contains(message, pattern) {
			return true
		}
	}

	return false
}

func parse(output string) []api.TmuxSession {
	sessions := []api.TmuxSession{}

	for _, line := range strings.Split(strings.TrimSpace(output), "\n") {
		if line == "" {
			continue
		}

		fields := strings.SplitN(line, delimiter, fieldCount)
		if len(fields) < fieldCount {
			continue
		}

		windows, windowsOK := atoi(fields[1])
		attached, attachedOK := atoi(fields[2])

		// If the numeric fields are not numeric, the line did not have the
		// shape we asked for — most likely a delimiter inside a session name.
		// Skipping beats recording nonsense.
		if !windowsOK || !attachedOK {
			continue
		}

		session := api.TmuxSession{
			Name:             fields[0],
			Windows:          windows,
			Attached:         attached != 0,
			WorkingDirectory: fields[4],
		}

		if activity, ok := atoi(fields[3]); ok && activity > 0 {
			session.LastActivityAt = time.Unix(int64(activity), 0).UTC().Format(time.RFC3339)
		}

		sessions = append(sessions, session)
	}

	return sessions
}

func atoi(raw string) (int, bool) {
	value, err := strconv.Atoi(strings.TrimSpace(raw))
	if err != nil {
		return 0, false
	}

	return value, true
}
