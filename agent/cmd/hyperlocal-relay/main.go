// Command hyperlocal-relay forwards WireGuard traffic between devices that cannot
// reach each other directly, and answers STUN binding requests.
//
// It carries only WireGuard-encrypted payloads, so it can read nothing it
// relays. Run it somewhere with a public address; the control plane hands its
// address and shared secret to agents in their peer maps.
package main

import (
	"context"
	"encoding/json"
	"errors"
	"flag"
	"fmt"
	"log/slog"
	"net"
	"net/http"
	"os"
	"os/signal"
	"syscall"
	"time"

	"github.com/josephmcgarvey/hyperlocal-control/agent/internal/relayreport"
	"github.com/josephmcgarvey/hyperlocal-control/agent/internal/relayserver"
)

const usage = `hyperlocal-relay

Usage:
  hyperlocal-relay --secret SECRET [flags]

Flags:
  --listen ADDR    UDP address for relay and STUN traffic (default :3478)
  --health ADDR    HTTP address for health and statistics (default 127.0.0.1:3479).
                   Keep it on loopback: /sessions lists every connected device.
  --report-to URL  Control plane to report statistics to, e.g.
                   https://hyperlocal.example.com. Reports are signed with the
                   shared secret, so nothing has to reach the relay inward.
  --secret SECRET  Shared secret issued by the control plane. May also be
                   supplied as HYPERLOCAL_RELAY_SECRET, which keeps it out of the
                   process list.
  --verbose        Log at debug level
`

func main() {
	if err := run(); err != nil {
		fmt.Fprintln(os.Stderr, "error:", err)
		os.Exit(1)
	}
}

func run() error {
	listen := flag.String("listen", ":3478", "UDP listen address")
	health := flag.String("health", "127.0.0.1:3479", "HTTP health address")
	reportTo := flag.String("report-to", "", "control plane base URL to report statistics to")
	secret := flag.String("secret", "", "shared secret")
	verbose := flag.Bool("verbose", false, "log at debug level")

	flag.Usage = func() { fmt.Fprint(os.Stderr, usage) }
	flag.Parse()

	// Preferring the environment keeps the secret out of `ps` output.
	if fromEnv := os.Getenv("HYPERLOCAL_RELAY_SECRET"); fromEnv != "" {
		*secret = fromEnv
	}

	if *secret == "" {
		flag.Usage()

		return errors.New("a shared secret is required")
	}

	level := slog.LevelInfo
	if *verbose {
		level = slog.LevelDebug
	}

	logger := slog.New(slog.NewTextHandler(os.Stderr, &slog.HandlerOptions{Level: level}))

	address, err := net.ResolveUDPAddr("udp", *listen)
	if err != nil {
		return fmt.Errorf("resolving %s: %w", *listen, err)
	}

	conn, err := net.ListenUDP("udp", address)
	if err != nil {
		return fmt.Errorf("listening on %s: %w", *listen, err)
	}
	defer conn.Close()

	server := relayserver.New(*secret, logger)

	ctx, stop := signal.NotifyContext(context.Background(), os.Interrupt, syscall.SIGTERM)
	defer stop()

	go serveHealth(ctx, *health, server, logger)

	if *reportTo != "" {
		reporter := &relayreport.Reporter{BaseURL: *reportTo, Secret: *secret, Log: logger}

		go reporter.Run(ctx, func() relayreport.Stats { return server.Stats() })

		logger.Info("reporting statistics", "to", relayreport.DescribeTarget(*reportTo))
	}

	logger.Info("relay listening", "udp", *listen, "health", *health)

	return server.Serve(ctx, conn)
}

// serveHealth exposes what the control plane polls to show relay status.
func serveHealth(ctx context.Context, address string, server *relayserver.Server, logger *slog.Logger) {
	mux := http.NewServeMux()

	mux.HandleFunc("/health", func(w http.ResponseWriter, r *http.Request) {
		w.Header().Set("Content-Type", "application/json")
		json.NewEncoder(w).Encode(map[string]any{
			"status": "ok",
			"stats":  server.Stats(),
		})
	})

	mux.HandleFunc("/sessions", func(w http.ResponseWriter, r *http.Request) {
		sessions := server.Sessions()
		out := make([]map[string]any, 0, len(sessions))

		for _, session := range sessions {
			out = append(out, map[string]any{
				"public_key": session.PublicKey,
				"last_seen":  session.LastSeen.UTC().Format(time.RFC3339),
				"bytes_in":   session.BytesIn,
				"bytes_out":  session.BytesOut,
			})
		}

		w.Header().Set("Content-Type", "application/json")
		json.NewEncoder(w).Encode(map[string]any{"sessions": out})
	})

	httpServer := &http.Server{
		Addr:              address,
		Handler:           mux,
		ReadHeaderTimeout: 5 * time.Second,
	}

	go func() {
		<-ctx.Done()
		shutdown, cancel := context.WithTimeout(context.Background(), 5*time.Second)
		defer cancel()
		httpServer.Shutdown(shutdown)
	}()

	if err := httpServer.ListenAndServe(); err != nil && !errors.Is(err, http.ErrServerClosed) {
		logger.Error("health endpoint stopped", "error", err)
	}
}
