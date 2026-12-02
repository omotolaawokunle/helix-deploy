// Package runner runs one command on this machine and reports its output and how it ended.
//
// It knows nothing about the network, command IDs or storage. The behaviour it has to
// have is described in PROTOCOL.md under "How the agent runs a command".
package runner

import (
	"context"
	"errors"
	"fmt"
	"os/exec"
	"syscall"
	"time"
)

// ErrResultUnknown means that the command was started, but how it ended cannot be told.
var ErrResultUnknown = errors.New("result unknown")

// How often to check whether a process group that was told to stop is gone.
const stopPoll = 20 * time.Millisecond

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

	// Credential is the user to run as. Nil means the one we are.
	Credential *syscall.Credential

	// OnStart, if set, is called once the process has started and before anything is
	// known about how it goes. The process ID is also that of its process group.
	OnStart func(pid int)

	Timeout   time.Duration // Counted from the start of the process. Must be positive.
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
// after Run has returned. It must not keep data, which is reused.
//
// A command that fails, times out or is cancelled has a Result and no error. An error
// means that the command could not be started, unless it is ErrResultUnknown.
func Run(ctx context.Context, cmd Command, onOutput func(stream Stream, data []byte)) (Result, error) {
	if ctx.Err() != nil {
		return Result{Outcome: Cancelled}, nil
	}

	proc := &exec.Cmd{
		Path: cmd.Shell,
		Args: []string{cmd.Shell, "-c", cmd.Script},
		Dir:  cmd.Dir,
		Env:  append([]string{}, cmd.Env...), // Never nil: that would inherit ours.
		// Its own session, and so its own process group, to stop everything together.
		SysProcAttr: &syscall.SysProcAttr{Setsid: true, Credential: cmd.Credential},
	}

	// With our own pipes, proc.Wait returns when the main process ends. With the ones
	// os/exec makes it also waits for the output, which a background process can hold
	// open; a timeout in that time would then stop a command that had already succeeded.
	pipes, err := attachPipes(proc, cmd.Stdin)
	if err != nil {
		return Result{}, fmt.Errorf("create pipes: %w", err)
	}

	if err := proc.Start(); err != nil {
		pipes.abandon()
		return Result{}, fmt.Errorf("start command: %w", err)
	}

	start := time.Now()
	if cmd.OnStart != nil {
		// Before proc.Wait, so that the process ID cannot have been reused yet.
		cmd.OnStart(proc.Process.Pid)
	}
	pipes.copy(cmd.Stdin, onOutput)

	ended := make(chan error, 1)
	go func() { ended <- proc.Wait() }()

	outcome, waitErr := await(ctx, proc.Process.Pid, start.Add(cmd.Timeout), cmd.StopGrace, ended)
	duration := time.Since(start)
	pipes.finish(cmd.DrainWait)

	// A non-zero exit code or a signal is an ExitError, and is part of the result.
	var exitErr *exec.ExitError
	if waitErr != nil && !errors.As(waitErr, &exitErr) {
		return Result{}, fmt.Errorf("%w: wait for command: %w", ErrResultUnknown, waitErr)
	}

	res := Result{Outcome: outcome, ExitCode: proc.ProcessState.ExitCode(), Duration: duration}
	if status, ok := proc.ProcessState.Sys().(syscall.WaitStatus); ok && status.Signaled() {
		res.ExitCode = 0
		res.Signal = int(status.Signal())
	}
	return res, nil
}

// await returns when the main process has ended, stopping the process group at the
// deadline or if ctx is cancelled. The error is the one from ended.
func await(ctx context.Context, pgid int, deadline time.Time, grace time.Duration, ended <-chan error) (Outcome, error) {
	timeout := time.NewTimer(time.Until(deadline))
	defer timeout.Stop()

	var outcome Outcome
	select {
	case err := <-ended:
		return Exited, err
	case <-timeout.C:
		outcome = TimedOut
	case <-ctx.Done():
		outcome = Cancelled
	}

	// If it ended at the same moment, select may have picked the other case.
	select {
	case err := <-ended:
		return Exited, err
	default:
	}

	StopGroup(pgid, grace)
	return outcome, <-ended
}

// StopGroup stops all processes in a group: politely first, and by force after grace.
// The main process ending is not enough, as its children may ignore SIGTERM.
func StopGroup(pgid int, grace time.Duration) {
	// An error means there is no process left that we can signal.
	if syscall.Kill(-pgid, syscall.SIGTERM) != nil {
		return
	}

	deadline := time.NewTimer(grace)
	defer deadline.Stop()
	poll := time.NewTicker(stopPoll)
	defer poll.Stop()

	for {
		select {
		case <-poll.C:
			if syscall.Kill(-pgid, 0) != nil {
				return
			}
		case <-deadline.C:
			// Fails only if the group ended just now.
			_ = syscall.Kill(-pgid, syscall.SIGKILL)
			return
		}
	}
}
