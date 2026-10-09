package relayserver

import (
	"testing"

	"github.com/josephmcgarvey/hyperlocal-control/agent/internal/relayproto"
)

// Silence here is what let a relay restart break every relayed tunnel until
// each agent was restarted by hand. The sessions were gone, and devices went
// on sending keepalives and forward frames into a table they had fallen out
// of, because nothing in the protocol ever told them so.
func TestAKeepaliveForAnUnknownSessionIsDisowned(t *testing.T) {
	_, relay := startRelay(t)
	alice := newDevice(t, relay, 1)

	frame, err := relayproto.EncodeKeepalive(alice.key)
	if err != nil {
		t.Fatalf("EncodeKeepalive() error = %v", err)
	}

	alice.send(frame)

	if reply := alice.receive(); !relayproto.IsUnregistered(reply) {
		t.Errorf("reply = %v, want the relay to say it holds no session", reply)
	}
}

func TestAForwardFromAnUnregisteredDeviceIsDisowned(t *testing.T) {
	_, relay := startRelay(t)
	alice := newDevice(t, relay, 1)
	bob := newDevice(t, relay, 2)

	frame, err := relayproto.EncodeForward(bob.key, []byte("an opaque wireguard packet"))
	if err != nil {
		t.Fatalf("EncodeForward() error = %v", err)
	}

	alice.send(frame)

	if reply := alice.receive(); !relayproto.IsUnregistered(reply) {
		t.Errorf("reply = %v, want the relay to say it holds no session", reply)
	}
}

// A device whose session is healthy must hear nothing back, or every keepalive
// would cost a needless round trip and a needless re-registration.
func TestAKeepaliveForALiveSessionIsNotDisowned(t *testing.T) {
	_, relay := startRelay(t)
	alice := newDevice(t, relay, 1)

	if reply := alice.register(relayproto.Token(secret, alice.key)); reply == nil {
		t.Fatal("registration was not acknowledged")
	}

	frame, err := relayproto.EncodeKeepalive(alice.key)
	if err != nil {
		t.Fatalf("EncodeKeepalive() error = %v", err)
	}

	alice.send(frame)

	if reply := alice.receive(); reply != nil {
		t.Errorf("reply = %v, want silence for a session that is still good", reply)
	}
}
