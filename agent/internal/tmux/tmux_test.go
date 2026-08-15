package tmux

import (
	"strings"
	"testing"
)

func TestFormatUsesNoControlCharacters(t *testing.T) {
	// tmux rewrites control characters when expanding a format, so a tab
	// delimiter arrives as an underscore and every line parses as one field.
	// This is the regression that hid every reported session.
	for _, char := range format {
		if char < 0x20 {
			t.Fatalf("format contains control character %q", char)
		}
	}
}

func TestParseReadsEveryField(t *testing.T) {
	sessions := parse("main|3|1|1754689200|/home/dev/app\n")

	if len(sessions) != 1 {
		t.Fatalf("got %d sessions, want 1", len(sessions))
	}

	got := sessions[0]

	if got.Name != "main" {
		t.Errorf("Name = %q, want \"main\"", got.Name)
	}

	if got.Windows != 3 {
		t.Errorf("Windows = %d, want 3", got.Windows)
	}

	if !got.Attached {
		t.Error("Attached = false, want true")
	}

	if got.WorkingDirectory != "/home/dev/app" {
		t.Errorf("WorkingDirectory = %q", got.WorkingDirectory)
	}

	if got.LastActivityAt == "" {
		t.Error("LastActivityAt should be set from the activity timestamp")
	}
}

func TestParseKeepsADelimiterInsideThePath(t *testing.T) {
	// The path is last and split with a bound, so a delimiter in it is data,
	// not a field boundary.
	sessions := parse("main|1|0|0|/home/dev/weird|dir\n")

	if len(sessions) != 1 {
		t.Fatalf("got %d sessions, want 1", len(sessions))
	}

	if got := sessions[0].WorkingDirectory; got != "/home/dev/weird|dir" {
		t.Errorf("WorkingDirectory = %q, want the full path", got)
	}
}

func TestParseHandlesDetachedSessions(t *testing.T) {
	sessions := parse("build|1|0|0|/srv\n")

	if sessions[0].Attached {
		t.Error("a session_attached of 0 must parse as detached")
	}

	if sessions[0].LastActivityAt != "" {
		t.Error("a zero activity timestamp should be left empty, not converted to the epoch")
	}
}

func TestParseReadsSeveralSessions(t *testing.T) {
	sessions := parse("main|3|1|1754689200|/a\nbuild|1|0|1754689100|/b\n")

	if len(sessions) != 2 {
		t.Fatalf("got %d sessions, want 2", len(sessions))
	}
}

func TestParseSkipsMalformedLines(t *testing.T) {
	sessions := parse("\nmain|3|1|1|/a\ntruncated|1\nbad|notanumber|1|1|/c\n")

	if len(sessions) != 1 {
		t.Fatalf("got %d sessions, want only the well-formed one", len(sessions))
	}

	if sessions[0].Name != "main" {
		t.Errorf("kept the wrong session: %q", sessions[0].Name)
	}
}

func TestParseOfEmptyOutputIsAnEmptySlice(t *testing.T) {
	sessions := parse("")

	// Not nil: the control plane treats an empty list as "no sessions", whereas
	// a nil would be omitted from the JSON body entirely.
	if sessions == nil {
		t.Fatal("parse returned nil, want an empty slice")
	}

	if len(sessions) != 0 {
		t.Errorf("got %d sessions, want 0", len(sessions))
	}
}

func TestNoServerRunningIsNotAnError(t *testing.T) {
	for name, stderr := range map[string]string{
		"no server":      "no server running on /tmp/tmux-1000/default",
		"no sessions":    "no sessions",
		"silent":         "",
		"socket missing": "error connecting to /tmp/tmux-0/default (No such file or directory)",
		"socket refused": "error connecting to /tmp/tmux-0/default (Connection refused)",
	} {
		t.Run(name, func(t *testing.T) {
			if !noServerRunning([]byte(stderr)) {
				t.Errorf("noServerRunning(%q) = false, want true", stderr)
			}
		})
	}
}

func TestRealFailuresAreReported(t *testing.T) {
	if noServerRunning([]byte("tmux: invalid option -- 'Z'")) {
		t.Error("a genuine tmux failure must not be treated as an idle server")
	}
}

func TestParseOfRealTmuxOutputShape(t *testing.T) {
	// Exactly what tmux 3.4 emits for the format above.
	sessions := parse("claude-demo|1|0|1786223992|/home/exedev/hyperlocal-control\n")

	if len(sessions) != 1 {
		t.Fatalf("got %d sessions, want 1", len(sessions))
	}

	if !strings.HasPrefix(sessions[0].LastActivityAt, "2026-") {
		t.Errorf("LastActivityAt = %q, want an RFC3339 timestamp", sessions[0].LastActivityAt)
	}
}
