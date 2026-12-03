package gateway

import (
	"bufio"
	"bytes"
	"context"
	"crypto/ed25519"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"log/slog"
	"net/http"
	"net/http/httptest"
	"os"
	"os/user"
	"path/filepath"
	"strings"
	"sync"
	"sync/atomic"
	"testing"
	"time"

	"github.com/coder/websocket"

	"github.com/omotolaawokunle/helix-deploy/apps/agent/internal/connection"
	"github.com/omotolaawokunle/helix-deploy/apps/agent/internal/executor"
	"github.com/omotolaawokunle/helix-deploy/apps/agent/internal/protocol"
	"github.com/omotolaawokunle/helix-deploy/apps/agent/internal/store"
)

const secret = "0123456789abcdef0123456789abcdef"

var agentID = id(1000)

// With the real agent.

func TestRunCommand(t *testing.T) {
	p := newPanel(t, nil)
	p.startAgent()

	lines := p.exec(1, "cat; exit 3", "input")
	if got := lines.next(); got.Type != "accepted" || got.ID != id(1) || got.Duplicate {
		t.Errorf("got %+v", got)
	}
	output, last := lines.rest(0)
	if output != "input" || last.Type != "exit" || last.Outcome != "exited" || last.ExitCode == nil || *last.ExitCode != 3 {
		t.Errorf("output = %q, last = %+v", output, last)
	}
	lines.wantEnd()

	// Again: the same answer, but nothing runs.
	lines = p.exec(1, "cat; exit 3", "input")
	if got := lines.next(); !got.Duplicate {
		t.Errorf("got %+v", got)
	}
	if output, _ := lines.rest(0); output != "input" {
		t.Errorf("output = %q", output)
	}

	p.want("DELETE", commandPath(1), http.StatusAccepted)
	p.waitFor("release", func() bool {
		line := p.exec(1, "true", "").next()
		return line.Type == "rejected" && line.Code == "released"
	})
}

func TestStatus(t *testing.T) {
	p := newPanel(t, nil)
	if got := p.status(); got != `{"connected":false}` {
		t.Errorf("status = %s", got)
	}
	p.startAgent()
	if got := p.status(); !strings.Contains(got, `"agent_version":"0.1.0"`) || !strings.Contains(got, `"connected_at":"20`) {
		t.Errorf("status = %s", got)
	}
}

func TestCancelAndRefusedRelease(t *testing.T) {
	p := newPanel(t, nil)
	p.startAgent()
	lines := p.exec(1, "echo ready; exec sleep 30", "")
	lines.next()
	lines.next()

	// Refused by the agent, as it still runs. That must not look like the command failing.
	p.want("DELETE", commandPath(1), http.StatusAccepted)
	p.want("POST", commandPath(1)+"/cancel", http.StatusAccepted)
	if _, last := lines.rest(1); last.Type != "exit" || last.Outcome != "cancelled" {
		t.Errorf("last = %+v", last)
	}
}

func TestRejected(t *testing.T) {
	p := newPanel(t, nil)
	p.startAgent()

	for name, tt := range map[string]struct {
		lines *lines
		code  string
	}{
		"unknown command": {p.events(5, 0), "unknown_command"},
		"too large":       {p.exec(1, "true", strings.Repeat("x", 600*1024)), "too_large"},
		// Each of these becomes 6 bytes in JSON, so that the message would be over 1 MiB.
		"too large as JSON": {p.exec(2, strings.Repeat("<", 100*1024), strings.Repeat("x", 500*1024)), "too_large"},
		"over any limit":    {p.exec(3, "true", strings.Repeat("x", 3<<20)), "too_large"},
	} {
		if got := tt.lines.next(); got.Type != "rejected" || got.Code != tt.code {
			t.Errorf("%s: got %+v", name, got)
		}
		tt.lines.wantEnd()
	}
	// The connection must have survived all that.
	if got := p.connects.Load(); got != 1 {
		t.Errorf("the agent connected %d times", got)
	}
}

