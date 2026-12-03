// Package install serves the install script and the agent itself to servers. Nothing in it
// is secret.
package install

import (
	_ "embed"
	"fmt"
	"io"
	"net/http"
	"os"
	"path/filepath"
	"strings"

	"github.com/omotolaawokunle/helix-deploy/apps/agent/internal/protocol"
)

//go:embed install.sh
var script string

var architectures = []string{"amd64", "arm64"}

// Handler serves the script for the panel at panelURL, and the agents in dir. Those are
// called helix-agent-linux-amd64 and helix-agent-linux-arm64.
func Handler(panelURL, dir string) (http.Handler, error) {
	origin, err := protocol.Origin(panelURL)
	if err != nil {
		return nil, err
	}
	script := strings.Replace(script, "'{{PANEL}}'", quote(origin), 1)

	mux := http.NewServeMux()
	mux.HandleFunc("GET /agent/install.sh", func(w http.ResponseWriter, _ *http.Request) {
		w.Header().Set("Content-Type", "text/x-shellscript; charset=utf-8")
		w.Header().Set("Cache-Control", "no-cache")
		_, _ = io.WriteString(w, script) // Fails only if the client is gone.
	})
	for _, arch := range architectures {
		file := filepath.Join(dir, "helix-agent-linux-"+arch)
		if _, err := os.Stat(file); err != nil {
			return nil, fmt.Errorf("agent to download: %w", err)
		}
		mux.HandleFunc("GET /agent/v1/download/linux/"+arch, func(w http.ResponseWriter, r *http.Request) {
			w.Header().Set("Content-Type", "application/octet-stream")
			w.Header().Set("Cache-Control", "no-cache")
			http.ServeFile(w, r, file)
		})
	}
	return mux, nil
}

// quote makes a shell word that means exactly s.
func quote(s string) string { return "'" + strings.ReplaceAll(s, "'", `'\''`) + "'" }
