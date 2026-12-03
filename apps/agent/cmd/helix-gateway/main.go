// Helix-gateway connects the panel's workers to the agents on servers.
//
// Its configuration comes from the environment:
//
//	HELIX_PANEL_URL       the panel's public address, for example https://panel.example.com (APP_URL)
//	HELIX_GATEWAY_SECRET  shared with Laravel, at least 32 characters
//	HELIX_API_URL         Laravel's internal address (http://api:8000)
//	HELIX_AGENT_LISTEN    for agents, behind the public proxy (:8090)
//	HELIX_WORKER_LISTEN   for workers, must not be reachable from outside (:8091)
//	HELIX_DOWNLOADS       directory with the agents to download (/usr/share/helix-agent)
package main

import (
	"cmp"
	"context"
	"errors"
	"fmt"
	"log/slog"
	"net"
	"net/http"
	"os"
	"os/signal"
	"syscall"
	"time"

	"github.com/omotolaawokunle/helix-deploy/apps/agent/internal/gateway"
	"github.com/omotolaawokunle/helix-deploy/apps/agent/internal/install"
	"github.com/omotolaawokunle/helix-deploy/apps/agent/internal/version"
)

func main() {
	ctx, stop := signal.NotifyContext(context.Background(), syscall.SIGTERM, syscall.SIGINT)
	defer stop()

	log := slog.New(slog.NewTextHandler(os.Stderr, nil))
	if err := run(ctx, os.Getenv, log, nil); err != nil {
		log.Error("the gateway stopped", "error", err)
		os.Exit(1)
	}
}

// run serves until ctx is cancelled. It calls ready, if given, with its addresses.
func run(ctx context.Context, getenv func(string) string, log *slog.Logger, ready func(agents, workers net.Addr)) error {
	// Laravel uses the same two, in the same order.
	panelURL, secret := cmp.Or(getenv("HELIX_PANEL_URL"), getenv("APP_URL")), getenv("HELIX_GATEWAY_SECRET")
	if panelURL == "" || secret == "" {
		return errors.New("HELIX_GATEWAY_SECRET, and HELIX_PANEL_URL or APP_URL, must be set")
	}

	gw, err := gateway.New(gateway.Config{
		PanelURL:   panelURL,
		Secret:     secret,
		Authorizer: gateway.NewLaravel(cmp.Or(getenv("HELIX_API_URL"), "http://api:8000"), secret),
	}, log)
	if err != nil {
		return err
	}
	downloads, err := install.Handler(panelURL, cmp.Or(getenv("HELIX_DOWNLOADS"), "/usr/share/helix-agent"))
	if err != nil {
		return err
	}

	public := http.NewServeMux()
	public.Handle("/agent/v1/connect", gw.AgentHandler())
	public.Handle("/agent/", downloads)

	agentListener, err := net.Listen("tcp", cmp.Or(getenv("HELIX_AGENT_LISTEN"), ":8090"))
	if err != nil {
		return fmt.Errorf("listen for agents: %w", err)
	}
	defer agentListener.Close()
	workerListener, err := net.Listen("tcp", cmp.Or(getenv("HELIX_WORKER_LISTEN"), ":8091"))
	if err != nil {
		return fmt.Errorf("listen for workers: %w", err)
	}
	defer workerListener.Close()

	agents, workers := newServer(public, log), newServer(gw.WorkerHandler(), log)
	failed := make(chan error, 2)
	go func() { failed <- agents.Serve(agentListener) }()
	go func() { failed <- workers.Serve(workerListener) }()

	log.Info("the gateway is running", "version", version.Version, "agents", agentListener.Addr(), "workers", workerListener.Addr())
	if ready != nil {
		ready(agentListener.Addr(), workerListener.Addr())
	}

	var serveErr error
	select {
	case <-ctx.Done():
		log.Info("stopping")
	case serveErr = <-failed:
	}

	// First, as the streams to workers end only when the agents are disconnected.
	gw.Stop()
	finish, cancel := context.WithTimeout(context.WithoutCancel(ctx), 2*time.Second)
	defer cancel()
	for _, server := range []*http.Server{agents, workers} {
		if err := server.Shutdown(finish); err != nil {
			log.Warn("closing connections that are still in use", "error", err)
			_ = server.Close()
		}
	}
	return serveErr
}

// newServer has no limit for whole requests: output is sent for as long as a command runs.
func newServer(handler http.Handler, log *slog.Logger) *http.Server {
	return &http.Server{
		Handler:           handler,
		ReadHeaderTimeout: 10 * time.Second,
		IdleTimeout:       2 * time.Minute,
		MaxHeaderBytes:    32 * 1024,
		ErrorLog:          slog.NewLogLogger(log.Handler(), slog.LevelWarn),
	}
}
