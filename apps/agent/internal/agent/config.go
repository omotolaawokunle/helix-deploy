package agent

import (
	"bytes"
	"crypto/tls"
	"crypto/x509"
	"encoding/json"
	"errors"
	"fmt"
	"io/fs"
	"os"
	"path/filepath"
	"slices"

	"github.com/omotolaawokunle/helix-deploy/apps/agent/internal/diskfile"
)

const defaultUser = "deploy"

// Config is what the owner of the server decides. The panel cannot change it.
type Config struct {
	// Users that commands may run as.
	Users []string `json:"users"`
	// CAFile has the certificates to trust instead of the system's, for a panel with a
	// private certificate authority.
	CAFile string `json:"ca_file,omitempty"`
}

// LoadConfig reads a configuration file.
func LoadConfig(path string) (Config, error) {
	data, err := os.ReadFile(path)
	if err != nil {
		return Config{}, fmt.Errorf("read configuration: %w", err)
	}

	var cfg Config
	decoder := json.NewDecoder(bytes.NewReader(data))
	decoder.DisallowUnknownFields() // A typing mistake must not go unnoticed.
	if err := decoder.Decode(&cfg); err != nil {
		return Config{}, fmt.Errorf("read configuration %s: %w", path, err)
	}
	if err := cfg.check(); err != nil {
		return Config{}, fmt.Errorf("configuration %s: %w", path, err)
	}
	return cfg, nil
}

// loadOrDefault is LoadConfig for a server that may not have a file yet.
func loadOrDefault(path string) (Config, error) {
	cfg, err := LoadConfig(path)
	if errors.Is(err, fs.ErrNotExist) {
		return Config{Users: []string{defaultUser}}, nil
	}
	return cfg, err
}

func (c Config) check() error {
	if len(c.Users) == 0 || slices.Contains(c.Users, "") {
		return errors.New("users must be a list of user names")
	}
	if c.CAFile != "" && !filepath.IsAbs(c.CAFile) {
		return fmt.Errorf("ca_file %q must be an absolute path", c.CAFile)
	}
	return nil
}

func (c Config) save(path string) error {
	data, err := json.MarshalIndent(c, "", "  ")
	if err != nil {
		return fmt.Errorf("save configuration: %w", err)
	}
	if err := os.MkdirAll(filepath.Dir(path), 0o755); err != nil {
		return fmt.Errorf("save configuration: %w", err)
	}
	if err := diskfile.Replace(path, append(data, '\n')); err != nil {
		return fmt.Errorf("save configuration: %w", err)
	}
	return nil
}

// tls returns nil if the system's certificate authorities are to be used.
func (c Config) tls() (*tls.Config, error) {
	if c.CAFile == "" {
		return nil, nil
	}
	data, err := os.ReadFile(c.CAFile)
	if err != nil {
		return nil, fmt.Errorf("read ca_file: %w", err)
	}
	pool := x509.NewCertPool()
	if !pool.AppendCertsFromPEM(data) {
		return nil, fmt.Errorf("ca_file %s has no certificates", c.CAFile)
	}
	return &tls.Config{RootCAs: pool}, nil
}
