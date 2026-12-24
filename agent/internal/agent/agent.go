// Package agent runs the device side of the control protocol.
package agent

import (
	"context"
	"crypto/rand"
	"encoding/hex"
	"errors"
	"fmt"
	"log/slog"
	"net"
	"net/http"
	"net/url"
	"os"
	"runtime"
	"slices"
	"strings"
	"time"

	"github.com/josephmcgarvey/hyperlocal/agent/internal/api"
	"github.com/josephmcgarvey/hyperlocal/agent/internal/firewall"
	"github.com/josephmcgarvey/hyperlocal/agent/internal/relayclient"
	"github.com/josephmcgarvey/hyperlocal/agent/internal/state"
	"github.com/josephmcgarvey/hyperlocal/agent/internal/wgconf"
	"github.com/josephmcgarvey/hyperlocal/agent/internal/wgkey"
)

// Version is the agent version reported to the control plane, and shown by
// `hyperlocal-agent --version`.
//
// A var rather than a const so the build can stamp it: the Makefile passes
// -X ...agent.Version=$(VERSION), derived from `git describe`. The value here
// is only what a plain `go build` produces. It must not be a const — the
// linker cannot rewrite one, which is why every release so far reported
// 0.1.0 no matter what it was tagged.
var Version = "dev"

// Options configures a run.
type Options struct {
	ServerURL  string
	Interface  string
	ListenPort int
	MTU        int
	Interval   time.Duration
	SSHUser    string
	Applier    wgconf.Applier
	Firewall   firewall.Firewall
	Logger     *slog.Logger
}

// Agent enrols the device and keeps its configuration current.
type Agent struct {
	store   *state.Store
	state   *state.State
	options Options
	log     *slog.Logger

	// relay is opened lazily, only once a peer actually needs it.
	relay        *relayclient.Client
	relayAddress string

	// directGrace records peers that have had one poll to prove a direct path
	// works before the agent gives up on it.
	directGrace map[string]bool

	// relayed records peers currently reached through the relay.
	relayed map[string]bool

	// lastDirectProbe is when direct paths were last given a fresh try.
	lastDirectProbe time.Time

	// loggedEndpoints is the endpoint last reported for each peer, so the
	// choice is logged when it actually changes.
	loggedEndpoints map[string]string

	// notedServer is the advertised address last warned about, so a move
	// that cannot happen yet is reported once rather than every minute.
	notedServer string

	// notedVersion is the available version this agent has already complained
	// about, so it complains once rather than every poll.
	notedVersion string
}

// directRetryInterval is how often a relayed peer is re-tested for a direct
// path, so a device does not stay on the slower route forever after a
// transient problem.
const directRetryInterval = 10 * time.Minute

// directTimeout is how long a peer may go without a handshake before its
// advertised endpoint is treated as unreachable.
//
// WireGuard rekeys roughly every two minutes on a live tunnel, so this sits
// comfortably past normal quiet without waiting so long that a laptop on hotel
// wifi appears broken.
const directTimeout = 3 * time.Minute

// New builds an agent from persisted state.
func New(store *state.Store, opts Options) (*Agent, error) {
	loaded, err := store.Load()
	if err != nil {
		return nil, err
	}

	if opts.Logger == nil {
		opts.Logger = slog.Default()
	}

	if opts.Interval <= 0 {
		opts.Interval = time.Minute
	}

	if opts.ListenPort == 0 {
		opts.ListenPort = wgconf.DefaultListenPort
	}

	if opts.MTU <= 0 {
		opts.MTU = wgconf.DefaultMTU
	}

	if opts.ServerURL == "" {
		opts.ServerURL = loaded.ServerURL
	}

	agent := &Agent{
		store:           store,
		state:           loaded,
		options:         opts,
		log:             opts.Logger,
		directGrace:     map[string]bool{},
		relayed:         map[string]bool{},
		loggedEndpoints: map[string]string{},
	}

	agent.hydratePaths()

	return agent, nil
}

