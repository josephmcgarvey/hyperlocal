package agent

import "testing"

func TestVirtualInterfacesAreRecognised(t *testing.T) {
	virtual := []string{
		"docker0", "br-1a2b3c", "veth9f2a", "virbr0", "vmnet8", "vboxnet0",
		"tailscale0", "wg0", "utun3", "tun0",
		"vEthernet (WSL)", "vEthernet (Default Switch)", "vEthernet (DockerNAT)",
	}

	for _, name := range virtual {
		if !isVirtualInterface(name) {
			t.Errorf("%q should be treated as virtual", name)
		}
	}
}

func TestRealInterfacesAreKept(t *testing.T) {
	// A false positive here silently removes the only address that works, so
	// these matter more than the list above.
	real := []string{
		"eth0", "eno1", "enp0s31f6", "wlan0", "wlp2s0", "en0", "en1",
		"Ethernet", "Ethernet 2", "Wi-Fi", "Local Area Connection",
	}

	for _, name := range real {
		if isVirtualInterface(name) {
			t.Errorf("%q should be treated as a real interface", name)
		}
	}
}
