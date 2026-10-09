// Package relayserver forwards packets between devices that cannot reach each
// other directly.
//
// It is deliberately ignorant: it authenticates a device, remembers where that
// device's packets arrive from, and copies WireGuard datagrams between
// registered peers. It never holds a key that could decrypt anything it carries.
package relayserver

import (
	"context"
	"errors"
	"fmt"
	"log/slog"
	"net"
	"sync"
	"sync/atomic"
	"time"

	"github.com/josephmcgarvey/hyperlocal-control/agent/internal/relayproto"
)

// SessionTTL is how long a registration survives without traffic.
//
// Long enough to ride out a quiet connection, short enough that a device which
// moved networks stops receiving packets at its old address.
const SessionTTL = 2 * time.Minute

// Session is one registered device.
type Session struct {
	PublicKey string
	Addr      *net.UDPAddr
	LastSeen  time.Time
	BytesIn   uint64
	BytesOut  uint64
}

// Stats is a point-in-time view for monitoring.
type Stats struct {
	Sessions        int    `json:"sessions"`
	PacketsRelayed  uint64 `json:"packets_relayed"`
	BytesRelayed    uint64 `json:"bytes_relayed"`
	PacketsDropped  uint64 `json:"packets_dropped"`
	StunRequests    uint64 `json:"stun_requests"`
	RegistrationsOK uint64 `json:"registrations_ok"`
	RegistrationsNo uint64 `json:"registrations_rejected"`
}

// Server is the relay.
type Server struct {
	sharedSecret string
	log          *slog.Logger

	mu       sync.RWMutex
	sessions map[string]*Session

	packetsRelayed  atomic.Uint64
	bytesRelayed    atomic.Uint64
	packetsDropped  atomic.Uint64
	stunRequests    atomic.Uint64
	registrationsOK atomic.Uint64
	registrationsNo atomic.Uint64
}

// New builds a relay authenticating with the given shared secret.
func New(sharedSecret string, logger *slog.Logger) *Server {
	if logger == nil {
		logger = slog.Default()
	}

	return &Server{
		sharedSecret: sharedSecret,
		log:          logger,
		sessions:     map[string]*Session{},
	}
}

// Serve reads and dispatches datagrams until the context is cancelled.
func (s *Server) Serve(ctx context.Context, conn *net.UDPConn) error {
	go s.expireSessions(ctx)

	buffer := make([]byte, relayproto.MaxPayload+1+relayproto.KeyLen)

	for {
		if ctx.Err() != nil {
			return nil
		}

		// A deadline keeps the read from blocking past cancellation.
		_ = conn.SetReadDeadline(time.Now().Add(time.Second))

		n, addr, err := conn.ReadFromUDP(buffer)
		if err != nil {
			var netErr net.Error

			if errors.As(err, &netErr) && netErr.Timeout() {
				continue
			}

			if ctx.Err() != nil {
				return nil
			}

			return fmt.Errorf("reading from relay socket: %w", err)
		}

		s.handle(conn, addr, buffer[:n])
	}
}

func (s *Server) handle(conn *net.UDPConn, addr *net.UDPAddr, frame []byte) {
	// STUN shares the port. The magic cookie makes the two unambiguous.
	if relayproto.IsStun(frame) {
		s.handleStun(conn, addr, frame)

		return
	}

	if len(frame) == 0 {
		return
	}

	switch frame[0] {
	case relayproto.TypeRegister:
		s.handleRegister(conn, addr, frame)

	case relayproto.TypeKeepalive:
		s.handleKeepalive(conn, addr, frame)

	case relayproto.TypeForward:
		s.handleForward(conn, addr, frame)

	default:
		s.packetsDropped.Add(1)
	}
}

func (s *Server) handleStun(conn *net.UDPConn, addr *net.UDPAddr, frame []byte) {
	s.stunRequests.Add(1)

	response, err := relayproto.BindingResponse(frame, addr)
	if err != nil {
		s.packetsDropped.Add(1)

		return
	}

	_, _ = conn.WriteToUDP(response, addr)
}

func (s *Server) handleRegister(conn *net.UDPConn, addr *net.UDPAddr, frame []byte) {
	publicKey, token, err := relayproto.DecodeRegister(frame)
	if err != nil {
		s.packetsDropped.Add(1)

		return
	}

	// Without this the relay would forward for anyone who found the port.
	if !relayproto.VerifyToken(s.sharedSecret, publicKey, token) {
		s.registrationsNo.Add(1)
		s.log.Warn("rejected relay registration", "from", addr.String())

		return
	}

	key := relayproto.FormatKey(publicKey)

	s.mu.Lock()
	existing, known := s.sessions[key]

	if known {
		existing.Addr = addr
		existing.LastSeen = time.Now()
	} else {
		s.sessions[key] = &Session{PublicKey: key, Addr: addr, LastSeen: time.Now()}
	}
	s.mu.Unlock()

	s.registrationsOK.Add(1)

	if !known {
		s.log.Info("relay session opened", "key", key, "from", addr.String())
	}

	// The acknowledgement doubles as a STUN answer: it tells the device the
	// address the relay sees, measured on the socket it actually uses.
	_, _ = conn.WriteToUDP(relayproto.EncodeRegisterAck(addr.String()), addr)
}

