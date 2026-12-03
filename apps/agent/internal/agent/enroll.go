package agent

import (
	"bytes"
	"context"
	"crypto/ed25519"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net/http"
	"os"
	"path/filepath"
	"runtime"
	"strings"
	"time"

	"github.com/omotolaawokunle/helix-deploy/apps/agent/internal/protocol"
	"github.com/omotolaawokunle/helix-deploy/apps/agent/internal/version"
)

// Enrolment is what is needed to connect this server to a panel.
type Enrolment struct {
	PanelURL string
	Token    string   // From the panel. Works once.
	Users    []string // Empty to keep what is configured.
	CAFile   string   // Empty to keep what is configured.
}

// Enroll makes this server known to the panel, and saves its configuration and identity.
// It returns the configuration.
//
// If it fails, an earlier enrolment stays as it was. It can be repeated with the same
// token, whether or not the panel got the first request.
func Enroll(ctx context.Context, paths Paths, e Enrolment) (Config, error) {
	origin, err := protocol.Origin(e.PanelURL)
	if err != nil {
		return Config{}, err
	}
	if e.Token == "" || strings.ContainsFunc(e.Token, func(r rune) bool { return r <= ' ' || r > '~' }) {
		return Config{}, errors.New("the token is missing or not complete")
	}

	cfg, err := loadOrDefault(paths.Config)
	if err != nil {
		return Config{}, err
	}
	if len(e.Users) > 0 {
		cfg.Users = e.Users
	}
	if e.CAFile != "" {
		cfg.CAFile = e.CAFile
	}
	if err := cfg.check(); err != nil {
		return Config{}, err
	}

	if err := os.MkdirAll(paths.Data, 0o700); err != nil {
		return Config{}, fmt.Errorf("create data directory: %w", err)
	}
	// The panel no longer accepts the token if this is the second time.
	if id, err := loadIdentity(paths.Data); err == nil && id.PanelURL == origin && id.TokenHash == hash(e.Token) {
		return cfg, cfg.save(paths.Config)
	}

	p, err := loadPending(paths.Data, e.Token)
	if err != nil {
		return Config{}, err
	}
	key, err := p.key()
	if err != nil {
		return Config{}, err
	}
	answer, err := requestEnrolment(ctx, cfg, origin, e.Token, key)
	if err != nil {
		return Config{}, err
	}

	if err := cfg.save(paths.Config); err != nil {
		return Config{}, err
	}
	id := identity{PanelURL: origin, ConnectURL: answer.ConnectURL, AgentID: answer.AgentID, pending: p}
	if err := id.save(paths.Data); err != nil {
		return Config{}, err
	}
	// From here on the file is of no use, but does no harm either.
	_ = os.Remove(filepath.Join(paths.Data, pendingFile))
	return cfg, nil
}

type enrolmentAnswer struct {
	AgentID    string `json:"agent_id"`
	ConnectURL string `json:"connect_url"`
}

func requestEnrolment(ctx context.Context, cfg Config, origin, token string, key ed25519.PrivateKey) (enrolmentAnswer, error) {
	var none enrolmentAnswer
	hostname, _ := os.Hostname() // Only shown to the user.
	body, err := json.Marshal(struct {
		Token        string `json:"token"`
		PublicKey    []byte `json:"public_key"`
		Signature    []byte `json:"signature"`
		AgentVersion string `json:"agent_version"`
		Hostname     string `json:"hostname"`
		OS           string `json:"os"`
		Arch         string `json:"arch"`
	}{
		Token:        token,
		PublicKey:    key.Public().(ed25519.PublicKey),
		Signature:    protocol.SignEnroll(key, token),
		AgentVersion: version.Version,
		Hostname:     hostname,
		OS:           runtime.GOOS,
		Arch:         runtime.GOARCH,
	})
	if err != nil {
		return none, fmt.Errorf("enrol: %w", err)
	}

	tlsConfig, err := cfg.tls()
	if err != nil {
		return none, err
	}
	transport := http.DefaultTransport.(*http.Transport).Clone()
	transport.TLSClientConfig = tlsConfig
	defer transport.CloseIdleConnections()
	client := &http.Client{
		Transport: transport,
		Timeout:   30 * time.Second,
		// Another place is not the panel the user chose, and must not get the token.
		CheckRedirect: func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse },
	}

	req, err := http.NewRequestWithContext(ctx, http.MethodPost, origin+"/api/v1/agent/enroll", bytes.NewReader(body))
	if err != nil {
		return none, fmt.Errorf("enrol: %w", err)
	}
	req.Header.Set("Content-Type", "application/json")
	req.Header.Set("Accept", "application/json")
	req.Header.Set("User-Agent", "helix-agent/"+version.Version)

	resp, err := client.Do(req)
	if err != nil {
		return none, fmt.Errorf("cannot reach the panel, try the same command again: %w", err)
	}
	defer resp.Body.Close()

	switch resp.StatusCode {
	case http.StatusOK, http.StatusCreated:
	case http.StatusUnauthorized:
		return none, errors.New("the panel does not know this token, or it has expired; create a new one in the panel")
	case http.StatusConflict:
		return none, errors.New("this token was already used; create a new one in the panel")
	default:
		return none, fmt.Errorf("the panel answered %s; try the same command again, or create a new token", resp.Status)
	}

	var answer enrolmentAnswer
	if err := json.NewDecoder(io.LimitReader(resp.Body, 64*1024)).Decode(&answer); err != nil {
		return none, fmt.Errorf("read the panel's answer: %w", err)
	}
	if !protocol.ValidID(answer.AgentID) {
		return none, errors.New("the panel's answer has no valid agent ID")
	}
	if err := protocol.CheckConnectURL(answer.ConnectURL, origin); err != nil {
		return none, fmt.Errorf("the panel's answer is refused: %w", err)
	}
	return answer, nil
}
