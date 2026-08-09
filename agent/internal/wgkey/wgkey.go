// Package wgkey generates and encodes WireGuard X25519 key pairs.
//
// The private key is created here, on the device, and never leaves it. Only the
// public half is sent to the control plane.
package wgkey

import (
	"crypto/ecdh"
	"crypto/rand"
	"encoding/base64"
	"fmt"
)

// KeyLen is the size of a WireGuard key in bytes.
const KeyLen = 32

// Pair is an X25519 key pair in WireGuard's base64 encoding.
type Pair struct {
	Private string
	Public  string
}

// Generate creates a new key pair from the system CSPRNG.
func Generate() (Pair, error) {
	key := make([]byte, KeyLen)

	if _, err := rand.Read(key); err != nil {
		return Pair{}, fmt.Errorf("reading random bytes: %w", err)
	}

	clamp(key)

	public, err := publicFrom(key)
	if err != nil {
		return Pair{}, err
	}

	return Pair{
		Private: base64.StdEncoding.EncodeToString(key),
		Public:  public,
	}, nil
}

// PublicFor derives the public key for an existing base64 private key, so a
// re-enrolling agent can reuse the key it already holds.
func PublicFor(privateBase64 string) (string, error) {
	key, err := base64.StdEncoding.DecodeString(privateBase64)
	if err != nil {
		return "", fmt.Errorf("decoding private key: %w", err)
	}

	if len(key) != KeyLen {
		return "", fmt.Errorf("private key is %d bytes, want %d", len(key), KeyLen)
	}

	clamp(key)

	return publicFrom(key)
}

func publicFrom(key []byte) (string, error) {
	private, err := ecdh.X25519().NewPrivateKey(key)
	if err != nil {
		return "", fmt.Errorf("deriving public key: %w", err)
	}

	return base64.StdEncoding.EncodeToString(private.PublicKey().Bytes()), nil
}

// clamp applies the RFC 7748 bit fixing that WireGuard expects, so the stored
// private key is byte-identical to what wg(8) would use.
func clamp(key []byte) {
	key[0] &= 248
	key[31] &= 127
	key[31] |= 64
}
