// Package service removes the background service the installers register.
//
// Only removal lives here. Installing is the installer scripts' job, because
// they know the flags a machine was set up with and re-deriving that inside the
// agent would make two sources of truth for one decision. Removal needs no such
// knowledge: the service is identified by name alone.
package service

import (
	"context"
	"errors"
	"fmt"
	"os"
	"os/exec"
	"runtime"
	"strings"
)

// What each installer registers.
//
// These are a contract with resources/install/agent.ps1 and
// resources/install/agent.sh. Changing a name here without changing the
// matching installer leaves behind a service that nothing removes.
const (
	// TaskName is the Windows scheduled task.
	TaskName = "HyperlocalAgent"

	// UnitName is the systemd unit, without its .service suffix.
	UnitName = "hyperlocal-agent"

	// UnitPath is where the installer writes the systemd unit.
	UnitPath = "/etc/systemd/system/hyperlocal-agent.service"

	// LaunchdLabel is the macOS job label.
	LaunchdLabel = "com.mcgstrategic.hyperlocal-agent"

	// LaunchdPlist is where the installer writes the launchd job.
	LaunchdPlist = "/Library/LaunchDaemons/com.mcgstrategic.hyperlocal-agent.plist"
)

// Runner executes a command. Injectable so removal can be tested without a
// service manager.
type Runner func(ctx context.Context, name string, args ...string) ([]byte, error)

// Remover takes the agent's background service off a machine.
//
// The zero value acts on the platform it is running on, driving the real
// service managers. Every field exists so a test can watch what would be done
// instead.
type Remover struct {
	// OS names the platform to act on. Empty means the one we are running on.
	OS string

	// Run executes a service-manager command.
	Run Runner

	// Exists reports whether a path is present.
	Exists func(path string) bool

	// RemoveFile deletes a path.
	RemoveFile func(path string) error
}

// Remove stops and deregisters the service.
//
// The bool reports whether a service was actually there to remove, so a caller
// can tell a person what happened without claiming to have removed something
// that was never installed.
//
// Absence is success, not an error: a machine that never had the service, or
// had it taken off by hand, is already in the state the caller wants. An error
// here is a real failure to remove something that is genuinely there — worth
// reporting, but not a reason to abandon the rest of an uninstall.
func (r *Remover) Remove(ctx context.Context) (bool, error) {
	switch r.goos() {
	case "linux":
		return r.removeSystemd(ctx)

	case "windows":
		return r.removeScheduledTask(ctx)

	case "darwin":
		return r.removeLaunchd(ctx)

	default:
		return false, nil
	}
}

// Describe names the service on this platform, for messages to a person.
func (r *Remover) Describe() string {
	switch r.goos() {
	case "linux":
		return "systemd unit " + UnitName

	case "windows":
		return "scheduled task " + TaskName

	case "darwin":
		return "launchd job " + LaunchdLabel

	default:
		return "background service"
	}
}

func (r *Remover) removeSystemd(ctx context.Context) (bool, error) {
	if !r.exists(UnitPath) {
		return false, nil
	}

	// Disabling fails on a unit that was never enabled and stopping fails on
	// one already stopped. Neither is worth reporting during an uninstall.
	_, _ = r.run(ctx, "systemctl", "disable", "--now", UnitName)

	if err := r.removeFile(UnitPath); err != nil {
		return false, fmt.Errorf("removing %s: %w", UnitPath, err)
	}

	// Without this, systemd keeps offering a unit whose file has gone.
	_, _ = r.run(ctx, "systemctl", "daemon-reload")

	return true, nil
}

func (r *Remover) removeScheduledTask(ctx context.Context) (bool, error) {
	// schtasks has no delete-if-present, and deleting a task that is not there
	// is an error, so presence is established first.
	if _, err := r.run(ctx, "schtasks", "/query", "/tn", TaskName); err != nil {
		return false, nil
	}

	// A running task owns a live agent process. Ending it first means the
	// delete is not racing one.
	_, _ = r.run(ctx, "schtasks", "/end", "/tn", TaskName)

	if _, err := r.run(ctx, "schtasks", "/delete", "/tn", TaskName, "/f"); err != nil {
		return false, fmt.Errorf("deleting the %s scheduled task: %w", TaskName, err)
	}

	return true, nil
}

func (r *Remover) removeLaunchd(ctx context.Context) (bool, error) {
	if !r.exists(LaunchdPlist) {
		return false, nil
	}

	// bootout is the current spelling; unload is the one that works on older
	// releases. Trying the modern one first means a supported system never
	// shells out twice, and an older one still gets unloaded.
	if _, err := r.run(ctx, "launchctl", "bootout", "system/"+LaunchdLabel); err != nil {
		_, _ = r.run(ctx, "launchctl", "unload", LaunchdPlist)
	}

	if err := r.removeFile(LaunchdPlist); err != nil {
		return false, fmt.Errorf("removing %s: %w", LaunchdPlist, err)
	}

	return true, nil
}

func (r *Remover) goos() string {
	if r.OS != "" {
		return r.OS
	}

	return runtime.GOOS
}

func (r *Remover) run(ctx context.Context, name string, args ...string) ([]byte, error) {
	if r.Run != nil {
		return r.Run(ctx, name, args...)
	}

	output, err := exec.CommandContext(ctx, name, args...).CombinedOutput()
	if err != nil {
		return output, fmt.Errorf("%s %s: %w: %s",
			name, strings.Join(args, " "), err, strings.TrimSpace(string(output)))
	}

	return output, nil
}

func (r *Remover) exists(path string) bool {
	if r.Exists != nil {
		return r.Exists(path)
	}

	_, err := os.Stat(path)

	return err == nil
}

func (r *Remover) removeFile(path string) error {
	if r.RemoveFile != nil {
		return r.RemoveFile(path)
	}

	if err := os.Remove(path); err != nil && !errors.Is(err, os.ErrNotExist) {
		return err
	}

	return nil
}
