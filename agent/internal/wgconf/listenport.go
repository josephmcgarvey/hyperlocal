package wgconf

import (
	"context"
	"strconv"
	"strings"
)

// ListenPort reports the UDP port an existing tunnel is bound to.
//
// Used to tell "something else has our port" from "we already have our port",
// which are indistinguishable from a failed bind alone.
//
// Returns 0 when the interface does not exist, which is the ordinary case
// before the tunnel has been brought up.
func ListenPort(ctx context.Context, iface string, run Runner) int {
	output, err := run(ctx, "wg", "show", iface, "listen-port")
	if err != nil {
		return 0
	}

	port, err := strconv.Atoi(strings.TrimSpace(string(output)))
	if err != nil {
		return 0
	}

	return port
}
