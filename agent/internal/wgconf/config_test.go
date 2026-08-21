package wgconf

import (
	"net"
	"strings"
	"testing"

	"github.com/josephmcgarvey/hyperlocal-control/agent/internal/api"
)

func peerMapWith(peers ...api.Peer) *api.PeerMap {
	m := &api.PeerMap{Revision: 1, Policy: "default-deny"}
	m.Peers = peers

	return m
}

func peer(publicKey, ipv4 string, endpoints ...api.Endpoint) api.Peer {
	p := api.Peer{
		PublicKey:  publicKey,
		AllowedIPs: []string{ipv4 + "/32"},
		Endpoints:  endpoints,
	}
	p.Addresses.IPv4 = ipv4

	return p
}

func TestRenderProducesStrippedConfig(t *testing.T) {
	cfg := FromPeerMap(
		peerMapWith(peer("AAAA", "100.100.0.2", api.Endpoint{Address: "192.168.1.5", Port: 41641, Priority: 1})),
		"PRIVATE",
		41641,
		nil,
		nil,
	)

	got := cfg.Render()

	for _, want := range []string{
		"[Interface]",
		"PrivateKey = PRIVATE",
		"ListenPort = 41641",
		"[Peer]",
		"PublicKey = AAAA",
		"AllowedIPs = 100.100.0.2/32",
		"Endpoint = 192.168.1.5:41641",
		"PersistentKeepalive = 25",
	} {
		if !strings.Contains(got, want) {
			t.Errorf("rendered config is missing %q:\n%s", want, got)
		}
	}

	// wg(8) rejects the wg-quick-only keys, so they must never be emitted.
	for _, unwanted := range []string{"Address =", "DNS ="} {
		if strings.Contains(got, unwanted) {
			t.Errorf("rendered config unexpectedly contains %q", unwanted)
		}
	}
}

func TestRenderIsDeterministicRegardlessOfPeerOrder(t *testing.T) {
	forward := FromPeerMap(peerMapWith(
		peer("BBBB", "100.100.0.3"),
		peer("AAAA", "100.100.0.2"),
	), "PRIVATE", 41641, nil, nil).Render()

	reversed := FromPeerMap(peerMapWith(
		peer("AAAA", "100.100.0.2"),
		peer("BBBB", "100.100.0.3"),
	), "PRIVATE", 41641, nil, nil).Render()

	if forward != reversed {
		t.Errorf("peer ordering changed the rendered config:\n%s\n---\n%s", forward, reversed)
	}
}

func TestBestEndpointPrefersHighestPriority(t *testing.T) {
	cfg := FromPeerMap(peerMapWith(peer("AAAA", "100.100.0.2",
		api.Endpoint{Address: "192.168.1.5", Port: 41641, Priority: 0},
		api.Endpoint{Address: "203.0.113.9", Port: 51820, Priority: 10},
	)), "PRIVATE", 41641, nil, nil)

	if got := cfg.Peers[0].Endpoint; got != "203.0.113.9:51820" {
		t.Errorf("Endpoint = %q, want the higher-priority address", got)
	}
}

func TestIPv6EndpointIsBracketed(t *testing.T) {
	cfg := FromPeerMap(peerMapWith(peer("AAAA", "100.100.0.2",
		api.Endpoint{Address: "fd7a::5", Port: 41641, Priority: 1},
	)), "PRIVATE", 41641, nil, nil)

	if got := cfg.Peers[0].Endpoint; got != "[fd7a::5]:41641" {
		t.Errorf("Endpoint = %q, want a bracketed IPv6 address", got)
	}
}

func TestPeerWithoutEndpointOmitsTheKey(t *testing.T) {
	got := FromPeerMap(peerMapWith(peer("AAAA", "100.100.0.2")), "PRIVATE", 41641, nil, nil).Render()

	if strings.Contains(got, "Endpoint =") {
		t.Errorf("config should omit Endpoint when none is known:\n%s", got)
	}
}

