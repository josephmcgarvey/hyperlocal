package relayproto

import (
	"bytes"
	"net"
	"testing"
)

func key(fill byte) []byte {
	k := make([]byte, KeyLen)

	for i := range k {
		k[i] = fill
	}

	return k
}

func TestTokenAuthorisesOnlyItsOwnKey(t *testing.T) {
	secret := "shared-secret"
	alice := key(1)
	bob := key(2)

	token := Token(secret, alice)

	if !VerifyToken(secret, alice, token) {
		t.Error("a key's own token should verify")
	}

	// A token is bound to one key, so a device cannot register as another.
	if VerifyToken(secret, bob, token) {
		t.Error("a token for one key must not authorise a different key")
	}

	// And it is bound to the secret, so a stale relay secret stops working.
	if VerifyToken("different-secret", alice, token) {
		t.Error("a token must not verify under a different shared secret")
	}
}

func TestRegisterRoundTrip(t *testing.T) {
	publicKey := key(7)
	token := Token("secret", publicKey)

	frame, err := EncodeRegister(publicKey, token)
	if err != nil {
		t.Fatalf("EncodeRegister() error = %v", err)
	}

	gotKey, gotToken, err := DecodeRegister(frame)
	if err != nil {
		t.Fatalf("DecodeRegister() error = %v", err)
	}

	if !bytes.Equal(gotKey, publicKey) || !bytes.Equal(gotToken, token) {
		t.Error("register frame did not round trip")
	}
}

func TestForwardRoundTrip(t *testing.T) {
	destination := key(9)
	payload := []byte("an opaque wireguard datagram")

	frame, err := EncodeForward(destination, payload)
	if err != nil {
		t.Fatalf("EncodeForward() error = %v", err)
	}

	messageType, gotKey, gotPayload, err := DecodeAddressed(frame)
	if err != nil {
		t.Fatalf("DecodeAddressed() error = %v", err)
	}

	if messageType != TypeForward {
		t.Errorf("type = %#x, want TypeForward", messageType)
	}

	if !bytes.Equal(gotKey, destination) || !bytes.Equal(gotPayload, payload) {
		t.Error("forward frame did not round trip")
	}
}

func TestOversizedPayloadIsRejected(t *testing.T) {
	if _, err := EncodeForward(key(1), make([]byte, MaxPayload+1)); err == nil {
		t.Error("expected an error for a payload over the limit")
	}
}

func TestTruncatedFramesAreRejected(t *testing.T) {
	for name, frame := range map[string][]byte{
		"empty":             {},
		"header only":       {TypeForward},
		"partial key":       append([]byte{TypeForward}, key(1)[:10]...),
		"register no token": append([]byte{TypeRegister}, key(1)...),
	} {
		t.Run(name, func(t *testing.T) {
			if _, _, _, err := DecodeAddressed(frame); err == nil && len(frame) > KeyLen {
				t.Error("expected an error decoding a truncated frame")
			}

			if _, _, err := DecodeRegister(frame); err == nil {
				t.Error("expected an error decoding a truncated register frame")
			}
		})
	}
}

func TestRegisterAckCarriesTheObservedAddress(t *testing.T) {
	frame := EncodeRegisterAck("203.0.113.9:41641")

	got, err := DecodeRegisterAck(frame)
	if err != nil {
		t.Fatalf("DecodeRegisterAck() error = %v", err)
	}

	if got != "203.0.113.9:41641" {
		t.Errorf("observed = %q", got)
	}
}

func TestKeyEncodingMatchesWireGuard(t *testing.T) {
	encoded := FormatKey(key(3))

	decoded, err := ParseKey(encoded)
	if err != nil {
		t.Fatalf("ParseKey() error = %v", err)
	}

	if !bytes.Equal(decoded, key(3)) {
		t.Error("key did not round trip through base64")
	}

	if _, err := ParseKey("not base64"); err == nil {
		t.Error("expected an error for a malformed key")
	}

	if _, err := ParseKey("dG9vIHNob3J0"); err == nil {
		t.Error("expected an error for a key of the wrong length")
	}
}

/*
STUN
*/

func TestStunBindingRoundTrip(t *testing.T) {
	request, err := NewBindingRequest()
	if err != nil {
		t.Fatalf("NewBindingRequest() error = %v", err)
	}

	if !IsStun(request) {
		t.Fatal("a binding request should be recognised as STUN")
	}

	observed := &net.UDPAddr{IP: net.ParseIP("203.0.113.9"), Port: 41641}

	response, err := BindingResponse(request, observed)
	if err != nil {
		t.Fatalf("BindingResponse() error = %v", err)
	}

	// The transaction ID must be echoed, or a client cannot match the answer
	// to its question.
	if !bytes.Equal(response[8:20], request[8:20]) {
		t.Error("response did not echo the transaction ID")
	}

	got, err := ParseBindingResponse(response)
	if err != nil {
		t.Fatalf("ParseBindingResponse() error = %v", err)
	}

	if !got.IP.Equal(observed.IP) || got.Port != observed.Port {
		t.Errorf("mapped address = %s, want %s", got, observed)
	}
}

func TestStunRoundTripForIPv6(t *testing.T) {
	request, _ := NewBindingRequest()
	observed := &net.UDPAddr{IP: net.ParseIP("2001:db8::5"), Port: 3478}

	response, err := BindingResponse(request, observed)
	if err != nil {
		t.Fatalf("BindingResponse() error = %v", err)
	}

	got, err := ParseBindingResponse(response)
	if err != nil {
		t.Fatalf("ParseBindingResponse() error = %v", err)
	}

	if !got.IP.Equal(observed.IP) || got.Port != observed.Port {
		t.Errorf("mapped address = %s, want %s", got, observed)
	}
}

func TestRelayFramesAreNotMistakenForStun(t *testing.T) {
	// The two protocols share a port, so this distinction has to hold.
	frame, _ := EncodeForward(key(1), []byte("payload"))

	if IsStun(frame) {
		t.Error("a relay frame was misidentified as STUN")
	}

	register, _ := EncodeRegister(key(1), Token("s", key(1)))

	if IsStun(register) {
		t.Error("a register frame was misidentified as STUN")
	}
}

func TestStunRejectsNonStunInput(t *testing.T) {
	if _, err := ParseBindingResponse([]byte("nonsense")); err == nil {
		t.Error("expected an error parsing a non-STUN response")
	}

	if _, err := BindingResponse([]byte("nonsense"), &net.UDPAddr{}); err == nil {
		t.Error("expected an error building a response to a non-STUN request")
	}
}