// hydratePaths restores what an earlier run concluded about each peer's path.
//
// Without this the maps below start empty on every process, so a one-shot
// `sync` always believes it is seeing each peer for the first time and can
// never conclude that a direct endpoint is dead.
func (a *Agent) hydratePaths() {
	for _, key := range a.state.Paths.Relayed {
		a.relayed[key] = true
	}

	for _, key := range a.state.Paths.DirectTried {
		a.directGrace[key] = true
	}

	a.lastDirectProbe = a.state.Paths.ProbedAt
}

// persistPaths records the current decisions, so the next process continues
// from them rather than starting over.
//
// Failing to write is logged and otherwise ignored: the agent has already
// decided how to reach its peers and can apply that now. The cost is that the
// next process starts over, which is what it did before this was persisted at
// all.
func (a *Agent) persistPaths() {
	decided := state.PathDecisions{
		Relayed:     sortedKeys(a.relayed),
		DirectTried: sortedKeys(a.directGrace),
		ProbedAt:    a.lastDirectProbe,
	}

	if decided.Equal(a.state.Paths) {
		return
	}

	a.state.Paths = decided

	if err := a.store.Save(a.state); err != nil {
		a.log.Warn("could not record how peers are being reached", "error", err)
	}
}

// sortedKeys returns the set's members in a stable order, so an unchanged set
// compares equal and does not rewrite the state file.
func sortedKeys(set map[string]bool) []string {
	keys := make([]string, 0, len(set))

	for key, member := range set {
		if member {
			keys = append(keys, key)
		}
	}

	slices.Sort(keys)

	return keys
}

// handshakes reads the interface's handshake times, treating any failure as
// "nothing has handshaked" — which errs towards relaying rather than towards a
// silently dead tunnel.
func (a *Agent) handshakes(ctx context.Context) map[string]time.Time {
	handshakes, err := wgconf.LatestHandshakes(ctx, a.options.Interface, wgconf.ExecRunner)
	if err != nil {
		return map[string]time.Time{}
	}

	return handshakes
}

// State exposes the current persisted state.
func (a *Agent) State() *state.State {
	return a.state
}

// Enroll claims an enrollment token and stores the resulting credential.
//
// The WireGuard key pair is generated here, on the device. Only the public half
// is ever transmitted.
func (a *Agent) Enroll(ctx context.Context, enrollmentToken string) error {
	if a.state.Enrolled() {
		return errors.New("this device is already enrolled; remove the state file to enrol again")
	}

	if a.options.ServerURL == "" {
		return errors.New("a server URL is required to enrol")
	}

	pair, err := wgkey.Generate()
	if err != nil {
		return err
	}

	hostname, _ := os.Hostname()

	client := api.New(a.options.ServerURL, "", "")

	// A retry after a lost response replays the original credential rather than
	// consuming a second use of a one-time token.
	resp, err := client.Enroll(ctx, api.EnrollRequest{
		Token:        enrollmentToken,
		Hostname:     hostname,
		PublicKey:    pair.Public,
		OS:           runtime.GOOS,
		Arch:         runtime.GOARCH,
		AgentVersion: Version,
		SSHUser:      a.options.SSHUser,
	}, newIdempotencyKey())
	if err != nil {
		return fmt.Errorf("enrolling: %w", err)
	}

	a.state = &state.State{
		ServerURL:  a.options.ServerURL,
		DeviceID:   resp.Data.Device.ID,
		Token:      resp.Data.Credential.Token,
		PrivateKey: pair.Private,
		PublicKey:  pair.Public,
		IPv4:       resp.Data.Device.Addresses.IPv4,
		IPv6:       resp.Data.Device.Addresses.IPv6,
	}

	if err := a.store.Save(a.state); err != nil {
		return err
	}

	a.log.Info("enrolled",
		"device", a.state.DeviceID,
		"ipv4", a.state.IPv4,
		"status", resp.Data.Device.Status,
	)

	return nil
}

