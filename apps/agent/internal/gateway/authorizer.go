package gateway

import (
	"bytes"
	"context"
	"crypto/ed25519"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net/http"
	"strings"
	"time"
)

// ErrUnknownAgent means that an agent does not exist or was revoked.
var ErrUnknownAgent = errors.New("unknown agent")

// Authorizer decides which agents may connect.
type Authorizer interface {
	// Authorize returns the key of an agent, or ErrUnknownAgent. The agent has not proved
	// yet that it has the key.
	Authorize(ctx context.Context, agent AgentInfo) (ed25519.PublicKey, error)
}

// AgentInfo is what an agent that wants to connect says about itself.
type AgentInfo struct {
	ID       string `json:"-"`
	Version  string `json:"agent_version"`
	RemoteIP string `json:"remote_ip"`
}

// Laravel asks the panel's API.
type Laravel struct {
	url    string
	secret string
	client *http.Client
}

// NewLaravel returns an Authorizer for the API at url, for example http://api:8000.
func NewLaravel(url, secret string) *Laravel {
	return &Laravel{
		url:    strings.TrimRight(url, "/"),
		secret: secret,
		client: &http.Client{
			Timeout: 5 * time.Second,
			// The secret is only for this address.
			CheckRedirect: func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse },
		},
	}
}

// Authorize implements Authorizer.
func (l *Laravel) Authorize(ctx context.Context, agent AgentInfo) (ed25519.PublicKey, error) {
	body, err := json.Marshal(agent)
	if err != nil {
		return nil, fmt.Errorf("authorize agent: %w", err)
	}
	// The ID was checked, so it cannot change the path.
	url := l.url + "/api/internal/agents/" + agent.ID + "/authorize"
	req, err := http.NewRequestWithContext(ctx, http.MethodPost, url, bytes.NewReader(body))
	if err != nil {
		return nil, fmt.Errorf("authorize agent: %w", err)
	}
	req.Header.Set("Authorization", "Bearer "+l.secret)
	req.Header.Set("Content-Type", "application/json")
	req.Header.Set("Accept", "application/json")

	resp, err := l.client.Do(req)
	if err != nil {
		return nil, fmt.Errorf("authorize agent: %w", err)
	}
	defer resp.Body.Close()

	switch resp.StatusCode {
	case http.StatusOK:
	case http.StatusNotFound:
		return nil, ErrUnknownAgent
	default:
		return nil, fmt.Errorf("authorize agent: the API answered %s", resp.Status)
	}

	var answer struct {
		PublicKey []byte `json:"public_key"`
	}
	if err := json.NewDecoder(io.LimitReader(resp.Body, 64*1024)).Decode(&answer); err != nil {
		return nil, fmt.Errorf("authorize agent: %w", err)
	}
	if len(answer.PublicKey) != ed25519.PublicKeySize {
		return nil, errors.New("authorize agent: the API sent a key that is not valid")
	}
	return answer.PublicKey, nil
}
