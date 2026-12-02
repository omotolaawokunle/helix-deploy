package gateway

import (
	"context"
	"crypto/ed25519"
	"crypto/rand"
	"errors"
	"fmt"
	"net"
	"net/http"
	"time"

	"github.com/coder/websocket"

	"github.com/omotolaawokunle/helix-deploy/apps/agent/internal/protocol"
)

const maxHello = 4 * 1024 // Nobody has proved anything yet, so do not read much.

// AgentHandler serves agents. It is the only part that may be reachable from outside.
func (g *Gateway) AgentHandler() http.Handler {
	mux := http.NewServeMux()
	mux.HandleFunc("GET /agent/v1/connect", g.serveAgent)
	return mux
}

func (g *Gateway) serveAgent(w http.ResponseWriter, r *http.Request) {
	s := newSession(g)
	defer s.end()

	conn, err := websocket.Accept(w, r, &websocket.AcceptOptions{
		OnPongReceived: func(context.Context, []byte) { s.received() },
	})
	if err != nil {
		return // Accept has answered.
	}
	defer conn.CloseNow()
	s.conn = conn

	log := g.log.With("remote_ip", remoteIP(r))
	disconnects := g.disconnectCount()
	if err := g.greet(r, s); err != nil {
		log.Warn("agent refused", "agent", s.agentID, "error", err)
		var refusal *refusal
		if errors.As(err, &refusal) {
			_ = conn.Close(refusal.code, refusal.reason)
		}
		return
	}

	previous, ok := g.register(s, disconnects)
	if !ok {
		_ = conn.Close(websocket.StatusTryAgainLater, "try again")
		return
	}
	defer g.unregister(s)
	if previous != nil {
		log.Warn("agent connected again, closing its earlier connection", "agent", s.agentID)
		// Closing waits for the other side, which is probably gone.
		go previous.close(protocol.CloseReplaced, "replaced by another connection", reasonDisconnected)
	}

	log.Info("agent connected", "agent", s.agentID, "version", s.version, "session", s.id)
	err = s.run()
	log.Info("agent disconnected", "agent", s.agentID, "session", s.id, "reason", err)
}

// refusal is an error that the agent is told about with a close code.
type refusal struct {
	code   websocket.StatusCode
	reason string // Sent to whoever connected, so it must not reveal anything.
	err    error  // For the log.
}

func (r *refusal) Error() string { return r.err.Error() }
func (r *refusal) Unwrap() error { return r.err }

// greet finds out who is connecting, and fills in s.
func (g *Gateway) greet(r *http.Request, s *session) error {
	ctx, cancel := context.WithTimeout(r.Context(), g.handshake)
	defer cancel()

	nonce := protocol.NewNonce()
	if err := s.write(ctx, &protocol.Challenge{Protocols: []int{protocol.Version}, Nonce: nonce}); err != nil {
		return err
	}

	s.conn.SetReadLimit(maxHello)
	m, err := s.read(ctx)
	if err != nil {
		return err
	}
	hello, ok := m.(*protocol.Hello)
	if !ok {
		return &refusal{protocol.CloseMalformed, "expected hello", fmt.Errorf("got %s instead of hello", protocol.Type(m))}
	}
	if hello.Protocol != protocol.Version {
		return &refusal{protocol.CloseNoVersion, "unsupported version", fmt.Errorf("version %d is not supported", hello.Protocol)}
	}

	// The same answer for every reason, so that it does not show which agents exist.
	unauthorized := func(err error) error {
		return &refusal{protocol.CloseUnauthorized, "unauthorized", err}
	}
	if !protocol.ValidID(hello.AgentID) {
		return unauthorized(errors.New("the agent ID is not valid"))
	}
	s.agentID, s.version = hello.AgentID, hello.AgentVersion

	key, err := g.authorize(ctx, AgentInfo{ID: s.agentID, Version: s.version, RemoteIP: remoteIP(r)})
	if errors.Is(err, ErrUnknownAgent) {
		return unauthorized(err)
	}
	if err != nil {
		return &refusal{websocket.StatusTryAgainLater, "try again", err}
	}
	if !protocol.VerifyConnect(key, g.origin, s.agentID, nonce, hello.Signature) {
		return unauthorized(errors.New("the signature is wrong"))
	}

	s.id = rand.Text()
	s.connectedAt = time.Now().UTC()
	s.conn.SetReadLimit(protocol.MaxMessage)
	return s.write(ctx, &protocol.Welcome{SessionID: s.id})
}

// authorize limits how many connections can make Laravel work at the same time, because
// anyone can open one.
func (g *Gateway) authorize(ctx context.Context, agent AgentInfo) (ed25519.PublicKey, error) {
	select {
	case g.authorizing <- struct{}{}:
		defer func() { <-g.authorizing }()
	case <-ctx.Done():
		return nil, fmt.Errorf("too many agents are connecting: %w", ctx.Err())
	}
	return g.authorizer.Authorize(ctx, agent)
}

// remoteIP is for information only: a client that does not come through our proxy can
// send any X-Real-IP.
func remoteIP(r *http.Request) string {
	if ip := net.ParseIP(r.Header.Get("X-Real-IP")); ip != nil {
		return ip.String()
	}
	host, _, _ := net.SplitHostPort(r.RemoteAddr)
	return host
}
