package relayserver

import (
	"context"
	"io"
	"log/slog"
	"net"
	"testing"
	"time"

	"github.com/josephmcgarvey/hyperlocal-control/agent/internal/relayproto"
)

const secret = "relay-shared-secret"

// startRelay runs a relay on a loopback port for the duration of a test.
func startRelay(t *testing.T) (*Server, *net.UDPAddr) {
	t.Helper()

	conn, err := net.ListenUDP("udp", &net.UDPAddr{IP: net.IPv4(127, 0, 0, 1)})
	if err != nil {
		t.Fatalf("ListenUDP() error = %v", err)
	}

	server := New(secret, slog.New(slog.NewTextHandler(io.Discard, nil)))
	ctx, cancel := context.WithCancel(context.Background())

	done := make(chan struct{})

	go func() {
		server.Serve(ctx, conn)
		close(done)
	}()

	t.Cleanup(func() {
		cancel()
		conn.Close()
		<-done
	})

	return server, conn.LocalAddr().(*net.UDPAddr)
}

// device is a test client speaking the relay protocol.
type device struct {
	t    *testing.T
	conn *net.UDPConn
	key  []byte
}

func newDevice(t *testing.T, relay *net.UDPAddr, fill byte) *device {
	t.Helper()

	conn, err := net.DialUDP("udp", nil, relay)
	if err != nil {
		t.Fatalf("DialUDP() error = %v", err)
	}

	t.Cleanup(func() { conn.Close() })

	key := make([]byte, relayproto.KeyLen)
	for i := range key {
		key[i] = fill
	}

	return &device{t: t, conn: conn, key: key}
}

func (d *device) send(frame []byte) {
	d.t.Helper()

	if _, err := d.conn.Write(frame); err != nil {
		d.t.Fatalf("Write() error = %v", err)
	}
}

// receive waits briefly for a datagram, returning nil if none arrives.
func (d *device) receive() []byte {
	d.t.Helper()

	buffer := make([]byte, 2048)
	d.conn.SetReadDeadline(time.Now().Add(500 * time.Millisecond))

	n, err := d.conn.Read(buffer)
	if err != nil {
		return nil
	}

	return buffer[:n]
}

func (d *device) register(token []byte) []byte {
	d.t.Helper()

	frame, err := relayproto.EncodeRegister(d.key, token)
	if err != nil {
		d.t.Fatalf("EncodeRegister() error = %v", err)
	}

	d.send(frame)

	return d.receive()
}

func TestRegistrationRequiresAValidToken(t *testing.T) {
	server, relay := startRelay(t)
	alice := newDevice(t, relay, 1)

	// An attacker who found the port but has no secret.
	if reply := alice.register(make([]byte, relayproto.TokenLen)); reply != nil {
		t.Error("relay answered a registration with a forged token")
	}

	if got := server.Stats().RegistrationsNo; got != 1 {
		t.Errorf("rejected registrations = %d, want 1", got)
	}

	if got := len(server.Sessions()); got != 0 {
		t.Errorf("a forged registration opened %d sessions", got)
	}
}

func TestRegistrationReportsTheObservedAddress(t *testing.T) {
	_, relay := startRelay(t)
	alice := newDevice(t, relay, 1)

	reply := alice.register(relayproto.Token(secret, alice.key))
	if reply == nil {
		t.Fatal("relay did not acknowledge a valid registration")
	}

	observed, err := relayproto.DecodeRegisterAck(reply)
	if err != nil {
		t.Fatalf("DecodeRegisterAck() error = %v", err)
	}

	// This is the device's own public address, measured on the socket it will
	// actually use — a STUN answer without a separate round trip.
	if observed != alice.conn.LocalAddr().String() {
		t.Errorf("observed = %q, want %q", observed, alice.conn.LocalAddr())
	}
}

func TestRelaysBetweenTwoRegisteredDevices(t *testing.T) {
	server, relay := startRelay(t)

	alice := newDevice(t, relay, 1)
	bob := newDevice(t, relay, 2)

	alice.register(relayproto.Token(secret, alice.key))
	bob.register(relayproto.Token(secret, bob.key))

	payload := []byte("an opaque wireguard datagram")

	frame, err := relayproto.EncodeForward(bob.key, payload)
	if err != nil {
		t.Fatalf("EncodeForward() error = %v", err)
	}

	alice.send(frame)

	delivered := bob.receive()
	if delivered == nil {
		t.Fatal("bob received nothing")
	}

	messageType, sender, got, err := relayproto.DecodeAddressed(delivered)
	if err != nil {
		t.Fatalf("DecodeAddressed() error = %v", err)
	}

	if messageType != relayproto.TypeDeliver {
		t.Errorf("type = %#x, want TypeDeliver", messageType)
	}

	if string(got) != string(payload) {
		t.Errorf("payload = %q, want %q", got, payload)
	}

	// The recipient learns who sent it, which is how the agent knows which
	// local socket to hand the packet to.
	if relayproto.FormatKey(sender) != relayproto.FormatKey(alice.key) {
		t.Error("delivered frame named the wrong sender")
	}

	waitFor(t, func() bool { return server.Stats().PacketsRelayed == 1 })
}

