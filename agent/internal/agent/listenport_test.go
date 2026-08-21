package agent

import (
	"context"
	"fmt"
	"net"
	"strings"
	"testing"
)

// noTunnel stands in for `wg show` on a machine where the interface does not
// exist yet, which is what the command reports before the tunnel is up.
func noTunnel(_ context.Context, _ string, _ ...string) ([]byte, error) {
	return nil, fmt.Errorf("no such device")
}

func agentOnPort(port int) *Agent {
	return &Agent{options: Options{ListenPort: port, Interface: "wg-test-absent"}}
}

func TestFreePortIsAccepted(t *testing.T) {
	// Ask the kernel for a port, release it, then check that port.
	conn, err := net.ListenPacket("udp", ":0")
	if err != nil {
		t.Fatalf("reserving a port: %v", err)
	}

	port := conn.LocalAddr().(*net.UDPAddr).Port
	conn.Close()

	if err := agentOnPort(port).checkListenPort(context.Background(), noTunnel); err != nil {
		t.Errorf("free port reported as taken: %v", err)
	}
}

func TestPortHeldByAnotherProcessIsReported(t *testing.T) {
	// This is the Tailscale case: something else already owns the port, and
	// nothing about it is visible from WireGuard's own output.
	conn, err := net.ListenPacket("udp", ":0")
	if err != nil {
		t.Fatalf("holding a port: %v", err)
	}
	defer conn.Close()

	port := conn.LocalAddr().(*net.UDPAddr).Port

	err = agentOnPort(port).checkListenPort(context.Background(), noTunnel)
	if err == nil {
		t.Fatal("a port held by another process was reported as free")
	}

	// The message has to be actionable: an operator reading it should not need
	// to already know what a listen port collision looks like.
	for _, want := range []string{"already in use", "ss -lunp", "--listen-port", "41641"} {
		if !strings.Contains(err.Error(), want) {
			t.Errorf("message lacks %q: %v", want, err)
		}
	}
}

func TestOurOwnTunnelHoldingThePortIsNotAConflict(t *testing.T) {
	// Once the tunnel is up the port is ours, and a bind will fail every time.
	// Reporting that as a conflict would cry wolf on every restart.
	conn, err := net.ListenPacket("udp", ":0")
	if err != nil {
		t.Fatalf("holding a port: %v", err)
	}
	defer conn.Close()

	port := conn.LocalAddr().(*net.UDPAddr).Port

	a := &Agent{options: Options{ListenPort: port, Interface: "wg0"}}

	ours := func(_ context.Context, _ string, _ ...string) ([]byte, error) {
		return []byte(fmt.Sprintf("%d\n", port)), nil
	}

	if err := a.checkListenPort(context.Background(), ours); err != nil {
		t.Errorf("our own tunnel reported as a conflict: %v", err)
	}
}
