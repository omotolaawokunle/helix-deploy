//go:build !linux

package executor

import (
	"errors"

	"github.com/omotolaawokunle/helix-deploy/apps/agent/internal/store"
)

// The agent is for Linux. Elsewhere it can be developed, but not recover from a crash.

func identify(int) (store.Process, error) {
	return store.Process{}, errors.New("only supported on Linux")
}

func isRunning(store.Process) bool { return false }
