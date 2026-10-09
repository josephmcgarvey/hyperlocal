// Package relayclient carries WireGuard traffic over a relay when a direct
// path is unavailable.
//
// WireGuard has no idea a relay is involved. For each relayed peer the client
// opens a loopback UDP socket and the peer's Endpoint is set to that socket, so
// WireGuard simply talks to what it believes is a local address. The client
// wraps what it receives and forwards it through the relay, and unwraps what
// comes back.
//
// Because WireGuard adopts whatever address it last received a valid packet
// from, a direct path that later starts working is picked up automatically —
// the relay stops being used without anything having to tear it down.
package relayclient

import (
	"context"
	"encoding/base64"
	"errors"
	"fmt"
	"log/slog"
	"net"
	"sync"
	"time"

	"github.com/josephmcgarvey/hyperlocal-control/agent/internal/relayproto"
)

// keepaliveInterval refreshes the relay session, and with it the NAT mapping
// that lets the relay reach back.
const keepaliveInterval = 30 * time.Second

// reregisterInterval re-announces the session even when nothing looks wrong.
//
// The relay says so explicitly when it holds no session for us, which recovers
// in one round trip, but that signal is a UDP datagram and can be lost. This
// bounds how long a device can stay silently unreachable if it is.
const reregisterInterval = 5 * time.Minute

// reregisterFloor is the shortest gap between registrations.
//
// Every dropped frame earns a rejection, so a device that has fallen out of
// the relay's table hears about it once per packet it was already sending.
// Without a floor, that answer would become a registration storm.
const reregisterFloor = 2 * time.Second

// Config describes how to reach the relay.
type Config struct {
	// Address is the relay's host:port.
	Address string

	// Token authorises this device, and only this device, with the relay.
	//
	// It is issued by the control plane as an HMAC of this device's public key
	// under the relay's shared secret. The device never learns that secret —
	// if it did, it could mint a token for any key and hijack another device's
	// relay session, black-holing its traffic.
	Token string

	// PublicKey is this device's WireGuard public key.
	PublicKey string

	// WireGuardPort is the local port WireGuard listens on.
	WireGuardPort int
}

// Client maintains a relay session and a loopback socket per relayed peer.
type Client struct {
	config Config
	log    *slog.Logger

	relayAddr *net.UDPAddr
	selfKey   []byte

	// conn is the single socket facing the relay. Using one socket for every
	// peer means one NAT mapping to keep alive, not one per peer.
	conn *net.UDPConn

	mu    sync.RWMutex
	peers map[string]*peerProxy

	observed string

	// lastRegister is when this device last announced itself, so a burst of
	// rejections cannot turn into a burst of registrations.
	lastRegister time.Time
}

// peerProxy is the loopback socket standing in for one relayed peer.
type peerProxy struct {
	key       []byte
	conn      *net.UDPConn
	localAddr *net.UDPAddr

	// wgAddr is where WireGuard's packets came from, learned on first contact
	// so replies can be delivered back to it.
	mu     sync.Mutex
	wgAddr *net.UDPAddr
}

// New prepares a client. Call Start to open sockets.
func New(config Config, logger *slog.Logger) (*Client, error) {
	if logger == nil {
		logger = slog.Default()
	}

	if config.Address == "" {
		return nil, errors.New("a relay address is required")
	}

	selfKey, err := relayproto.ParseKey(config.PublicKey)
	if err != nil {
		return nil, fmt.Errorf("parsing this device's public key: %w", err)
	}

	relayAddr, err := net.ResolveUDPAddr("udp", config.Address)
	if err != nil {
		return nil, fmt.Errorf("resolving relay address %s: %w", config.Address, err)
	}

	return &Client{
		config:    config,
		log:       logger,
		relayAddr: relayAddr,
		selfKey:   selfKey,
		peers:     map[string]*peerProxy{},
	}, nil
}

// Start opens the relay socket, registers, and begins forwarding.
func (c *Client) Start(ctx context.Context) error {
	conn, err := net.ListenUDP("udp", &net.UDPAddr{})
	if err != nil {
		return fmt.Errorf("opening relay socket: %w", err)
	}

	c.conn = conn

	if err := c.register(); err != nil {
		conn.Close()

		return err
	}

	go c.readRelay(ctx)
	go c.keepalive(ctx)

	return nil
}