// The gateway is replaced again and again while a command writes.
func TestGatewayRestarts(t *testing.T) {
	p := newPanel(t, nil)
	p.startAgent()
	lines := p.exec(1, "i=0; while [ $i -lt 400 ]; do i=$((i+1)); echo line $i; sleep 0.01; done", "")
	lines.next()

	var output strings.Builder
	var last uint64
	for restarts := 0; ; {
		line := lines.next()
		switch line.Type {
		case "output":
			if line.Seq != last+1 {
				t.Fatalf("event %d after %d", line.Seq, last)
			}
			last = line.Seq
			output.Write(line.Data)
			if restarts < 2 && last == uint64(50*(restarts+1)) {
				restarts++
				go p.restart()
			}
			continue
		case "interrupted":
			if line.Reason != reasonStopping {
				t.Errorf("reason = %q", line.Reason)
			}
			p.waitFor("reconnect", p.connected)
			lines = p.events(1, last)
			continue
		case "exit":
			if restarts != 2 || line.Outcome != "exited" {
				t.Errorf("%d restarts, exit = %+v", restarts, line)
			}
		default:
			t.Fatalf("got %+v", line)
		}
		break
	}

	var want strings.Builder
	for i := range 400 {
		fmt.Fprintln(&want, "line", i+1)
	}
	if output.String() != want.String() {
		t.Error("output is missing or repeated")
	}
}

// A worker that does not read must not hold up others, and can continue later.
func TestSlowWorker(t *testing.T) {
	p := newPanel(t, func(l *limits) { l.queue = 8 })
	p.startAgent()
	const size = 40_000_000 // More than the network's buffers.
	slow := p.exec(1, fmt.Sprintf("head -c %d /dev/zero", size), "")
	slow.next()

	for n := 2; n < 5; n++ {
		lines := p.exec(n, "echo quick", "")
		lines.next()
		if output, _ := lines.rest(0); output != "quick\n" {
			t.Errorf("output = %q", output)
		}
	}
	time.Sleep(300 * time.Millisecond)

	got, interruptions := 0, 0
	for last := uint64(0); ; {
		line := slow.next()
		if line.Type == "interrupted" {
			if line.Reason != reasonTooSlow {
				t.Fatalf("reason = %q", line.Reason)
			}
			interruptions++
			slow = p.events(1, last)
			continue
		}
		if line.Type == "exit" {
			break
		}
		if line.Seq != last+1 {
			t.Fatalf("event %d after %d", line.Seq, last)
		}
		last = line.Seq
		got += len(line.Data)
	}
	if got != size || interruptions == 0 {
		t.Errorf("%d bytes with %d interruptions", got, interruptions)
	}
}

func TestSecondReaderReplacesFirst(t *testing.T) {
	p := newPanel(t, nil)
	p.startAgent()
	first := p.exec(1, "echo one; sleep 0.5; echo two", "")
	first.next()
	first.next()

	second := p.events(1, 0)
	if got := first.next(); got.Type != "interrupted" || got.Reason != reasonReplaced {
		t.Errorf("first got %+v", got)
	}
	if output, _ := second.rest(0); output != "one\ntwo\n" {
		t.Errorf("second got %q", output)
	}
}

func TestWorkerGoesAway(t *testing.T) {
	p := newPanel(t, nil)
	p.startAgent()
	// It must still run when the subscription ends, or its end would be the reason.
	file := filepath.Join(t.TempDir(), "continue")
	lines := p.exec(1, "echo one; while [ ! -e '"+file+"' ]; do sleep 0.02; done; echo two", "")
	lines.next()
	lines.next()
	lines.close()

	s := p.gateway.Load().session(agentID)
	p.waitFor("the subscription to end", func() bool {
		s.mu.Lock()
		defer s.mu.Unlock()
		return len(s.subscriptions) == 0
	})
	if err := os.WriteFile(file, nil, 0o600); err != nil {
		t.Fatal(err)
	}
	if output, last := p.events(1, 1).rest(1); output != "two\n" || last.Outcome != "exited" {
		t.Errorf("output = %q, last = %+v", output, last)
	}
}

// The time limit for sending a line must not count for the next request.
func TestConnectionIsUsableAfterStream(t *testing.T) {
	p := newPanel(t, func(l *limits) { l.write = 200 * time.Millisecond })
	p.startAgent()
	lines := p.exec(1, "true", "")
	for lines.next().Type != "exit" {
	}
	lines.wantEnd()

	time.Sleep(300 * time.Millisecond)
	p.want("POST", commandPath(1)+"/cancel", http.StatusAccepted) // The client does not retry a POST.
}

