// Package executor runs the commands the agent is asked to run. It decides whether a
// command may run, and joins running it to storing its output.
//
// It does not know how requests arrive. Its methods match the messages in PROTOCOL.md.
package executor

import (
	"context"
	"errors"
	"fmt"
	"log/slog"
	"slices"
	"sync"
	"time"

	"github.com/omotolaawokunle/helix-deploy/apps/agent/internal/runner"
	"github.com/omotolaawokunle/helix-deploy/apps/agent/internal/store"
)

// Limits from the protocol.
const (
	maxScript  = 100 * 1024
	maxStdin   = 512 * 1024
	minTimeout = time.Second
	maxTimeout = 24 * time.Hour

	defaultMaxRunning = 32
	defaultStopGrace  = 10 * time.Second
	defaultDrainWait  = 2 * time.Second
)

// Why the context of a command was cancelled.
var (
	errCancelled = errors.New("cancelled on request")
	errStopping  = errors.New("the agent was stopped while the command was running")
)

// Request is a command to run.
type Request struct {
	ID      string
	Script  string
	User    string
	Timeout time.Duration
	Stdin   []byte
}

// Executor runs commands. It is safe for concurrent use.
type Executor struct {
	store        *store.Store
	allowedUsers []string
	log          *slog.Logger

	maxRunning int
	stopGrace  time.Duration
	drainWait  time.Duration

	// Parent of the contexts of all commands.
	ctx  context.Context
	stop context.CancelCauseFunc
	done sync.WaitGroup

	admission sync.Mutex // Held by Exec. Taken before mu.

	mu       sync.Mutex
	stopping bool
	running  int
	lastEnd  time.Time
	cancels  map[string]context.CancelCauseFunc
}

// New returns an executor that runs commands as allowedUsers only.
//
// It first stops what an earlier agent left running in s, and marks those commands as
// lost. That can take as long as a command gets to stop.
func New(s *store.Store, allowedUsers []string, log *slog.Logger) *Executor {
	return newExecutor(s, allowedUsers, log, defaultStopGrace)
}

func newExecutor(s *store.Store, allowedUsers []string, log *slog.Logger, stopGrace time.Duration) *Executor {
	ctx, stop := context.WithCancelCause(context.Background())
	e := &Executor{
		store:        s,
		allowedUsers: slices.Clone(allowedUsers),
		log:          log,
		maxRunning:   defaultMaxRunning,
		stopGrace:    stopGrace,
		drainWait:    defaultDrainWait,
		ctx:          ctx,
		stop:         stop,
		cancels:      make(map[string]context.CancelCauseFunc),
	}
	e.recoverCommands()
	return e
}

// Exec starts a command and returns without waiting for it. Read its events with Resume.
//
// If the ID is known, nothing is started and duplicate is true. An error is a *Rejection,
// and means that the command has not run because of this request and will not.
func (e *Executor) Exec(req Request) (duplicate bool, err error) {
	// One at a time. Otherwise a request that arrives twice at once could be refused, as
	// busy for example, while its other copy is being accepted.
	e.admission.Lock()
	defer e.admission.Unlock()

	// First, so that a repeated request gets the same answer even if it would no longer
	// be allowed.
	if cmd, err := e.store.Get(req.ID); err == nil {
		return isDuplicate(cmd)
	}
	if err := e.check(req); err != nil {
		return false, err
	}
	if err := e.reserve(); err != nil {
		return false, err
	}

	cmd, err := e.store.Create(req.ID)
	if err != nil {
		e.unreserve()

		if errors.Is(err, store.ErrInvalidID) {
			return false, reject(Invalid, "id: %v", err)
		}
		e.log.Error("cannot record command", "command", req.ID, "error", err)
		return false, reject(StorageFailed, "the command could not be recorded: %v", err)
	}

	ctx, cancel := context.WithCancelCause(e.ctx)
	e.mu.Lock()
	e.cancels[req.ID] = cancel
	e.mu.Unlock()

	go func() {
		defer e.done.Done()
		defer cancel(nil)
		e.run(ctx, cmd, req)
	}()
	return false, nil
}

