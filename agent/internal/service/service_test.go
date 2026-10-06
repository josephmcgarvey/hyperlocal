package service

import (
	"context"
	"errors"
	"strings"
	"testing"
)

// recorder captures the commands a Remover would run, and can fail chosen ones.
type recorder struct {
	commands []string
	removed  []string
	present  map[string]bool
	failOn   string
}

func (r *recorder) run(_ context.Context, name string, args ...string) ([]byte, error) {
	line := strings.TrimSpace(name + " " + strings.Join(args, " "))
	r.commands = append(r.commands, line)

	if r.failOn != "" && strings.Contains(line, r.failOn) {
		return nil, errors.New("command failed")
	}

	return nil, nil
}

func (r *recorder) exists(path string) bool { return r.present[path] }

func (r *recorder) removeFile(path string) error {
	r.removed = append(r.removed, path)

	return nil
}

func (r *recorder) remover(goos string) *Remover {
	return &Remover{OS: goos, Run: r.run, Exists: r.exists, RemoveFile: r.removeFile}
}

func (r *recorder) ran(fragment string) bool {
	for _, command := range r.commands {
		if strings.Contains(command, fragment) {
			return true
		}
	}

	return false
}

func TestRemoveTakesTheServiceOffEachPlatform(t *testing.T) {
	cases := []struct {
		goos    string
		present map[string]bool
		// commands that must run, and the file that must be deleted.
		wants   []string
		deletes string
	}{
		{
			goos:    "linux",
			present: map[string]bool{UnitPath: true},
			wants:   []string{"systemctl disable --now hyperlocal-agent", "systemctl daemon-reload"},
			deletes: UnitPath,
		},
		{
			goos:    "windows",
			wants:   []string{"schtasks /end /tn HyperlocalAgent", "schtasks /delete /tn HyperlocalAgent /f"},
			deletes: "",
		},
		{
			goos:    "darwin",
			present: map[string]bool{LaunchdPlist: true},
			wants:   []string{"launchctl bootout system/" + LaunchdLabel},
			deletes: LaunchdPlist,
		},
	}

	for _, test := range cases {
		t.Run(test.goos, func(t *testing.T) {
			rec := &recorder{present: test.present}

			removed, err := rec.remover(test.goos).Remove(context.Background())
			if err != nil {
				t.Fatalf("Remove() error = %v", err)
			}

			if !removed {
				t.Error("Remove() reported nothing removed, want it to report the service was there")
			}

			for _, want := range test.wants {
				if !rec.ran(want) {
					t.Errorf("never ran %q; ran %v", want, rec.commands)
				}
			}

			if test.deletes == "" {
				return
			}

			if len(rec.removed) != 1 || rec.removed[0] != test.deletes {
				t.Errorf("deleted %v, want just %s", rec.removed, test.deletes)
			}
		})
	}
}

func TestRemoveLeavesAMachineAloneWhenNoServiceIsInstalled(t *testing.T) {
	// A machine that never had the service, or had it taken off by hand, is
	// already where the caller wants it. Reporting that as an error would make
	// an uninstall fail on exactly the machines needing the least work, and on
	// Windows deleting an absent task is itself an error — hence the query
	// first.
	for _, goos := range []string{"linux", "windows", "darwin"} {
		t.Run(goos, func(t *testing.T) {
			rec := &recorder{present: map[string]bool{}, failOn: "/query"}

			removed, err := rec.remover(goos).Remove(context.Background())
			if err != nil {
				t.Fatalf("Remove() error = %v, want nil for an absent service", err)
			}

			if removed {
				t.Error("Remove() claimed to remove a service that was not installed")
			}

			if rec.ran("/delete") || rec.ran("disable") || rec.ran("bootout") {
				t.Errorf("tried to tear down an absent service: %v", rec.commands)
			}

			if len(rec.removed) != 0 {
				t.Errorf("deleted %v, want nothing", rec.removed)
			}
		})
	}
}

func TestRemoveFallsBackToUnloadWhenBootoutIsUnsupported(t *testing.T) {
	// bootout is the current spelling; older macOS only understands unload.
	rec := &recorder{present: map[string]bool{LaunchdPlist: true}, failOn: "bootout"}

	if _, err := rec.remover("darwin").Remove(context.Background()); err != nil {
		t.Fatalf("Remove() error = %v", err)
	}

	if !rec.ran("launchctl unload " + LaunchdPlist) {
		t.Errorf("never fell back to unload; ran %v", rec.commands)
	}
}

func TestRemoveReportsAFailureToDeleteSomethingThatIsThere(t *testing.T) {
	// The distinction that matters: absent is success, but present-and-stuck is
	// a leftover service that would restart the agent after an uninstall.
	rec := &recorder{failOn: "/delete"}

	removed, err := rec.remover("windows").Remove(context.Background())
	if err == nil {
		t.Fatal("Remove() error = nil, want the stuck task reported")
	}

	if removed {
		t.Error("Remove() reported success for a task it could not delete")
	}
}

func TestRemoveDoesNothingOnAnUnsupportedPlatform(t *testing.T) {
	rec := &recorder{}

	removed, err := rec.remover("plan9").Remove(context.Background())
	if err != nil || removed {
		t.Errorf("Remove() = %v, %v, want false, nil", removed, err)
	}

	if len(rec.commands) != 0 {
		t.Errorf("ran %v, want nothing", rec.commands)
	}
}