// Observed is the public address the relay reported for this device.
//
// It is a STUN answer measured on the socket that carries relayed traffic, and
// is worth reporting to the control plane as a candidate endpoint.
func (c *Client) Observed() string {
	c.mu.RLock()
	defer c.mu.RUnlock()

	return c.observed
}

// EndpointFor returns the loopback address to configure as a peer's Endpoint,
// opening a proxy socket for it if this is the first time it is seen.
func (c *Client) EndpointFor(publicKey string) (string, error) {
	c.mu.Lock()
	defer c.mu.Unlock()

	if existing, ok := c.peers[publicKey]; ok {
		return existing.localAddr.String(), nil
	}

	key, err := relayproto.ParseKey(publicKey)
	if err != nil {
		return "", err
	}

	// Bound to loopback: this socket is WireGuard's private business and must
	// never be reachable from the network.
	conn, err := net.ListenUDP("udp", &net.UDPAddr{IP: net.IPv4(127, 0, 0, 1)})
	if err != nil {
		return "", fmt.Errorf("opening proxy socket for peer: %w", err)
	}

	proxy := &peerProxy{
		key:       key,
		conn:      conn,
		localAddr: conn.LocalAddr().(*net.UDPAddr),
	}

	c.peers[publicKey] = proxy

	go c.readPeer(proxy)

	c.log.Debug("relay proxy opened", "peer", publicKey, "local", proxy.localAddr.String())

	return proxy.localAddr.String(), nil
}

// Close shuts down every socket.
func (c *Client) Close() error {
	c.mu.Lock()
	defer c.mu.Unlock()

	for _, proxy := range c.peers {
		proxy.conn.Close()
	}

	c.peers = map[string]*peerProxy{}

	if c.conn != nil {
		return c.conn.Close()
	}

	return nil
}

func (c *Client) register() error {
	if err := c.sendRegister(); err != nil {
		return err
	}

	// The acknowledgement carries our observed address, so it is worth a short
	// wait; failing to get it is not fatal, since traffic still flows.
	buffer := make([]byte, 2048)
	_ = c.conn.SetReadDeadline(time.Now().Add(3 * time.Second))

	n, _, err := c.conn.ReadFromUDP(buffer)
	_ = c.conn.SetReadDeadline(time.Time{})

	if err != nil {
		c.log.Warn("relay did not acknowledge registration", "error", err)

		return nil
	}

	observed, err := relayproto.DecodeRegisterAck(buffer[:n])
	if err != nil {
		return nil
	}

	c.mu.Lock()
	c.observed = observed
	c.mu.Unlock()

	c.log.Info("relay session established", "relay", c.config.Address, "observed", observed)

	return nil
}

// sendRegister announces this device, without waiting for the answer.
//
// Only Start reads the acknowledgement inline. Once readRelay is running it
// owns the socket, and a second reader here would race it for whichever
// datagram arrived first.
func (c *Client) sendRegister() error {
	token, err := base64.StdEncoding.DecodeString(c.config.Token)
	if err != nil {
		return fmt.Errorf("decoding relay token: %w", err)
	}

	frame, err := relayproto.EncodeRegister(c.selfKey, token)
	if err != nil {
		return err
	}

	c.mu.Lock()
	c.lastRegister = time.Now()
	c.mu.Unlock()

	if _, err := c.conn.WriteToUDP(frame, c.relayAddr); err != nil {
		return fmt.Errorf("registering with relay: %w", err)
	}

	return nil
}

// reregister re-announces this device, no more often than the floor allows.
func (c *Client) reregister() {
	c.mu.RLock()
	recent := time.Since(c.lastRegister) < reregisterFloor
	c.mu.RUnlock()

	if recent {
		return
	}

	if err := c.sendRegister(); err != nil {
		c.log.Warn("could not re-register with the relay", "error", err)
	}
}

