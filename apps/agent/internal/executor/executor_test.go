package executor

import (
	"bytes"
	"context"
	"errors"
	"fmt"
	"io"
	"log/slog"
	"os"
	"os/user"
	"path/filepath"
	"strconv"
	"strings"
	"sync"
	"syscall"
	"testing"
	"time"

	"github.com/omotolaawokunle/helix-deploy/apps/agent/internal/runner"
	"github.com/omotolaawokunle/helix-deploy/apps/agent/internal/store"
)

func TestExec(t *testing.T) {
	tests := []struct {
		name       string
		script     string
		stdin      string
		timeout    time.Duration
		wantOutput string
		want       store.Exit
	}{
		{name: "success", script: "echo hello", wantOutput: "hello\n", want: store.Exit{Outcome: runner.Exited}},
		{name: "failure", script: "echo no >&2; exit 4", wantOutput: "no\n", want: store.Exit{Outcome: runner.Exited, ExitCode: 4}},
		{name: "stdin", script: "cat", stdin: "input", wantOutput: "input", want: store.Exit{Outcome: runner.Exited}},
		{name: "timeout", script: "exec sleep 30", timeout: time.Second, want: store.Exit{Outcome: runner.TimedOut, Signal: int(syscall.SIGTERM)}},
	}

	for _, tt := range tests {
		t.Run(tt.name, func(t *testing.T) {
			e := newTest(t, t.TempDir())
			req := request(1, tt.script)
			req.Stdin = []byte(tt.stdin)
			if tt.timeout > 0 {
				req.Timeout = tt.timeout
			}
			mustExec(t, e, req)

			output, exit := result(t, e, req.ID)
			if output != tt.wantOutput {
				t.Errorf("output = %q, want %q", output, tt.wantOutput)
			}
			exit.Duration = 0
			if exit != tt.want {
				t.Errorf("exit = %+v, want %+v", exit, tt.want)
			}
		})
	}
}

// Only these variables, and the user's home directory, as with SSH.
func TestEnvironment(t *testing.T) {
	t.Setenv("HELIX_SECRET", "leaked")
	e := newTest(t, t.TempDir())
	req := request(1, "/usr/bin/env; echo dir=$(pwd -P)")
	mustExec(t, e, req)
	output, _ := result(t, e, req.ID)

	home, err := filepath.EvalSymlinks(me(t).HomeDir)
	if err != nil {
		t.Fatal(err)
	}
	for _, want := range []string{"HOME=" + me(t).HomeDir, "USER=" + me(t).Username, "LOGNAME=" + me(t).Username, "LANG=C.UTF-8", "PATH=" + searchPath, "SHELL=/", "dir=" + home} {
		if !strings.Contains("\n"+output, "\n"+want) {
			t.Errorf("no %q in:\n%s", want, output)
		}
	}
	if strings.Contains(output, "HELIX_SECRET") {
		t.Error("the agent's own environment was passed on")
	}
}

func TestRejections(t *testing.T) {
	tests := []struct {
		name   string
		change func(*Request)
		want   Code
	}{
		{"no script", func(r *Request) { r.Script = "" }, Invalid},
		{"no user", func(r *Request) { r.User = "" }, Invalid},
		{"no timeout", func(r *Request) { r.Timeout = 0 }, Invalid},
		{"timeout too long", func(r *Request) { r.Timeout = 25 * time.Hour }, Invalid},
		{"ID that is not a UUID", func(r *Request) { r.ID = "../../etc" }, Invalid},
		{"script too large", func(r *Request) { r.Script = strings.Repeat("#", maxScript+1) }, TooLarge},
		{"stdin too large", func(r *Request) { r.Stdin = make([]byte, maxStdin+1) }, TooLarge},
		{"user not allowed", func(r *Request) { r.User = "daemon" }, UserNotAllowed},
	}

	e := newTest(t, t.TempDir())
	marker := filepath.Join(t.TempDir(), "ran")
	for _, tt := range tests {
		t.Run(tt.name, func(t *testing.T) {
			req := request(1, "touch "+marker)
			tt.change(&req)
			_, err := e.Exec(req)
			wantCode(t, err, tt.want)

			_, err = e.Resume(req.ID, 0)
			wantCode(t, err, UnknownCommand)
		})
	}
	e.Stop()
	if _, err := os.Stat(marker); err == nil {
		t.Error("a rejected command ran")
	}
}

func TestLargestAllowedRequest(t *testing.T) {
	e := newTest(t, t.TempDir())
	req := request(1, "wc -c #")
	req.Script += strings.Repeat("x", maxScript-len(req.Script))
	req.Stdin = make([]byte, maxStdin)
	mustExec(t, e, req)
	if output, exit := result(t, e, req.ID); strings.TrimSpace(output) != strconv.Itoa(maxStdin) {
		t.Errorf("output = %q, exit = %+v", output, exit)
	}
}

