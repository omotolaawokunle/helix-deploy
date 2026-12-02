// Package connection keeps the agent connected to the gateway. It passes requests to the
// executor and sends back the events of commands.
package connection

import (
	"context"
	"crypto/ed25519"
	"crypto/tls"
	"errors"
	"fmt"
	"log/slog"
	"math/rand/v2"
	"net/http"
	"strings"
	"time"

	"github.com/coder/websocket"

	"github.com/omotolaawokunle/helix-deploy/apps/agent/internal/executor"
	"github.com/omotolaawokunle/helix-deploy/apps/agent/internal/protocol"
)

// Config says where to connect to, and as whom.
type Config struct {
	PanelURL   string // For example https://panel.example.com.
	ConnectURL string // From enrolment. Must be on the same host as PanelURL.
	AgentID    string
	Key        ed25519.PrivateKey
	Version    string      // Of the agent.
	TLS        *tls.Config // Nil for the system's certificate authorities.
}

// timings are fields rather than constants for the tests.
type timings struct {
	handshake    time.Duration // For everything up to the welcome.
	idle         time.Duration // Close after receiving nothing for this long.
	write        time.Duration // For one message.
	closing      time.Duration // To receive the reason after a write failed.
	drain        time.Duration // To send the last events when stopping.
	firstRetry   time.Duration
	maxRetry     time.Duration
	stable       time.Duration // A connection this old starts again at firstRetry.
	replaced     time.Duration // Wait after another agent took over.
	unauthorized time.Duration // Wait after being refused.
}

var defaultTimings = timings{
	handshake:    30 * time.Second,
	idle:         60 * time.Second,
	write:        60 * time.Second,
	closing:      time.Second,
	drain:        5 * time.Second,
	firstRetry:   time.Second,
	maxRetry:     60 * time.Second,
	stable:       60 * time.Second,
	replaced:     5 * time.Minute,
	unauthorized: 15 * time.Minute,
}

// Client is the agent's side of the connection.
type Client struct {
	cfg    Config
	origin string
	http   *http.Client
	exec   *executor.Executor
	log    *slog.Logger
	timings
}

// New checks cfg and returns a client. It connects when Run is called.
func New(cfg Config, exec *executor.Executor, log *slog.Logger) (*Client, error) {
	origin, err := protocol.Origin(cfg.PanelURL)
	if err != nil {
		return nil, err
	}

	// The same rules, with the names that WebSocket URLs use.
	scheme, rest, _ := strings.Cut(cfg.ConnectURL, "://")
	httpScheme, ok := map[string]string{"wss": "https", "ws": "http"}[strings.ToLower(scheme)]
	if !ok {
		return nil, fmt.Errorf("connect URL %q does not start with wss://", cfg.ConnectURL)
	}
	connectOrigin, err := protocol.Origin(httpScheme + "://" + rest)
	if err != nil {
		return nil, fmt.Errorf("connect URL: %w", err)
	}
	if connectOrigin != origin {
		return nil, fmt.Errorf("connect URL is on %s, but the panel is %s", connectOrigin, origin)
	}

	if len(cfg.Key) != ed25519.PrivateKeySize {
		return nil, errors.New("the agent's key is not valid")
	}

	transport := http.DefaultTransport.(*http.Transport).Clone()
	transport.TLSClientConfig = cfg.TLS
	transport.Protocols = new(http.Protocols)
	transport.Protocols.SetHTTP1(true) // WebSockets do not work over HTTP/2 here.

	return &Client{
		cfg:    cfg,
		origin: origin,
		http: &http.Client{
			Transport: transport,
			// Another place is not the panel the user chose.
			CheckRedirect: func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse },
		},
		exec:    exec,
		log:     log,
		timings: defaultTimings,
	}, nil
}

// Run stays connected until ctx is cancelled, reconnecting whenever needed.
//
// When ctx is cancelled it first sends the remaining events of commands that have ended.
// To report the commands that stopping the agent ends, stop the executor before that.
func (c *Client) Run(ctx context.Context) {
	limit := c.firstRetry
	for ctx.Err() == nil {
		connected, err := c.connectOnce(ctx)
		if ctx.Err() != nil {
			return
		}

		if connected >= c.stable {
			limit = c.firstRetry
		}
		wait, fixed := c.fixedWait(err)
		if !fixed {
			// Random, so that not all agents come back at once after the gateway restarts.
			wait = rand.N(limit)
			limit = min(2*limit, c.maxRetry)
		}

		level := slog.LevelWarn
		if fixed {
			level = slog.LevelError // Waiting will not solve it; someone has to look.
		}
		c.log.Log(ctx, level, "not connected", "error", err, "retry_in", wait.Round(time.Millisecond))

		select {
		case <-time.After(wait):
		case <-ctx.Done():
		}
	}
}

