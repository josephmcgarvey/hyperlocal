package agent

import (
	"context"
	"encoding/json"
	"io"
	"log/slog"
	"net/http"
	"net/http/httptest"
	"strings"
	"testing"

	"github.com/josephmcgarvey/hyperlocal/agent/internal/api"
	"github.com/josephmcgarvey/hyperlocal/agent/internal/firewall"
	"github.com/josephmcgarvey/hyperlocal/agent/internal/state"
	"github.com/josephmcgarvey/hyperlocal/agent/internal/wgconf"
)

// fakeApplier records what the agent asked it to install.
type fakeApplier struct {
	applies int
	closes  int
	err     error
	last    wgconf.Config
}

func (f *fakeApplier) Apply(_ context.Context, cfg wgconf.Config, _ wgconf.Addresses) error {
	f.applies++
	f.last = cfg

	return f.err
}

func (f *fakeApplier) Close(context.Context) error {
	f.closes++

	return nil
}

type fakeFirewall struct {
	applies int
	closes  int
	err     error
	last    firewall.Policy
}

func (f *fakeFirewall) Apply(_ context.Context, policy firewall.Policy) error {
	f.applies++
	f.last = policy

	return f.err
}

func (f *fakeFirewall) Close(context.Context) error {
	f.closes++

	return nil
}

// controlPlane is a stand-in for the server, recording what the agent sent.
type controlPlane struct {
	server   *httptest.Server
	revision int64
	peers    []api.Peer
	status   int
	acks     []api.AckRequest
	beats    int
	logouts  int

	// advertise is the server_url the heartbeat reports, if any.
	advertise string
}

func newControlPlane(t *testing.T) *controlPlane {
	t.Helper()

	cp := &controlPlane{revision: 1, status: http.StatusOK}

	mux := http.NewServeMux()

	mux.HandleFunc("/api/v1/devices/dev-1/heartbeat", func(w http.ResponseWriter, r *http.Request) {
		cp.beats++

		json.NewEncoder(w).Encode(map[string]any{
			"data": map[string]any{},
			"meta": map[string]any{"server_url": cp.advertise},
		})
	})

	mux.HandleFunc("/api/v1/devices/dev-1/peer-map", func(w http.ResponseWriter, r *http.Request) {
		if cp.status != http.StatusOK {
			w.WriteHeader(cp.status)
			w.Write([]byte(`{"message":"not approved","status":"pending"}`))

			return
		}

		payload := map[string]any{
			"data": map[string]any{
				"revision": cp.revision,
				"policy":   "default-deny",
				"peers":    cp.peers,
			},
		}

		json.NewEncoder(w).Encode(payload)
	})

	mux.HandleFunc("/api/v1/devices/dev-1/logout", func(w http.ResponseWriter, r *http.Request) {
		cp.logouts++
		w.Write([]byte(`{"data":{}}`))
	})

	mux.HandleFunc("/api/v1/devices/dev-1/peer-map/ack", func(w http.ResponseWriter, r *http.Request) {
		body, _ := io.ReadAll(r.Body)

		var ack api.AckRequest
		json.Unmarshal(body, &ack)
		cp.acks = append(cp.acks, ack)

		w.Write([]byte(`{"data":{}}`))
	})

	cp.server = httptest.NewServer(mux)
	t.Cleanup(cp.server.Close)

	return cp
}

func newAgent(t *testing.T, cp *controlPlane, applier *fakeApplier, rules *fakeFirewall) *Agent {
	t.Helper()

	store, err := state.NewStore(t.TempDir())
	if err != nil {
		t.Fatalf("NewStore() error = %v", err)
	}

	if err := store.Save(&state.State{
		ServerURL:  cp.server.URL,
		DeviceID:   "dev-1",
		Token:      "1|token",
		PrivateKey: "cHJpdmF0ZQ==",
		PublicKey:  "cHVibGlj",
	}); err != nil {
		t.Fatalf("Save() error = %v", err)
	}

	instance, err := New(store, Options{
		Interface: "wg0",
		Applier:   applier,
		Firewall:  rules,
		Logger:    slog.New(slog.NewTextHandler(io.Discard, nil)),
	})
	if err != nil {
		t.Fatalf("New() error = %v", err)
	}

	return instance
}