func TestUnknownUserFailsToStart(t *testing.T) {
	e := newTest(t, t.TempDir())
	e.allowedUsers = []string{"no-such-user"}
	req := request(1, "true")
	req.User = "no-such-user"
	mustExec(t, e, req)

	if _, exit := result(t, e, req.ID); exit.Outcome != store.StartFailed || exit.Message == "" {
		t.Errorf("exit = %+v, want start_failed with a message", exit)
	}
}

func TestDuplicateRunsOnce(t *testing.T) {
	e := newTest(t, t.TempDir())
	e.maxRunning = 1 // A copy must not be refused as busy either.
	log := filepath.Join(t.TempDir(), "log")
	req := request(1, "echo ran >> "+log+"; sleep 0.3")

	var wg sync.WaitGroup
	var mu sync.Mutex
	started := 0
	for range 20 {
		wg.Go(func() {
			duplicate, err := e.Exec(req)
			if err != nil {
				t.Errorf("Exec: %v", err)
			}
			mu.Lock()
			defer mu.Unlock()
			if !duplicate {
				started++
			}
		})
	}
	wg.Wait()
	result(t, e, req.ID)

	if duplicate, err := e.Exec(req); !duplicate || err != nil {
		t.Errorf("Exec after the end = %v, %v, want a duplicate", duplicate, err)
	}
	if started != 1 {
		t.Errorf("started %d times, want 1", started)
	}
	if data, _ := os.ReadFile(log); string(data) != "ran\n" {
		t.Errorf("log = %q, want one line", data)
	}
}

func TestBusy(t *testing.T) {
	e := newTest(t, t.TempDir())
	e.maxRunning = 2
	mustExec(t, e, request(1, "sleep 30"))
	mustExec(t, e, request(2, "sleep 30"))

	_, err := e.Exec(request(3, "true"))
	wantCode(t, err, Busy)

	// Once the exit is visible, there is room.
	if err := e.Cancel(id(1)); err != nil {
		t.Fatal(err)
	}
	result(t, e, id(1))
	mustExec(t, e, request(3, "true"))
}

func TestCancel(t *testing.T) {
	e := newTest(t, t.TempDir())
	mustExec(t, e, request(1, "sleep 30"))
	for range 2 {
		if err := e.Cancel(id(1)); err != nil {
			t.Errorf("Cancel: %v", err)
		}
	}
	if _, exit := result(t, e, id(1)); exit.Outcome != runner.Cancelled {
		t.Errorf("Outcome = %q, want %q", exit.Outcome, runner.Cancelled)
	}
	if err := e.Cancel(id(1)); err != nil {
		t.Errorf("Cancel after the end: %v", err)
	}
	wantCode(t, e.Cancel(id(2)), UnknownCommand)
}

func TestRelease(t *testing.T) {
	e := newTest(t, t.TempDir())
	req := request(1, "sleep 30")
	mustExec(t, e, req)
	wantCode(t, e.Release(req.ID), StillRunning)
	if err := e.Cancel(req.ID); err != nil {
		t.Fatal(err)
	}
	result(t, e, req.ID)

	if err := e.Release(req.ID); err != nil {
		t.Errorf("Release: %v", err)
	}
	if err := e.Release(id(2)); err != nil {
		t.Errorf("Release of an unknown command: %v", err)
	}
	_, err := e.Exec(req)
	wantCode(t, err, Released)
	_, err = e.Resume(req.ID, 0)
	wantCode(t, err, Released)
}

func TestStop(t *testing.T) {
	e := newTest(t, t.TempDir())
	mustExec(t, e, request(1, "sleep 30"))
	mustExec(t, e, request(2, "true"))
	result(t, e, id(2))

	start := time.Now()
	e.Stop()
	if took := time.Since(start); took > 5*time.Second {
		t.Errorf("Stop took %v", took)
	}

	if _, exit := result(t, e, id(1)); exit.Outcome != store.Lost || exit.Message == "" {
		t.Errorf("exit = %+v, want lost with a message", exit)
	}
	if _, exit := result(t, e, id(2)); exit.Outcome != runner.Exited {
		t.Errorf("a command that had ended became %q", exit.Outcome)
	}
	_, err := e.Exec(request(3, "true"))
	wantCode(t, err, Stopping)
}

// Commands that are accepted while the agent stops must also end, and be waited for.
func TestStopWhenIdle(t *testing.T) {
	const quiet = 300 * time.Millisecond
	e := newTest(t, t.TempDir())

	// Like a deployment: commands with gaps that are shorter than quiet.
	mustExec(t, e, request(1, "sleep 0.5"))
	stopped := make(chan time.Time, 1)
	go func() {
		if !e.StopWhenIdle(t.Context(), quiet) {
			t.Error("StopWhenIdle gave up")
		}
		stopped <- time.Now()
	}()
	for n := 1; n <= 4; n++ {
		if _, exit := result(t, e, id(n)); exit.Outcome != runner.Exited {
			t.Fatalf("command %d: %+v", n, exit)
		}
		time.Sleep(quiet / 3)
		mustExec(t, e, request(n+1, "sleep 0.1"))
	}
	result(t, e, id(5))
	ended := time.Now()

	if got := (<-stopped).Sub(ended); got < quiet-50*time.Millisecond {
		t.Errorf("stopped %v after the last command, want at least %v", got, quiet)
	}
	_, err := e.Exec(request(6, "true"))
	wantCode(t, err, Stopping)
}