func TestPeersMissingKeyOrAddressAreSkipped(t *testing.T) {
	noKey := api.Peer{AllowedIPs: []string{"100.100.0.3/32"}}
	noAddresses := api.Peer{PublicKey: "BBBB"}

	cfg := FromPeerMap(peerMapWith(noKey, noAddresses, peer("AAAA", "100.100.0.2")), "PRIVATE", 41641, nil, nil)

	if len(cfg.Peers) != 1 {
		t.Fatalf("got %d peers, want only the usable one", len(cfg.Peers))
	}

	if cfg.Peers[0].PublicKey != "AAAA" {
		t.Errorf("kept the wrong peer: %q", cfg.Peers[0].PublicKey)
	}
}

func TestEmptyPeerMapRendersInterfaceOnly(t *testing.T) {
	got := FromPeerMap(peerMapWith(), "PRIVATE", 41641, nil, nil).Render()

	if strings.Contains(got, "[Peer]") {
		t.Errorf("a default-deny map must produce no peers:\n%s", got)
	}
}

func TestRedactedHidesThePrivateKey(t *testing.T) {
	got := FromPeerMap(peerMapWith(peer("AAAA", "100.100.0.2")), "SUPER-SECRET", 41641, nil, nil).Redacted()

	if strings.Contains(got, "SUPER-SECRET") {
		t.Errorf("redacted config still contains the private key:\n%s", got)
	}

	if !strings.Contains(got, "[redacted]") {
		t.Errorf("redacted config should mark the omission:\n%s", got)
	}
}

func TestRelayEndpointOverridesAnUnreachableDirectOne(t *testing.T) {
	// The peer advertises a LAN address that is well-formed and unreachable.
	// Once the agent has decided to relay this peer, the relay must win.
	cfg := FromPeerMap(
		peerMapWith(peer("AAAA", "100.100.0.2", api.Endpoint{Address: "192.168.1.5", Port: 41641, Priority: 1})),
		"PRIVATE",
		41641,
		map[string]string{"AAAA": "127.0.0.1:60833"},
		nil,
	)

	if got := cfg.Peers[0].Endpoint; got != "127.0.0.1:60833" {
		t.Errorf("Endpoint = %q, want the relay proxy to take precedence", got)
	}
}

func TestDirectEndpointIsKeptForPeersNotBeingRelayed(t *testing.T) {
	cfg := FromPeerMap(
		peerMapWith(peer("AAAA", "100.100.0.2", api.Endpoint{Address: "203.0.113.9", Port: 41641, Priority: 1})),
		"PRIVATE",
		41641,
		map[string]string{"BBBB": "127.0.0.1:60833"},
		nil,
	)

	if got := cfg.Peers[0].Endpoint; got != "203.0.113.9:41641" {
		t.Errorf("Endpoint = %q, want the direct address left alone", got)
	}
}

// mustNet parses a CIDR into the form net.Interfaces reports: the interface's
// own address with the network's mask.
func mustNet(t *testing.T, cidr string) *net.IPNet {
	t.Helper()

	ip, network, err := net.ParseCIDR(cidr)
	if err != nil {
		t.Fatalf("parsing %q: %v", cidr, err)
	}

	return &net.IPNet{IP: ip, Mask: network.Mask}
}

func TestSameSubnetEndpointBeatsAHigherPriorityPublicOne(t *testing.T) {
	// The case this exists for. The control plane records the observed public
	// address at priority 10 and the peer's own LAN address at 0, so priority
	// alone sends traffic out to the WAN and back — which the router has to
	// hairpin, and most will not. Both machines then sit on the same LAN
	// exchanging nothing.
	cfg := FromPeerMap(
		peerMapWith(peer("AAAA", "100.100.0.5",
			api.Endpoint{Address: "192.168.1.50", Port: 41641, Priority: 0},
			api.Endpoint{Address: "71.188.126.235", Port: 41641, Priority: 10},
		)),
		"PRIVATE",
		41641,
		nil,
		[]*net.IPNet{mustNet(t, "192.168.1.23/24")},
	)

	if got := cfg.Peers[0].Endpoint; got != "192.168.1.50:41641" {
		t.Errorf("Endpoint = %q, want the peer's LAN address", got)
	}

	if got := cfg.Peers[0].Via; got != "same-subnet" {
		t.Errorf("Via = %q, want same-subnet", got)
	}
}