func peerWith(grants ...api.Grant) api.Peer {
	peer := api.Peer{
		ID:         "peer-1",
		Hostname:   "server",
		PublicKey:  "cGVlcg==",
		AllowedIPs: []string{"100.100.0.7/32"},
	}
	peer.Addresses.IPv4 = "100.100.0.7"
	peer.Access.Outbound = grants

	return peer
}

func TestReconcilesEvenWhenTheRevisionHasNotChanged(t *testing.T) {
	cp := newControlPlane(t)
	cp.peers = []api.Peer{peerWith(api.Grant{Protocol: "tcp", Ports: []int{22}})}

	applier := &fakeApplier{}
	fw := &fakeFirewall{}
	instance := newAgent(t, cp, applier, fw)

	for range 3 {
		if err := instance.SyncOnce(context.Background()); err != nil {
			t.Fatalf("SyncOnce() error = %v", err)
		}
	}

	// The firewall must be reinstalled on every poll. Applying only on change
	// means a ruleset flushed by a reboot or another tool is never restored,
	// and the device silently loses its enforcement.
	if fw.applies != 3 {
		t.Errorf("firewall applied %d times across 3 polls, want 3", fw.applies)
	}

	if applier.applies != 3 {
		t.Errorf("wireguard config applied %d times across 3 polls, want 3", applier.applies)
	}
}

func TestAcknowledgesOnlyWhenSomethingChanged(t *testing.T) {
	cp := newControlPlane(t)
	instance := newAgent(t, cp, &fakeApplier{}, &fakeFirewall{})

	instance.SyncOnce(context.Background())
	instance.SyncOnce(context.Background())
	instance.SyncOnce(context.Background())

	// A routine reconcile that changed nothing is not worth reporting.
	if len(cp.acks) != 1 {
		t.Fatalf("got %d acknowledgements across 3 polls, want 1", len(cp.acks))
	}

	if cp.acks[0].Status != "applied" {
		t.Errorf("Status = %q, want \"applied\"", cp.acks[0].Status)
	}
}

func TestAcknowledgesAgainWhenPolicyMoves(t *testing.T) {
	cp := newControlPlane(t)
	instance := newAgent(t, cp, &fakeApplier{}, &fakeFirewall{})

	instance.SyncOnce(context.Background())

	cp.revision = 2
	instance.SyncOnce(context.Background())

	if len(cp.acks) != 2 {
		t.Fatalf("got %d acknowledgements, want 2", len(cp.acks))
	}

	if cp.acks[1].Revision != 2 {
		t.Errorf("Revision = %d, want 2", cp.acks[1].Revision)
	}
}

func TestReportsAFailureEvenOnAnUnchangedRevision(t *testing.T) {
	cp := newControlPlane(t)
	fw := &fakeFirewall{err: context.DeadlineExceeded}
	instance := newAgent(t, cp, &fakeApplier{}, fw)

	instance.SyncOnce(context.Background())
	instance.SyncOnce(context.Background())

	// A device that cannot apply its policy must stay visible to an operator,
	// not go quiet after the first report.
	if len(cp.acks) != 2 {
		t.Fatalf("got %d acknowledgements, want a failure reported each time", len(cp.acks))
	}

	for _, ack := range cp.acks {
		if ack.Status != "failed" {
			t.Errorf("Status = %q, want \"failed\"", ack.Status)
		}
	}
}

func TestFailureLeavesTheAppliedRevisionUnrecorded(t *testing.T) {
	cp := newControlPlane(t)
	instance := newAgent(t, cp, &fakeApplier{err: context.DeadlineExceeded}, &fakeFirewall{})

	instance.SyncOnce(context.Background())

	// Recording it would mean the agent stops treating the revision as
	// outstanding, and never retries the thing that failed.
	if got := instance.State().AppliedRevision; got != 0 {
		t.Errorf("AppliedRevision = %d, want it left unset after a failure", got)
	}
}

func TestFirewallPolicyCarriesTheCompiledGrants(t *testing.T) {
	cp := newControlPlane(t)
	cp.peers = []api.Peer{peerWith(api.Grant{Protocol: "tcp", Ports: []int{22}})}

	fw := &fakeFirewall{}
	instance := newAgent(t, cp, &fakeApplier{}, fw)

	instance.SyncOnce(context.Background())

	if len(fw.last.Peers) != 1 {
		t.Fatalf("got %d peers in the policy, want 1", len(fw.last.Peers))
	}

	rendered := firewall.RenderNftables(fw.last)

	if !strings.Contains(rendered, "ip daddr 100.100.0.7 tcp dport 22 accept") {
		t.Errorf("compiled grant did not reach the firewall:\n%s", rendered)
	}
}