func TestQuietCommandKeepsStreamAlive(t *testing.T) {
	p := newPanel(t, func(l *limits) { l.keepAlive = 20 * time.Millisecond })
	p.startAgent()
	lines := p.exec(1, "sleep 0.5", "")
	for lines.next().Type != "exit" {
	}
	if lines.empty < 10 {
		t.Errorf("%d empty lines in half a second", lines.empty)
	}
}

func TestRevokedAgent(t *testing.T) {
	p := newPanel(t, nil)
	p.startAgent()
	lines := p.exec(1, "sleep 30", "")
	lines.next()

	p.revoke()
	p.want("DELETE", "/v1/agents/"+agentID+"/session", http.StatusNoContent)
	if got := lines.next(); got.Type != "interrupted" || got.Reason != reasonDisconnected {
		t.Errorf("got %+v", got)
	}
	p.want("GET", commandPath(1)+"/events?after=0", http.StatusServiceUnavailable)
	p.want("DELETE", "/v1/agents/"+agentID+"/session", http.StatusNoContent)
}

// Workers' requests that are refused.

func TestSecretIsNeeded(t *testing.T) {
	p := newPanel(t, nil)
	p.startAgent()
	for _, header := range []string{"", "Bearer", "Bearer ", secret, "Bearer " + secret + "x", "Bearer " + strings.ToUpper(secret)} {
		for _, target := range []string{"GET /v1/agents/" + agentID, "PUT " + commandPath(1), "GET /nothing"} {
			method, path, _ := strings.Cut(target, " ")
			req, _ := http.NewRequest(method, p.workers.URL+path, strings.NewReader("{}"))
			req.Header.Set("Authorization", header)
			resp, err := http.DefaultClient.Do(req)
			if err != nil {
				t.Fatal(err)
			}
			_ = resp.Body.Close()
			if resp.StatusCode != http.StatusUnauthorized {
				t.Errorf("%s with %q: %s", target, header, resp.Status)
			}
		}
	}
}

// Agents and workers use different ports, so that a mistake in nginx cannot open this up.
func TestAgentsCannotReachWorkerRequests(t *testing.T) {
	p := newPanel(t, nil)
	for _, path := range []string{"/v1/agents/" + agentID, "/agent/v1/agents/" + agentID, "/"} {
		req, _ := http.NewRequest("GET", p.agents.URL+path, nil)
		req.Header.Set("Authorization", "Bearer "+secret)
		resp, err := http.DefaultClient.Do(req)
		if err != nil {
			t.Fatal(err)
		}
		_ = resp.Body.Close()
		if resp.StatusCode != http.StatusNotFound {
			t.Errorf("%s: %s", path, resp.Status)
		}
	}
}

func TestBadRequests(t *testing.T) {
	p := newPanel(t, nil)
	p.want("PUT", commandPath(1), http.StatusServiceUnavailable) // Not connected.
	p.startAgent()
	p.want("PUT", commandPath(1), http.StatusBadRequest) // No body.
	p.want("PUT", "/v1/agents/"+agentID+"/commands/abc", http.StatusBadRequest)
	p.want("GET", commandPath(1)+"/events", http.StatusBadRequest)
	p.want("GET", commandPath(1)+"/events?after=-1", http.StatusBadRequest)
}

func TestConfigThatIsRefused(t *testing.T) {
	good := Config{PanelURL: "https://panel.example.com", Secret: secret, Authorizer: NewLaravel("http://api", secret)}
	if _, err := New(good, slog.Default()); err != nil {
		t.Fatal(err)
	}
	for name, change := range map[string]func(*Config){
		"no secret":     func(c *Config) { c.Secret = "" },
		"short secret":  func(c *Config) { c.Secret = secret[1:] },
		"no TLS":        func(c *Config) { c.PanelURL = "http://panel.example.com" },
		"no authorizer": func(c *Config) { c.Authorizer = nil },
	} {
		cfg := good
		change(&cfg)
		if _, err := New(cfg, slog.Default()); err == nil {
			t.Errorf("%s: no error", name)
		}
	}
}

// Agents that the test plays, because the real one does not behave like this.

