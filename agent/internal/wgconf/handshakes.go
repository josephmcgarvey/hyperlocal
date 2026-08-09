package wgconf

import (
	"context"
	"strconv"
	"strings"
	"time"
)

// LatestHandshakes reports when each peer last completed a handshake.
//
// This is how the agent tells a working path from a plausible-looking one. A
// peer's advertised endpoint is usually its LAN address, which is perfectly
// well-formed and completely unreachable from anywhere else — configuring it
// produces a tunnel that never carries a packet. Only a handshake proves the
// path is real.
//
// A peer that has never completed one is absent from the returned map.
func LatestHandshakes(ctx context.Context, iface string, run Runner) (map[string]time.Time, error) {
	output, err := run(ctx, "wg", "show", iface, "latest-handshakes")
	if err != nil {
		return nil, err
	}

	handshakes := map[string]time.Time{}

	for _, line := range strings.Split(strings.TrimSpace(string(output)), "\n") {
		fields := strings.Fields(line)
		if len(fields) != 2 {
			continue
		}

		seconds, err := strconv.ParseInt(fields[1], 10, 64)
		if err != nil || seconds == 0 {
			// Zero means "never", which is exactly the case worth relaying.
			continue
		}

		handshakes[fields[0]] = time.Unix(seconds, 0)
	}

	return handshakes, nil
}

// HandshakeStale reports whether a peer's last handshake is old enough to treat
// the direct path as not working.
//
// WireGuard rekeys about every two minutes on an active tunnel and retries a
// failed handshake every few seconds, so silence well past that means the
// endpoint is not reachable rather than merely quiet.
func HandshakeStale(last time.Time, now time.Time, threshold time.Duration) bool {
	return last.IsZero() || now.Sub(last) > threshold
}