// Activate joins without anyone copying a secret onto this machine.
//
// The agent asks for an activation, prints a short code, and waits. An operator
// types that code into the panel and chooses the network and tags. Only then is
// a credential issued, and only once.
//
// The key pair is generated here, before anything is sent, so that the public
// half can travel with the request and the private half never leaves.
func (a *Agent) Activate(ctx context.Context) error {
	if a.state.Enrolled() {
		return errors.New("this device is already enrolled; remove the state file to enrol again")
	}

	if a.options.ServerURL == "" {
		return errors.New("a server URL is required to activate")
	}

	pair, err := wgkey.Generate()
	if err != nil {
		return err
	}

	hostname, _ := os.Hostname()

	client := api.New(a.options.ServerURL, "", "")

	started, err := client.StartActivation(ctx, api.StartActivationRequest{
		PublicKey:    pair.Public,
		Hostname:     hostname,
		OS:           runtime.GOOS,
		Arch:         runtime.GOARCH,
		AgentVersion: Version,
		SSHUser:      a.options.SSHUser,
	})
	if err != nil {
		return fmt.Errorf("starting activation: %w", err)
	}

	// Printed rather than logged: this is the one thing a person has to read,
	// and it should not be buried in structured output or a log file.
	fmt.Printf("\nTo add this machine, open:\n\n    %s\n\nand enter this code:\n\n    %s\n\nWaiting for approval — this code expires in %d minutes.\n\n",
		started.Data.VerificationURI,
		started.Data.UserCode,
		started.Data.ExpiresIn/60,
	)

	interval := time.Duration(started.Data.Interval) * time.Second
	if interval <= 0 {
		interval = 5 * time.Second
	}

	deadline := time.Now().Add(time.Duration(started.Data.ExpiresIn) * time.Second)

	ticker := time.NewTicker(interval)
	defer ticker.Stop()

	for {
		select {
		case <-ctx.Done():
			return ctx.Err()
		case <-ticker.C:
		}

		if time.Now().After(deadline) {
			return errors.New("this code expired before it was approved; run activate again")
		}

		result, err := client.PollActivation(ctx, started.Data.DeviceCode)
		if err != nil {
			// A poll that fails is usually the network, not a decision. Keep
			// waiting rather than discarding a code a person may be typing.
			a.log.Debug("polling activation failed", "error", err)

			continue
		}

		switch result.Status {
		case "pending":
			continue
		case "denied":
			return errors.New("this activation was denied")
		case "expired":
			return errors.New("this activation expired; run activate again")
		case "approved":
			a.state = &state.State{
				ServerURL:  a.options.ServerURL,
				DeviceID:   result.Data.Device.ID,
				Token:      result.Data.Credential.Token,
				PrivateKey: pair.Private,
				PublicKey:  pair.Public,
				IPv4:       result.Data.Device.Addresses.IPv4,
				IPv6:       result.Data.Device.Addresses.IPv6,
			}

			if err := a.store.Save(a.state); err != nil {
				return err
			}

			a.log.Info("activated",
				"device", a.state.DeviceID,
				"ipv4", a.state.IPv4,
				"status", result.Data.Device.Status,
			)

			return nil
		default:
			return fmt.Errorf("unexpected activation status %q", result.Status)
		}
	}
}

// Run polls until the context is cancelled.
func (a *Agent) Run(ctx context.Context) error {
	if !a.state.Enrolled() {
		return errors.New("this device is not enrolled")
	}

	ticker := time.NewTicker(a.options.Interval)
	defer ticker.Stop()

	if err := a.checkListenPort(ctx, wgconf.ExecRunner); err != nil {
		// Logged rather than fatal. The agent still heartbeats, so the device
		// stays visible in the panel with its version and address — a crash
		// loop would remove exactly the evidence an operator needs. The tunnel
		// will not carry traffic until this is resolved.
		a.log.Error("listen port unavailable", "error", err)
	}

	// Sync once immediately so starting the agent takes effect at once rather
	// than after a full interval.
	a.syncOnce(ctx)

	for {
		select {
		case <-ctx.Done():
			return nil
		case <-ticker.C:
			a.syncOnce(ctx)
		}
	}
}

// SyncOnce performs a single cycle and returns.
//
// Useful for a systemd timer or a cron entry on a device that does not want a
// long-running daemon, and for checking configuration by hand.
func (a *Agent) SyncOnce(ctx context.Context) error {
	if !a.state.Enrolled() {
		return errors.New("this device is not enrolled")
	}

	a.syncOnce(ctx)

	return nil
}