func TestAgentsThatAreRefused(t *testing.T) {
	_, otherKey, _ := ed25519.GenerateKey(nil)
	tests := []struct {
		name      string
		change    func(p *panel, hello *protocol.Hello, nonce string)
		want      websocket.StatusCode
		wantAsked bool
	}{
		{"unknown agent", func(_ *panel, h *protocol.Hello, _ string) { h.AgentID = id(7) }, protocol.CloseUnauthorized, true},
		{"other key", func(p *panel, h *protocol.Hello, nonce string) {
			h.Signature, _ = protocol.SignConnect(otherKey, p.agents.URL, agentID, nonce)
		}, protocol.CloseUnauthorized, true},
		{"signed for another panel", func(p *panel, h *protocol.Hello, nonce string) {
			h.Signature, _ = protocol.SignConnect(p.key, "https://other.example.com", agentID, nonce)
		}, protocol.CloseUnauthorized, true},
		{"old nonce", func(p *panel, h *protocol.Hello, _ string) {
			h.Signature, _ = protocol.SignConnect(p.key, p.agents.URL, agentID, protocol.NewNonce())
		}, protocol.CloseUnauthorized, true},
		{"no signature", func(_ *panel, h *protocol.Hello, _ string) { h.Signature = nil }, protocol.CloseUnauthorized, true},
		{"ID with a path", func(_ *panel, h *protocol.Hello, _ string) { h.AgentID = "../../users" }, protocol.CloseUnauthorized, false},
		{"other version", func(_ *panel, h *protocol.Hello, _ string) { h.Protocol = 2 }, protocol.CloseNoVersion, false},
		{"API is down", func(p *panel, _ *protocol.Hello, _ string) { p.setError(errors.New("down")) }, websocket.StatusTryAgainLater, true},
		{"long hello", func(_ *panel, h *protocol.Hello, _ string) { h.AgentVersion = strings.Repeat("x", maxHello) }, websocket.StatusMessageTooBig, false},
	}
	for _, tt := range tests {
		t.Run(tt.name, func(t *testing.T) {
			p := newPanel(t, nil)
			a := p.dial()
			hello, nonce := a.hello()
			tt.change(p, hello, nonce)
			a.send(hello)
			if got := a.closeCode(); got != tt.want {
				t.Errorf("closed with %d, want %d", got, tt.want)
			}
			if asked := p.asked.Load() > 0; asked != tt.wantAsked {
				t.Errorf("asked the API: %v, want %v", asked, tt.wantAsked)
			}
			if p.connected() {
				t.Error("the agent is connected")
			}
		})
	}
}

func TestMalformedMessages(t *testing.T) {
	for name, send := range map[string]func(*fakeAgent){
		"not JSON":     func(a *fakeAgent) { a.sendRaw("hello") },
		"unknown type": func(a *fakeAgent) { a.sendRaw(`{"type":"interrupted","reason":"x"}`) },
		"not for us":   func(a *fakeAgent) { a.send(&protocol.Exec{ID: id(1)}) },
	} {
		t.Run(name, func(t *testing.T) {
			p := newPanel(t, nil)
			a := p.connectFake()
			send(a)
			if got := a.closeCode(); got != protocol.CloseMalformed {
				t.Errorf("closed with %d, want %d", got, protocol.CloseMalformed)
			}
		})
	}
	t.Run("before hello", func(t *testing.T) {
		p := newPanel(t, nil)
		a := p.dial()
		a.send(&protocol.Accepted{ID: id(1)})
		a.receive()
		if got := a.closeCode(); got != protocol.CloseMalformed {
			t.Errorf("closed with %d, want %d", got, protocol.CloseMalformed)
		}
	})
}

func TestNewConnectionReplacesOld(t *testing.T) {
	p := newPanel(t, nil)
	old := p.connectFake()
	lines := p.events(1, 0)
	old.receive()

	p.connectFake()
	if got := old.closeCode(); got != protocol.CloseReplaced {
		t.Errorf("closed with %d, want %d", got, protocol.CloseReplaced)
	}
	if got := lines.next(); got.Reason != reasonDisconnected {
		t.Errorf("got %+v", got)
	}
	time.Sleep(50 * time.Millisecond)
	if !p.connected() {
		t.Error("the end of the old connection removed the new one")
	}
}

// The key is revoked after it was read, but before the agent counts as connected.
func TestRevokedWhileConnecting(t *testing.T) {
	p := newPanel(t, nil)
	p.onAsk = func() {
		p.onAsk = nil
		p.gateway.Load().disconnect(agentID)
	}
	a := p.dial()
	hello, _ := a.hello()
	a.send(hello)
	if got := a.closeCode(); got != websocket.StatusTryAgainLater {
		t.Errorf("closed with %d, want %d", got, websocket.StatusTryAgainLater)
	}
	if p.connected() {
		t.Error("the agent is connected")
	}
}

