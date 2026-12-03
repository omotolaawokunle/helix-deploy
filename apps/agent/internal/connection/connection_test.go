package connection

import (
	"context"
	"crypto/ed25519"
	"crypto/tls"
	"crypto/x509"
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
	"sync/atomic"
	"testing"
	"time"

	"github.com/coder/websocket"

	"github.com/omotolaawokunle/helix-deploy/apps/agent/internal/executor"
	"github.com/omotolaawokunle/helix-deploy/apps/agent/internal/protocol"
	"github.com/omotolaawokunle/helix-deploy/apps/agent/internal/store"
)

const agentID = "agent-1"

func TestRunCommand(t *testing.T) {
	a := startAgent(t, nil)
	gw := a.accept()

	exec := a.command(1, "cat; echo err >&2; exit 3")
	exec.Stdin = []byte("in")
	gw.send(exec)

	if got := receive[*protocol.Accepted](gw); got.ID != id(1) || got.Duplicate {
		t.Errorf("got %+v", got)
	}
	output, exit := gw.result(1, 1)
	if output != "inerr\n" && output != "err\nin" {
		t.Errorf("output = %q", output)
	}
	if exit.Outcome != "exited" || exit.ExitCode == nil || *exit.ExitCode != 3 || exit.Signal != 0 || exit.Seq != 3 {
		t.Errorf("exit = %+v", exit)
	}
}

func TestRequests(t *testing.T) {
	a := startAgent(t, nil)
	gw := a.accept()

	rejected := func(m protocol.Message, n int, code executor.Code) {
		t.Helper()
		gw.send(m)
		if got := receive[*protocol.Rejected](gw); got.ID != id(n) || got.Request != protocol.Type(m) || got.Code != string(code) || got.Message == "" {
			t.Errorf("got %+v, want %s", got, code)
		}
	}

	rejected(&protocol.Resume{ID: id(1)}, 1, executor.UnknownCommand)
	rejected(&protocol.Cancel{ID: id(1)}, 1, executor.UnknownCommand)
	for _, ms := range []int64{0, -1, -1 << 63, 1<<63 - 1, 1 << 44} {
		exec := a.command(1, "true")
		exec.TimeoutMS = ms
		rejected(exec, 1, executor.Invalid)
	}

	gw.send(a.command(1, "exec sleep 30"))
	receive[*protocol.Accepted](gw)
	rejected(&protocol.Release{ID: id(1)}, 1, executor.StillRunning)

	gw.send(&protocol.Cancel{ID: id(1)})
	if _, exit := gw.result(1, 1); exit.Outcome != "cancelled" || exit.ExitCode != nil || exit.Signal != 15 {
		t.Errorf("exit = %+v", exit)
	}
	gw.send(&protocol.Release{ID: id(1)})
	rejected(a.command(1, "true"), 1, executor.Released)
}

// The same request again: nothing runs twice, and the events start from the beginning.
func TestDuplicate(t *testing.T) {
	a := startAgent(t, nil)
	gw := a.accept()
	log := filepath.Join(t.TempDir(), "log")
	exec := a.command(1, "echo ran | tee -a "+log)

	for i := range 2 {
		gw.send(exec)
		if got := receive[*protocol.Accepted](gw); got.Duplicate != (i == 1) {
			t.Errorf("request %d: duplicate = %v", i+1, got.Duplicate)
		}
		if output, _ := gw.result(1, 1); output != "ran\n" {
			t.Errorf("request %d: output = %q", i+1, output)
		}
	}
	if data, _ := os.ReadFile(log); string(data) != "ran\n" {
		t.Errorf("log = %q", data)
	}
}

// The connection is lost again and again while a command writes.
func TestContinueAfterLostConnections(t *testing.T) {
	a := startAgent(t, nil)
	gw := a.accept()
	gw.send(a.command(1, "i=0; while [ $i -lt 300 ]; do i=$((i+1)); echo line $i; sleep 0.002; done"))
	receive[*protocol.Accepted](gw)

	var output strings.Builder
	var last uint64
	for drops := 0; ; {
		m := gw.next()
		if exit, ok := m.(*protocol.Exit); ok {
			if exit.Seq != last+1 {
				t.Errorf("exit has number %d after %d", exit.Seq, last)
			}
			if drops < 5 {
				t.Errorf("only %d lost connections", drops)
			}
			break
		}
		ev := m.(*protocol.Output)
		if ev.Seq != last+1 {
			t.Fatalf("event %d after %d", ev.Seq, last)
		}
		last = ev.Seq
		output.Write(ev.Data)

		if last%25 == 0 && drops < 5 {
			drops++
			_ = gw.conn.CloseNow()
			gw = a.accept()
			gw.send(&protocol.Resume{ID: id(1), After: last})
		}
	}

	var want strings.Builder
	for i := range 300 {
		fmt.Fprintln(&want, "line", i+1)
	}
	if output.String() != want.String() {
		t.Error("output is missing or repeated")
	}
}

