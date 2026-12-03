package agent

import (
	"bufio"
	"bytes"
	"context"
	"crypto/ed25519"
	"encoding/json"
	"encoding/pem"
	"errors"
	"io"
	"log/slog"
	"net/http"
	"net/http/httptest"
	"os"
	"os/user"
	"path/filepath"
	"slices"
	"strings"
	"sync"
	"testing"
	"time"

	"github.com/omotolaawokunle/helix-deploy/apps/agent/internal/gateway"
	"github.com/omotolaawokunle/helix-deploy/apps/agent/internal/protocol"
)

const (
	agentID = "00000000-0000-4000-8000-000000001000"
	secret  = "0123456789abcdef0123456789abcdef"
)

func TestEnroll(t *testing.T) {
	p := newPanel(t, false)
	paths := newPaths(t)
	cfg := p.enroll(paths, "token-1")
	if !slices.Equal(cfg.Users, []string{"deploy"}) {
		t.Errorf("users = %v, want only deploy", cfg.Users)
	}

	id, err := loadIdentity(paths.Data)
	if err != nil || id.AgentID != agentID || id.PanelURL != p.URL {
		t.Errorf("identity = %+v, %v", id, err)
	}
	key, err := id.key()
	if err != nil || !p.keys["token-1"].Equal(key.Public()) {
		t.Errorf("the saved key is not the one the panel has: %v", err)
	}

	for path, want := range map[string]os.FileMode{paths.Data: 0o700, filepath.Join(paths.Data, identityFile): 0o600} {
		if info, err := os.Stat(path); err != nil || info.Mode().Perm() != want {
			t.Errorf("%s: %v, %v, want %v", path, info.Mode(), err, want)
		}
	}
	entries, _ := os.ReadDir(paths.Data)
	for _, entry := range entries {
		data, _ := os.ReadFile(filepath.Join(paths.Data, entry.Name()))
		if strings.Contains(string(data), "token-1") {
			t.Errorf("%s has the token", entry.Name())
		}
	}

	// The same command again must not fail because the token was used.
	p.enroll(paths, "token-1")
	if p.requests != 1 {
		t.Errorf("%d requests, want 1", p.requests)
	}
}

func TestEnrollWhenAnswerIsLost(t *testing.T) {
	p := newPanel(t, false)
	paths := newPaths(t)
	p.loseAnswer = true
	if _, err := Enroll(t.Context(), paths, Enrolment{PanelURL: p.URL, Token: "token-1"}); err == nil {
		t.Fatal("no error")
	}
	if _, err := loadIdentity(paths.Data); !errors.Is(err, ErrNotEnrolled) {
		t.Errorf("%v, want ErrNotEnrolled", err)
	}
	p.enroll(paths, "token-1") // The panel refuses this if the key is another one.

	// With another token it is another enrolment, which needs its own key.
	p.loseAnswer = true
	if _, err := Enroll(t.Context(), paths, Enrolment{PanelURL: p.URL, Token: "token-2"}); err == nil {
		t.Fatal("no error")
	}
	p.enroll(paths, "token-3")
	if p.keys["token-2"].Equal(p.keys["token-3"]) {
		t.Error("two tokens were used with the same key")
	}
}

func TestEnrollAgain(t *testing.T) {
	p := newPanel(t, false)
	paths := newPaths(t)
	if _, err := Enroll(t.Context(), paths, Enrolment{PanelURL: p.URL, Token: "token-1", Users: []string{"root", "deploy"}}); err != nil {
		t.Fatal(err)
	}
	before, _ := loadIdentity(paths.Data)

	// A failure leaves everything as it was.
	_, err := Enroll(t.Context(), paths, Enrolment{PanelURL: p.URL, Token: "expired", Users: []string{"other"}})
	if err == nil || !strings.Contains(err.Error(), "expired") {
		t.Errorf("err = %v", err)
	}
	if after, _ := loadIdentity(paths.Data); after.AgentID != before.AgentID || !bytes.Equal(after.Seed, before.Seed) {
		t.Error("the identity has changed")
	}
	if cfg, err := LoadConfig(paths.Config); err != nil || !slices.Equal(cfg.Users, []string{"root", "deploy"}) {
		t.Errorf("configuration = %+v, %v", cfg, err)
	}

	if cfg := p.enroll(paths, "token-2"); !slices.Equal(cfg.Users, []string{"root", "deploy"}) {
		t.Errorf("users = %v, want the configured ones", cfg.Users)
	}
	if after, _ := loadIdentity(paths.Data); bytes.Equal(after.Seed, before.Seed) {
		t.Error("the key is still the old one")
	}
}