func TestSilentAgents(t *testing.T) {
	p := newPanel(t, func(l *limits) {
		l.handshake, l.idle, l.ping = 200*time.Millisecond, 200*time.Millisecond, 50*time.Millisecond
	})

	t.Run("before hello", func(t *testing.T) {
		a := p.dial()
		a.receive()
		a.wantClosedWithin(2 * time.Second)
	})
	t.Run("answering pings", func(t *testing.T) {
		a := p.connectFake()
		closed := a.conn.CloseRead(t.Context()) // Answers pings.
		select {
		case <-closed.Done():
			t.Error("the connection was closed")
		case <-time.After(time.Second):
		}
	})
	t.Run("not answering", func(t *testing.T) {
		p.connectFake() // Does not read, and so does not answer.
		p.waitFor("disconnect", func() bool { return !p.connected() })
	})
}

func TestOldEventsAreIgnored(t *testing.T) {
	p := newPanel(t, nil)
	a := p.connectFake()
	output := func(seq uint64, data string) {
		a.send(&protocol.Output{ID: id(1), Seq: seq, Stream: "stdout", Data: []byte(data)})
	}

	resumed := p.events(1, 7)
	a.receive()
	a.send(&protocol.Accepted{ID: id(1)})       // For an earlier request.
	output(12, "old")                           // From an earlier stream, further on
	a.send(&protocol.Exit{ID: id(1), Seq: 13})  // and at its end.
	output(1, "old")                            // Or one from the start.
	a.send(&protocol.Output{ID: id(2), Seq: 8}) // Another command.
	a.send(&protocol.Rejected{ID: id(1), Request: "cancel", Code: "unknown_command"})
	output(8, "a")
	output(8, "old")
	output(9, "b")
	a.send(&protocol.Exit{ID: id(1), Seq: 10, Outcome: "exited"})
	if got, last := resumed.rest(7); got != "ab" || last.Seq != 10 {
		t.Errorf("output = %q, last = %+v", got, last)
	}

	started := p.exec(1, "true", "")
	a.receive()
	output(1, "old")
	a.send(&protocol.Exit{ID: id(1), Seq: 1, Outcome: "old"})
	a.send(&protocol.Accepted{ID: id(1), Duplicate: true})
	output(1, "new")
	a.send(&protocol.Exit{ID: id(1), Seq: 2, Outcome: "exited"})
	if line := started.next(); line.Type != "accepted" {
		t.Errorf("got %+v", line)
	}
	if got, last := started.rest(0); got != "new" || last.Outcome != "exited" {
		t.Errorf("output = %q, last = %+v", got, last)
	}

	// After a power cut there may be fewer events than the worker has seen.
	fewer := p.events(1, 50)
	a.receive()
	a.send(&protocol.Exit{ID: id(1), Seq: 20, Outcome: "lost"})
	if line := fewer.next(); line.Outcome != "lost" {
		t.Errorf("got %+v", line)
	}
}

func TestStopRefusesNewAgents(t *testing.T) {
	p := newPanel(t, nil)
	p.gateway.Load().Stop()
	a := p.dial()
	hello, _ := a.hello()
	a.send(hello)
	if got := a.closeCode(); got != websocket.StatusTryAgainLater {
		t.Errorf("closed with %d, want %d", got, websocket.StatusTryAgainLater)
	}
}

func TestAuthorizingIsLimited(t *testing.T) {
	p := newPanel(t, func(l *limits) { l.authorizing = 2 })
	var now, most atomic.Int32
	p.onAsk = func() {
		most.Store(max(most.Load(), now.Add(1)))
		time.Sleep(20 * time.Millisecond)
		now.Add(-1)
	}
	var wg sync.WaitGroup
	for range 10 {
		a := p.dial()
		hello, _ := a.hello()
		wg.Go(func() { a.send(hello); a.receive() })
	}
	wg.Wait()
	if most.Load() > 2 {
		t.Errorf("%d requests at once", most.Load())
	}
}

