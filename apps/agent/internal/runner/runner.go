// Package runner runs one command on this machine and reports its output and how it ended.
//
// It knows nothing about the network, command IDs or storage. The behaviour it has to
// have is described in PROTOCOL.md under "How the agent runs a command".
package runner

import (
	"context"
	"errors"
	"time"
)

// Stream says where a piece of output came from.
type Stream string

const (
	Stdout Stream = "stdout"
	Stderr Stream = "stderr"
)

// Outcome says why a command ended.
type Outcome string

const (
	Exited    Outcome = "exited"
	TimedOut  Outcome = "timed_out"
	Cancelled Outcome = "cancelled"
)

// Command is what to run.
type Command struct {
	Shell  string // Absolute path, for example /bin/bash.
	Script string // Passed to the shell with -c.
	Dir    string
	Env    []string // The complete environment, as KEY=value. Empty means empty.
	Stdin  []byte

	Timeout   time.Duration // Counted from the start of the process.
	StopGrace time.Duration // Between SIGTERM and SIGKILL.
	DrainWait time.Duration // How long to keep reading output after the main process ended.
}

// Result is how a command that started has ended.
type Result struct {
	Outcome  Outcome
	ExitCode int // Only meaningful when Signal is 0.
	Signal   int // The signal that ended the main process, or 0.
	Duration time.Duration
}

// Run runs cmd and returns when it has ended. Cancelling ctx stops the command.
//
// onOutput gets output as it arrives. It is never called by two goroutines at once, nor
// after Run has returned. It must not keep data, which may be reused.
//
// The error is only for commands that could not be started. A command that fails, times
// out or is cancelled has a Result and no error.
func Run(ctx context.Context, cmd Command, onOutput func(stream Stream, data []byte)) (Result, error) {
	return Result{}, errors.New("runner: not implemented")
}