func TestCommandEndsWhileDisconnected(t *testing.T) {
	a := startAgent(t, nil)
	gw := a.accept()
	done := filepath.Join(t.TempDir(), "done")
	gw.send(a.command(1, "echo start; sleep 0.3; echo end; touch "+done))
	receive[*protocol.Accepted](gw)
	_ = gw.conn.CloseNow()

	waitForFile(t, done)
	gw = a.accept()
	// Nothing is sent before it is asked for: the first answer is to this.
	gw.send(&protocol.Cancel{ID: id(9)})
	receive[*protocol.Rejected](gw)

	gw.send(&protocol.Resume{ID: id(1), After: 1})
	if output, exit := gw.result(1, 2); output != "end\n" || exit.Outcome != "exited" {
		t.Errorf("output = %q, exit = %+v", output, exit)
	}
	// The exit comes even if more was seen than there is.
	gw.send(&protocol.Resume{ID: id(1), After: 99})
	if exit := receive[*protocol.Exit](gw); exit.Seq != 3 {
		t.Errorf("exit = %+v", exit)
	}
}

// After each resume the events start from the asked position, following at most some that
// were already on their way. No two streams of a command run at once.
func TestResumeReplacesStream(t *testing.T) {
	a := startAgent(t, nil)
	gw := a.accept()
	// More than fits in the network's buffers, so that a stream is in the middle of sending
	// when the next one is asked for.
	gw.send(a.command(1, "head -c 20000000 /dev/zero"))
	receive[*protocol.Accepted](gw)

	const resumes = 10
	for range resumes {
		time.Sleep(20 * time.Millisecond)
		gw.send(&protocol.Resume{ID: id(1), After: 2})
	}

	restarts, last := 0, uint64(0)
	for {
		m := gw.next()
		if exit, ok := m.(*protocol.Exit); ok {
			if exit.Seq != last+1 {
				t.Errorf("exit has number %d after %d", exit.Seq, last)
			}
			break
		}
		seq := m.(*protocol.Output).Seq
		switch seq {
		case last + 1:
		case 3:
			restarts++
		default:
			t.Fatalf("event %d after %d", seq, last)
		}
		last = seq
	}
	if restarts > resumes {
		t.Errorf("%d restarts after %d resumes", restarts, resumes)
	}
}

func TestManyCommandsAtOnce(t *testing.T) {
	a := startAgent(t, nil)
	gw := a.accept()
	const commands = 20
	for i := range commands {
		gw.send(a.command(i, "head -c 200000 /dev/zero"))
	}

	size, next := map[string]int{}, map[string]uint64{}
	for exits := 0; exits < commands; {
		switch m := gw.next().(type) {
		case *protocol.Accepted:
		case *protocol.Output:
			next[m.ID]++
			if m.Seq != next[m.ID] {
				t.Fatalf("event %d of %s, want %d", m.Seq, m.ID, next[m.ID])
			}
			size[m.ID] += len(m.Data)
		case *protocol.Exit:
			exits++
			if size[m.ID] != 200000 {
				t.Errorf("%d bytes from %s", size[m.ID], m.ID)
			}
		default:
			t.Fatalf("got %#v", m)
		}
	}
}

func TestMessagesThatAreRefused(t *testing.T) {
	for name, send := range map[string]func(*gateway){
		"unknown type":    func(gw *gateway) { gw.sendRaw(websocket.MessageText, `{"type":"dance"}`) },
		"not JSON":        func(gw *gateway) { gw.sendRaw(websocket.MessageText, `hello`) },
		"not text":        func(gw *gateway) { gw.sendRaw(websocket.MessageBinary, `{"type":"cancel","id":"x"}`) },
		"not for agents":  func(gw *gateway) { gw.send(&protocol.Accepted{ID: "x"}) },
		"second greeting": func(gw *gateway) { gw.send(&protocol.Welcome{SessionID: "x"}) },
	} {
		t.Run(name, func(t *testing.T) {
			a := startAgent(t, nil)
			gw := a.accept()
			send(gw)
			if got := gw.closeCode(); got != protocol.CloseMalformed {
				t.Errorf("closed with %d, want %d", got, protocol.CloseMalformed)
			}
			a.accept() // It comes back.
		})
	}
}