// Resume returns a reader for the events of a command after number after. The caller has
// to close it.
func (e *Executor) Resume(id string, after uint64) (*store.Reader, error) {
	cmd, err := e.store.Get(id)
	if err != nil {
		return nil, reject(UnknownCommand, "there is no such command")
	}

	r, err := cmd.NewReader(after)
	if errors.Is(err, store.ErrReleased) {
		return nil, reject(Released, "the command was released")
	}
	if err != nil {
		e.log.Error("cannot read command", "command", id, "error", err)
		return nil, reject(StorageFailed, "the output could not be read: %v", err)
	}
	return r, nil
}

// Cancel starts stopping a command and returns without waiting for it. It does nothing
// if the command has ended.
func (e *Executor) Cancel(id string) error {
	if _, err := e.store.Get(id); err != nil {
		return reject(UnknownCommand, "there is no such command")
	}

	e.mu.Lock()
	cancel, ok := e.cancels[id]
	e.mu.Unlock()
	if ok {
		cancel(errCancelled)
	}
	return nil
}

// Release deletes the output of a command that has ended. An unknown command is fine:
// there is nothing left to delete.
func (e *Executor) Release(id string) error {
	cmd, err := e.store.Get(id)
	if err != nil {
		return nil
	}

	err = cmd.Release()
	if errors.Is(err, store.ErrStillRunning) {
		return reject(StillRunning, "the command has not ended")
	}
	if err != nil {
		e.log.Error("cannot release command", "command", id, "error", err)
		return reject(StorageFailed, "the output could not be deleted: %v", err)
	}
	return nil
}

// Stop refuses new commands, stops the running ones and marks them as lost. It returns
// when all have ended.
func (e *Executor) Stop() {
	e.mu.Lock()
	e.stopping = true
	e.mu.Unlock()

	e.stop(errStopping)
	e.done.Wait()
}

// StopWhenIdle waits until no command has run for quiet, and then refuses new ones. One
// moment without a command is not enough: a deployment has short gaps between them.
//
// It returns false if ctx was cancelled first. Then nothing has changed.
func (e *Executor) StopWhenIdle(ctx context.Context, quiet time.Duration) bool {
	for {
		wait := e.stopIfIdle(quiet)
		if wait <= 0 {
			return true
		}
		select {
		case <-time.After(wait):
		case <-ctx.Done():
			return false
		}
	}
}

// stopIfIdle returns the shortest time after which it can succeed, or 0 if it did.
func (e *Executor) stopIfIdle(quiet time.Duration) time.Duration {
	e.mu.Lock()
	defer e.mu.Unlock()

	if e.running > 0 {
		return quiet
	}
	if wait := quiet - time.Since(e.lastEnd); wait > 0 {
		return wait
	}
	e.stopping = true
	return 0
}

func (e *Executor) check(req Request) error {
	switch {
	case req.Script == "":
		return reject(Invalid, "script is missing")
	case req.User == "":
		return reject(Invalid, "user is missing")
	case req.Timeout < minTimeout || req.Timeout > maxTimeout:
		return reject(Invalid, "timeout must be between %v and %v", minTimeout, maxTimeout)
	case len(req.Script) > maxScript:
		return reject(TooLarge, "script is over %d bytes", maxScript)
	case len(req.Stdin) > maxStdin:
		return reject(TooLarge, "stdin is over %d bytes", maxStdin)
	case !slices.Contains(e.allowedUsers, req.User):
		return reject(UserNotAllowed, "this agent may not run commands as %q", req.User)
	}
	return nil
}

// reserve takes a place for a command. If it does not start, give it back with unreserve.
func (e *Executor) reserve() error {
	e.mu.Lock()
	defer e.mu.Unlock()

	if e.stopping {
		return reject(Stopping, "the agent is stopping")
	}
	if e.running >= e.maxRunning {
		return reject(Busy, "%d commands are running", e.running)
	}
	e.running++
	// While holding the lock: after Stop has set stopping, nothing may be added.
	e.done.Add(1)
	return nil
}