func TestLaravel(t *testing.T) {
	public, _, _ := ed25519.GenerateKey(nil)
	status, body := http.StatusOK, ""
	server := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		got, _ := io.ReadAll(r.Body)
		if r.Method != "POST" || r.URL.Path != "/api/internal/agents/"+agentID+"/authorize" || r.Header.Get("Authorization") != "Bearer "+secret {
			t.Errorf("%s %s with %q", r.Method, r.URL, r.Header.Get("Authorization"))
		}
		if string(got) != `{"agent_version":"0.1.0","remote_ip":"203.0.113.7"}` {
			t.Errorf("body = %s", got)
		}
		w.Header().Set("Location", "/elsewhere")
		w.WriteHeader(status)
		_, _ = io.WriteString(w, body)
	}))
	defer server.Close()

	laravel := NewLaravel(server.URL+"/", secret)
	agent := AgentInfo{ID: agentID, Version: "0.1.0", RemoteIP: "203.0.113.7"}

	key, _ := json.Marshal(map[string][]byte{"public_key": public})
	body = string(key)
	if got, err := laravel.Authorize(t.Context(), agent); err != nil || !got.Equal(public) {
		t.Errorf("got %v, %v", got, err)
	}
	status = http.StatusNotFound
	if _, err := laravel.Authorize(t.Context(), agent); !errors.Is(err, ErrUnknownAgent) {
		t.Errorf("404: %v, want ErrUnknownAgent", err)
	}
	for _, bad := range []struct {
		status int
		body   string
	}{{500, ""}, {401, ""}, {302, ""}, {200, "<html>"}, {200, "{}"}, {200, `{"public_key":"c2hvcnQ="}`}} {
		status, body = bad.status, bad.body
		if _, err := laravel.Authorize(t.Context(), agent); err == nil || errors.Is(err, ErrUnknownAgent) {
			t.Errorf("%d %q: %v, want another error", bad.status, bad.body, err)
		}
	}
}

// Helpers.

// panel is a gateway with both of its servers, and plays Laravel.
type panel struct {
	t        *testing.T
	gateway  atomic.Pointer[Gateway]
	agents   *httptest.Server
	workers  *httptest.Server
	limits   limits
	key      ed25519.PrivateKey
	connects atomic.Int32
	asked    atomic.Int32
	onAsk    func()

	mu     sync.Mutex
	public ed25519.PublicKey
	err    error
}

func newPanel(t *testing.T, change func(*limits)) *panel {
	t.Helper()
	p := &panel{t: t, limits: defaultLimits}
	if change != nil {
		change(&p.limits)
	}
	p.public, p.key, _ = ed25519.GenerateKey(nil)
	p.agents = httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		p.connects.Add(1)
		p.gateway.Load().AgentHandler().ServeHTTP(w, r)
	}))
	p.workers = httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		p.gateway.Load().WorkerHandler().ServeHTTP(w, r)
	}))
	p.start()
	t.Cleanup(func() {
		p.gateway.Load().Stop()
		p.agents.Close()
		p.workers.CloseClientConnections()
		p.workers.Close()
	})
	return p
}

// start puts a new gateway in place and returns the old one.
func (p *panel) start() *Gateway {
	g, err := newGateway(Config{PanelURL: p.agents.URL, Secret: secret, Authorizer: p}, slog.New(slog.DiscardHandler), p.limits)
	if err != nil {
		p.t.Error(err)
	}
	return p.gateway.Swap(g)
}

// restart replaces the gateway by one that knows nothing.
func (p *panel) restart() { p.start().Stop() }

func (p *panel) Authorize(_ context.Context, agent AgentInfo) (ed25519.PublicKey, error) {
	p.asked.Add(1)
	if p.onAsk != nil {
		p.onAsk()
	}
	p.mu.Lock()
	defer p.mu.Unlock()
	if p.err != nil {
		return nil, p.err
	}
	if agent.ID != agentID || agent.Version != "0.1.0" || agent.RemoteIP != "127.0.0.1" {
		return nil, ErrUnknownAgent
	}
	return p.public, nil
}

func (p *panel) setError(err error) {
	p.mu.Lock()
	defer p.mu.Unlock()
	p.err = err
}

func (p *panel) revoke() { p.setError(ErrUnknownAgent) }

func (p *panel) connected() bool { return p.gateway.Load().session(agentID) != nil }