// syncOnce performs one full cycle. Errors are logged rather than returned: a
// transient control-plane outage must not stop the agent, which should keep
// retrying on its normal schedule.
func (a *Agent) syncOnce(ctx context.Context) {
	client := a.client()

	if err := a.heartbeat(ctx, client); err != nil {
		a.log.Error("heartbeat failed", "error", err)
	}

	if err := a.syncPeerMap(ctx, client); err != nil {
		if errors.Is(err, api.ErrNotApproved) {
			a.log.Info("waiting for an operator to approve this device")

			return
		}

		a.log.Error("applying peer map failed", "error", err)
	}
}

func (a *Agent) client() *api.Client {
	return api.New(a.state.ServerURL, a.state.Token, a.state.DeviceID)
}

func (a *Agent) heartbeat(ctx context.Context, client *api.Client) error {
	result, err := client.Heartbeat(ctx, api.HeartbeatRequest{
		ReportedAt:   time.Now().UTC().Format(time.RFC3339),
		AgentVersion: Version,
		Endpoints:    a.localEndpoints(),
	})
	if err != nil {
		return err
	}

	a.noteVersion(result)
	a.followServer(ctx, result.ServerURL)

	return nil
}

// followServer moves this device to the control plane's new address.
//
// The server address is saved at enrolment and used for every request after,
// so a control plane that moved to a new domain kept its whole fleet on the
// old one, and re-running the installer did not help: it checks the identity
// against the saved address too. The control plane now says where it lives in
// every heartbeat, and the agent switches once the new address answers.
//
// The new address must accept this device's own credential before it is
// saved. That proves it is the same control plane, holding the same records,
// rather than any server that happens to be named — and a move that is
// half-finished, with the new domain not yet serving, simply waits for the
// next heartbeat. An https address is never traded for a plain http one.
func (a *Agent) followServer(ctx context.Context, advertised string) {
	current := strings.TrimRight(a.state.ServerURL, "/")
	next := strings.TrimRight(strings.TrimSpace(advertised), "/")

	if next == "" || strings.EqualFold(next, current) {
		return
	}

	if reason := unacceptableServer(current, next); reason != "" {
		if a.notedServer != next {
			a.notedServer = next
			a.log.Warn("not moving to the control plane's advertised address", "address", next, "reason", reason)
		}

		return
	}

	_, err := api.New(next, a.state.Token, a.state.DeviceID).PeerMap(ctx)
	if err != nil && !errors.Is(err, api.ErrNotApproved) {
		if a.notedServer != next {
			a.notedServer = next
			a.log.Warn("the control plane's new address does not accept this device yet; will try again", "address", next, "error", err)
		}

		return
	}

	previous := a.state.ServerURL
	a.state.ServerURL = next

	if err := a.store.Save(a.state); err != nil {
		a.state.ServerURL = previous
		a.log.Error("could not save the control plane's new address", "address", next, "error", err)

		return
	}

	a.notedServer = ""
	a.log.Info("moved to the control plane's new address", "from", previous, "to", next)
}

// unacceptableServer explains why an advertised address may not replace the
// current one, or returns "" when it may.
func unacceptableServer(current, next string) string {
	parsed, err := url.Parse(next)
	if err != nil || parsed.Host == "" || (parsed.Scheme != "https" && parsed.Scheme != "http") {
		return "it is not an http or https address"
	}

	if parsed.Scheme == "http" && !strings.HasPrefix(strings.ToLower(current), "http://") {
		return "it would replace an https address with a plain http one"
	}

	return ""
}

// noteVersion says so, once, when this agent is behind what is on offer.
//
// There is no self-update, so the only thing this can do is tell whoever has a
// shell on the machine. Once per version rather than once per poll: a warning
// every minute about something a person has to come and fix is noise, and
// noise is how the warning that matters gets missed.
func (a *Agent) noteVersion(result api.HeartbeatResult) {
	if !result.Outdated || result.LatestVersion == a.notedVersion {
		return
	}

	a.notedVersion = result.LatestVersion

	a.log.Warn(
		"this agent is behind the version the control plane is serving",
		"running", Version,
		"available", result.LatestVersion,
	)
}

