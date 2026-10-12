// Package api is the client for the hyperlocal-control agent protocol.
//
// The wire types are declared here rather than reused from anywhere else, so a
// change to the server's internal models cannot silently change the contract.
// See docs/api-v1.md.
package api

// EnrollRequest claims an enrollment token.
type EnrollRequest struct {
	Token        string `json:"token"`
	Hostname     string `json:"hostname"`
	PublicKey    string `json:"public_key"`
	DisplayName  string `json:"display_name,omitempty"`
	OS           string `json:"os,omitempty"`
	OSVersion    string `json:"os_version,omitempty"`
	Arch         string `json:"arch,omitempty"`
	AgentVersion string `json:"agent_version,omitempty"`
	SSHUser      string `json:"ssh_user,omitempty"`
}

// EnrollResponse is returned once, and carries the only copy of the credential.
type EnrollResponse struct {
	Data struct {
		Device     Device `json:"device"`
		Credential struct {
			Token     string `json:"token"`
			ExpiresAt string `json:"expires_at"`
			Type      string `json:"type"`
		} `json:"credential"`
	} `json:"data"`
}

// Device is the control plane's view of this machine.
type Device struct {
	ID        string `json:"id"`
	Hostname  string `json:"hostname"`
	Status    string `json:"status"`
	Addresses struct {
		IPv4 string `json:"ipv4"`
		IPv6 string `json:"ipv6"`
	} `json:"addresses"`
	AgentVersion string `json:"agent_version"`
	LastSeenAt   string `json:"last_seen_at"`
}

// Endpoint is an address this device can be reached on.
type Endpoint struct {
	Address  string `json:"address"`
	Port     int    `json:"port"`
	Type     string `json:"type,omitempty"`
	Priority int    `json:"priority,omitempty"`
}

// HeartbeatResult is what the control plane says back.
type HeartbeatResult struct {
	// LatestVersion is the agent version the control plane is serving.
	LatestVersion string

	// Outdated reports whether this device is behind that version.
	//
	// Decided by the control plane, not here. Version strings come from `git
	// describe` and need normalising before they can be compared; doing that
	// in one place server-side beats three platforms each deciding for
	// themselves and disagreeing.
	Outdated bool
}

type heartbeatEnvelope struct {
	Meta struct {
		LatestAgentVersion string `json:"latest_agent_version"`
		AgentOutdated      bool   `json:"agent_outdated"`
	} `json:"meta"`
}

// HeartbeatRequest reports liveness and connectivity.
type HeartbeatRequest struct {
	ReportedAt   string     `json:"reported_at,omitempty"`
	AgentVersion string     `json:"agent_version,omitempty"`
	OSVersion    string     `json:"os_version,omitempty"`
	Endpoints    []Endpoint `json:"endpoints,omitempty"`
}

// Grant is one permitted class of traffic to or from a peer.
type Grant struct {
	Protocol string `json:"protocol"`
	Ports    []int  `json:"ports"`
}

// Peer is another device this one may exchange traffic with.
type Peer struct {
	ID        string `json:"id"`
	Hostname  string `json:"hostname"`
	PublicKey string `json:"public_key"`
	Addresses struct {
		IPv4 string `json:"ipv4"`
		IPv6 string `json:"ipv6"`
	} `json:"addresses"`
	AllowedIPs []string   `json:"allowed_ips"`
	Endpoints  []Endpoint `json:"endpoints"`
	Access     struct {
		Outbound []Grant `json:"outbound"`
		Inbound  []Grant `json:"inbound"`
	} `json:"access"`
}

// PeerMap is this device's slice of a compiled revision.
type PeerMap struct {
	Revision   int64  `json:"revision"`
	Policy     string `json:"policy"`
	CompiledAt string `json:"compiled_at"`
	Self       struct {
		ID        string `json:"id"`
		Addresses struct {
			IPv4 string `json:"ipv4"`
			IPv6 string `json:"ipv6"`
		} `json:"addresses"`
		PublicKey string `json:"public_key"`
	} `json:"self"`
	Network struct {
		ID       string `json:"id"`
		Slug     string `json:"slug"`
		IPv4CIDR string `json:"ipv4_cidr"`
		IPv6CIDR string `json:"ipv6_cidr"`
	} `json:"network"`

	// Relay is null when relaying is switched off for this network, or when
	// the control plane has no relay configured.
	Relay *Relay `json:"relay"`

	Peers []Peer `json:"peers"`
}

// Relay is how this device reaches the fallback relay.
//
// The token authorises this device only; the relay's shared secret is never
// sent to a device.
type Relay struct {
	Address string `json:"address"`
	Token   string `json:"token"`
}

type peerMapEnvelope struct {
	Data PeerMap `json:"data"`
}

// AckRequest reports whether a revision was applied.
type AckRequest struct {
	Revision int64  `json:"revision"`
	Status   string `json:"status"`
	Error    string `json:"error,omitempty"`
}

// RotateKeyRequest registers a newly generated public key.
type RotateKeyRequest struct {
	PublicKey string `json:"public_key"`
}

// TmuxSession is one persistent session an operator could attach to.
type TmuxSession struct {
	Name             string `json:"name"`
	Windows          int    `json:"windows"`
	Attached         bool   `json:"attached"`
	WorkingDirectory string `json:"working_directory,omitempty"`
	LastActivityAt   string `json:"last_activity_at,omitempty"`
}

// TmuxRequest replaces the reported session list.
type TmuxRequest struct {
	Sessions []TmuxSession `json:"sessions"`
}

// StartActivationRequest asks the control plane to begin a device-code join.
//
// It carries no credential — a machine that has not joined has none — and the
// public key is sent up front so approval can register it without a second
// exchange.
type StartActivationRequest struct {
	PublicKey    string `json:"public_key"`
	Hostname     string `json:"hostname,omitempty"`
	OS           string `json:"os,omitempty"`
	Arch         string `json:"arch,omitempty"`
	AgentVersion string `json:"agent_version,omitempty"`
	SSHUser      string `json:"ssh_user,omitempty"`
}

// StartActivationResponse splits the two codes: DeviceCode is the secret this
// agent proves itself with, UserCode is the short one a person types.
type StartActivationResponse struct {
	Data struct {
		DeviceCode      string `json:"device_code"`
		UserCode        string `json:"user_code"`
		VerificationURI string `json:"verification_uri"`
		ExpiresIn       int    `json:"expires_in"`
		Interval        int    `json:"interval"`
	} `json:"data"`
}

// PollActivationResponse reports where an activation has got to. Credential is
// populated only once, on the poll that first sees it approved.
type PollActivationResponse struct {
	Status string `json:"status"`
	Data   struct {
		Device     Device `json:"device"`
		Credential struct {
			Token     string `json:"token"`
			ExpiresAt string `json:"expires_at"`
			Type      string `json:"type"`
		} `json:"credential"`
	} `json:"data"`
}