func TestHandshakeThatIsRefused(t *testing.T) {
	for name, tt := range map[string]struct {
		challenge *protocol.Challenge
		want      websocket.StatusCode
	}{
		"other version": {&protocol.Challenge{Protocols: []int{2, 3}, Nonce: protocol.NewNonce()}, protocol.CloseNoVersion},
		"bad nonce":     {&protocol.Challenge{Protocols: []int{1}, Nonce: "sign this\nplease"}, protocol.CloseMalformed},
	} {
		t.Run(name, func(t *testing.T) {
			a := startAgent(t, nil)
			gw := a.connection()
			gw.send(tt.challenge)
			if got := gw.closeCode(); got != tt.want {
				t.Errorf("closed with %d, want %d", got, tt.want)
			}
		})
	}
}

func TestWhenToReconnect(t *testing.T) {
	for code, waits := range map[websocket.StatusCode]bool{
		websocket.StatusGoingAway:     false,
		websocket.StatusTryAgainLater: false,
		protocol.CloseMalformed:       false,
		protocol.CloseUnauthorized:    true,
		protocol.CloseNoVersion:       true,
		protocol.CloseReplaced:        true,
	} {
		t.Run(code.String(), func(t *testing.T) {
			a := startAgent(t, nil)
			gw := a.accept()
			_ = gw.conn.Close(code, "")

			select {
			case <-a.connections:
				if waits {
					t.Error("reconnected at once")
				}
			case <-time.After(300 * time.Millisecond):
				if !waits {
					t.Error("did not reconnect")
				}
			}
		})
	}
}

// The reason must not get lost because a write fails at the same time.
func TestReplacedWhileSending(t *testing.T) {
	a := startAgent(t, nil)
	gw := a.accept()
	gw.send(a.command(1, "while :; do echo noise; done"))
	receive[*protocol.Accepted](gw)
	gw.next()
	_ = gw.conn.Close(protocol.CloseReplaced, "")

	select {
	case <-a.connections:
		t.Error("reconnected at once")
	case <-time.After(500 * time.Millisecond):
	}
}

func TestWaitsGrow(t *testing.T) {
	var attempts atomic.Int32
	server := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, _ *http.Request) {
		attempts.Add(1)
		http.Error(w, "down", http.StatusBadGateway)
	}))
	defer server.Close()

	a := newAgent(t, server.URL, nil)
	a.client.firstRetry, a.client.maxRetry = 10*time.Millisecond, 200*time.Millisecond
	a.run()
	time.Sleep(time.Second)

	// On average 5+10+20+40+80 ms and then 100 ms each. Without growing it would be 200.
	if got := attempts.Load(); got < 5 || got > 40 {
		t.Errorf("%d attempts in a second", got)
	}
}

func TestSilentGateway(t *testing.T) {
	a := startAgent(t, func(c *Client) { c.timings.idle = 300 * time.Millisecond })
	gw := a.accept()

	// Pings keep the connection open. They are only answered while reading.
	reading := gw.conn.CloseRead(t.Context())
	for range 8 {
		time.Sleep(100 * time.Millisecond)
		if err := gw.conn.Ping(t.Context()); err != nil {
			t.Fatalf("closed in spite of pings: %v", err)
		}
	}

	select {
	case <-reading.Done():
	case <-time.After(2 * time.Second):
		t.Error("the connection stayed open without any sign of life")
	}
	a.accept()
}

// Stopping the agent ends its commands, and the panel hears about it.
func TestStop(t *testing.T) {
	a := startAgent(t, nil)
	gw := a.accept()
	gw.send(a.command(1, "echo started; exec sleep 30"))
	receive[*protocol.Accepted](gw)
	receive[*protocol.Output](gw)

	stopped := make(chan struct{})
	go func() {
		a.exec.Stop()
		a.stop()
		close(stopped)
	}()

	if exit := receive[*protocol.Exit](gw); exit.Outcome != "lost" || exit.ExitCode != nil || exit.Message == "" {
		t.Errorf("exit = %+v", exit)
	}
	if got := gw.closeCode(); got != websocket.StatusGoingAway {
		t.Errorf("closed with %d, want %d", got, websocket.StatusGoingAway)
	}
	select {
	case <-stopped:
	case <-time.After(5 * time.Second):
		t.Error("Run did not return")
	}
}