func TestPublicEndpointIsUsedWhenThePeerIsNotLocal(t *testing.T) {
	// The ordinary remote case must be untouched: off our subnets, only the
	// observed public address can work, and priority decides as before.
	cfg := FromPeerMap(
		peerMapWith(peer("AAAA", "100.100.0.5",
			api.Endpoint{Address: "192.168.1.50", Port: 41641, Priority: 0},
			api.Endpoint{Address: "71.188.126.235", Port: 41641, Priority: 10},
		)),
		"PRIVATE",
		41641,
		nil,
		[]*net.IPNet{mustNet(t, "10.55.0.4/24")},
	)

	if got := cfg.Peers[0].Endpoint; got != "71.188.126.235:41641" {
		t.Errorf("Endpoint = %q, want the observed public address", got)
	}

	if got := cfg.Peers[0].Via; got != "priority" {
		t.Errorf("Via = %q, want priority", got)
	}
}

func TestPriorityStillDecidesBetweenTwoSameSubnetEndpoints(t *testing.T) {
	cfg := FromPeerMap(
		peerMapWith(peer("AAAA", "100.100.0.5",
			api.Endpoint{Address: "192.168.1.50", Port: 41641, Priority: 0},
			api.Endpoint{Address: "192.168.1.51", Port: 41641, Priority: 5},
		)),
		"PRIVATE",
		41641,
		nil,
		[]*net.IPNet{mustNet(t, "192.168.1.23/24")},
	)

	if got := cfg.Peers[0].Endpoint; got != "192.168.1.51:41641" {
		t.Errorf("Endpoint = %q, want the higher-priority local address", got)
	}
}

func TestRelayStillWinsOverASameSubnetEndpoint(t *testing.T) {
	// Being on the same subnet does not mean reachable — a guest VLAN with
	// client isolation looks identical. By the time a peer is relayed the agent
	// has already watched its direct path fail, so the relay must still win.
	cfg := FromPeerMap(
		peerMapWith(peer("AAAA", "100.100.0.5",
			api.Endpoint{Address: "192.168.1.50", Port: 41641, Priority: 0},
		)),
		"PRIVATE",
		41641,
		map[string]string{"AAAA": "127.0.0.1:60833"},
		[]*net.IPNet{mustNet(t, "192.168.1.23/24")},
	)

	if got := cfg.Peers[0].Endpoint; got != "127.0.0.1:60833" {
		t.Errorf("Endpoint = %q, want the relay to take precedence", got)
	}

	if got := cfg.Peers[0].Via; got != "relay" {
		t.Errorf("Via = %q, want relay", got)
	}
}

func TestVersionSixEndpointOnALocalSubnetIsPreferred(t *testing.T) {
	cfg := FromPeerMap(
		peerMapWith(peer("AAAA", "100.100.0.5",
			api.Endpoint{Address: "fd7a:115c::50", Port: 41641, Priority: 0},
			api.Endpoint{Address: "203.0.113.9", Port: 41641, Priority: 10},
		)),
		"PRIVATE",
		41641,
		nil,
		[]*net.IPNet{mustNet(t, "fd7a:115c::23/64")},
	)

	if got := cfg.Peers[0].Endpoint; got != "[fd7a:115c::50]:41641" {
		t.Errorf("Endpoint = %q, want the bracketed local IPv6 address", got)
	}
}

func TestRenderIgnoresVia(t *testing.T) {
	// Via is diagnostic. If it reached the rendered output it would break the
	// byte-identical guarantee an unchanged map depends on.
	cfg := FromPeerMap(
		peerMapWith(peer("AAAA", "100.100.0.5",
			api.Endpoint{Address: "192.168.1.50", Port: 41641, Priority: 0},
		)),
		"PRIVATE",
		41641,
		nil,
		[]*net.IPNet{mustNet(t, "192.168.1.23/24")},
	)

	if strings.Contains(cfg.Render(), "same-subnet") {
		t.Errorf("Via leaked into the rendered config:\n%s", cfg.Render())
	}
}
