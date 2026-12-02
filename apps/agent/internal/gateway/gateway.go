// Package gateway connects Laravel's workers to agents. Agents connect to it over
// WebSockets and workers use it over HTTP.
//
// It only passes messages on. The agent keeps the output of commands and the worker knows
// how far it has read, so nothing is lost when the gateway restarts. See PROTOCOL.md.
package gateway

import (
	"errors"
	"fmt"
	"log/slog"
	"sync"
	"time"

	"github.com/coder/websocket"

	"github.com/omotolaawokunle/helix-deploy/apps/agent/internal/protocol"
)

const minSecret = 32

// Config is what a gateway needs to know.
type Config struct {
	PanelURL   string // The address agents use, for example https://panel.example.com.
	Secret     string // What workers must send. At least 32 characters.
	Authorizer Authorizer
}

// limits are fields rather than constants for the tests.
type limits struct {
	handshake   time.Duration // For an agent to say who it is.
	ping        time.Duration // Between pings to agents.
	idle        time.Duration // Close after receiving nothing from an agent for this long.
	write       time.Duration // For one message to an agent, or one line to a worker.
	keepAlive   time.Duration // Between empty lines to a worker.
	queue       int           // Events waiting for one worker.
	authorizing int           // Requests to Laravel at the same time.
}

var defaultLimits = limits{
	handshake:   10 * time.Second,
	ping:        20 * time.Second,
	idle:        60 * time.Second,
	write:       30 * time.Second,
	keepAlive:   10 * time.Second,
	queue:       256,
	authorizing: 16,
}

// Gateway holds the connections of all agents.
type Gateway struct {
	origin     string
	secret     string
	authorizer Authorizer
	log        *slog.Logger
	limits

	authorizing chan struct{} // Has a value for each request to Laravel.

	mu       sync.Mutex
	sessions map[string]*session // By agent ID.
	stopping bool
	// Counts calls of Disconnect, to notice one that comes while an agent is connecting.
	disconnects uint64
}

// New checks cfg and returns a gateway.
func New(cfg Config, log *slog.Logger) (*Gateway, error) {
	return newGateway(cfg, log, defaultLimits)
}

func newGateway(cfg Config, log *slog.Logger, limits limits) (*Gateway, error) {
	origin, err := protocol.Origin(cfg.PanelURL)
	if err != nil {
		return nil, err
	}
	if len(cfg.Secret) < minSecret {
		return nil, fmt.Errorf("the gateway's secret must have at least %d characters", minSecret)
	}
	if cfg.Authorizer == nil {
		return nil, errors.New("the gateway needs an authorizer")
	}
	return &Gateway{
		origin:      origin,
		secret:      cfg.Secret,
		authorizer:  cfg.Authorizer,
		log:         log,
		limits:      limits,
		authorizing: make(chan struct{}, limits.authorizing),
		sessions:    make(map[string]*session),
	}, nil
}

// Stop ends all connections and refuses new ones.
func (g *Gateway) Stop() {
	g.mu.Lock()
	g.stopping = true
	sessions := g.sessions
	g.sessions = make(map[string]*session)
	g.mu.Unlock()

	var wg sync.WaitGroup
	for _, s := range sessions {
		wg.Go(func() { s.close(websocket.StatusGoingAway, "gateway is stopping", reasonStopping) })
	}
	wg.Wait()
}

// disconnect ends the session of an agent whose key was revoked.
func (g *Gateway) disconnect(agentID string) {
	g.mu.Lock()
	g.disconnects++
	s := g.sessions[agentID]
	delete(g.sessions, agentID)
	g.mu.Unlock()

	if s != nil {
		s.close(protocol.CloseUnauthorized, "revoked", reasonDisconnected)
	}
}

func (g *Gateway) session(agentID string) *session {
	g.mu.Lock()
	defer g.mu.Unlock()

	return g.sessions[agentID]
}

// register makes s the session of its agent and returns the one it replaces, if any.
// It fails if the gateway is stopping, or if an agent was disconnected since disconnects
// was read: the key may have been revoked after it was checked.
func (g *Gateway) register(s *session, disconnects uint64) (previous *session, ok bool) {
	g.mu.Lock()
	defer g.mu.Unlock()

	if g.stopping || g.disconnects != disconnects {
		return nil, false
	}
	previous = g.sessions[s.agentID]
	g.sessions[s.agentID] = s
	return previous, true
}

func (g *Gateway) unregister(s *session) {
	g.mu.Lock()
	defer g.mu.Unlock()

	if g.sessions[s.agentID] == s { // Not if it was replaced.
		delete(g.sessions, s.agentID)
	}
}

func (g *Gateway) disconnectCount() uint64 {
	g.mu.Lock()
	defer g.mu.Unlock()

	return g.disconnects
}
