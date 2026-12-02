package agent

import (
	"crypto/ed25519"
	"crypto/sha256"
	"encoding/hex"
	"encoding/json"
	"errors"
	"fmt"
	"io/fs"
	"os"
	"path/filepath"

	"github.com/omotolaawokunle/helix-deploy/apps/agent/internal/diskfile"
)

const (
	identityFile = "identity.json"
	// The key of an enrolment that may not have finished. Sending the same key again is
	// what makes it safe to repeat one whose answer was lost.
	pendingFile = "enrolment.json"
)

// ErrNotEnrolled means that this server has no identity yet.
var ErrNotEnrolled = errors.New("this server is not enrolled; use the install command from the panel")

// identity is who the agent is, and for which panel. It has the private key.
type identity struct {
	PanelURL   string `json:"panel_url"`
	ConnectURL string `json:"connect_url"`
	AgentID    string `json:"agent_id"`
	pending
}

type pending struct {
	Seed      []byte `json:"private_key"` // What the key is made from.
	TokenHash string `json:"token_hash"`  // Of the token it is or was enrolled with.
}

func (p pending) key() (ed25519.PrivateKey, error) {
	if len(p.Seed) != ed25519.SeedSize {
		return nil, errors.New("the private key is not valid")
	}
	return ed25519.NewKeyFromSeed(p.Seed), nil
}

func loadIdentity(dir string) (identity, error) {
	var id identity
	err := readJSON(filepath.Join(dir, identityFile), &id)
	if errors.Is(err, fs.ErrNotExist) {
		return identity{}, ErrNotEnrolled
	}
	if err != nil {
		return identity{}, fmt.Errorf("read identity: %w", err)
	}
	return id, nil
}

func (id identity) save(dir string) error {
	if err := writeJSON(filepath.Join(dir, identityFile), id); err != nil {
		return fmt.Errorf("save identity: %w", err)
	}
	return nil
}

// loadPending returns the key of an earlier attempt with the same token, or a new one that
// is on disk by the time this returns.
func loadPending(dir, token string) (pending, error) {
	path := filepath.Join(dir, pendingFile)
	var p pending
	// A file that cannot be read is from an attempt that never got to send its key.
	if err := readJSON(path, &p); err == nil && p.TokenHash == hash(token) && len(p.Seed) == ed25519.SeedSize {
		return p, nil
	}

	_, key, err := ed25519.GenerateKey(nil)
	if err != nil {
		return pending{}, fmt.Errorf("create key: %w", err)
	}
	p = pending{Seed: key.Seed(), TokenHash: hash(token)}
	if err := writeJSON(path, p); err != nil {
		return pending{}, fmt.Errorf("save key: %w", err)
	}
	return p, nil
}

func hash(token string) string {
	sum := sha256.Sum256([]byte(token))
	return hex.EncodeToString(sum[:])
}

func readJSON(path string, v any) error {
	data, err := os.ReadFile(path)
	if err != nil {
		return err
	}
	return json.Unmarshal(data, v)
}

func writeJSON(path string, v any) error {
	data, err := json.Marshal(v)
	if err != nil {
		return err
	}
	return diskfile.Replace(path, data)
}