func TestConfigThatIsRefused(t *testing.T) {
	_, key, _ := ed25519.GenerateKey(nil)
	good := Config{PanelURL: "https://panel.example.com", ConnectURL: "wss://panel.example.com/agent/v1/connect", AgentID: agentID, Key: key}
	if _, err := New(good, nil, slog.Default()); err != nil {
		t.Fatalf("a good configuration was refused: %v", err)
	}

	for name, change := range map[string]func(*Config){
		"panel without TLS":   func(c *Config) { c.PanelURL = "http://panel.example.com" },
		"connect without TLS": func(c *Config) { c.ConnectURL = "ws://panel.example.com/agent" },
		"other host":          func(c *Config) { c.ConnectURL = "wss://evil.example.com/agent" },
		"other port":          func(c *Config) { c.ConnectURL = "wss://panel.example.com:8443/agent" },
		"not a WebSocket":     func(c *Config) { c.ConnectURL = "https://panel.example.com/agent" },
		"no key":              func(c *Config) { c.Key = nil },
	} {
		cfg := good
		change(&cfg)
		if _, err := New(cfg, nil, slog.Default()); err == nil {
			t.Errorf("%s: no error", name)
		}
	}
}

func TestRedirectIsNotFollowed(t *testing.T) {
	var reached atomic.Bool
	other := httptest.NewServer(http.HandlerFunc(func(http.ResponseWriter, *http.Request) { reached.Store(true) }))
	defer other.Close()
	var redirects atomic.Int32
	server := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		redirects.Add(1)
		http.Redirect(w, r, other.URL, http.StatusTemporaryRedirect)
	}))
	defer server.Close()

	newAgent(t, server.URL, nil).run()
	for redirects.Load() < 2 {
		time.Sleep(5 * time.Millisecond)
	}
	if reached.Load() {
		t.Error("followed a redirect")
	}
}

func TestCertificates(t *testing.T) {
	for _, trusted := range []bool{true, false} {
		t.Run(fmt.Sprint("trusted=", trusted), func(t *testing.T) {
			var reached atomic.Bool
			server := httptest.NewUnstartedServer(http.HandlerFunc(func(http.ResponseWriter, *http.Request) { reached.Store(true) }))
			server.Config.ErrorLog = slog.NewLogLogger(slog.DiscardHandler, slog.LevelError)
			server.EnableHTTP2 = true // As real proxies do; the agent must not choose it.
			server.StartTLS()
			defer server.Close()

			var config *tls.Config
			if trusted {
				config = &tls.Config{RootCAs: x509.NewCertPool()}
				config.RootCAs.AddCert(server.Certificate())
			}
			newAgent(t, server.URL, config).run()
			time.Sleep(200 * time.Millisecond)
			if reached.Load() != trusted {
				t.Errorf("reached the server: %v", reached.Load())
			}
		})
	}
}

// Helpers.

// agent is a real client and executor, connecting to a gateway that the test plays.
type agent struct {
	t           *testing.T
	client      *Client
	exec        *executor.Executor
	origin      string
	public      ed25519.PublicKey
	user        string
	connections chan *websocket.Conn
	run, stop   func()
}

func newAgent(t *testing.T, url string, config *tls.Config) *agent {
	t.Helper()
	me, err := user.Current()
	if err != nil {
		t.Fatal(err)
	}
	s, err := store.Open(t.TempDir())
	if err != nil {
		t.Fatal(err)
	}
	log := slog.New(slog.DiscardHandler)
	exec := executor.New(s, []string{me.Username}, log)

	public, private, _ := ed25519.GenerateKey(nil)
	client, err := New(Config{
		PanelURL:   url,
		ConnectURL: "ws" + strings.TrimPrefix(url, "http") + "/agent/v1/connect",
		AgentID:    agentID,
		Key:        private,
		Version:    "0.1.0",
		TLS:        config,
	}, exec, log)
	if err != nil {
		t.Fatal(err)
	}
	client.firstRetry, client.maxRetry = 5*time.Millisecond, 20*time.Millisecond
	client.drain = 500 * time.Millisecond

	ctx, cancel := context.WithCancel(context.Background())
	ended := make(chan struct{})
	a := &agent{t: t, client: client, exec: exec, origin: url, public: public, user: me.Username}
	a.run = func() { go func() { defer close(ended); client.Run(ctx) }() }
	a.stop = func() { cancel(); <-ended }
	t.Cleanup(func() {
		exec.Stop()
		a.stop()
		_ = s.Close()
	})
	return a
}

