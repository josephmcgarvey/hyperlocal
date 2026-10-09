// Package state persists what the agent must remember between runs.
//
// The file holds the device's WireGuard private key and its bearer credential,
// so it is written with owner-only permissions and never logged.
package state

import (
	"encoding/json"
	"errors"
	"fmt"
	"os"
	"path/filepath"
	"runtime"
	"slices"
	"time"
)

// FileName is the state file's name inside the state directory.
const FileName = "state.json"

// PathDecisions is how the agent last decided to reach each peer.
//
// These have to outlive the process. Giving up on a direct endpoint takes two
// polls — one to let the endpoint prove itself, a second to notice nothing came
// back — so an agent that forgets them on exit never reaches the second poll.
// A one-shot `sync` would then leave every peer on a direct endpoint, including
// ones already proven dead, and applying that would undo the relayed endpoints
// the long-running service had installed.
type PathDecisions struct {
	// Relayed is the public keys currently reached through the relay.
	Relayed []string `json:"relayed,omitempty"`

	// DirectTried is the public keys whose direct endpoint has already had a
	// poll in which to prove itself.
	DirectTried []string `json:"direct_tried,omitempty"`

	// ProbedAt is when direct paths were last given a fresh try.
	ProbedAt time.Time `json:"probed_at,omitempty"`
}

// Equal reports whether two sets of decisions match, so a poll that changed
// nothing does not rewrite the state file.
func (p PathDecisions) Equal(other PathDecisions) bool {
	return slices.Equal(p.Relayed, other.Relayed) &&
		slices.Equal(p.DirectTried, other.DirectTried) &&
		p.ProbedAt.Equal(other.ProbedAt)
}

// State is the agent's persistent identity.
type State struct {
	ServerURL  string `json:"server_url"`
	DeviceID   string `json:"device_id"`
	Token      string `json:"token"`
	PrivateKey string `json:"private_key"`
	PublicKey  string `json:"public_key"`
	IPv4       string `json:"ipv4,omitempty"`
	IPv6       string `json:"ipv6,omitempty"`

	// AppliedRevision is the last peer map successfully applied, so a restart
	// does not reapply configuration that is already in place.
	AppliedRevision int64 `json:"applied_revision,omitempty"`

	// Paths is how the agent last decided to reach each peer.
	Paths PathDecisions `json:"paths,omitempty"`
}

// Enrolled reports whether the agent holds a usable credential.
func (s *State) Enrolled() bool {
	return s.DeviceID != "" && s.Token != ""
}

// Store reads and writes the state file.
type Store struct {
	dir string
}

// NewStore uses the given directory, creating it owner-only if absent.
//
// The mode is applied even when the directory already exists: MkdirAll leaves
// an existing directory's permissions alone, so without this an agent pointed
// at a pre-created world-readable path would quietly keep its private key
// there.
func NewStore(dir string) (*Store, error) {
	if err := os.MkdirAll(dir, 0o700); err != nil {
		return nil, fmt.Errorf("creating state directory %s: %w", dir, err)
	}

	if err := os.Chmod(dir, 0o700); err != nil {
		return nil, fmt.Errorf("securing state directory %s: %w", dir, err)
	}

	return &Store{dir: dir}, nil
}

// Path is the location of the state file.
func (s *Store) Path() string {
	return filepath.Join(s.dir, FileName)
}

// Load reads the state, returning an empty State when none exists yet.
func (s *Store) Load() (*State, error) {
	raw, err := os.ReadFile(s.Path())

	if errors.Is(err, os.ErrNotExist) {
		return &State{}, nil
	}

	if err != nil {
		return nil, fmt.Errorf("reading state: %w", err)
	}

	var loaded State

	if err := json.Unmarshal(raw, &loaded); err != nil {
		return nil, fmt.Errorf("parsing state file %s: %w", s.Path(), err)
	}

	return &loaded, nil
}

// Save writes the state atomically, so an interrupted write cannot leave the
// agent holding a half-written credential it can never use.
func (s *Store) Save(state *State) error {
	encoded, err := json.MarshalIndent(state, "", "  ")
	if err != nil {
		return fmt.Errorf("encoding state: %w", err)
	}

	temp, err := os.CreateTemp(s.dir, ".state-*.json")
	if err != nil {
		return fmt.Errorf("creating temporary state file: %w", err)
	}

	tempPath := temp.Name()

	defer func() {
		temp.Close()
		os.Remove(tempPath)
	}()

	if err := temp.Chmod(0o600); err != nil {
		return fmt.Errorf("securing state file: %w", err)
	}

	if _, err := temp.Write(encoded); err != nil {
		return fmt.Errorf("writing state: %w", err)
	}

	if err := temp.Sync(); err != nil {
		return fmt.Errorf("flushing state: %w", err)
	}

	if err := temp.Close(); err != nil {
		return fmt.Errorf("closing state: %w", err)
	}

	if err := os.Rename(tempPath, s.Path()); err != nil {
		return fmt.Errorf("replacing state file: %w", err)
	}

	return nil
}

// Delete removes the state file, forgetting this machine's identity.
//
// A file that is already gone counts as success: the caller wants no identity
// on this machine, and there is none. Only the directory's other contents are
// left alone, so a state directory shared with anything else survives.
func (s *Store) Delete() error {
	if err := os.Remove(s.Path()); err != nil && !errors.Is(err, os.ErrNotExist) {
		return fmt.Errorf("removing state file: %w", err)
	}

	return nil
}

// DefaultDir is where state lives unless overridden.
//
// A system service runs privileged and uses a machine-wide location; a
// developer running the agent by hand gets a path under their own profile
// instead of a permission error.
func DefaultDir() string {
	if runtime.GOOS == "windows" {
		// Geteuid is meaningless on Windows, so the service and interactive
		// cases share ProgramData, which is where a machine-wide service is
		// expected to keep its state.
		if data := os.Getenv("ProgramData"); data != "" {
			return filepath.Join(data, "hyperlocal-agent")
		}

		return filepath.Join("C:\\", "ProgramData", "hyperlocal-agent")
	}

	if os.Geteuid() == 0 {
		return "/var/lib/hyperlocal-agent"
	}

	if dir := os.Getenv("XDG_STATE_HOME"); dir != "" {
		return filepath.Join(dir, "hyperlocal-agent")
	}

	home, err := os.UserHomeDir()
	if err != nil {
		return ".hyperlocal-agent"
	}

	return filepath.Join(home, ".local", "state", "hyperlocal-agent")
}