// fixedWait returns how long to wait after errors that trying again soon cannot solve.
func (c *Client) fixedWait(err error) (time.Duration, bool) {
	if errors.Is(err, errNoVersion) {
		return c.unauthorized, true
	}
	switch websocket.CloseStatus(err) {
	case protocol.CloseUnauthorized, protocol.CloseNoVersion:
		return c.unauthorized, true
	case protocol.CloseReplaced:
		return c.replaced, true
	}
	return 0, false
}

// connectOnce connects and handles messages until the connection ends. It returns how long
// the connection was usable and why it ended.
func (c *Client) connectOnce(ctx context.Context) (time.Duration, error) {
	s := newSession(c)
	defer s.close()

	conn, sessionID, err := c.dial(ctx, s)
	if err != nil {
		return 0, err
	}
	defer conn.CloseNow()

	c.log.Info("connected", "session", sessionID)
	start := time.Now()
	err = s.run(ctx, conn)
	return time.Since(start), err
}

var errNoVersion = errors.New("the panel and this agent have no protocol version in common")

// dial opens a connection and proves who we are.
func (c *Client) dial(ctx context.Context, s *session) (_ *websocket.Conn, sessionID string, err error) {
	ctx, cancel := context.WithTimeout(ctx, c.handshake)
	defer cancel()

	conn, _, err := websocket.Dial(ctx, c.cfg.ConnectURL, &websocket.DialOptions{
		HTTPClient: c.http,
		HTTPHeader: http.Header{"User-Agent": {"helix-agent/" + c.cfg.Version}},
		OnPingReceived: func(context.Context, []byte) bool {
			s.received()
			return true
		},
	})
	if err != nil {
		return nil, "", fmt.Errorf("connect: %w", err)
	}
	defer func() {
		if err != nil {
			_ = conn.CloseNow()
		}
	}()
	conn.SetReadLimit(protocol.MaxMessage)

	challenge, err := expect[*protocol.Challenge](ctx, conn)
	if err != nil {
		return nil, "", err
	}
	if !supports(challenge.Protocols) {
		_ = conn.Close(protocol.CloseNoVersion, "no common protocol version")
		return nil, "", errNoVersion
	}

	signature, err := protocol.SignConnect(c.cfg.Key, c.origin, c.cfg.AgentID, challenge.Nonce)
	if err != nil {
		_ = conn.Close(protocol.CloseMalformed, "invalid nonce")
		return nil, "", err
	}
	err = write(ctx, conn, &protocol.Hello{
		Protocol:     protocol.Version,
		AgentID:      c.cfg.AgentID,
		AgentVersion: c.cfg.Version,
		Signature:    signature,
	})
	if err != nil {
		return nil, "", err
	}

	welcome, err := expect[*protocol.Welcome](ctx, conn)
	if err != nil {
		return nil, "", err
	}
	return conn, welcome.SessionID, nil
}

func supports(versions []int) bool {
	for _, v := range versions {
		if v == protocol.Version {
			return true
		}
	}
	return false
}

// expect reads a message that has to be of type M.
func expect[M protocol.Message](ctx context.Context, conn *websocket.Conn) (M, error) {
	var none M
	m, err := read(ctx, conn)
	if err != nil {
		return none, err
	}
	want, ok := m.(M)
	if !ok {
		_ = conn.Close(protocol.CloseMalformed, "unexpected message")
		return none, fmt.Errorf("got %T instead of %T", m, none)
	}
	return want, nil
}

// read returns the next message. If it cannot be understood, the connection is closed.
func read(ctx context.Context, conn *websocket.Conn) (protocol.Message, error) {
	kind, data, err := conn.Read(ctx)
	if err != nil {
		return nil, fmt.Errorf("read: %w", err)
	}
	if kind != websocket.MessageText {
		_ = conn.Close(protocol.CloseMalformed, "not a text message")
		return nil, errors.New("got a message that is not text")
	}

	m, err := protocol.Unmarshal(data)
	if err != nil {
		_ = conn.Close(protocol.CloseMalformed, "cannot decode message")
		return nil, err
	}
	return m, nil
}

func write(ctx context.Context, conn *websocket.Conn, m protocol.Message) error {
	data, err := protocol.Marshal(m)
	if err != nil {
		return err
	}
	if err := conn.Write(ctx, websocket.MessageText, data); err != nil {
		return fmt.Errorf("write: %w", err)
	}
	return nil
}