// readRelay delivers packets arriving from the relay to the right proxy socket.
func (c *Client) readRelay(ctx context.Context) {
	buffer := make([]byte, relayproto.MaxPayload+1+relayproto.KeyLen)

	for ctx.Err() == nil {
		_ = c.conn.SetReadDeadline(time.Now().Add(time.Second))

		n, _, err := c.conn.ReadFromUDP(buffer)
		if err != nil {
			var netErr net.Error

			if errors.As(err, &netErr) && netErr.Timeout() {
				continue
			}

			return
		}

		frame := buffer[:n]

		// The relay holds no session for us — it restarted, or ours expired.
		// Re-registering here is what keeps a relay restart from silently
		// breaking every relayed tunnel until the agent is restarted by hand.
		if relayproto.IsUnregistered(frame) {
			c.log.Warn("relay holds no session for this device, re-registering", "relay", c.config.Address)
			c.reregister()

			continue
		}

		// An acknowledgement for a registration readRelay sent itself.
		if frame[0] == relayproto.TypeRegisterAck {
			if observed, err := relayproto.DecodeRegisterAck(frame); err == nil {
				c.mu.Lock()
				c.observed = observed
				c.mu.Unlock()

				c.log.Info("relay session re-established", "relay", c.config.Address, "observed", observed)
			}

			continue
		}

		messageType, sender, payload, err := relayproto.DecodeAddressed(frame)
		if err != nil || messageType != relayproto.TypeDeliver {
			continue
		}

		c.deliver(relayproto.FormatKey(sender), payload)
	}
}

// deliver hands a relayed payload to WireGuard through the peer's proxy socket.
func (c *Client) deliver(senderKey string, payload []byte) {
	c.mu.RLock()
	proxy, ok := c.peers[senderKey]
	c.mu.RUnlock()

	if !ok {
		// A peer reached us before we polled the map that mentions it — the
		// usual case when the other side is approved first. Opening the proxy
		// on demand means its handshake lands now instead of being dropped
		// until our next poll.
		//
		// Safe to do unprompted: the relay only forwards for devices it has
		// authenticated, and WireGuard discards anything from a key it has not
		// been configured with.
		endpoint, err := c.EndpointFor(senderKey)
		if err != nil {
			return
		}

		c.log.Debug("opened a relay proxy for an inbound peer", "peer", senderKey, "local", endpoint)

		c.mu.RLock()
		proxy, ok = c.peers[senderKey]
		c.mu.RUnlock()

		if !ok {
			return
		}
	}

	proxy.mu.Lock()
	target := proxy.wgAddr
	proxy.mu.Unlock()

	// Until WireGuard has sent through this proxy we do not know which local
	// port to answer, so fall back to its listening port.
	if target == nil {
		target = &net.UDPAddr{IP: net.IPv4(127, 0, 0, 1), Port: c.config.WireGuardPort}
	}

	_, _ = proxy.conn.WriteToUDP(payload, target)
}

// readPeer forwards WireGuard's outbound packets for one peer into the relay.
func (c *Client) readPeer(proxy *peerProxy) {
	buffer := make([]byte, relayproto.MaxPayload)

	for {
		n, from, err := proxy.conn.ReadFromUDP(buffer)
		if err != nil {
			return
		}

		// Remember where WireGuard speaks from so replies reach it.
		proxy.mu.Lock()
		proxy.wgAddr = from
		proxy.mu.Unlock()

		frame, err := relayproto.EncodeForward(proxy.key, buffer[:n])
		if err != nil {
			continue
		}

		_, _ = c.conn.WriteToUDP(frame, c.relayAddr)
	}
}

// keepalive refreshes the relay session and the NAT mapping behind it.
func (c *Client) keepalive(ctx context.Context) {
	keepalives := time.NewTicker(keepaliveInterval)
	defer keepalives.Stop()

	registrations := time.NewTicker(reregisterInterval)
	defer registrations.Stop()

	frame, err := relayproto.EncodeKeepalive(c.selfKey)
	if err != nil {
		return
	}

	for {
		select {
		case <-ctx.Done():
			return
		case <-keepalives.C:
			if _, err := c.conn.WriteToUDP(frame, c.relayAddr); err != nil {
				c.log.Warn("relay keepalive failed", "error", err)
			}
		case <-registrations.C:
			c.reregister()
		}
	}
}
