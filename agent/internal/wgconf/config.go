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
//
// Not 41641, which is Tailscale's default, and not 51820, which is
// WireGuard's own. Anyone reaching for a self-hosted private network is
// unusually likely to have one or both already running, and a collision does
// not announce itself: the other process receives the handshakes, cannot make
// sense of them, and drops them. The tunnel then looks configured and passes
// no traffic. 51827 sits beside the WireGuard convention, so it still reads as
// WireGuard traffic in a firewall log, without being a port anything else
// claims by default.
const DefaultListenPort = 51827

// keepaliveSeconds keeps a NAT mapping open so a peer behind NAT stays
// reachable without having to initiate every conversation itself.
const keepaliveSeconds = 25

// Config is the interface configuration to apply.
// DefaultMTU is the tunnel's maximum packet size, in bytes.
//
// Nothing was setting an MTU at all, so the tunnel took the platform default
// of 1420 — which is right for WireGuard carried directly over Ethernet and
// wrong the moment the relay is involved:
//
//	payload                      1420
//	+ WireGuard header and tag    +32 → 1452
//	+ relay envelope              +33 → 1485
//	+ UDP                          +8 → 1493
//	+ IPv4                        +20 → 1513   over a 1500-byte path
//
// A full-size relayed packet does not fit, and the ICMP that would normally
// teach the sender that goes to the agent's relay socket rather than to
// WireGuard, so path MTU discovery never hears about it. Small packets cross
// and large ones vanish, which is the worst way for a network to fail.
//
// 1280 is the minimum any IPv6 path must carry, so it needs no assumptions
// about the route: it survives the relay, an IPv6 outer header, and a PPPoE
// hop that offers only 1492. The relay-safe ceiling is 1407, but choosing it
// would trade a guarantee for 9% more payload, and a tunnel that works
// everywhere is worth more than one that is slightly faster where it works.
// It is also the value Tailscale settled on, for the same reasons.
const DefaultMTU = 1280

type Config struct {
	PrivateKey string
	ListenPort int
	Peers      []Peer

	// MTU is the interface's packet size. Zero leaves it to the platform.
	//
	// Render deliberately does not emit it: `wg setconf` and `wg syncconf`
	// accept only keys, ports and peers, and would reject an MTU line. Linux
	// and macOS set it with a command, and only the Windows tunnel service —
	// which reads a wg-quick-style file — takes it from the configuration.
	MTU int
}

// Peer is one remote endpoint of the tunnel.
type Peer struct {
	PublicKey  string
	AllowedIPs []string
	Endpoint   string

	// Via records why Endpoint was chosen: "relay", "same-subnet", or
	// "priority". Diagnostic only — Render ignores it, so it cannot affect the
	// byte-identical output an unchanged map is required to produce.
	Via string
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
//
// localNets are the subnets this machine is directly attached to; see
// bestEndpoint for why they outrank a higher-priority public address.
func FromPeerMap(m *api.PeerMap, privateKey string, listenPort int, relayEndpoints map[string]string, localNets []*net.IPNet) Config {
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
		via := "relay"

		if endpoint == "" {
			var sameSubnet bool

			endpoint, sameSubnet = bestEndpoint(peer.Endpoints, localNets)

			via = "priority"
			if sameSubnet {
				via = "same-subnet"
			}
		}

		peers = append(peers, Peer{
			PublicKey:  peer.PublicKey,
			AllowedIPs: peer.AllowedIPs,
			Endpoint:   endpoint,
			Via:        via,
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
// bestEndpoint chooses the address most likely to produce a handshake, and
// reports whether that address is on one of our own subnets.
//
// Priority alone is not enough. The control plane records the address it
// observed a heartbeat arriving from at priority 10, above the LAN addresses a
// device reports about itself at priority 0. That ordering is right when two
// peers sit behind different NATs, where only the public address can work.
//
// It is wrong when the peer is on the same LAN. Sending to the public address
// from inside the network needs the router to hairpin traffic back in, which
// many consumer routers will not do — so the tunnel fails at home while working
// from everywhere else, with no error, because WireGuard answers nothing it
// cannot authenticate. An endpoint inside one of our own subnets therefore wins
// outright, and priority only breaks ties within a tier.
func bestEndpoint(endpoints []api.Endpoint, localNets []*net.IPNet) (endpoint string, sameSubnet bool) {
	bestPriority := -1

	for _, candidate := range endpoints {
		if candidate.Address == "" || candidate.Port == 0 {
			continue
		}

		local := onLocalSubnet(candidate.Address, localNets)

		if endpoint != "" {
			// A same-subnet address already chosen is never given up.
			if sameSubnet && !local {
				continue
			}

			// Within a tier, priority decides.
			if sameSubnet == local && candidate.Priority <= bestPriority {
				continue
			}
		}

		endpoint = joinHostPort(candidate.Address, candidate.Port)
		bestPriority = candidate.Priority
		sameSubnet = local
	}

	return endpoint, sameSubnet
}

// onLocalSubnet reports whether an address sits on a network this machine is
// directly attached to.
func onLocalSubnet(address string, localNets []*net.IPNet) bool {
	ip := net.ParseIP(address)
	if ip == nil {
		return false
	}

	for _, network := range localNets {
		if network != nil && network.Contains(ip) {
			return true
		}
	}

	return false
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
