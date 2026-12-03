// Package agent is the agent as a whole: its files, enrolling it, and running it.
package agent

import (
	"context"
	"log/slog"
	"path/filepath"
	"sync"
	"time"

	"github.com/omotolaawokunle/helix-deploy/apps/agent/internal/connection"
	"github.com/omotolaawokunle/helix-deploy/apps/agent/internal/executor"
	"github.com/omotolaawokunle/helix-deploy/apps/agent/internal/store"
	"github.com/omotolaawokunle/helix-deploy/apps/agent/internal/version"
)

const (
	defaultQuiet    = 10 * time.Second // Without commands, before restarting.
	cleanupInterval = time.Hour
)

// Paths says where the agent keeps its files.
type Paths struct {
	Config string // A file, for the user to change.
	Data   string // A directory that nobody else may read.
}

// DefaultPaths are the ones the install script relies on.
var DefaultPaths = Paths{Config: "/etc/helix-agent/config.json", Data: "/var/lib/helix-agent"}

// Run runs the agent until ctx is cancelled. Commands that are running then are stopped.
//
// A value on restart asks it to return as soon as that does not interrupt anything. The
// next start then uses a new version or configuration.
func Run(ctx context.Context, paths Paths, restart <-chan struct{}, log *slog.Logger) error {
	return run(ctx, paths, restart, log, defaultQuiet)
}

func run(ctx context.Context, paths Paths, restart <-chan struct{}, log *slog.Logger, quiet time.Duration) error {
	cfg, err := LoadConfig(paths.Config)
	if err != nil {
		return err
	}
	tlsConfig, err := cfg.tls()
	if err != nil {
		return err
	}
	id, err := loadIdentity(paths.Data)
	if err != nil {
		return err
	}
	key, err := id.key()
	if err != nil {
		return err
	}

	commands, err := store.Open(filepath.Join(paths.Data, "commands"))
	if err != nil {
		return err
	}
	defer commands.Close()

	log.Info("starting", "version", version.Version, "agent", id.AgentID, "panel", id.PanelURL, "users", cfg.Users)
	exec := executor.New(commands, cfg.Users, log)
	client, err := connection.New(connection.Config{
		PanelURL:   id.PanelURL,
		ConnectURL: id.ConnectURL,
		AgentID:    id.AgentID,
		Key:        key,
		Version:    version.Version,
		TLS:        tlsConfig,
	}, exec, log)
	if err != nil {
		return err
	}

	// Not ctx: the connection has to outlive the commands, to report how they ended.
	connected, disconnect := context.WithCancel(context.WithoutCancel(ctx))
	defer disconnect()
	var background sync.WaitGroup
	background.Go(func() { client.Run(connected) })
	background.Go(func() { cleanUp(connected, commands, log) })

	select {
	case <-ctx.Done():
		log.Info("stopping")
	case <-restart:
		log.Info("restarting when no command has run for a while", "wait", quiet)
		if exec.StopWhenIdle(ctx, quiet) {
			log.Info("restarting")
		} else {
			log.Info("stopping")
		}
	}

	exec.Stop()
	disconnect()
	background.Wait()
	return nil
}

// cleanUp deletes what is left of old commands.
func cleanUp(ctx context.Context, commands *store.Store, log *slog.Logger) {
	ticker := time.NewTicker(cleanupInterval)
	defer ticker.Stop()
	for {
		if err := commands.DeleteExpired(time.Now()); err != nil {
			log.Error("cannot delete old commands", "error", err)
		}
		select {
		case <-ticker.C:
		case <-ctx.Done():
			return
		}
	}
}