// syncPeerMap fetches the current revision and reconciles the machine with it.
//
// Configuration is reapplied on every poll, not only when the revision changes.
// Both `wg syncconf` and `nft -f` replace whole state and are no-ops when
// nothing differs, so reconciling unconditionally costs almost nothing — and it
// repairs configuration that changed behind the agent's back. Applying only on
// change means a flushed firewall or a deleted interface stays broken until
// policy happens to move, which for a security control is failing open.
func (a *Agent) syncPeerMap(ctx context.Context, client *api.Client) error {
	peerMap, err := client.PeerMap(ctx)
	if err != nil {
		return err
	}

	changed := peerMap.Revision != a.state.AppliedRevision

	if changed {
		a.log.Info("applying peer map",
			"revision", peerMap.Revision,
			"peers", len(peerMap.Peers),
			"policy", peerMap.Policy,
		)
	}

	relayEndpoints := a.relayEndpoints(ctx, peerMap)

	cfg := wgconf.FromPeerMap(peerMap, a.state.PrivateKey, a.options.ListenPort, relayEndpoints, a.localNetworks())
	cfg.MTU = a.options.MTU

	a.logEndpoints(cfg.Peers)

	applyErr := a.options.Applier.Apply(ctx, cfg, wgconf.Addresses{
		IPv4:     peerMap.Self.Addresses.IPv4,
		IPv6:     peerMap.Self.Addresses.IPv6,
		IPv4CIDR: peerMap.Network.IPv4CIDR,
		IPv6CIDR: peerMap.Network.IPv6CIDR,
	})

	// The firewall goes on after the tunnel: WireGuard decides which peers
	// exist at all, these rules narrow what may flow between them.
	if applyErr == nil && a.options.Firewall != nil {
		applyErr = a.options.Firewall.Apply(ctx, firewallPolicy(peerMap, a.options.Interface))
	}

	// A routine reconcile that changed nothing is not news, so it is neither
	// acknowledged nor logged. A failure always is, even on an unchanged
	// revision — that is the signal that something is wrong on the device.
	if !changed && applyErr == nil {
		return nil
	}

	// The control plane is told either way, so a device stuck on a bad revision
	// is visible to an operator rather than silently diverging.
	ack := api.AckRequest{Revision: peerMap.Revision, Status: "applied"}

	if applyErr != nil {
		ack.Status = "failed"
		ack.Error = applyErr.Error()
	}

	if err := client.AckPeerMap(ctx, ack); err != nil {
		a.log.Error("acknowledging peer map failed", "error", err)
	}

	if applyErr != nil {
		return applyErr
	}

	a.state.AppliedRevision = peerMap.Revision
	a.state.IPv4 = peerMap.Self.Addresses.IPv4
	a.state.IPv6 = peerMap.Self.Addresses.IPv6

	return a.store.Save(a.state)
}

// RotateKey generates a new key pair and registers the public half.
func (a *Agent) RotateKey(ctx context.Context) error {
	pair, err := wgkey.Generate()
	if err != nil {
		return err
	}

	if err := a.client().RotateKey(ctx, pair.Public); err != nil {
		return fmt.Errorf("registering rotated key: %w", err)
	}

	a.state.PrivateKey = pair.Private
	a.state.PublicKey = pair.Public

	// Force the next poll to reapply, since the interface still holds the old
	// private key.
	a.state.AppliedRevision = 0

	return a.store.Save(a.state)
}

// Logout surrenders the credential and forgets it locally.
func (a *Agent) Logout(ctx context.Context) error {
	if err := a.client().Logout(ctx); err != nil {
		return err
	}

	a.state.Token = ""

	return a.store.Save(a.state)
}

// Credential is what the control plane makes of this machine's identity.
type Credential int

