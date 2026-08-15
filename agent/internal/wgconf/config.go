// Package wgconf renders and applies WireGuard configuration.
package wgconf

import (
	"fmt"
	"net"
	"sort"
	"strconv"
	"strings"

	"github.com/josephmcgarvey/hyperlocal-control/agent/internal/api"
)

// DefaultListenPort is the UDP port the agent listens on by default.
const DefaultListenPort = 41641

// keepaliveSeconds keeps a NAT mapping open so a peer behind NAT stays
// reachable without having to initiate every conversation itself.
const keepaliveSeconds = 25

// Config is the interface configuration to apply.
type Config struct {
	PrivateKey string
	ListenPort int
	Peers      []Peer
}

// Peer is one remote endpoint of the tunnel.
type Peer struct {
	PublicKey  string
	AllowedIPs []string
	Endpoint   string
}

// FromPeerMap builds a configuration from a compiled peer map.
//
// The rendered output is deterministic: peers are ordered by public key so an
// unchanged map produces byte-identical configuration and the agent can tell a
// real change from a reordering.
//
// relayEndpoints supplies a loopback address for peers that have no direct
// path, keyed by public key. WireGuard is told nothing about the relay — it
// simply sees a local endpoint and talks to it.
func FromPeerMap(m *api.PeerMap, privateKey string, listenPort int, relayEndpoints map[string]string) Config {
	peers := make([]Peer, 0, len(m.Peers))

	for _, peer := range m.Peers {
		if peer.PublicKey == "" || len(peer.AllowedIPs) == 0 {
			continue
		}

		// A relay endpoint wins over the advertised one. By the time a peer is
		// in this map the agent has already established that its direct
		// address produces no handshake, so preferring the direct endpoint
		// here would just reinstate the path that does not work.
		endpoint := relayEndpoints[peer.PublicKey]

		if endpoint == "" {
			endpoint = bestEndpoint(peer.Endpoints)
		}

		peers = append(peers, Peer{
			PublicKey:  peer.PublicKey,
			AllowedIPs: peer.AllowedIPs,
			Endpoint:   endpoint,
		})
	}

	sort.Slice(peers, func(i, j int) bool {
		return peers[i].PublicKey < peers[j].PublicKey
	})

	return Config{
		PrivateKey: privateKey,
		ListenPort: listenPort,
		Peers:      peers,
	}
}

// bestEndpoint picks the highest-priority reachable address.
//
// An empty result is fine: WireGuard will learn the peer's address from the
// first packet it receives, so a peer with no known endpoint can still connect
// as long as one side can initiate.
func bestEndpoint(endpoints []api.Endpoint) string {
	best := ""
	bestPriority := -1

	for _, endpoint := range endpoints {
		if endpoint.Address == "" || endpoint.Port == 0 {
			continue
		}

		if endpoint.Priority <= bestPriority {
			continue
		}

		bestPriority = endpoint.Priority
		best = joinHostPort(endpoint.Address, endpoint.Port)
	}

	return best
}

func joinHostPort(address string, port int) string {
	return net.JoinHostPort(address, strconv.Itoa(port))
}

// Render produces a wg(8) configuration in the stripped form `wg setconf` and
// `wg syncconf` accept — interface addressing is applied separately with ip(8),
// and wg itself rejects the Address and DNS keys that wg-quick understands.
func (c Config) Render() string {
	var out strings.Builder

	out.WriteString("[Interface]\n")
	fmt.Fprintf(&out, "PrivateKey = %s\n", c.PrivateKey)

	if c.ListenPort > 0 {
		fmt.Fprintf(&out, "ListenPort = %d\n", c.ListenPort)
	}

	for _, peer := range c.Peers {
		out.WriteString("\n[Peer]\n")
		fmt.Fprintf(&out, "PublicKey = %s\n", peer.PublicKey)
		fmt.Fprintf(&out, "AllowedIPs = %s\n", strings.Join(peer.AllowedIPs, ", "))

		if peer.Endpoint != "" {
			fmt.Fprintf(&out, "Endpoint = %s\n", peer.Endpoint)
			fmt.Fprintf(&out, "PersistentKeepalive = %d\n", keepaliveSeconds)
		}
	}

	return out.String()
}

// Redacted renders the configuration with the private key removed, for logging.
func (c Config) Redacted() string {
	redacted := c
	redacted.PrivateKey = "[redacted]"

	return redacted.Render()
}