func TestEnrolmentThatIsRefused(t *testing.T) {
	t.Run("by us", func(t *testing.T) {
		p := newPanel(t, false)
		for name, e := range map[string]Enrolment{
			"no token":          {PanelURL: p.URL},
			"token with a line": {PanelURL: p.URL, Token: "a\nb"},
			"no TLS":            {PanelURL: "http://panel.example.com", Token: "token-1"},
			"no panel":          {Token: "token-1"},
			"relative CA file":  {PanelURL: p.URL, Token: "token-1", CAFile: "ca.pem"},
			"missing CA file":   {PanelURL: p.URL, Token: "token-1", CAFile: "/nonexistent/ca.pem"},
		} {
			if _, err := Enroll(t.Context(), newPaths(t), e); err == nil {
				t.Errorf("%s: no error", name)
			}
		}
		if p.requests != 0 {
			t.Errorf("%d requests were sent", p.requests)
		}
	})

	for name, answer := range map[string]http.HandlerFunc{
		"redirect": func(w http.ResponseWriter, r *http.Request) {
			http.Redirect(w, r, "/elsewhere", http.StatusTemporaryRedirect)
		},
		"used token":   func(w http.ResponseWriter, _ *http.Request) { w.WriteHeader(http.StatusConflict) },
		"not JSON":     func(w http.ResponseWriter, _ *http.Request) { _, _ = io.WriteString(w, "<html>") },
		"bad agent ID": func(w http.ResponseWriter, r *http.Request) { sendAnswer(w, "../x", "ws://"+r.Host+"/") },
		"other host":   func(w http.ResponseWriter, _ *http.Request) { sendAnswer(w, agentID, "wss://other.example.com/") },
	} {
		t.Run(name, func(t *testing.T) {
			requests := 0
			server := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
				requests++
				answer(w, r)
			}))
			defer server.Close()
			paths := newPaths(t)
			if _, err := Enroll(t.Context(), paths, Enrolment{PanelURL: server.URL, Token: "token-1"}); err == nil {
				t.Error("no error")
			}
			if _, err := loadIdentity(paths.Data); !errors.Is(err, ErrNotEnrolled) {
				t.Errorf("%v, want ErrNotEnrolled", err)
			}
			if requests != 1 {
				t.Errorf("%d requests, want 1", requests)
			}
		})
	}
}

func TestLoadConfig(t *testing.T) {
	path := filepath.Join(t.TempDir(), "config.json")
	for content, ok := range map[string]bool{
		`{"users":["deploy","root"]}`:                  true,
		`{"users":["deploy"],"ca_file":"/etc/ca.pem"}`: true,
		`{"users":[]}`:                         false,
		`{}`:                                   false,
		`{"users":[""]}`:                       false,
		`{"users":["deploy"],"user":["root"]}`: false,
		`{"users":["deploy"],"ca_file":"ca.pem"}`: false,
		`{"users":["deploy"`:                      false,
	} {
		if err := os.WriteFile(path, []byte(content), 0o600); err != nil {
			t.Fatal(err)
		}
		if _, err := LoadConfig(path); (err == nil) != ok {
			t.Errorf("%s: %v", content, err)
		}
	}
}