const (
	// CredentialUnknown means the question could not be answered, typically
	// because the server was unreachable. The identity must be kept: throwing
	// one away over a network problem would turn every flaky connection into a
	// re-enrollment.
	CredentialUnknown Credential = iota

	// CredentialValid means the identity authenticated and the device is a
	// member of its network.
	CredentialValid

	// CredentialPending means the identity is good but no operator has approved
	// the device yet. Waiting is the only correct response.
	CredentialPending

	// CredentialRejected means the control plane does not recognise this
	// identity at all, which is what deleting a device leaves behind. Only a
	// fresh enrollment fixes it.
	CredentialRejected

	// CredentialRevoked means the device is known and deliberately barred.
	// Re-enrolling would quietly undo an operator's decision, so nothing
	// automatic may.
	CredentialRevoked
)

// String names the credential for a person reading output.
func (c Credential) String() string {
	switch c {
	case CredentialValid:
		return "valid"

	case CredentialPending:
		return "pending approval"

	case CredentialRejected:
		return "rejected"

	case CredentialRevoked:
		return "revoked"

	default:
		return "unknown"
	}
}

// Verify asks the control plane what it makes of this machine's identity.
//
// The peer map is the probe because it is the one authenticated read that
// changes nothing. A heartbeat would move last_seen_at, which would make
// running a diagnostic indistinguishable from the agent doing its job.
func (a *Agent) Verify(ctx context.Context) (Credential, error) {
	if !a.state.Enrolled() {
		// Holding no identity is not a rejection, but the caller's next move is
		// the same one it would make for a rejection: get an identity.
		return CredentialRejected, nil
	}

	_, err := a.client().PeerMap(ctx)

	switch {
	case err == nil:
		return CredentialValid, nil

	case errors.Is(err, api.ErrNotApproved):
		return CredentialPending, nil
	}

	var apiErr *api.Error
	if errors.As(err, &apiErr) {
		switch apiErr.StatusCode {
		// The credential no longer resolves to a device. Deleting a device
		// leaves its tokens behind with nothing to authenticate as, so this is
		// what a deleted device looks like from here.
		case http.StatusUnauthorized:
			return CredentialRejected, nil

		// Known, but not permitted to use the agent API: suspended or revoked.
		case http.StatusForbidden:
			return CredentialRevoked, nil
		}
	}

	return CredentialUnknown, err
}

// UninstallReport records which parts of a teardown actually happened.
//
// It exists so the command can tell a person the truth: announcing a clean
// sweep while the log above it carries warnings is how someone comes to believe
// a machine was cleaned up when it was not.
type UninstallReport struct {
	CredentialSurrendered bool
	TunnelRemoved         bool
	RulesRemoved          bool
	IdentityForgotten     bool
}

// Uninstall takes this machine off the network and forgets its identity.
//
// The order is deliberate. The credential is surrendered first, while it still
// exists, so the control plane can retire it rather than wait for it to expire.
// The tunnel and the firewall rules come down next. The identity goes last,
// because once it is gone nothing that needs it can be attempted.
//
// Only failing to forget the identity is fatal. Everything else is reported and
// stepped over: a machine being decommissioned may never reach the control
// plane again, and refusing to clean up locally over that is precisely how an
// uninstall ends up leaving half an agent behind.
func (a *Agent) Uninstall(ctx context.Context) (UninstallReport, error) {
	var report UninstallReport

	if a.state.Enrolled() {
		if err := a.client().Logout(ctx); err != nil {
			a.log.Warn("could not surrender the credential, so the control plane will expire it instead",
				"error", err)
		} else {
			report.CredentialSurrendered = true
		}
	}

	if err := a.options.Applier.Close(ctx); err != nil {
		a.log.Warn("could not remove the tunnel",
			"interface", a.options.Interface, "error", err)
	} else {
		report.TunnelRemoved = true
	}

	if err := a.options.Firewall.Close(ctx); err != nil {
		a.log.Warn("could not remove the firewall rules", "error", err)
	} else {
		report.RulesRemoved = true
	}

	if err := a.store.Delete(); err != nil {
		return report, err
	}

	a.state = &state.State{}
	report.IdentityForgotten = true

	return report, nil
}

