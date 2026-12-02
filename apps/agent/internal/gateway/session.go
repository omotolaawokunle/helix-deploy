package gateway

import (
	"context"
	"errors"
	"fmt"
	"sync"
	"time"

	"github.com/coder/websocket"

	"github.com/omotolaawokunle/helix-deploy/apps/agent/internal/protocol"
)

var errIdle = errors.New("nothing was received from the agent")

// session is the connection of one agent.
type session struct {
	gateway *Gateway
	conn    *websocket.Conn

	id          string
	agentID     string
	version     string
	connectedAt time.Time

	ctx    context.Context
	cancel context.CancelCauseFunc
	idle   *time.Timer

	// Held while subscribing and sending the request that goes with it, so that the agent
	// gets requests in the order in which the subscriptions replaced each other.
	requesting sync.Mutex

	mu            sync.Mutex
	subscriptions map[string]*subscription // By command ID. Nil when the session has ended.
}

func newSession(g *Gateway) *session {
	// Not the request's context: a write that is cancelled halfway closes the connection.
	ctx, cancel := context.WithCancelCause(context.Background())
	return &session{
		gateway:       g,
		ctx:           ctx,
		cancel:        cancel,
		idle:          time.AfterFunc(g.handshake+g.idle, func() { cancel(errIdle) }),
		subscriptions: make(map[string]*subscription),
	}
}

func (s *session) received() { s.idle.Reset(s.gateway.idle) }

// run passes on messages from the agent until the connection ends, and returns why.
func (s *session) run() error {
	s.received()
	go s.ping()

	for {
		m, err := s.read(s.ctx)
		if err != nil {
			if cause := context.Cause(s.ctx); cause != nil {
				err = cause
			}
			var refusal *refusal
			if errors.As(err, &refusal) {
				_ = s.conn.Close(refusal.code, refusal.reason)
			}
			return err
		}
		s.received()

		switch m := m.(type) {
		case *protocol.Accepted:
			s.deliver(m.ID, m)
		case *protocol.Output:
			s.deliver(m.ID, m)
		case *protocol.Exit:
			s.deliver(m.ID, m)
		case *protocol.Rejected:
			s.deliver(m.ID, m)
		default:
			_ = s.conn.Close(protocol.CloseMalformed, "unexpected message")
			return fmt.Errorf("got %s, which is not for the gateway", protocol.Type(m))
		}
	}
}

// ping keeps the connection open. The answers reset s.idle.
func (s *session) ping() {
	ticker := time.NewTicker(s.gateway.ping)
	defer ticker.Stop()
	for {
		select {
		case <-s.ctx.Done():
			return
		case <-ticker.C:
		}
		// Whether it fails does not matter: s.idle decides when to give up.
		ctx, cancel := context.WithTimeout(s.ctx, s.gateway.ping)
		_ = s.conn.Ping(ctx)
		cancel()
	}
}

// close ends the session and tells the agent why. Workers get reason.
func (s *session) close(code websocket.StatusCode, text, reason string) {
	s.endSubscriptions(reason)
	_ = s.conn.Close(code, text)
	s.cancel(fmt.Errorf("closed: %s", text))
}

// end cleans up when the connection has ended.
func (s *session) end() {
	s.idle.Stop()
	s.cancel(nil)
	s.endSubscriptions(reasonDisconnected)
}

func (s *session) read(ctx context.Context) (protocol.Message, error) {
	kind, data, err := s.conn.Read(ctx)
	if err != nil {
		return nil, fmt.Errorf("read: %w", err)
	}
	if kind != websocket.MessageText {
		return nil, &refusal{protocol.CloseMalformed, "not a text message", errors.New("got a message that is not text")}
	}
	m, err := protocol.Unmarshal(data)
	if err != nil {
		return nil, &refusal{protocol.CloseMalformed, "cannot decode message", err}
	}
	return m, nil
}

func (s *session) write(ctx context.Context, m protocol.Message) error {
	data, err := protocol.Marshal(m)
	if err != nil {
		return err
	}
	return s.writeRaw(ctx, data)
}

func (s *session) writeRaw(ctx context.Context, data []byte) error {
	ctx, cancel := context.WithTimeout(ctx, s.gateway.write)
	defer cancel()
	if err := s.conn.Write(ctx, websocket.MessageText, data); err != nil {
		return fmt.Errorf("write: %w", err)
	}
	return nil
}