// Over TLS with a private certificate authority, as on a real server.
func TestRun(t *testing.T) {
	p := newPanel(t, true)
	paths := newPaths(t)
	_, err := Enroll(t.Context(), paths, Enrolment{PanelURL: p.URL, Token: "token-1", Users: []string{me(t)}, CAFile: p.caFile})
	if err != nil {
		t.Fatal(err)
	}

	stop, _ := p.start(paths, nil)
	if got := p.exec(1, "echo hello"); !strings.Contains(got, `"exit_code":0`) {
		t.Errorf("got %s", got)
	}

	// Stopping reports what happened to the running command, even if that takes longer than
	// the 5 seconds for sending the last events.
	ready := filepath.Join(t.TempDir(), "ready")
	result := make(chan string, 1)
	go func() { result <- p.exec(2, "trap 'sleep 6; exit' TERM; touch '"+ready+"'; sleep 30 & wait") }()
	p.waitUntil("the command runs", func() bool { _, err := os.Stat(ready); return err == nil })
	stop()
	if got := <-result; !strings.Contains(got, `"outcome":"lost"`) {
		t.Errorf("got %s", got)
	}
}

func TestRestart(t *testing.T) {
	p := newPanel(t, false)
	paths := newPaths(t)
	if _, err := Enroll(t.Context(), paths, Enrolment{PanelURL: p.URL, Token: "token-1", Users: []string{me(t)}}); err != nil {
		t.Fatal(err)
	}

	restart := make(chan struct{})
	_, ended := p.start(paths, restart)

	result := make(chan string, 1)
	go func() { result <- p.exec(1, "sleep 1; echo done") }()
	p.waitUntil("the command runs", func() bool { return p.commandExists(paths, 1) })
	close(restart)
	if got := <-result; !strings.Contains(got, `"outcome":"exited"`) {
		t.Errorf("got %s", got)
	}
	select {
	case <-ended:
	case <-time.After(5 * time.Second):
		t.Error("the agent did not end by itself")
	}
}

func TestRunWithoutIdentity(t *testing.T) {
	paths := newPaths(t)
	if err := (Config{Users: []string{"deploy"}}).save(paths.Config); err != nil {
		t.Fatal(err)
	}
	if err := Run(t.Context(), paths, nil, slog.New(slog.DiscardHandler)); !errors.Is(err, ErrNotEnrolled) {
		t.Errorf("%v, want ErrNotEnrolled", err)
	}
}

// Helpers.

// panel has a real gateway, and plays Laravel.
type panel struct {
	*httptest.Server
	t       *testing.T
	gateway *gateway.Gateway
	caFile  string

	mu         sync.Mutex
	keys       map[string]ed25519.PublicKey // By token.
	requests   int
	loseAnswer bool
}

func newPanel(t *testing.T, useTLS bool) *panel {
	t.Helper()
	p := &panel{t: t, keys: make(map[string]ed25519.PublicKey)}
	mux := http.NewServeMux()
	mux.HandleFunc("POST /api/v1/agent/enroll", p.serveEnroll)
	mux.HandleFunc("/agent/", func(w http.ResponseWriter, r *http.Request) { p.gateway.AgentHandler().ServeHTTP(w, r) })
	mux.HandleFunc("/v1/", func(w http.ResponseWriter, r *http.Request) { p.gateway.WorkerHandler().ServeHTTP(w, r) })
	if useTLS {
		p.Server = httptest.NewTLSServer(mux)
		p.caFile = filepath.Join(t.TempDir(), "ca.pem")
		data := pem.EncodeToMemory(&pem.Block{Type: "CERTIFICATE", Bytes: p.Certificate().Raw})
		if err := os.WriteFile(p.caFile, data, 0o600); err != nil {
			t.Fatal(err)
		}
	} else {
		p.Server = httptest.NewServer(mux)
	}

	var err error
	p.gateway, err = gateway.New(gateway.Config{PanelURL: p.URL, Secret: secret, Authorizer: p}, slog.New(slog.DiscardHandler))
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { p.gateway.Stop(); p.Close() })
	return p
}