// relayEndpoints returns a loopback endpoint for each peer that needs relaying,
// keyed by the peer's public key.
//
// Only peers with no direct endpoint are relayed. WireGuard adopts whatever
// address it last received a valid packet from, so a peer that starts out
// relayed moves to a direct path on its own the moment one works — nothing has
// to notice and switch it over.
func (a *Agent) relayEndpoints(ctx context.Context, peerMap *api.PeerMap) map[string]string {
	if peerMap.Relay == nil {
		a.closeRelay()

		return nil
	}

	handshakes := a.handshakes(ctx)
	now := time.Now()

	// Periodically forget what we decided, so a peer that was relayed because
	// of a temporary network problem gets another chance at a direct path.
	if now.Sub(a.lastDirectProbe) > directRetryInterval {
		a.relayed = map[string]bool{}
		a.directGrace = map[string]bool{}
		a.lastDirectProbe = now
	}

	needsRelay := make([]api.Peer, 0, len(peerMap.Peers))

	for _, peer := range peerMap.Peers {
		if peer.PublicKey == "" {
			continue
		}

		// No endpoint at all: the only way to reach it is the relay.
		if len(peer.Endpoints) == 0 {
			needsRelay = append(needsRelay, peer)

			continue
		}

		// Already relayed, and staying that way until the next probe window.
		//
		// This has to be sticky. A relayed tunnel produces perfectly healthy
		// handshakes — over the relay — and reading those as proof the direct
		// endpoint works would switch back to an address that never worked,
		// breaking the tunnel until the timeout expired and it flapped back.
		if a.relayed[peer.PublicKey] {
			needsRelay = append(needsRelay, peer)

			continue
		}

		// First sight of this peer: leave the direct endpoint in place so a
		// working path gets its chance before anything is relayed.
		if !a.directGrace[peer.PublicKey] {
			a.directGrace[peer.PublicKey] = true

			continue
		}

		// It has had its chance and nothing came back, so the address is
		// unreachable however well-formed it looks.
		if wgconf.HandshakeStale(handshakes[peer.PublicKey], now, directTimeout) {
			a.relayed[peer.PublicKey] = true
			needsRelay = append(needsRelay, peer)
		}
	}

	a.persistPaths()

	if len(needsRelay) == 0 {
		return nil
	}

	client, err := a.ensureRelay(ctx, peerMap.Relay)
	if err != nil {
		// A relay that cannot be reached is not fatal: peers with a direct
		// path still work, and the rest simply stay unreachable.
		a.log.Warn("relay unavailable", "error", err)

		return nil
	}

	endpoints := map[string]string{}

	for _, peer := range needsRelay {
		endpoint, err := client.EndpointFor(peer.PublicKey)
		if err != nil {
			a.log.Warn("could not open a relay path", "peer", peer.Hostname, "error", err)

			continue
		}

		endpoints[peer.PublicKey] = endpoint
	}

	if len(endpoints) > 0 {
		a.log.Info("relaying peers with no direct path", "count", len(endpoints), "relay", peerMap.Relay.Address)
	}

	return endpoints
}

// ensureRelay lazily starts the relay client, restarting it if the relay
// address changed.
func (a *Agent) ensureRelay(ctx context.Context, relay *api.Relay) (*relayclient.Client, error) {
	if a.relay != nil && a.relayAddress == relay.Address {
		return a.relay, nil
	}

	a.closeRelay()

	client, err := relayclient.New(relayclient.Config{
		Address:       relay.Address,
		Token:         relay.Token,
		PublicKey:     a.state.PublicKey,
		WireGuardPort: a.options.ListenPort,
	}, a.log)
	if err != nil {
		return nil, err
	}

	if err := client.Start(ctx); err != nil {
		return nil, err
	}

	a.relay = client
	a.relayAddress = relay.Address

	return client, nil
}

func (a *Agent) closeRelay() {
	if a.relay == nil {
		return
	}

	a.relay.Close()
	a.relay = nil
	a.relayAddress = ""
}