func startAgent(t *testing.T, change func(*Client)) *agent {
	t.Helper()
	connections := make(chan *websocket.Conn)
	server := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.URL.Path != "/agent/v1/connect" || r.UserAgent() != "helix-agent/0.1.0" {
			t.Errorf("request for %s by %q", r.URL.Path, r.UserAgent())
		}
		conn, err := websocket.Accept(w, r, nil)
		if err != nil {
			return
		}
		conn.SetReadLimit(protocol.MaxMessage)
		select {
		case connections <- conn:
		case <-t.Context().Done():
			_ = conn.CloseNow()
		}
	}))
	t.Cleanup(server.Close)

	a := newAgent(t, server.URL, nil)
	a.connections = connections
	if change != nil {
		change(a.client)
	}
	a.run()
	return a
}

func (a *agent) command(n int, script string) *protocol.Exec {
	return &protocol.Exec{ID: id(n), Script: script, User: a.user, TimeoutMS: 20_000}
}

// connection waits for the agent to connect.
func (a *agent) connection() *gateway {
	a.t.Helper()
	select {
	case conn := <-a.connections:
		a.t.Cleanup(func() { _ = conn.CloseNow() })
		return &gateway{t: a.t, conn: conn}
	case <-time.After(5 * time.Second):
		a.t.Fatal("the agent did not connect")
		return nil
	}
}

// accept waits for the agent to connect and checks who it is.
func (a *agent) accept() *gateway {
	a.t.Helper()
	gw := a.connection()
	nonce := protocol.NewNonce()
	gw.send(&protocol.Challenge{Protocols: []int{1, 2}, Nonce: nonce})

	hello := receive[*protocol.Hello](gw)
	if hello.Protocol != 1 || hello.AgentID != agentID || hello.AgentVersion != "0.1.0" {
		a.t.Errorf("hello = %+v", hello)
	}
	if !protocol.VerifyConnect(a.public, a.origin, agentID, nonce, hello.Signature) {
		a.t.Error("the signature is wrong")
	}
	gw.send(&protocol.Welcome{SessionID: "session-1"})
	return gw
}

type gateway struct {
	t    *testing.T
	conn *websocket.Conn
}

func (gw *gateway) send(m protocol.Message) {
	gw.t.Helper()
	if err := write(gw.t.Context(), gw.conn, m); err != nil {
		gw.t.Fatal(err)
	}
}

func (gw *gateway) sendRaw(kind websocket.MessageType, data string) {
	gw.t.Helper()
	if err := gw.conn.Write(gw.t.Context(), kind, []byte(data)); err != nil {
		gw.t.Fatal(err)
	}
}

func (gw *gateway) next() protocol.Message {
	gw.t.Helper()
	ctx, cancel := context.WithTimeout(gw.t.Context(), 10*time.Second)
	defer cancel()
	m, err := read(ctx, gw.conn)
	if err != nil {
		gw.t.Fatal(err)
	}
	return m
}

func receive[M protocol.Message](gw *gateway) M {
	gw.t.Helper()
	m := gw.next()
	want, ok := m.(M)
	if !ok {
		gw.t.Fatalf("got %#v, want %T", m, want)
	}
	return want
}

// result reads the events of a command, from number first up to the exit.
func (gw *gateway) result(n int, first uint64) (string, *protocol.Exit) {
	gw.t.Helper()
	var output strings.Builder
	for seq := first; ; seq++ {
		switch m := gw.next().(type) {
		case *protocol.Output:
			if m.ID != id(n) || m.Seq != seq {
				gw.t.Fatalf("got event %d of %s, want %d of %s", m.Seq, m.ID, seq, id(n))
			}
			output.Write(m.Data)
		case *protocol.Exit:
			if m.ID != id(n) || m.Seq != seq {
				gw.t.Fatalf("got exit %d of %s, want %d of %s", m.Seq, m.ID, seq, id(n))
			}
			return output.String(), m
		default:
			gw.t.Fatalf("got %#v", m)
		}
	}
}

func (gw *gateway) closeCode() websocket.StatusCode {
	gw.t.Helper()
	ctx, cancel := context.WithTimeout(gw.t.Context(), 5*time.Second)
	defer cancel()
	for {
		_, _, err := gw.conn.Read(ctx)
		if err == nil {
			continue
		}
		if errors.Is(err, io.EOF) && websocket.CloseStatus(err) == -1 {
			gw.t.Fatal("the connection was cut without a reason")
		}
		return websocket.CloseStatus(err)
	}
}

func id(n int) string { return fmt.Sprintf("00000000-0000-4000-8000-%012d", n) }

func waitForFile(t *testing.T, path string) {
	t.Helper()
	for range 500 {
		if _, err := os.Stat(path); err == nil {
			return
		}
		time.Sleep(10 * time.Millisecond)
	}
	t.Fatalf("%s did not appear", path)
}
