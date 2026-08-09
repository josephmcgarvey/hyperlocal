package state

import (
	"os"
	"path/filepath"
	"strings"
	"testing"
)

func TestLoadReturnsEmptyStateWhenNoneExists(t *testing.T) {
	store, err := NewStore(t.TempDir())
	if err != nil {
		t.Fatalf("NewStore() error = %v", err)
	}

	loaded, err := store.Load()
	if err != nil {
		t.Fatalf("Load() error = %v", err)
	}

	if loaded.Enrolled() {
		t.Error("a fresh store should not report an enrolled device")
	}
}

func TestSaveThenLoadRoundTrips(t *testing.T) {
	store, err := NewStore(t.TempDir())
	if err != nil {
		t.Fatalf("NewStore() error = %v", err)
	}

	want := &State{
		ServerURL:       "https://control.example",
		DeviceID:        "01jzzz",
		Token:           "1|secret",
		PrivateKey:      "cHJpdmF0ZQ==",
		PublicKey:       "cHVibGlj",
		IPv4:            "100.100.0.1",
		AppliedRevision: 7,
	}

	if err := store.Save(want); err != nil {
		t.Fatalf("Save() error = %v", err)
	}

	got, err := store.Load()
	if err != nil {
		t.Fatalf("Load() error = %v", err)
	}

	if *got != *want {
		t.Errorf("round trip changed the state:\ngot  %+v\nwant %+v", got, want)
	}

	if !got.Enrolled() {
		t.Error("a state with a device and token should report as enrolled")
	}
}

func TestStateFileIsOwnerOnly(t *testing.T) {
	dir := t.TempDir()

	store, err := NewStore(dir)
	if err != nil {
		t.Fatalf("NewStore() error = %v", err)
	}

	if err := store.Save(&State{Token: "1|secret", PrivateKey: "private"}); err != nil {
		t.Fatalf("Save() error = %v", err)
	}

	// The file holds the private key and the bearer credential.
	info, err := os.Stat(store.Path())
	if err != nil {
		t.Fatalf("Stat() error = %v", err)
	}

	if perm := info.Mode().Perm(); perm != 0o600 {
		t.Errorf("state file mode = %v, want 0600", perm)
	}

	dirInfo, err := os.Stat(dir)
	if err != nil {
		t.Fatalf("Stat(dir) error = %v", err)
	}

	if perm := dirInfo.Mode().Perm(); perm&0o077 != 0 {
		t.Errorf("state directory mode = %v, want no group or world access", perm)
	}
}

func TestSaveLeavesNoTemporaryFilesBehind(t *testing.T) {
	dir := t.TempDir()

	store, err := NewStore(dir)
	if err != nil {
		t.Fatalf("NewStore() error = %v", err)
	}

	for range 3 {
		if err := store.Save(&State{Token: "1|secret"}); err != nil {
			t.Fatalf("Save() error = %v", err)
		}
	}

	entries, err := os.ReadDir(dir)
	if err != nil {
		t.Fatalf("ReadDir() error = %v", err)
	}

	// An atomic write goes via a temporary file; none may survive, or a
	// credential would be readable from a stray file.
	for _, entry := range entries {
		if strings.HasPrefix(entry.Name(), ".state-") {
			t.Errorf("temporary file left behind: %s", entry.Name())
		}
	}

	if len(entries) != 1 {
		t.Errorf("expected only the state file, found %d entries", len(entries))
	}
}

func TestLoadRejectsACorruptFile(t *testing.T) {
	dir := t.TempDir()

	if err := os.WriteFile(filepath.Join(dir, FileName), []byte("{not json"), 0o600); err != nil {
		t.Fatalf("WriteFile() error = %v", err)
	}

	store, err := NewStore(dir)
	if err != nil {
		t.Fatalf("NewStore() error = %v", err)
	}

	if _, err := store.Load(); err == nil {
		t.Error("expected an error for a corrupt state file, got nil")
	}
}
