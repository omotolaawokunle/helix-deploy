package main

import (
	"context"
	"crypto/ed25519"
	"encoding/json"
	"io"
	"log/slog"
	"net"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"strings"
	"testing"
	"time"

	"github.com/coder/websocket"

	"github.com/omotolaawokunle/helix-deploy/apps/agent/internal/protocol"
)

const (
	secret  = "0123456789abcdef0123456789abcdef"
	agentID = "00000000-0000-4000-8000-000000001000"
)

var key = ed25519.NewKeyFromSeed([]byte(secret))

func TestRun(t *testing.T) {
	ctx, cancel := context.WithCancel(t.Context())
	defer cancel()
	addresses := make(chan [2]string, 1)
	ended := make(chan error, 1)
	go func() {
		ended <- run(ctx, environment(t, nil), slog.New(slog.DiscardHandler), func(agents, workers net.Addr) {
			addresses <- [2]string{"http://" + agents.String(), "http://" + workers.String()}
		})
	}()

	var agents, workers string
	select {
	case a := <-addresses:
		agents, workers = a[0], a[1]
	case err := <-ended:
		t.Fatal(err)
	}

	for _, tt := range []struct {
		url  string
		want int
	}{
		{agents + "/agent/install.sh", http.StatusOK},
		{agents + "/agent/v1/download/linux/amd64", http.StatusOK},
		{agents + "/agent/v1/connect", http.StatusUpgradeRequired}, // Not a WebSocket.
		{workers + "/v1/agents/a", http.StatusOK},
		// Each part is only on its own port.
		{agents + "/v1/agents/a", http.StatusNotFound},
		{workers + "/agent/install.sh", http.StatusNotFound},
	} {
		req, _ := http.NewRequest("GET", tt.url, nil)
		req.Header.Set("Authorization", "Bearer "+secret)
		resp, err := http.DefaultClient.Do(req)
		if err != nil {
			t.Fatal(err)
		}
		_ = resp.Body.Close()
		if resp.StatusCode != tt.want {
			t.Errorf("%s: %s, want %d", tt.url, resp.Status, tt.want)
		}
	}

	// A worker that is reading must be told that it has to come back.
	connectAgent(t, "ws"+strings.TrimPrefix(agents, "http")+"/agent/v1/connect")
	req, _ := http.NewRequest("GET", workers+"/v1/agents/"+agentID+"/commands/"+agentID+"/events?after=0", nil)
	req.Header.Set("Authorization", "Bearer "+secret)
	resp, err := http.DefaultClient.Do(req)
	if err != nil {
		t.Fatal(err)
	}
	defer resp.Body.Close()

	cancel()
	if body, err := io.ReadAll(resp.Body); err != nil || !strings.Contains(string(body), "gateway_stopping") {
		t.Errorf("the worker got %q, %v", body, err)
	}
	select {
	case err := <-ended:
		if err != nil {
			t.Error(err)
		}
	case <-time.After(5 * time.Second): // Docker waits 10.
		t.Error("the gateway did not stop")
	}
}

// connectAgent plays an agent up to the welcome.
func connectAgent(t *testing.T, url string) {
	t.Helper()
	conn, _, err := websocket.Dial(t.Context(), url, nil)
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { _ = conn.CloseNow() })
	read := func() protocol.Message {
		_, data, err := conn.Read(t.Context())
		if err != nil {
			t.Fatal(err)
		}
		m, err := protocol.Unmarshal(data)
		if err != nil {
			t.Fatal(err)
		}
		return m
	}

	signature, err := protocol.SignConnect(key, "https://panel.example.com", agentID, read().(*protocol.Challenge).Nonce)
	if err != nil {
		t.Fatal(err)
	}
	hello, err := protocol.Marshal(&protocol.Hello{Protocol: protocol.Version, AgentID: agentID, Signature: signature})
	if err != nil {
		t.Fatal(err)
	}
	if err := conn.Write(t.Context(), websocket.MessageText, hello); err != nil {
		t.Fatal(err)
	}
	if _, ok := read().(*protocol.Welcome); !ok {
		t.Fatal("no welcome")
	}
	go func() {
		for { // Ignores requests, and answers when the gateway closes the connection.
			if _, _, err := conn.Read(context.Background()); err != nil {
				return
			}
		}
	}()

	// The gateway registers the agent just after the welcome.
	time.Sleep(100 * time.Millisecond)
}

func TestSettingsThatAreRefused(t *testing.T) {
	for name, change := range map[string]map[string]string{
		"no secret":    {"HELIX_GATEWAY_SECRET": ""},
		"short secret": {"HELIX_GATEWAY_SECRET": "secret"},
		"no panel":     {"HELIX_PANEL_URL": ""},
		"no TLS":       {"HELIX_PANEL_URL": "http://panel.example.com"},
		"no agents":    {"HELIX_DOWNLOADS": "/nonexistent"},
		"bad address":  {"HELIX_WORKER_LISTEN": "nonsense"},
	} {
		if err := run(t.Context(), environment(t, change), slog.New(slog.DiscardHandler), nil); err == nil {
			t.Errorf("%s: no error", name)
		}
	}
}

func TestPanelURL(t *testing.T) {
	for name, tt := range map[string]struct {
		change map[string]string
		want   string
	}{
		"its own setting":   {map[string]string{"APP_URL": "https://app.example.com"}, "https://panel.example.com"},
		"the app's address": {map[string]string{"APP_URL": "https://app.example.com", "HELIX_PANEL_URL": ""}, "https://app.example.com"},
	} {
		t.Run(name, func(t *testing.T) {
			ctx, cancel := context.WithCancel(t.Context())
			defer cancel()
			address := make(chan string, 1)
			ended := make(chan error, 1)
			go func() {
				ended <- run(ctx, environment(t, tt.change), slog.New(slog.DiscardHandler), func(agents, _ net.Addr) {
					address <- agents.String()
				})
			}()

			select {
			case err := <-ended:
				t.Fatal(err)
			case a := <-address:
				resp, err := http.Get("http://" + a + "/agent/install.sh")
				if err != nil {
					t.Fatal(err)
				}
				defer resp.Body.Close()
				script, err := io.ReadAll(resp.Body)
				if err != nil || !strings.Contains(string(script), "PANEL='"+tt.want+"'") {
					t.Errorf("the script is not for %s (%v)", tt.want, err)
				}
			}

			cancel()
			if err := <-ended; err != nil {
				t.Error(err)
			}
		})
	}
}

func environment(t *testing.T, change map[string]string) func(string) string {
	dir := t.TempDir()
	for _, arch := range []string{"amd64", "arm64"} {
		if err := os.WriteFile(filepath.Join(dir, "helix-agent-linux-"+arch), []byte("agent"), 0o600); err != nil {
			t.Fatal(err)
		}
	}
	api := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, _ *http.Request) {
		_ = json.NewEncoder(w).Encode(map[string]any{"public_key": key.Public()})
	}))
	t.Cleanup(api.Close)
	env := map[string]string{
		"HELIX_API_URL":        api.URL,
		"HELIX_PANEL_URL":      "https://panel.example.com",
		"HELIX_GATEWAY_SECRET": secret,
		"HELIX_AGENT_LISTEN":   "127.0.0.1:0",
		"HELIX_WORKER_LISTEN":  "127.0.0.1:0",
		"HELIX_DOWNLOADS":      dir,
	}
	for name, value := range change {
		env[name] = value
	}
	return func(name string) string { return env[name] }
}
