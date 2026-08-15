package relayclient

import (
	"context"
	"encoding/base64"
	"io"
	"log/slog"
	"net"
	"testing"
	"time"

	"github.com/josephmcgarvey/hyperlocal-control/agent/internal/relayproto"
	"github.com/josephmcgarvey/hyperlocal-control/agent/internal/relayserver"
	"github.com/josephmcgarvey/hyperlocal-control/agent/internal/wgkey"
)

const secret = "relay-shared-secret"

func quietLogger() *slog.Logger {
	return slog.New(slog.NewTextHandler(io.Discard, nil))
}

// startRelay runs a real relay for the duration of a test.
func startRelay(t *testing.T) string {
	t.Helper()

	conn, err := net.ListenUDP("udp", &net.UDPAddr{IP: net.IPv4(127, 0, 0, 1)})
	if err != nil {
		t.Fatalf("ListenUDP() error = %v", err)
	}

	ctx, cancel := context.WithCancel(context.Background())
	done := make(chan struct{})

	go func() {
		relayserver.New(secret, quietLogger()).Serve(ctx, conn)
		close(done)
	}()

	t.Cleanup(func() {
		cancel()
		conn.Close()
		<-done
	})

	return conn.LocalAddr().String()
}

// fakeWireGuard stands in for the WireGuard interface: a loopback socket that
// sends to, and receives from, the proxy the relay client provides.
type fakeWireGuard struct {
	conn *net.UDPConn
}

func newFakeWireGuard(t *testing.T) *fakeWireGuard {
	t.Helper()

	conn, err := net.ListenUDP("udp", &net.UDPAddr{IP: net.IPv4(127, 0, 0, 1)})
	if err != nil {
		t.Fatalf("ListenUDP() error = %v", err)
	}

	t.Cleanup(func() { conn.Close() })

	return &fakeWireGuard{conn: conn}
}

func (f *fakeWireGuard) port() int {
	return f.conn.LocalAddr().(*net.UDPAddr).Port
}

func (f *fakeWireGuard) sendTo(t *testing.T, endpoint string, payload []byte) {
	t.Helper()

	addr, err := net.ResolveUDPAddr("udp", endpoint)
	if err != nil {
		t.Fatalf("ResolveUDPAddr() error = %v", err)
	}

	if _, err := f.conn.WriteToUDP(payload, addr); err != nil {
		t.Fatalf("WriteToUDP() error = %v", err)
	}
}

func (f *fakeWireGuard) receive() []byte {
	buffer := make([]byte, 2048)
	f.conn.SetReadDeadline(time.Now().Add(2 * time.Second))

	n, err := f.conn.Read(buffer)
	if err != nil {
		return nil
	}

	return buffer[:n]
}

// newClient builds a started relay client with a fresh key pair.
func newClient(t *testing.T, relayAddr string, wgPort int) (*Client, string) {
	t.Helper()

	pair, err := wgkey.Generate()
	if err != nil {
		t.Fatalf("Generate() error = %v", err)
	}

	key, err := relayproto.ParseKey(pair.Public)
	if err != nil {
		t.Fatalf("ParseKey() error = %v", err)
	}

	client, err := New(Config{
		Address:       relayAddr,
		Token:         base64.StdEncoding.EncodeToString(relayproto.Token(secret, key)),
		PublicKey:     pair.Public,
		WireGuardPort: wgPort,
	}, quietLogger())
	if err != nil {
		t.Fatalf("New() error = %v", err)
	}

	if err := client.Start(context.Background()); err != nil {
		t.Fatalf("Start() error = %v", err)
	}

	t.Cleanup(func() { client.Close() })

	return client, pair.Public
}

func TestRegistrationLearnsTheObservedAddress(t *testing.T) {
	relay := startRelay(t)
	client, _ := newClient(t, relay, 41641)

	if client.Observed() == "" {
		t.Error("client did not learn its observed address from the relay")
	}
}

func TestTrafficFlowsBetweenTwoPeersThroughTheRelay(t *testing.T) {
	relay := startRelay(t)

	aliceWG := newFakeWireGuard(t)
	bobWG := newFakeWireGuard(t)

	alice, aliceKey := newClient(t, relay, aliceWG.port())
	bob, bobKey := newClient(t, relay, bobWG.port())

	// Each side asks for the loopback endpoint standing in for the other.
	aliceEndpoint, err := alice.EndpointFor(bobKey)
	if err != nil {
		t.Fatalf("EndpointFor() error = %v", err)
	}

	if _, err := bob.EndpointFor(aliceKey); err != nil {
		t.Fatalf("EndpointFor() error = %v", err)
	}

	payload := []byte("an opaque wireguard handshake")
	aliceWG.sendTo(t, aliceEndpoint, payload)

	got := bobWG.receive()
	if got == nil {
		t.Fatal("nothing arrived at the far end")
	}

	// The payload must survive untouched: the relay carries sealed envelopes.
	if string(got) != string(payload) {
		t.Errorf("payload = %q, want %q", got, payload)
	}
}

func TestTrafficFlowsBackTheOtherWay(t *testing.T) {
	relay := startRelay(t)

	aliceWG := newFakeWireGuard(t)
	bobWG := newFakeWireGuard(t)

	alice, aliceKey := newClient(t, relay, aliceWG.port())
	bob, bobKey := newClient(t, relay, bobWG.port())

	aliceEndpoint, _ := alice.EndpointFor(bobKey)
	bobEndpoint, _ := bob.EndpointFor(aliceKey)

	// Alice speaks first so both proxies have learned where WireGuard lives.
	aliceWG.sendTo(t, aliceEndpoint, []byte("hello"))
	bobWG.receive()

	bobWG.sendTo(t, bobEndpoint, []byte("reply"))

	got := aliceWG.receive()
	if got == nil {
		t.Fatal("the reply never arrived")
	}

	if string(got) != "reply" {
		t.Errorf("payload = %q, want \"reply\"", got)
	}
}