func (p *panel) serveEnroll(w http.ResponseWriter, r *http.Request) {
	var req struct {
		Token     string `json:"token"`
		PublicKey []byte `json:"public_key"`
		Signature []byte `json:"signature"`
		OS        string `json:"os"`
	}
	if err := json.NewDecoder(r.Body).Decode(&req); err != nil {
		p.t.Error(err)
	}
	if !protocol.VerifyEnroll(req.PublicKey, req.Token, req.Signature) || req.OS == "" {
		p.t.Error("the request is not correct")
	}

	p.mu.Lock()
	defer p.mu.Unlock()
	p.requests++
	if !strings.HasPrefix(req.Token, "token-") {
		w.WriteHeader(http.StatusUnauthorized)
		return
	}
	if known, used := p.keys[req.Token]; used && !known.Equal(ed25519.PublicKey(req.PublicKey)) {
		w.WriteHeader(http.StatusConflict)
		return
	}
	p.keys[req.Token] = req.PublicKey
	if p.loseAnswer {
		p.loseAnswer = false
		panic(http.ErrAbortHandler) // Closes the connection.
	}
	scheme := "ws"
	if r.TLS != nil {
		scheme = "wss"
	}
	sendAnswer(w, agentID, scheme+"://"+r.Host+"/agent/v1/connect")
}

func sendAnswer(w http.ResponseWriter, id, connectURL string) {
	_ = json.NewEncoder(w).Encode(map[string]string{"agent_id": id, "connect_url": connectURL})
}

// Authorize implements gateway.Authorizer.
func (p *panel) Authorize(context.Context, gateway.AgentInfo) (ed25519.PublicKey, error) {
	p.mu.Lock()
	defer p.mu.Unlock()
	return p.keys["token-1"], nil
}

func (p *panel) enroll(paths Paths, token string) Config {
	p.t.Helper()
	cfg, err := Enroll(p.t.Context(), paths, Enrolment{PanelURL: p.URL, Token: token})
	if err != nil {
		p.t.Fatal(err)
	}
	return cfg
}

// start runs the agent and waits until it is connected. Stop also waits for it to end.
func (p *panel) start(paths Paths, restart <-chan struct{}) (stop func(), ended <-chan struct{}) {
	p.t.Helper()
	ctx, cancel := context.WithCancel(context.Background())
	done := make(chan struct{})
	go func() {
		defer close(done)
		if err := run(ctx, paths, restart, slog.New(slog.DiscardHandler), 100*time.Millisecond); err != nil {
			p.t.Error(err)
		}
	}()
	stop = func() { cancel(); <-done }
	p.t.Cleanup(stop)

	p.waitUntil("the agent is connected", func() bool {
		resp := p.request("GET", "/v1/agents/"+agentID, nil)
		defer resp.Body.Close()
		body, _ := io.ReadAll(resp.Body)
		return strings.Contains(string(body), `"connected":true`)
	})
	return stop, done
}

func (p *panel) request(method, path string, body io.Reader) *http.Response {
	req, _ := http.NewRequest(method, p.URL+path, body)
	req.Header.Set("Authorization", "Bearer "+secret)
	resp, err := p.Client().Do(req)
	if err != nil {
		p.t.Error(err)
		return &http.Response{Body: http.NoBody}
	}
	return resp
}

// exec runs a command and returns the last line.
func (p *panel) exec(n int, script string) string {
	body, _ := json.Marshal(map[string]any{"script": script, "user": me(p.t), "timeout_ms": 60_000})
	resp := p.request("PUT", "/v1/agents/"+agentID+"/commands/"+commandID(n), bytes.NewReader(body))
	defer resp.Body.Close()
	last := ""
	for lines := bufio.NewScanner(resp.Body); lines.Scan(); {
		if lines.Text() != "" {
			last = lines.Text()
		}
	}
	return last
}

func (p *panel) commandExists(paths Paths, n int) bool {
	_, err := os.Stat(filepath.Join(paths.Data, "commands", commandID(n), "command.json"))
	return err == nil
}

func (p *panel) waitUntil(what string, done func() bool) {
	p.t.Helper()
	for deadline := time.Now().Add(10 * time.Second); time.Now().Before(deadline); time.Sleep(10 * time.Millisecond) {
		if done() {
			return
		}
	}
	p.t.Fatalf("waited too long until %s", what)
}

func commandID(n int) string { return agentID[:len(agentID)-1] + string(rune('0'+n)) }

func newPaths(t *testing.T) Paths {
	dir := t.TempDir()
	return Paths{Config: filepath.Join(dir, "etc", "config.json"), Data: filepath.Join(dir, "data")}
}

func me(t *testing.T) string {
	u, err := user.Current()
	if err != nil {
		t.Fatal(err)
	}
	return u.Username
}