// firewallPolicy translates the compiled access grants into a firewall policy.
//
// Peer addresses come from the peer map rather than allowed_ips, because
// allowed_ips carries prefixes while the firewall matches host addresses.
func firewallPolicy(m *api.PeerMap, iface string) firewall.Policy {
	peers := make([]firewall.PeerPolicy, 0, len(m.Peers))

	for _, peer := range m.Peers {
		addresses := []string{}

		for _, address := range []string{peer.Addresses.IPv4, peer.Addresses.IPv6} {
			if address != "" {
				addresses = append(addresses, address)
			}
		}

		if len(addresses) == 0 {
			continue
		}

		peers = append(peers, firewall.PeerPolicy{
			Addresses: addresses,
			Outbound:  grantsFor(peer.Access.Outbound),
			Inbound:   grantsFor(peer.Access.Inbound),
		})
	}

	return firewall.Policy{Interface: iface, Peers: peers}
}

func grantsFor(grants []api.Grant) []firewall.Grant {
	out := make([]firewall.Grant, 0, len(grants))

	for _, grant := range grants {
		out = append(out, firewall.Grant{Protocol: grant.Protocol, Ports: grant.Ports})
	}

	return out
}

// newIdempotencyKey returns a random key identifying one enrollment attempt, so
// a retry after a lost response is recognised as the same request.
func newIdempotencyKey() string {
	buf := make([]byte, 16)

	if _, err := rand.Read(buf); err != nil {
		// Without a key the server simply treats the retry as a fresh request,
		// which is the pre-idempotency behaviour rather than a failure.
		return ""
	}

	return hex.EncodeToString(buf)
}

// localEndpoints reports the addresses this device believes it has.
//
// Loopback and the tunnel interface itself are skipped: neither is useful to a
// peer trying to reach us, and advertising the tunnel address would invite a
// routing loop.
// logEndpoints reports each peer's endpoint the first time it is seen and
// whenever it changes.
//
// Gating this on the peer map revision — the first attempt — meant the line
// never appeared in a steady state, which is exactly when someone is trying to
// find out what was chosen. Restarting did not help either, because the applied
// revision is persisted across restarts.
func (a *Agent) logEndpoints(peers []wgconf.Peer) {
	for _, peer := range peers {
		if a.loggedEndpoints[peer.PublicKey] == peer.Endpoint {
			continue
		}

		a.loggedEndpoints[peer.PublicKey] = peer.Endpoint

		a.log.Info("peer endpoint",
			"peer", peer.PublicKey,
			"endpoint", orNone(peer.Endpoint),
			"via", peer.Via,
		)
	}
}

// orNone labels an absent endpoint, which means no address was advertised at
// all and WireGuard can only wait to be contacted.
func orNone(endpoint string) string {
	if endpoint == "" {
		return "none"
	}

	return endpoint
}

// localNetworks are the subnets this machine is directly attached to. A peer
// whose endpoint falls inside one of them can be reached over the LAN, which
// wgconf.bestEndpoint prefers to a public address the router may not hairpin.
//
// Container and hypervisor bridges are excluded along with the tunnel itself —
// see usableInterfaces. Docker gives every host the same default ranges, so
// including them made unrelated machines look like neighbours.
func (a *Agent) localNetworks() []*net.IPNet {
	networks := []*net.IPNet{}

	for _, iface := range usableInterfaces(a.options.Interface) {
		addresses, err := iface.Addrs()
		if err != nil {
			continue
		}

		for _, addr := range addresses {
			ipNet, ok := addr.(*net.IPNet)
			if !ok || ipNet.IP.IsLinkLocalUnicast() {
				continue
			}

			networks = append(networks, ipNet)
		}
	}

	return networks
}

func (a *Agent) localEndpoints() []api.Endpoint {
	endpoints := []api.Endpoint{}

	for _, iface := range usableInterfaces(a.options.Interface) {
		addresses, err := iface.Addrs()
		if err != nil {
			continue
		}

		for _, addr := range addresses {
			ipNet, ok := addr.(*net.IPNet)
			if !ok || ipNet.IP.IsLinkLocalUnicast() {
				continue
			}

			endpoints = append(endpoints, api.Endpoint{
				Address: ipNet.IP.String(),
				Port:    a.options.ListenPort,
				Type:    "local",
			})
		}
	}

	return endpoints
}