// startAgent runs the real agent.
func (p *panel) startAgent() {
	p.t.Helper()
	s, err := store.Open(p.t.TempDir())
	if err != nil {
		p.t.Fatal(err)
	}
	log := slog.New(slog.DiscardHandler)
	exec := executor.New(s, []string{me()}, log)
	client, err := connection.New(connection.Config{
		PanelURL:   p.agents.URL,
		ConnectURL: p.connectURL(),
		AgentID:    agentID,
		Key:        p.key,
		Version:    "0.1.0",
	}, exec, log)
	if err != nil {
		p.t.Fatal(err)
	}
	ctx, cancel := context.WithCancel(context.Background())
	ended := make(chan struct{})
	go func() { defer close(ended); client.Run(ctx) }()
	p.t.Cleanup(func() {
		exec.Stop()
		cancel()
		<-ended
		_ = s.Close()
	})
	p.waitFor("the agent", p.connected)
}

func (p *panel) connectURL() string {
	return "ws" + strings.TrimPrefix(p.agents.URL, "http") + "/agent/v1/connect"
}

func (p *panel) waitFor(what string, done func() bool) {
	p.t.Helper()
	for deadline := time.Now().Add(10 * time.Second); time.Now().Before(deadline); time.Sleep(5 * time.Millisecond) {
		if done() {
			return
		}
	}
	p.t.Fatalf("waited too long for %s", what)
}

func (p *panel) request(method, path string, body io.Reader) *http.Response {
	p.t.Helper()
	req, err := http.NewRequestWithContext(p.t.Context(), method, p.workers.URL+path, body)
	if err != nil {
		p.t.Fatal(err)
	}
	req.Header.Set("Authorization", "Bearer "+secret)
	resp, err := http.DefaultClient.Do(req)
	if err != nil {
		p.t.Fatal(err)
	}
	p.t.Cleanup(func() { _ = resp.Body.Close() })
	return resp
}

func (p *panel) want(method, path string, status int) {
	p.t.Helper()
	if resp := p.request(method, path, nil); resp.StatusCode != status {
		p.t.Errorf("%s %s: %s, want %d", method, path, resp.Status, status)
	}
}

func (p *panel) status() string {
	p.t.Helper()
	body, _ := io.ReadAll(p.request("GET", "/v1/agents/"+agentID, nil).Body)
	return strings.TrimSpace(string(body))
}

func (p *panel) exec(n int, script, stdin string) *lines {
	p.t.Helper()
	body, err := json.Marshal(map[string]any{"script": script, "user": me(), "timeout_ms": 60_000, "stdin": []byte(stdin)})
	if err != nil {
		p.t.Fatal(err)
	}
	return p.lines(p.request("PUT", commandPath(n), bytes.NewReader(body)))
}

func (p *panel) events(n int, after uint64) *lines {
	p.t.Helper()
	return p.lines(p.request("GET", fmt.Sprintf("%s/events?after=%d", commandPath(n), after), nil))
}

func (p *panel) lines(resp *http.Response) *lines {
	p.t.Helper()
	if resp.StatusCode != http.StatusOK {
		p.t.Fatalf("%s %s: %s", resp.Request.Method, resp.Request.URL.Path, resp.Status)
	}
	scanner := bufio.NewScanner(resp.Body)
	scanner.Buffer(nil, 2*protocol.MaxMessage)
	return &lines{t: p.t, body: resp.Body, scanner: scanner}
}

// lines is what a worker reads.
type lines struct {
	t       *testing.T
	body    io.Closer
	scanner *bufio.Scanner
	empty   int
}

type line struct {
	Type, ID, Stream, Outcome, Code, Reason string
	Seq                                     uint64
	Data                                    []byte
	Duplicate                               bool
	ExitCode                                *int `json:"exit_code"`
}

func (l *lines) next() line {
	l.t.Helper()
	for l.scanner.Scan() {
		if len(l.scanner.Bytes()) == 0 {
			l.empty++
			continue
		}
		var got line
		if err := json.Unmarshal(l.scanner.Bytes(), &got); err != nil {
			l.t.Fatalf("%s: %v", l.scanner.Text(), err)
		}
		return got
	}
	l.t.Fatalf("the stream ended: %v", l.scanner.Err())
	return line{}
}