func (s *Server) handleKeepalive(conn *net.UDPConn, addr *net.UDPAddr, frame []byte) {
	if len(frame) < 1+relayproto.KeyLen {
		s.packetsDropped.Add(1)

		return
	}

	key := relayproto.FormatKey(frame[1 : 1+relayproto.KeyLen])

	s.mu.Lock()
	session, ok := s.sessions[key]
	refreshed := ok && session.Addr.String() == addr.String()

	// A device that changed address re-registers rather than keepalives, so
	// only refresh when the address still matches.
	if refreshed {
		session.LastSeen = time.Now()
	}
	s.mu.Unlock()

	if !refreshed {
		s.disown(conn, addr)
	}
}

// disown tells a device the relay holds no session for it.
//
// Silence here is what made a relay restart break every relayed tunnel until
// each agent was restarted by hand: a device whose session had gone kept
// sending keepalives and forward frames forever, and nothing in the protocol
// ever told it otherwise.
func (s *Server) disown(conn *net.UDPConn, addr *net.UDPAddr) {
	_, _ = conn.WriteToUDP(relayproto.EncodeUnregistered(), addr)
}

func (s *Server) handleForward(conn *net.UDPConn, addr *net.UDPAddr, frame []byte) {
	_, destination, payload, err := relayproto.DecodeAddressed(frame)
	if err != nil {
		s.packetsDropped.Add(1)

		return
	}

	sender := s.sessionAt(addr)

	// Only registered devices may use the relay as a forwarder.
	if sender == nil {
		s.packetsDropped.Add(1)
		s.disown(conn, addr)

		return
	}

	destinationKey := relayproto.FormatKey(destination)

	s.mu.RLock()
	target, ok := s.sessions[destinationKey]
	s.mu.RUnlock()

	if !ok {
		s.packetsDropped.Add(1)

		return
	}

	senderKey, err := relayproto.ParseKey(sender.PublicKey)
	if err != nil {
		s.packetsDropped.Add(1)

		return
	}

	out, err := relayproto.EncodeDeliver(senderKey, payload)
	if err != nil {
		s.packetsDropped.Add(1)

		return
	}

	if _, err := conn.WriteToUDP(out, target.Addr); err != nil {
		s.packetsDropped.Add(1)

		return
	}

	s.packetsRelayed.Add(1)
	s.bytesRelayed.Add(uint64(len(payload)))

	s.mu.Lock()
	sender.LastSeen = time.Now()
	sender.BytesOut += uint64(len(payload))
	target.BytesIn += uint64(len(payload))
	s.mu.Unlock()
}

// sessionAt finds the session registered from a given address.
func (s *Server) sessionAt(addr *net.UDPAddr) *Session {
	s.mu.RLock()
	defer s.mu.RUnlock()

	for _, session := range s.sessions {
		if session.Addr.String() == addr.String() {
			return session
		}
	}

	return nil
}

// expireSessions drops registrations that have gone quiet.
func (s *Server) expireSessions(ctx context.Context) {
	ticker := time.NewTicker(SessionTTL / 4)
	defer ticker.Stop()

	for {
		select {
		case <-ctx.Done():
			return
		case <-ticker.C:
			cutoff := time.Now().Add(-SessionTTL)

			s.mu.Lock()
			for key, session := range s.sessions {
				if session.LastSeen.Before(cutoff) {
					delete(s.sessions, key)
					s.log.Info("relay session expired", "key", key)
				}
			}
			s.mu.Unlock()
		}
	}
}

// Stats reports current activity for the control plane to display.
func (s *Server) Stats() Stats {
	s.mu.RLock()
	sessions := len(s.sessions)
	s.mu.RUnlock()

	return Stats{
		Sessions:        sessions,
		PacketsRelayed:  s.packetsRelayed.Load(),
		BytesRelayed:    s.bytesRelayed.Load(),
		PacketsDropped:  s.packetsDropped.Load(),
		StunRequests:    s.stunRequests.Load(),
		RegistrationsOK: s.registrationsOK.Load(),
		RegistrationsNo: s.registrationsNo.Load(),
	}
}

// Sessions lists the current registrations.
func (s *Server) Sessions() []Session {
	s.mu.RLock()
	defer s.mu.RUnlock()

	out := make([]Session, 0, len(s.sessions))

	for _, session := range s.sessions {
		out = append(out, *session)
	}

	return out
}