func TestTheSamePeerAlwaysGetsTheSameEndpoint(t *testing.T) {
	relay := startRelay(t)
	client, _ := newClient(t, relay, 41641)
	_, peerKey := newClient(t, relay, 41642)

	first, err := client.EndpointFor(peerKey)
	if err != nil {
		t.Fatalf("EndpointFor() error = %v", err)
	}

	second, err := client.EndpointFor(peerKey)
	if err != nil {
		t.Fatalf("EndpointFor() error = %v", err)
	}

	// A changing endpoint would make the rendered WireGuard config differ on
	// every poll and force a needless reconfiguration each time.
	if first != second {
		t.Errorf("endpoint changed between calls: %q then %q", first, second)
	}
}

func TestProxyEndpointsAreLoopbackOnly(t *testing.T) {
	relay := startRelay(t)
	client, _ := newClient(t, relay, 41641)
	_, peerKey := newClient(t, relay, 41642)

	endpoint, err := client.EndpointFor(peerKey)
	if err != nil {
		t.Fatalf("EndpointFor() error = %v", err)
	}

	host, _, err := net.SplitHostPort(endpoint)
	if err != nil {
		t.Fatalf("SplitHostPort() error = %v", err)
	}

	// These sockets carry WireGuard's traffic in the clear relative to the
	// relay framing, and must never be reachable from the network.
	if !net.ParseIP(host).IsLoopback() {
		t.Errorf("proxy endpoint %q is not on loopback", endpoint)
	}
}

func TestAnUnknownPeerKeyIsRejected(t *testing.T) {
	relay := startRelay(t)
	client, _ := newClient(t, relay, 41641)

	if _, err := client.EndpointFor("not-a-key"); err == nil {
		t.Error("expected an error for a malformed peer key")
	}
}

func TestClientRefusesToStartWithoutARelayAddress(t *testing.T) {
	pair, _ := wgkey.Generate()

	if _, err := New(Config{Token: "irrelevant", PublicKey: pair.Public}, quietLogger()); err == nil {
		t.Error("expected an error when no relay address is configured")
	}
}

func TestAWrongSecretStillStartsButCarriesNothing(t *testing.T) {
	relay := startRelay(t)

	aliceWG := newFakeWireGuard(t)
	bobWG := newFakeWireGuard(t)

	pair, _ := wgkey.Generate()

	// A device whose relay secret is stale — the relay will refuse it.
	wrongKey, _ := relayproto.ParseKey(pair.Public)

	alice, err := New(Config{
		Address:       relay,
		Token:         base64.StdEncoding.EncodeToString(relayproto.Token("the-wrong-secret", wrongKey)),
		PublicKey:     pair.Public,
		WireGuardPort: aliceWG.port(),
	}, quietLogger())
	if err != nil {
		t.Fatalf("New() error = %v", err)
	}

	if err := alice.Start(context.Background()); err != nil {
		t.Fatalf("Start() error = %v", err)
	}
	defer alice.Close()

	bob, bobKey := newClient(t, relay, bobWG.port())
	bob.EndpointFor(pair.Public)

	endpoint, _ := alice.EndpointFor(bobKey)
	aliceWG.sendTo(t, endpoint, []byte("should not arrive"))

	if got := bobWG.receive(); got != nil {
		t.Errorf("relay carried traffic for an unauthenticated device: %q", got)
	}
}

func TestPayloadsSurviveIntact(t *testing.T) {
	relay := startRelay(t)

	aliceWG := newFakeWireGuard(t)
	bobWG := newFakeWireGuard(t)

	alice, _ := newClient(t, relay, aliceWG.port())
	_, bobKey := newClient(t, relay, bobWG.port())

	endpoint, _ := alice.EndpointFor(bobKey)

	// A full-size datagram with every byte value, to catch any framing that
	// mangles content.
	payload := make([]byte, 1200)
	for i := range payload {
		payload[i] = byte(i % 256)
	}

	aliceWG.sendTo(t, endpoint, payload)

	got := bobWG.receive()
	if got == nil {
		t.Fatal("nothing arrived")
	}

	if len(got) != len(payload) {
		t.Fatalf("length = %d, want %d", len(got), len(payload))
	}

	for i := range payload {
		if got[i] != payload[i] {
			t.Fatalf("payload differs at byte %d", i)
		}
	}
}

func TestRelayFramingIsStrippedBeforeWireGuardSeesIt(t *testing.T) {
	relay := startRelay(t)

	aliceWG := newFakeWireGuard(t)
	bobWG := newFakeWireGuard(t)

	alice, _ := newClient(t, relay, aliceWG.port())
	_, bobKey := newClient(t, relay, bobWG.port())

	endpoint, _ := alice.EndpointFor(bobKey)
	aliceWG.sendTo(t, endpoint, []byte("payload"))

	got := bobWG.receive()
	if got == nil {
		t.Fatal("nothing arrived")
	}

	// WireGuard must receive exactly what was sent — no type byte, no key.
	if len(got) != len("payload") || got[0] == relayproto.TypeDeliver {
		t.Errorf("relay framing leaked into the payload: %q", got)
	}
}
