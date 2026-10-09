// Package relayproto is the wire format between agents and the relay.
//
// The relay is a dumb pipe. Everything it forwards is already WireGuard
// encrypted, so it moves sealed envelopes it cannot open — which is what makes
// it safe to use a relay you do not fully trust.
package relayproto

import (
	"crypto/hmac"
	"crypto/sha256"
	"encoding/base64"
	"errors"
	"fmt"
)

// KeyLen is the length of a WireGuard public key in bytes.
const KeyLen = 32

// TokenLen is the length of the registration HMAC.
const TokenLen = sha256.Size

// MaxPayload bounds a forwarded packet. WireGuard's own datagrams sit well
// inside a normal MTU; anything larger is not ours.
const MaxPayload = 1500

// Message types.
const (
	TypeRegister    byte = 0x01
	TypeRegisterAck byte = 0x02
	TypeForward     byte = 0x03
	TypeDeliver     byte = 0x04
	TypeKeepalive   byte = 0x05

	// TypeUnregistered is the relay telling a device it holds no session for
	// it, so the device re-registers instead of talking to a table it has
	// fallen out of.
	TypeUnregistered byte = 0x06
)

var (
	// ErrShortFrame means the datagram was truncated or not ours.
	ErrShortFrame = errors.New("relay frame is too short")

	// ErrUnknownType means the leading byte is not a message we speak.
	ErrUnknownType = errors.New("unknown relay message type")

	// ErrBadToken means registration failed authentication.
	ErrBadToken = errors.New("invalid relay registration token")
)

// Token derives the registration credential for a public key.
//
// The relay verifies this with a shared secret issued by the control plane,
// which means it can authorise a device without ever talking to the control
// plane — keeping the relay stateless and independent of it.
func Token(sharedSecret string, publicKey []byte) []byte {
	mac := hmac.New(sha256.New, []byte(sharedSecret))
	mac.Write(publicKey)

	return mac.Sum(nil)
}

// VerifyToken reports whether a token authorises this key. The comparison is
// constant time so a wrong token leaks nothing about the right one.
func VerifyToken(sharedSecret string, publicKey, token []byte) bool {
	return hmac.Equal(Token(sharedSecret, publicKey), token)
}

// EncodeRegister builds a registration frame.
func EncodeRegister(publicKey, token []byte) ([]byte, error) {
	if len(publicKey) != KeyLen {
		return nil, fmt.Errorf("public key is %d bytes, want %d", len(publicKey), KeyLen)
	}

	if len(token) != TokenLen {
		return nil, fmt.Errorf("token is %d bytes, want %d", len(token), TokenLen)
	}

	frame := make([]byte, 0, 1+KeyLen+TokenLen)
	frame = append(frame, TypeRegister)
	frame = append(frame, publicKey...)
	frame = append(frame, token...)

	return frame, nil
}

// DecodeRegister reads a registration frame.
func DecodeRegister(frame []byte) (publicKey, token []byte, err error) {
	if len(frame) < 1+KeyLen+TokenLen {
		return nil, nil, ErrShortFrame
	}

	if frame[0] != TypeRegister {
		return nil, nil, ErrUnknownType
	}

	return frame[1 : 1+KeyLen], frame[1+KeyLen : 1+KeyLen+TokenLen], nil
}

// EncodeRegisterAck confirms a registration and reports the address the relay
// observed the device arriving from.
//
// That address is a STUN binding response in all but name, measured on the very
// socket the device uses for relayed traffic.
func EncodeRegisterAck(observed string) []byte {
	frame := make([]byte, 0, 1+len(observed))
	frame = append(frame, TypeRegisterAck)
	frame = append(frame, observed...)

	return frame
}

// DecodeRegisterAck reads the observed address from an acknowledgement.
func DecodeRegisterAck(frame []byte) (string, error) {
	if len(frame) < 1 {
		return "", ErrShortFrame
	}

	if frame[0] != TypeRegisterAck {
		return "", ErrUnknownType
	}

	return string(frame[1:]), nil
}

// EncodeForward wraps a payload for delivery to another device.
func EncodeForward(destination, payload []byte) ([]byte, error) {
	return encodeAddressed(TypeForward, destination, payload)
}

// EncodeDeliver wraps a payload being handed to its recipient.
func EncodeDeliver(source, payload []byte) ([]byte, error) {
	return encodeAddressed(TypeDeliver, source, payload)
}

func encodeAddressed(messageType byte, key, payload []byte) ([]byte, error) {
	if len(key) != KeyLen {
		return nil, fmt.Errorf("key is %d bytes, want %d", len(key), KeyLen)
	}

	if len(payload) > MaxPayload {
		return nil, fmt.Errorf("payload is %d bytes, over the %d limit", len(payload), MaxPayload)
	}

	frame := make([]byte, 0, 1+KeyLen+len(payload))
	frame = append(frame, messageType)
	frame = append(frame, key...)
	frame = append(frame, payload...)

	return frame, nil
}

// DecodeAddressed reads a forward or deliver frame, returning the key it names
// and the opaque payload.
func DecodeAddressed(frame []byte) (messageType byte, key, payload []byte, err error) {
	if len(frame) < 1+KeyLen {
		return 0, nil, nil, ErrShortFrame
	}

	messageType = frame[0]

	if messageType != TypeForward && messageType != TypeDeliver {
		return 0, nil, nil, ErrUnknownType
	}

	return messageType, frame[1 : 1+KeyLen], frame[1+KeyLen:], nil
}

// EncodeKeepalive builds a frame that refreshes a session without carrying data.
func EncodeKeepalive(publicKey []byte) ([]byte, error) {
	if len(publicKey) != KeyLen {
		return nil, fmt.Errorf("public key is %d bytes, want %d", len(publicKey), KeyLen)
	}

	frame := make([]byte, 0, 1+KeyLen)
	frame = append(frame, TypeKeepalive)
	frame = append(frame, publicKey...)

	return frame, nil
}

// EncodeUnregistered tells a device the relay is holding no session for it.
//
// One byte, carrying nothing. The device already knows which relay it asked
// and which key it asked as, and a reply smaller than the frame that prompted
// it cannot be used to amplify traffic at somebody else.
func EncodeUnregistered() []byte {
	return []byte{TypeUnregistered}
}

// IsUnregistered reports whether a frame is the relay disowning our session.
func IsUnregistered(frame []byte) bool {
	return len(frame) == 1 && frame[0] == TypeUnregistered
}

// FormatKey renders a key the way WireGuard does, for logs and lookups.
func FormatKey(key []byte) string {
	return base64.StdEncoding.EncodeToString(key)
}

// ParseKey decodes a WireGuard-style base64 key.
func ParseKey(encoded string) ([]byte, error) {
	key, err := base64.StdEncoding.DecodeString(encoded)
	if err != nil {
		return nil, fmt.Errorf("decoding key: %w", err)
	}

	if len(key) != KeyLen {
		return nil, fmt.Errorf("key is %d bytes, want %d", len(key), KeyLen)
	}

	return key, nil
}
