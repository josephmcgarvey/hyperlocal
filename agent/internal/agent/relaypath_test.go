package agent

import (
	"context"
	"io"
	"log/slog"
	"os"
	"slices"
	"testing"

	"github.com/josephmcgarvey/hyperlocal-control/agent/internal/api"
	"github.com/josephmcgarvey/hyperlocal-control/agent/internal/state"
)

// peerWithDeadEndpoint is a peer the control plane gave an endpoint that will
// never answer — the shape of a device behind NAT with no port forwarded.
func peerWithDeadEndpoint(publicKey string) api.Peer {
	peer := api.Peer{PublicKey: publicKey, Hostname: "unreachable"}
	peer.Endpoints = []api.Endpoint{{Address: "198.51.100.9", Port: 51827}}

	return peer
}

// unreachableRelay fails to resolve without touching the network, so the
// decision is observable without standing a relay up.
func unreachableRelay() *api.Relay {
	return &api.Relay{Address: "127.0.0.1:not-a-port", Token: "t"}
}

func agentInDir(t *testing.T, dir string) (*Agent, *state.Store) {
	t.Helper()

	store, err := state.NewStore(dir)
	if err != nil {
		t.Fatalf("NewStore() error = %v", err)
	}

	instance, err := New(store, Options{
		// An interface that does not exist, so no handshake is ever reported
		// and every direct endpoint looks as dead as it is.
		Interface: "hl-absent0",
		Logger:    slog.New(slog.NewTextHandler(io.Discard, nil)),
	})
	if err != nil {
		t.Fatalf("New() error = %v", err)
	}

	return instance, store
}

// Giving up on a direct endpoint takes two polls. The agent used to hold that
// progress only in memory, so a one-shot `sync` never reached the second poll:
// it always saw the peer for the first time, left the dead endpoint in place,
// and applying that reverted whatever the service had relayed.
func TestPathDecisionsSurviveTheProcess(t *testing.T) {
	const key = "4dPfjEzyOVUxIeKcR4xlXmhC0NWmNgDNxgGCQFOa9G4="

	dir := t.TempDir()
	peerMap := &api.PeerMap{Relay: unreachableRelay(), Peers: []api.Peer{peerWithDeadEndpoint(key)}}

	first, store := agentInDir(t, dir)
	first.relayEndpoints(context.Background(), peerMap)

	saved, err := store.Load()
	if err != nil {
		t.Fatalf("Load() error = %v", err)
	}

	if !slices.Contains(saved.Paths.DirectTried, key) {
		t.Fatalf("after one poll DirectTried = %v, want it to contain the peer", saved.Paths.DirectTried)
	}

	if slices.Contains(saved.Paths.Relayed, key) {
		t.Fatal("the peer was relayed on its first poll, before the direct endpoint had a chance")
	}

	// A second process, which is what `sync` is.
	second, _ := agentInDir(t, dir)
	second.relayEndpoints(context.Background(), peerMap)

	saved, err = store.Load()
	if err != nil {
		t.Fatalf("Load() error = %v", err)
	}

	if !slices.Contains(saved.Paths.Relayed, key) {
		t.Fatalf("after a second poll Relayed = %v, want it to contain the peer", saved.Paths.Relayed)
	}
}

// A peer with no endpoint at all has only the relay, so it should not wait a
// poll for a direct path that was never offered.
func TestAPeerWithNoEndpointIsRelayedAtOnce(t *testing.T) {
	const key = "9TVPEk7EFPDjObyEi6pdFdOTdQtLx5RB7Cs8U04J938="

	instance, store := agentInDir(t, t.TempDir())
	peerMap := &api.PeerMap{
		Relay: unreachableRelay(),
		Peers: []api.Peer{{PublicKey: key, Hostname: "endpointless"}},
	}

	instance.relayEndpoints(context.Background(), peerMap)

	saved, err := store.Load()
	if err != nil {
		t.Fatalf("Load() error = %v", err)
	}

	if slices.Contains(saved.Paths.DirectTried, key) {
		t.Fatalf("DirectTried = %v, want no grace period for a peer with no endpoint", saved.Paths.DirectTried)
	}
}

// Rewriting the state file on every poll would mean writing the device's
// private key over and over for no reason.
func TestAnUnchangedDecisionDoesNotRewriteState(t *testing.T) {
	instance, store := agentInDir(t, t.TempDir())
	peerMap := &api.PeerMap{
		Relay: unreachableRelay(),
		Peers: []api.Peer{peerWithDeadEndpoint("GJfBRIfZHzUiTZY836EFLuNnPmvN6sEkRtpdcM3TL3g=")},
	}

	instance.relayEndpoints(context.Background(), peerMap)

	before, err := os.Stat(store.Path())
	if err != nil {
		t.Fatalf("Stat() error = %v", err)
	}

	// Nothing changed since the poll above, so this must be a no-op.
	instance.persistPaths()

	after, err := os.Stat(store.Path())
	if err != nil {
		t.Fatalf("Stat() error = %v", err)
	}

	if !before.ModTime().Equal(after.ModTime()) {
		t.Error("persistPaths() rewrote the state file although nothing had changed")
	}
}