func TestUnregisteredDevicesCannotForward(t *testing.T) {
	server, relay := startRelay(t)

	bob := newDevice(t, relay, 2)
	bob.register(relayproto.Token(secret, bob.key))

	// Never registered, so the relay must not act as an open forwarder for it.
	stranger := newDevice(t, relay, 3)
	frame, _ := relayproto.EncodeForward(bob.key, []byte("unwanted"))
	stranger.send(frame)

	if delivered := bob.receive(); delivered != nil {
		t.Error("relay forwarded a packet from an unregistered device")
	}

	if server.Stats().PacketsDropped == 0 {
		t.Error("expected the packet to be counted as dropped")
	}
}

func TestForwardingToAnUnknownDestinationIsDropped(t *testing.T) {
	server, relay := startRelay(t)

	alice := newDevice(t, relay, 1)
	alice.register(relayproto.Token(secret, alice.key))

	missing := make([]byte, relayproto.KeyLen)
	for i := range missing {
		missing[i] = 9
	}

	frame, _ := relayproto.EncodeForward(missing, []byte("nowhere"))
	alice.send(frame)

	waitFor(t, func() bool { return server.Stats().PacketsDropped > 0 })

	if server.Stats().PacketsRelayed != 0 {
		t.Error("relay claimed to forward to a device that is not registered")
	}
}

// waitFor polls until a condition holds, so a test never races the server's
// own goroutine.
func waitFor(t *testing.T, condition func() bool) {
	t.Helper()

	deadline := time.Now().Add(2 * time.Second)

	for time.Now().Before(deadline) {
		if condition() {
			return
		}

		time.Sleep(5 * time.Millisecond)
	}

	t.Fatal("condition was not met within the deadline")
}

func TestReregistrationFollowsADeviceThatMoved(t *testing.T) {
	server, relay := startRelay(t)

	alice := newDevice(t, relay, 1)
	alice.register(relayproto.Token(secret, alice.key))

	// The same key arriving from a new socket, as happens when a laptop
	// changes network.
	moved := newDevice(t, relay, 1)
	moved.register(relayproto.Token(secret, moved.key))

	sessions := server.Sessions()
	if len(sessions) != 1 {
		t.Fatalf("got %d sessions, want the moved device to replace its own", len(sessions))
	}

	if sessions[0].Addr.String() != moved.conn.LocalAddr().String() {
		t.Error("relay did not follow the device to its new address")
	}
}

func TestAnswersStunOnTheSamePort(t *testing.T) {
	server, relay := startRelay(t)
	alice := newDevice(t, relay, 1)

	request, err := relayproto.NewBindingRequest()
	if err != nil {
		t.Fatalf("NewBindingRequest() error = %v", err)
	}

	alice.send(request)

	reply := alice.receive()
	if reply == nil {
		t.Fatal("relay did not answer a STUN binding request")
	}

	mapped, err := relayproto.ParseBindingResponse(reply)
	if err != nil {
		t.Fatalf("ParseBindingResponse() error = %v", err)
	}

	expected := alice.conn.LocalAddr().(*net.UDPAddr)
	if mapped.Port != expected.Port {
		t.Errorf("mapped port = %d, want %d", mapped.Port, expected.Port)
	}

	if server.Stats().StunRequests != 1 {
		t.Error("STUN request was not counted")
	}
}

func TestStunNeedsNoRegistration(t *testing.T) {
	_, relay := startRelay(t)
	stranger := newDevice(t, relay, 4)

	request, _ := relayproto.NewBindingRequest()
	stranger.send(request)

	// Discovering your own address is harmless and must work before you hold
	// any credential.
	if stranger.receive() == nil {
		t.Error("relay refused STUN to an unregistered device")
	}
}

func TestGarbageIsCountedAndIgnored(t *testing.T) {
	server, relay := startRelay(t)
	stranger := newDevice(t, relay, 5)

	stranger.send([]byte{0xFF, 0xFF, 0xFF})

	waitFor(t, func() bool { return server.Stats().PacketsDropped > 0 })

	if len(server.Sessions()) != 0 {
		t.Error("garbage must not create a session")
	}
}

func TestStatsTrackRelayedVolume(t *testing.T) {
	server, relay := startRelay(t)

	alice := newDevice(t, relay, 1)
	bob := newDevice(t, relay, 2)
	alice.register(relayproto.Token(secret, alice.key))
	bob.register(relayproto.Token(secret, bob.key))

	payload := make([]byte, 100)

	for range 3 {
		frame, _ := relayproto.EncodeForward(bob.key, payload)
		alice.send(frame)
		bob.receive()
	}

	// The relay writes the packet before incrementing its counters, so the
	// recipient can observe delivery first. Wait for the books to settle.
	waitFor(t, func() bool { return server.Stats().PacketsRelayed == 3 })

	stats := server.Stats()

	if stats.PacketsRelayed != 3 {
		t.Errorf("packets relayed = %d, want 3", stats.PacketsRelayed)
	}

	if stats.BytesRelayed != 300 {
		t.Errorf("bytes relayed = %d, want 300", stats.BytesRelayed)
	}

	if stats.Sessions != 2 {
		t.Errorf("sessions = %d, want 2", stats.Sessions)
	}
}
