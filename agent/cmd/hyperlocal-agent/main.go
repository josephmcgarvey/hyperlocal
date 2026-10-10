// Command hyperlocal-agent is the device-side agent for hyperlocal-control.
//
// It enrols a machine, generates and owns its WireGuard private key locally,
// polls the control plane for compiled configuration, applies it, and reports
// heartbeats and tmux sessions.
package main

import (
	"context"
	"errors"
	"flag"
	"fmt"
	"log/slog"
	"os"
	"os/signal"
	"syscall"
	"time"

	"github.com/josephmcgarvey/hyperlocal-control/agent/internal/agent"
	"github.com/josephmcgarvey/hyperlocal-control/agent/internal/firewall"
	"github.com/josephmcgarvey/hyperlocal-control/agent/internal/service"
	"github.com/josephmcgarvey/hyperlocal-control/agent/internal/state"
	"github.com/josephmcgarvey/hyperlocal-control/agent/internal/wgconf"
)

const usage = `hyperlocal-agent %s

Usage:
  hyperlocal-agent activate --server URL [flags]
  hyperlocal-agent enroll --server URL --token TOKEN [flags]
  hyperlocal-agent run [flags]
  hyperlocal-agent sync [flags]
  hyperlocal-agent status
  hyperlocal-agent verify
  hyperlocal-agent rotate-key
  hyperlocal-agent logout
  hyperlocal-agent uninstall

Flags:
  --server URL       Control plane base URL
  --token TOKEN      Enrollment token (enroll only)
  --state-dir DIR    Where to keep the device identity (default %s)
  --interface NAME   WireGuard interface name (default wg0)
  --listen-port N    UDP port to listen on (default %d)
  --mtu N            Tunnel packet size in bytes (default %d), sized so a
                     relayed packet still fits on a 1500-byte path
  --interval D       Poll interval (default 1m)
  --ssh-user NAME    SSH user to advertise for copyable commands
  --apply            Actually configure WireGuard and the firewall; without it
                     the agent runs in dry-run and only prints what it would do
                     (uninstall ignores this and always acts for real)

Exit codes for verify, which the installers branch on:
  0  the identity is good, or is waiting for an operator to approve it
  1  the control plane could not be reached, so nothing was decided
  3  the identity was rejected and this machine must enrol again
  4  the device was revoked on purpose; re-enrolling is an operator's decision

  2 is skipped because flag parsing already uses it for a usage error.
`

// Exit statuses that mean something specific to a caller. Everything else
// fails with 1, and flag parsing owns 2.
const (
	exitRejected = 3
	exitRevoked  = 4
)

// exitCodeError fixes the process exit status as well as carrying a message, so
// a script can branch on why a command failed instead of parsing its output.
type exitCodeError struct {
	code int
	err  error
}

func (e *exitCodeError) Error() string { return e.err.Error() }

func (e *exitCodeError) Unwrap() error { return e.err }

func main() {
	if err := run(); err != nil {
		fmt.Fprintln(os.Stderr, "error:", err)

		// A double-clicked window closes the instant this returns, taking the
		// message with it.
		pauseIfLaunchedByExplorer()

		var coded *exitCodeError
		if errors.As(err, &coded) {
			os.Exit(coded.code)
		}

		os.Exit(1)
	}
}

func run() error {
	flags := flag.NewFlagSet("hyperlocal-agent", flag.ExitOnError)

	server := flags.String("server", "", "control plane base URL")
	token := flags.String("token", "", "enrollment token")
	stateDir := flags.String("state-dir", state.DefaultDir(), "state directory")
	iface := flags.String("interface", "wg0", "WireGuard interface name")
	listenPort := flags.Int("listen-port", wgconf.DefaultListenPort, "UDP listen port")
	mtu := flags.Int("mtu", wgconf.DefaultMTU, "tunnel MTU in bytes")
	interval := flags.Duration("interval", time.Minute, "poll interval")
	sshUser := flags.String("ssh-user", "", "SSH user to advertise")
	apply := flags.Bool("apply", false, "actually configure WireGuard")
	verbose := flags.Bool("verbose", false, "log at debug level")

	flags.Usage = func() {
		fmt.Fprintf(os.Stderr, usage, agent.Version, state.DefaultDir(), wgconf.DefaultListenPort, wgconf.DefaultMTU)
	}

	if len(os.Args) < 2 {
		flags.Usage()

		return errors.New("a command is required")
	}

	command := os.Args[1]

	if err := flags.Parse(os.Args[2:]); err != nil {
		return err
	}

	level := slog.LevelInfo
	if *verbose {
		level = slog.LevelDebug
	}

	logger := slog.New(slog.NewTextHandler(os.Stderr, &slog.HandlerOptions{Level: level}))

	store, err := state.NewStore(*stateDir)
	if err != nil {
		return err
	}

	var applier wgconf.Applier = &wgconf.DryRunApplier{Out: os.Stdout}
	var rules firewall.Firewall = &firewall.DryRun{Out: os.Stdout}

	// Uninstalling is not something to rehearse. A dry run would print a
	// teardown and leave the tunnel and the rules exactly where they were,
	// which is the opposite of what the command is for.
	if *apply || command == "uninstall" {
		// Selected at runtime so an unsupported platform fails with a clear
		// message rather than by shelling out to a binary that is not there.
		applier = wgconf.NewPlatformApplier(*iface)
		rules = firewall.NewPlatformFirewall()
	}

	instance, err := agent.New(store, agent.Options{
		ServerURL:  *server,
		Interface:  *iface,
		ListenPort: *listenPort,
		MTU:        *mtu,
		Interval:   *interval,
		SSHUser:    *sshUser,
		Applier:    applier,
		Firewall:   rules,
		Logger:     logger,
	})
	if err != nil {
		return err
	}

	ctx, stop := signal.NotifyContext(context.Background(), os.Interrupt, syscall.SIGTERM)
	defer stop()

	switch command {
	case "enroll":
		if *token == "" {
			return errors.New("--token is required to enrol")
		}

		return instance.Enroll(ctx, *token)

	case "activate":
		return instance.Activate(ctx)

	case "run":
		logger.Info("agent starting",
			"device", instance.State().DeviceID,
			"interface", *iface,
			"apply", *apply,
			"interval", interval.String(),
		)

		return instance.Run(ctx)

	case "sync":
		return instance.SyncOnce(ctx)

	case "status":
		return printStatus(instance, store)

	case "rotate-key":
		return instance.RotateKey(ctx)

	case "verify":
		return runVerify(ctx, instance)

	case "logout":
		return instance.Logout(ctx)

	case "uninstall":
		return runUninstall(ctx, instance)

	case "help", "-h", "--help":
		flags.Usage()

		return nil

	default:
		flags.Usage()

		return fmt.Errorf("unknown command %q", command)
	}
}