// rest reads the output after number after, and the line that follows it.
func (l *lines) rest(after uint64) (string, line) {
	l.t.Helper()
	var output strings.Builder
	for {
		got := l.next()
		if got.Type != "output" {
			return output.String(), got
		}
		after++
		if got.Seq != after {
			l.t.Fatalf("event %d, want %d", got.Seq, after)
		}
		output.Write(got.Data)
	}
}

func (l *lines) wantEnd() {
	l.t.Helper()
	for l.scanner.Scan() {
		if l.scanner.Text() != "" {
			l.t.Errorf("there is more: %s", l.scanner.Text())
		}
	}
	if err := l.scanner.Err(); err != nil {
		l.t.Errorf("the stream did not end properly: %v", err)
	}
}

func (l *lines) close() { _ = l.body.Close() }

// fakeAgent is the agent's side of a connection.
type fakeAgent struct {
	p    *panel
	conn *websocket.Conn
}

func (p *panel) dial() *fakeAgent {
	p.t.Helper()
	conn, _, err := websocket.Dial(p.t.Context(), p.connectURL(), nil)
	if err != nil {
		p.t.Fatal(err)
	}
	conn.SetReadLimit(protocol.MaxMessage)
	p.t.Cleanup(func() { _ = conn.CloseNow() })
	return &fakeAgent{p: p, conn: conn}
}

func (p *panel) connectFake() *fakeAgent {
	p.t.Helper()
	previous := p.gateway.Load().session(agentID)
	a := p.dial()
	hello, _ := a.hello()
	a.send(hello)
	if m, ok := a.receive().(*protocol.Welcome); !ok || m.SessionID == "" {
		p.t.Fatalf("got %+v", m)
	}
	p.waitFor("the session", func() bool {
		s := p.gateway.Load().session(agentID)
		return s != nil && s != previous
	})
	return a
}

// hello reads the challenge and returns a correct answer.
func (a *fakeAgent) hello() (*protocol.Hello, string) {
	a.p.t.Helper()
	challenge, ok := a.receive().(*protocol.Challenge)
	if !ok {
		a.p.t.Fatal("no challenge")
	}
	signature, err := protocol.SignConnect(a.p.key, a.p.agents.URL, agentID, challenge.Nonce)
	if err != nil {
		a.p.t.Fatal(err)
	}
	return &protocol.Hello{Protocol: 1, AgentID: agentID, AgentVersion: "0.1.0", Signature: signature}, challenge.Nonce
}

func (a *fakeAgent) send(m protocol.Message) {
	a.p.t.Helper()
	data, err := protocol.Marshal(m)
	if err != nil {
		a.p.t.Fatal(err)
	}
	a.sendRaw(string(data))
}

func (a *fakeAgent) sendRaw(data string) {
	a.p.t.Helper()
	if err := a.conn.Write(a.p.t.Context(), websocket.MessageText, []byte(data)); err != nil {
		a.p.t.Error(err)
	}
}

func (a *fakeAgent) receive() protocol.Message {
	a.p.t.Helper()
	ctx, cancel := context.WithTimeout(a.p.t.Context(), 5*time.Second)
	defer cancel()
	_, data, err := a.conn.Read(ctx)
	if err != nil {
		a.p.t.Error(err)
		return nil
	}
	m, err := protocol.Unmarshal(data)
	if err != nil {
		a.p.t.Error(err)
	}
	return m
}

func (a *fakeAgent) closeCode() websocket.StatusCode {
	a.p.t.Helper()
	ctx, cancel := context.WithTimeout(a.p.t.Context(), 5*time.Second)
	defer cancel()
	for {
		if _, _, err := a.conn.Read(ctx); err != nil {
			return websocket.CloseStatus(err)
		}
	}
}

func (a *fakeAgent) wantClosedWithin(limit time.Duration) {
	a.p.t.Helper()
	ctx, cancel := context.WithTimeout(a.p.t.Context(), limit)
	defer cancel()
	if _, _, err := a.conn.Read(ctx); err == nil || ctx.Err() != nil {
		a.p.t.Errorf("not closed: %v", err)
	}
}

func id(n int) string { return fmt.Sprintf("00000000-0000-4000-8000-%012d", n) }

func commandPath(n int) string { return "/v1/agents/" + agentID + "/commands/" + id(n) }

func me() string {
	u, err := user.Current()
	if err != nil {
		panic(err)
	}
	return u.Username
}
