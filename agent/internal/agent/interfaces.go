package agent

import (
	"net"
	"strings"
)

// virtualPrefixes are interface names that belong to container runtimes,
// hypervisors and other tunnels rather than to a real network this machine is
// attached to.
//
// Their addresses are worse than useless as endpoints. Docker hands every host
// the same default ranges — 172.17.0.0/16 upwards — so two unrelated machines
// running containers appear to share a subnet, and an agent comparing subnets
// concludes a peer is one hop away when its bridge address is reachable only
// from the host itself. That is not hypothetical: a Windows laptop with Docker
// picked a Linux peer's 172.18.0.1 and sent handshakes into a void.
//
// Matching on name is a heuristic. It is the pragmatic one available: the
// kernel does not label an interface "virtual", and the alternative — probing
// every candidate — is a larger change than the problem warrants on its own.
var virtualPrefixes = []string{
	"docker", "br-", "veth", "virbr", "vmnet", "vboxnet", "vnet",
	"tailscale", "zt", "tun", "tap", "wg", "utun", "gpd", "ham",
	"vethernet", "isatap", "teredo", "hyper-v", "wsl", "vmware", "npcap",
}

// isVirtualInterface reports whether an interface looks like a bridge, a
// container network or another tunnel.
func isVirtualInterface(name string) bool {
	lowered := strings.ToLower(name)

	for _, prefix := range virtualPrefixes {
		if strings.HasPrefix(lowered, prefix) || strings.Contains(lowered, "("+prefix) {
			return true
		}
	}

	return false
}

// usableInterfaces returns the interfaces whose addresses are worth telling
// other machines about: up, not loopback, not the tunnel being configured, and
// not obviously virtual.
func usableInterfaces(tunnel string) []net.Interface {
	all, err := net.Interfaces()
	if err != nil {
		return nil
	}

	usable := make([]net.Interface, 0, len(all))

	for _, iface := range all {
		if iface.Flags&net.FlagUp == 0 || iface.Flags&net.FlagLoopback != 0 {
			continue
		}

		if iface.Name == tunnel || isVirtualInterface(iface.Name) {
			continue
		}

		usable = append(usable, iface)
	}

	return usable
}
