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
  hyperlocal-agent rotate-key
  hyperlocal-agent logout

Flags:
  --server URL       Control plane base URL
  --token TOKEN      Enrollment token (enroll only)
  --state-dir DIR    Where to keep the device identity (default %s)
  --interface NAME   WireGuard interface name (default wg0)
  --listen-port N    UDP port to listen on (default %d)
  --interval D       Poll interval (default 1m)
  --ssh-user NAME    SSH user to advertise for copyable commands
  --apply            Actually configure WireGuard and the firewall; without it
                     the agent runs in dry-run and only prints what it would do
`

func main() {
	if err := run(); err != nil {
		fmt.Fprintln(os.Stderr, "error:", err)

		// A double-clicked window closes the instant this returns, taking the
		// message with it.
		pauseIfLaunchedByExplorer()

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
	interval := flags.Duration("interval", time.Minute, "poll interval")
	sshUser := flags.String("ssh-user", "", "SSH user to advertise")
	apply := flags.Bool("apply", false, "actually configure WireGuard")
	verbose := flags.Bool("verbose", false, "log at debug level")

	flags.Usage = func() {
		fmt.Fprintf(os.Stderr, usage, agent.Version, state.DefaultDir(), wgconf.DefaultListenPort)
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

	if *apply {
		// Selected at runtime so an unsupported platform fails with a clear
		// message rather than by shelling out to a binary that is not there.
		applier = wgconf.NewPlatformApplier(*iface)
		rules = firewall.NewPlatformFirewall()
	}

	instance, err := agent.New(store, agent.Options{
		ServerURL:  *server,
		Interface:  *iface,
		ListenPort: *listenPort,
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

	case "logout":
		return instance.Logout(ctx)

	case "help", "-h", "--help":
		flags.Usage()

		return nil

	default:
		flags.Usage()

		return fmt.Errorf("unknown command %q", command)
	}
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