// runVerify reports what the control plane makes of this machine's identity and
// repeats the verdict in the exit status, which is the part an installer reads.
//
// Only a definite answer changes anything. An unreachable server is reported as
// a failure to decide rather than as a bad identity, because the installers must
// never discard a working enrollment over a network blip.
func runVerify(ctx context.Context, instance *agent.Agent) error {
	credential, err := instance.Verify(ctx)

	fmt.Printf("credential: %s\n", credential)

	switch credential {
	case agent.CredentialValid, agent.CredentialPending:
		return nil

	case agent.CredentialRejected:
		return &exitCodeError{code: exitRejected, err: errors.New(
			"the control plane does not recognise this machine, so it must enrol again")}

	case agent.CredentialRevoked:
		return &exitCodeError{code: exitRevoked, err: errors.New(
			"this device has been revoked, and re-enrolling it is an operator's decision")}

	default:
		return &exitCodeError{code: 1, err: fmt.Errorf("could not reach the control plane: %w", err)}
	}
}

// runUninstall removes everything the installer put on this machine.
//
// The service goes first, and that order is the whole point: it exists to
// restart the agent, so an agent starting up midway through a teardown would
// reapply the very configuration being removed.
func runUninstall(ctx context.Context, instance *agent.Agent) error {
	remover := &service.Remover{}

	removed, err := remover.Remove(ctx)

	switch {
	case err != nil:
		// Reported, not fatal. A leftover service is visible and fixable; an
		// abandoned uninstall leaves a machine configured and unmanaged.
		fmt.Fprintf(os.Stderr, "warning: %v\n", err)

	case removed:
		fmt.Printf("removed the %s\n", remover.Describe())

	default:
		fmt.Printf("no %s to remove\n", remover.Describe())
	}

	report, err := instance.Uninstall(ctx)
	if err != nil {
		return err
	}

	// Only what actually happened. Each failure has already been logged as a
	// warning, so claiming a clean sweep here would contradict the lines above
	// it — and the reader would believe this one.
	for _, step := range []struct {
		done bool
		what string
	}{
		{report.CredentialSurrendered, "surrendered the credential"},
		{report.TunnelRemoved, "removed the tunnel"},
		{report.RulesRemoved, "removed the firewall rules"},
		{report.IdentityForgotten, "forgot this machine's identity"},
	} {
		if step.done {
			fmt.Println(step.what)
		}
	}

	// Windows holds a lock on a running executable, so the one case this cannot
	// finish is deleting itself. Saying where it is beats leaving it to be found.
	if path, err := os.Executable(); err == nil {
		fmt.Printf("this binary is still at %s and can be deleted once it exits\n", path)
	}

	return nil
}

// printStatus reports what the agent knows, without ever printing the private
// key or the bearer token.
func printStatus(instance *agent.Agent, store *state.Store) error {
	current := instance.State()

	fmt.Printf("state file:       %s\n", store.Path())
	fmt.Printf("enrolled:         %t\n", current.Enrolled())

	if !current.Enrolled() {
		return nil
	}

	fmt.Printf("server:           %s\n", current.ServerURL)
	fmt.Printf("device:           %s\n", current.DeviceID)
	fmt.Printf("public key:       %s\n", current.PublicKey)
	fmt.Printf("ipv4:             %s\n", current.IPv4)
	fmt.Printf("ipv6:             %s\n", orDash(current.IPv6))
	fmt.Printf("applied revision: %d\n", current.AppliedRevision)

	return nil
}

func orDash(value string) string {
	if value == "" {
		return "—"
	}

	return value
}
