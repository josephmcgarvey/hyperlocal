package relayclient

import (
	"context"
	"net"
	"sync"
	"testing"
	"time"

	"github.com/josephmcgarvey/hyperlocal-control/agent/internal/relayserver"
)

// startRestartableRelay runs a relay whose process can be replaced without its
// address changing, which is what a restart looks like from a device.
//
// The socket is kept and a fresh Server is given it, so the new process has an
// empty session table and the same host:port — exactly the real case.
func startRestartableRelay(t *testing.T) (address string, restart func()) {
	t.Helper()

	conn, err := net.ListenUDP("udp", &net.UDPAddr{IP: net.IPv4(127, 0, 0, 1)})
	if err != nil {
		t.Fatalf("ListenUDP() error = %v", err)
	}

	var (
		mu     sync.Mutex
		cancel context.CancelFunc
		done   chan struct{}
	)

	serve := func() {
		ctx, stop := context.WithCancel(context.Background())
		finished := make(chan struct{})

		go func() {
			relayserver.New(secret, quietLogger()).Serve(ctx, conn)
			close(finished)
		}()

		mu.Lock()
		cancel, done = stop, finished
		mu.Unlock()
	}

	stopCurrent := func() {
		mu.Lock()
		stop, finished := cancel, done
		mu.Unlock()

		stop()
		<-finished
	}

	serve()

	t.Cleanup(func() {
		stopCurrent()
		conn.Close()
	})

	return conn.LocalAddr().String(), func() {
		stopCurrent()
		serve()
	}
}

// A relay restart used to break every relayed tunnel until each agent process
// was restarted by hand. The relay lost its sessions; the clients went on
// sending keepalives and forward frames into a table they had fallen out of,
// indefinitely, because nothing in the protocol ever told them otherwise.
func TestTrafficResumesAfterTheRelayRestarts(t *testing.T) {
	relay, restart := startRestartableRelay(t)

	aliceWG := newFakeWireGuard(t)
	bobWG := newFakeWireGuard(t)

	alice, aliceKey := newClient(t, relay, aliceWG.port())
	bob, bobKey := newClient(t, relay, bobWG.port())

	aliceEndpoint, err := alice.EndpointFor(bobKey)
	if err != nil {
		t.Fatalf("EndpointFor() error = %v", err)
	}

	bobEndpoint, err := bob.EndpointFor(aliceKey)
	if err != nil {
		t.Fatalf("EndpointFor() error = %v", err)
	}

	// Prove the path works before disturbing it, so a failure below cannot be
	// blamed on a test that never worked.
	aliceWG.sendTo(t, aliceEndpoint, []byte("before the restart"))

	if got := bobWG.receive(); string(got) != "before the restart" {
		t.Fatalf("before the restart the far end received %q", got)
	}

	restart()

	// Packets sent immediately after the restart are lost: the relay has no
	// session to forward them to. What has to happen is that it says so, both
	// devices re-register on their own, and traffic comes back — with nobody
	// touching either agent.
	deadline := time.Now().Add(20 * time.Second)

	for {
		// Both sides send, because a device only learns it has been forgotten
		// from a frame it sent. One that is merely receiving waits for its
		// next keepalive instead, which is slower than this test wants to sit.
		bobWG.sendTo(t, bobEndpoint, []byte("bob is still here"))
		aliceWG.sendTo(t, aliceEndpoint, []byte("after the restart"))

		if string(bobWG.receive()) == "after the restart" {
			return
		}

		if time.Now().After(deadline) {
			t.Fatal("traffic never resumed after the relay restarted")
		}
	}
}
