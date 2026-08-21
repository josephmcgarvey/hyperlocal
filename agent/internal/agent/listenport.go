package agent

import (
	"context"
	"fmt"
	"net"

	"github.com/josephmcgarvey/hyperlocal-control/agent/internal/wgconf"
)

// checkListenPort reports whether something other than this agent's own tunnel
// already holds the UDP port.
//
// Worth checking because the failure is otherwise invisible. Another process on
// the port receives the handshakes, cannot authenticate them, and discards
// them; WireGuard answers nothing it cannot authenticate, so both ends look
// correctly configured and neither ever handshakes. Diagnosing that from the
// outside takes a packet capture.
//
// A failed bind on its own does not mean a conflict: once the tunnel is up, the
// port is held by us. So a failure is only reported when the interface is
// absent or bound to some other port.
func (a *Agent) checkListenPort(ctx context.Context, run wgconf.Runner) error {
	port := a.options.ListenPort

	conn, err := net.ListenPacket("udp", fmt.Sprintf(":%d", port))
	if err == nil {
		conn.Close()

		return nil
	}

	if wgconf.ListenPort(ctx, a.options.Interface, run) == port {
		return nil
	}

	return fmt.Errorf(
		"UDP port %d is already in use by another process, so this tunnel cannot receive: "+
			"handshakes will arrive there and be discarded. Find the owner with "+
			"`ss -lunp | grep %d`, then run the agent with --listen-port on a free port "+
			"(Tailscale defaults to 41641 and WireGuard to 51820)",
		port, port,
	)
}