func (e *Executor) unreserve() {
	e.mu.Lock()
	defer e.mu.Unlock()

	e.running--
	e.done.Done()
}

func (e *Executor) run(ctx context.Context, cmd *store.Command, req Request) {
	log := e.log.With("command", req.ID, "user", req.User)
	log.Info("command accepted")

	exit := e.execute(ctx, cmd, req, log)

	// Before Finish, so that whoever sees the exit can start the next command.
	e.mu.Lock()
	e.running--
	e.lastEnd = time.Now()
	delete(e.cancels, req.ID)
	e.mu.Unlock()

	if err := cmd.Finish(exit); err != nil {
		log.Error("cannot store the result", "error", err)
	}
	log.Info("command ended", "outcome", exit.Outcome, "exit_code", exit.ExitCode,
		"signal", exit.Signal, "duration", exit.Duration)
}

// execute runs the command and returns how it ended.
func (e *Executor) execute(ctx context.Context, cmd *store.Command, req Request, log *slog.Logger) store.Exit {
	acc, err := lookupAccount(req.User)
	if err != nil {
		return store.Exit{Outcome: store.StartFailed, Message: err.Error()}
	}

	res, err := runner.Run(ctx, runner.Command{
		Shell:      acc.shell,
		Script:     req.Script,
		Dir:        acc.workingDir(),
		Env:        acc.environment(),
		Stdin:      req.Stdin,
		Credential: acc.credential,
		OnStart: func(pid int) {
			if err := recordProcess(cmd, pid); err != nil {
				log.Warn("the command cannot be stopped if the agent crashes", "error", err)
			}
		},
		Timeout:   req.Timeout,
		StopGrace: e.stopGrace,
		DrainWait: e.drainWait,
	}, func(stream runner.Stream, data []byte) {
		if err := cmd.Append(stream, data); err != nil {
			log.Error("cannot store output, the rest is thrown away", "error", err)
		}
	})

	switch {
	case errors.Is(err, runner.ErrResultUnknown):
		return store.Exit{Outcome: store.Lost, Message: err.Error()}
	case err != nil:
		return store.Exit{Outcome: store.StartFailed, Message: err.Error()}
	}

	exit := store.Exit{
		Outcome:  res.Outcome,
		ExitCode: res.ExitCode,
		Signal:   res.Signal,
		Duration: res.Duration,
	}
	// Nobody asked for this command to be stopped, so it must not look as if they had.
	if cause := context.Cause(ctx); res.Outcome == runner.Cancelled && errors.Is(cause, errStopping) {
		exit.Outcome = store.Lost
		exit.Message = cause.Error()
	}
	return exit
}

func recordProcess(cmd *store.Command, pid int) error {
	p, err := identify(pid)
	if err != nil {
		return fmt.Errorf("identify process: %w", err)
	}
	return cmd.SetProcess(p)
}

// recoverCommands deals with the commands that were running when the last agent stopped.
func (e *Executor) recoverCommands() {
	var wg sync.WaitGroup
	for _, cmd := range e.store.Unfinished() {
		wg.Go(func() {
			log := e.log.With("command", cmd.ID())

			// If the main process is gone, the command had ended. What it left in the
			// background may be a site run by PM2, and stays.
			if p, ok := cmd.Process(); ok && isRunning(p) {
				log.Warn("stopping a command left by the last agent", "pid", p.PID)
				runner.StopGroup(p.PID, e.stopGrace)
			}

			err := cmd.Finish(store.Exit{
				Outcome: store.Lost,
				Message: "the agent stopped unexpectedly while the command was running",
			})
			if err != nil {
				log.Error("cannot store the result", "error", err)
			}
			log.Warn("command lost")
		})
	}
	wg.Wait()
}

func isDuplicate(cmd *store.Command) (bool, error) {
	if cmd.Released() {
		return false, reject(Released, "the command ran before and was released")
	}
	return true, nil
}