func TestStopWhenIdleCanBeCancelled(t *testing.T) {
	e := newTest(t, t.TempDir())
	mustExec(t, e, request(1, "sleep 30"))
	ctx, cancel := context.WithTimeout(t.Context(), 50*time.Millisecond)
	defer cancel()
	if e.StopWhenIdle(ctx, 10*time.Millisecond) {
		t.Error("stopped while a command was running")
	}
	mustExec(t, e, request(2, "true"))
}

func TestStopWhileStarting(t *testing.T) {
	e := newTest(t, t.TempDir())
	var wg sync.WaitGroup
	for i := range 10 {
		wg.Go(func() { _, _ = e.Exec(request(i, "sleep 30")) })
	}
	time.Sleep(5 * time.Millisecond)
	e.Stop()
	if left := e.store.Unfinished(); len(left) != 0 {
		t.Errorf("%d commands are unfinished after Stop", len(left))
	}
	wg.Wait()
}

func TestLogHasNoSecrets(t *testing.T) {
	var buf bytes.Buffer
	e := newTest(t, t.TempDir())
	e.log = slog.New(slog.NewTextHandler(&buf, &slog.HandlerOptions{Level: slog.LevelDebug}))
	req := request(1, "cat; echo secret-output; : secret-script")
	req.Stdin = []byte("secret-stdin")
	mustExec(t, e, req)
	result(t, e, req.ID)
	e.Stop()

	if strings.Contains(buf.String(), "secret") {
		t.Errorf("secrets in the log:\n%s", buf.String())
	}
	if !strings.Contains(buf.String(), req.ID) || !strings.Contains(buf.String(), "outcome=exited") {
		t.Errorf("the command is not in the log:\n%s", buf.String())
	}
}

func TestLoginShell(t *testing.T) {
	path := filepath.Join(t.TempDir(), "passwd")
	content := "root:x:0:0:root:/root:/bin/bash\nnone:x:1:1::/:\nbroken\ndeploy:x:1000:1000:a b,,:/home/deploy:/bin/zsh\n"
	if err := os.WriteFile(path, []byte(content), 0o600); err != nil {
		t.Fatal(err)
	}
	for name, want := range map[string]string{"root": "/bin/bash", "deploy": "/bin/zsh", "none": "/bin/sh", "missing": "/bin/sh"} {
		if got, err := loginShell(path, name); got != want || err != nil {
			t.Errorf("loginShell(%s) = %q, %v, want %q", name, got, err, want)
		}
	}
}

// Helpers.

func id(n int) string { return fmt.Sprintf("00000000-0000-4000-8000-%012d", n) }

func request(n int, script string) Request {
	u, err := user.Current()
	if err != nil {
		panic(err)
	}
	return Request{ID: id(n), Script: script, User: u.Username, Timeout: 20 * time.Second}
}

func me(t *testing.T) *user.User {
	t.Helper()
	u, err := user.Current()
	if err != nil {
		t.Fatal(err)
	}
	return u
}

func openStore(t *testing.T, dir string) *store.Store {
	t.Helper()
	s, err := store.Open(dir)
	if err != nil {
		t.Fatal(err)
	}
	t.Cleanup(func() { _ = s.Close() })
	return s
}

func newTest(t *testing.T, dir string) *Executor {
	t.Helper()
	log := slog.New(slog.DiscardHandler)
	e := newExecutor(openStore(t, dir), []string{me(t).Username}, log, 500*time.Millisecond)
	t.Cleanup(e.Stop)
	return e
}

func mustExec(t *testing.T, e *Executor, req Request) {
	t.Helper()
	if duplicate, err := e.Exec(req); duplicate || err != nil {
		t.Fatalf("Exec = %v, %v, want a new command", duplicate, err)
	}
}

// result waits for a command to end and returns its output, both streams together.
func result(t *testing.T, e *Executor, id string) (string, store.Exit) {
	t.Helper()
	r, err := e.Resume(id, 0)
	if err != nil {
		t.Fatalf("Resume: %v", err)
	}
	defer r.Close()

	var output strings.Builder
	for {
		ev, err := r.Next(t.Context())
		if errors.Is(err, io.EOF) {
			t.Fatal("no exit")
		}
		if err != nil {
			t.Fatalf("Next: %v", err)
		}
		if ev.Exit != nil {
			return output.String(), *ev.Exit
		}
		output.Write(ev.Data)
	}
}

func wantCode(t *testing.T, err error, want Code) {
	t.Helper()
	var rejection *Rejection
	if !errors.As(err, &rejection) || rejection.Code != want {
		t.Errorf("error = %v, want %s", err, want)
	}
}