func TestAPeerWithNoAddressesIsLeftOutOfTheFirewall(t *testing.T) {
	cp := newControlPlane(t)
	bare := api.Peer{ID: "peer-2", PublicKey: "cGVlcg=="}
	cp.peers = []api.Peer{bare}

	fw := &fakeFirewall{}
	instance := newAgent(t, cp, &fakeApplier{}, fw)

	instance.SyncOnce(context.Background())

	if len(fw.last.Peers) != 0 {
		t.Errorf("a peer with no addresses cannot be matched on and must be skipped")
	}
}

func TestAPendingDeviceAppliesNothing(t *testing.T) {
	cp := newControlPlane(t)
	cp.status = http.StatusConflict

	applier := &fakeApplier{}
	fw := &fakeFirewall{}
	instance := newAgent(t, cp, applier, fw)

	instance.SyncOnce(context.Background())

	// Waiting for approval is a normal state, not a failure, and must not
	// install a half-formed configuration.
	if applier.applies != 0 || fw.applies != 0 {
		t.Errorf("an unapproved device applied configuration: wg=%d fw=%d", applier.applies, fw.applies)
	}

	if len(cp.acks) != 0 {
		t.Errorf("an unapproved device should not acknowledge anything")
	}
}

func TestHeartbeatIsSentEveryPoll(t *testing.T) {
	cp := newControlPlane(t)
	instance := newAgent(t, cp, &fakeApplier{}, &fakeFirewall{})

	instance.SyncOnce(context.Background())
	instance.SyncOnce(context.Background())

	if cp.beats != 2 {
		t.Errorf("got %d heartbeats across 2 polls, want 2", cp.beats)
	}
}

func TestSyncRequiresEnrolment(t *testing.T) {
	store, err := state.NewStore(t.TempDir())
	if err != nil {
		t.Fatalf("NewStore() error = %v", err)
	}

	instance, err := New(store, Options{Applier: &fakeApplier{}, Firewall: &fakeFirewall{}})
	if err != nil {
		t.Fatalf("New() error = %v", err)
	}

	if err := instance.SyncOnce(context.Background()); err == nil {
		t.Error("expected an error syncing an unenrolled device")
	}
}

// A steady-state agent must still be able to say which endpoint it chose. The
// line was gated on the peer map revision at first, so it never appeared once
// things settled — and restarting did not help, because the applied revision is
// persisted. It now fires on a change of endpoint instead.
func TestEndpointIsLoggedOnFirstSyncAndWhenItChanges(t *testing.T) {
	var logged []string

	handler := slog.NewTextHandler(&captureWriter{lines: &logged}, &slog.HandlerOptions{Level: slog.LevelInfo})

	a := &Agent{
		log:             slog.New(handler),
		loggedEndpoints: map[string]string{},
	}

	peers := []wgconf.Peer{{PublicKey: "AAAA", Endpoint: "192.168.1.50:41641", Via: "same-subnet"}}

	a.logEndpoints(peers)
	if len(logged) != 1 {
		t.Fatalf("first sync logged %d lines, want 1", len(logged))
	}

	// An unchanged endpoint must not repeat every poll.
	a.logEndpoints(peers)
	if len(logged) != 1 {
		t.Errorf("unchanged endpoint logged again: %d lines", len(logged))
	}

	// A change must be reported.
	a.logEndpoints([]wgconf.Peer{{PublicKey: "AAAA", Endpoint: "203.0.113.9:41641", Via: "priority"}})
	if len(logged) != 2 {
		t.Errorf("changed endpoint logged %d lines, want 2", len(logged))
	}

	if !strings.Contains(logged[0], "same-subnet") {
		t.Errorf("first line does not say why: %q", logged[0])
	}
}

type captureWriter struct{ lines *[]string }

func (w *captureWriter) Write(p []byte) (int, error) {
	*w.lines = append(*w.lines, string(p))

	return len(p), nil
}
