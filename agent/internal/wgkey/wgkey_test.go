package wgkey

import (
	"encoding/base64"
	"testing"
)

func TestGenerateProducesDistinctClampedKeys(t *testing.T) {
	first, err := Generate()
	if err != nil {
		t.Fatalf("Generate() error = %v", err)
	}

	second, err := Generate()
	if err != nil {
		t.Fatalf("Generate() error = %v", err)
	}

	if first.Private == second.Private {
		t.Fatal("two generated private keys are identical")
	}

	for name, encoded := range map[string]string{"private": first.Private, "public": first.Public} {
		raw, err := base64.StdEncoding.DecodeString(encoded)
		if err != nil {
			t.Fatalf("%s key is not valid base64: %v", name, err)
		}

		if len(raw) != KeyLen {
			t.Fatalf("%s key is %d bytes, want %d", name, len(raw), KeyLen)
		}
	}

	// RFC 7748 clamping is what wg(8) applies before use; storing the clamped
	// form means the file and the running interface agree byte for byte.
	raw, _ := base64.StdEncoding.DecodeString(first.Private)

	if raw[0]&7 != 0 {
		t.Error("private key low bits are not cleared")
	}

	if raw[31]&128 != 0 {
		t.Error("private key high bit is not cleared")
	}

	if raw[31]&64 == 0 {
		t.Error("private key second-highest bit is not set")
	}
}

func TestPublicForIsDeterministic(t *testing.T) {
	pair, err := Generate()
	if err != nil {
		t.Fatalf("Generate() error = %v", err)
	}

	derived, err := PublicFor(pair.Private)
	if err != nil {
		t.Fatalf("PublicFor() error = %v", err)
	}

	if derived != pair.Public {
		t.Errorf("PublicFor() = %q, want %q", derived, pair.Public)
	}
}

func TestPublicForRejectsBadInput(t *testing.T) {
	for name, input := range map[string]string{
		"not base64":   "!!!not base64!!!",
		"wrong length": base64.StdEncoding.EncodeToString([]byte("too short")),
	} {
		t.Run(name, func(t *testing.T) {
			if _, err := PublicFor(input); err == nil {
				t.Error("expected an error, got nil")
			}
		})
	}
}
