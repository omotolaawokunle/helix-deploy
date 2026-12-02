package runner

import (
	"bytes"
	"context"
	"errors"
	"strconv"
	"strings"
	"syscall"
	"testing"
	"time"
)

// Running a command and reporting what happened.

func TestRunResult(t *testing.T) {
	tests := []struct {
		name       string
		script     string
		stdin      string
		wantCode   int
		wantSignal int
		wantStdout string
		wantStderr string
	}{
		{name: "success", script: "echo hello", wantStdout: "hello\n"},
		{name: "exit code", script: "exit 7", wantCode: 7},
		{name: "streams are kept apart", script: "echo out; echo err >&2", wantStdout: "out\n", wantStderr: "err\n"},
		{name: "output before a failure", script: "echo partial; exit 1", wantCode: 1, wantStdout: "partial\n"},
		{name: "no newline at the end", script: "printf abc", wantStdout: "abc"},
		{name: "bytes that are not text", script: `printf '\377\000\376'`, wantStdout: "\xff\x00\xfe"},
		{name: "stdin", script: "cat", stdin: "from stdin", wantStdout: "from stdin"},
		{name: "empty stdin ends at once", script: "cat; echo done", wantStdout: "done\n"},
		{name: "stdin that is not read", script: "echo ok", stdin: strings.Repeat("x", 512*1024), wantStdout: "ok\n"},
		{name: "ended by a signal", script: "kill -KILL $$", wantSignal: int(syscall.SIGKILL)},
	}

	for _, tt := range tests {
		t.Run(tt.name, func(t *testing.T) {
			cmd := command(tt.script)
			cmd.Stdin = []byte(tt.stdin)

			res, out := mustRun(t, context.Background(), cmd)

			if res.Outcome != Exited {
				t.Errorf("Outcome = %q, want %q", res.Outcome, Exited)
			}
			if res.Signal != tt.wantSignal {
				t.Errorf("Signal = %d, want %d", res.Signal, tt.wantSignal)
			}
			if tt.wantSignal == 0 && res.ExitCode != tt.wantCode {
				t.Errorf("ExitCode = %d, want %d", res.ExitCode, tt.wantCode)
			}
			if got := out.stdout.String(); got != tt.wantStdout {
				t.Errorf("stdout = %q, want %q", got, tt.wantStdout)
			}
			if got := out.stderr.String(); got != tt.wantStderr {
				t.Errorf("stderr = %q, want %q", got, tt.wantStderr)
			}
		})
	}
}

func TestRunUsesDir(t *testing.T) {
	cmd := command("cat marker")
	cmd.Dir = t.TempDir()

	write := command("printf found > marker")
	write.Dir = cmd.Dir
	mustRun(t, context.Background(), write)

	_, out := mustRun(t, context.Background(), cmd)
	if got := out.stdout.String(); got != "found" {
		t.Errorf("stdout = %q, want %q", got, "found")
	}
}

func TestRunDoesNotInheritEnvironment(t *testing.T) {
	t.Setenv("HELIX_SECRET", "leaked")

	for name, env := range map[string][]string{
		"some variables": {"GREETING=hi"},
		"no variables":   nil,
	} {
		t.Run(name, func(t *testing.T) {
			cmd := command(`echo "secret=$HELIX_SECRET greeting=$GREETING"`)
			cmd.Env = env

			want := "secret= greeting=\n"
			if env != nil {
				want = "secret= greeting=hi\n"
			}

			_, out := mustRun(t, context.Background(), cmd)
			if got := out.stdout.String(); got != want {
				t.Errorf("stdout = %q, want %q", got, want)
			}
		})
	}
}

// Both streams are written at once and are larger than a pipe holds. Run it with -race.
func TestRunLosesNoOutput(t *testing.T) {
	const size = 1 << 20

	_, out := mustRun(t, context.Background(), command(
		"head -c 1048576 /dev/zero & head -c 1048576 /dev/zero >&2; wait",
	))

	if got := out.stdout.Len(); got != size {
		t.Errorf("stdout has %d bytes, want %d", got, size)
	}
	if got := out.stderr.Len(); got != size {
		t.Errorf("stderr has %d bytes, want %d", got, size)
	}
}

func TestRunSendsOutputAsItArrives(t *testing.T) {
	start := time.Now()
	var first time.Duration

	_, err := Run(context.Background(), command("echo early; sleep 1"), func(Stream, []byte) {
		if first == 0 {
			first = time.Since(start)
		}
	})
	if err != nil {
		t.Fatalf("Run: %v", err)
	}
	if first == 0 || first > 700*time.Millisecond {
		t.Errorf("first output after %v, want it before the command ended", first)
	}
}

func TestRunReportsProcessID(t *testing.T) {
	started := 0
	cmd := command("echo $$")
	cmd.OnStart = func(pid int) { started = pid }

	_, out := mustRun(t, context.Background(), cmd)
	if got := strings.TrimSpace(out.stdout.String()); got != strconv.Itoa(started) {
		t.Errorf("OnStart got %d, but the process ID is %s", started, got)
	}
}

func TestRunReportsStartFailure(t *testing.T) {
	cmd := command("echo hello")
	cmd.Shell = "/does/not/exist"

	if _, err := Run(context.Background(), cmd, func(Stream, []byte) {}); !errors.Is(err, syscall.ENOENT) {
		t.Errorf("error = %v, want one that wraps ENOENT", err)
	}
}

// Stopping a command, and everything it started.

func TestRunStops(t *testing.T) {
	const ignoreTerm = "trap '' TERM; echo ready; while :; do sleep 0.1; done"

	tests := []struct {
		name        string
		script      string
		cancel      bool
		wantOutcome Outcome
		wantSignal  int
	}{
		{name: "timeout", script: "echo ready; exec sleep 30", wantOutcome: TimedOut, wantSignal: int(syscall.SIGTERM)},
		{name: "cancel", script: "echo ready; exec sleep 30", cancel: true, wantOutcome: Cancelled, wantSignal: int(syscall.SIGTERM)},
		{name: "timeout, SIGTERM ignored", script: ignoreTerm, wantOutcome: TimedOut, wantSignal: int(syscall.SIGKILL)},
		{name: "cancel, SIGTERM ignored", script: ignoreTerm, cancel: true, wantOutcome: Cancelled, wantSignal: int(syscall.SIGKILL)},
		// Ending tidily after SIGTERM does not make it a success.
		{name: "timeout, clean exit", script: "trap 'exit 0' TERM; echo ready; while :; do sleep 0.1; done", wantOutcome: TimedOut},
	}

	for _, tt := range tests {
		t.Run(tt.name, func(t *testing.T) {
			ctx, cancel := context.WithCancel(context.Background())
			defer cancel()

			cmd := command(tt.script)
			cmd.StopGrace = 500 * time.Millisecond
			if !tt.cancel {
				cmd.Timeout = 500 * time.Millisecond
			}

			start := time.Now()
			res, err := Run(ctx, cmd, func(Stream, []byte) {
				if tt.cancel {
					cancel()
				}
			})
			if err != nil {
				t.Fatalf("Run: %v", err)
			}

			if res.Outcome != tt.wantOutcome {
				t.Errorf("Outcome = %q, want %q", res.Outcome, tt.wantOutcome)
			}
			if res.Signal != tt.wantSignal {
				t.Errorf("Signal = %d, want %d", res.Signal, tt.wantSignal)
			}
			if took := time.Since(start); took > 5*time.Second {
				t.Errorf("took %v to stop", took)
			}
		})
	}
}

func TestRunStopsChildren(t *testing.T) {
	for name, script := range map[string]string{
		"child":                        "sleep 30 & echo $!; wait",
		"child that ignores SIGTERM":   "(trap '' TERM; while :; do sleep 0.1; done) & echo $!; wait",
		"child that closed its output": "sleep 30 >/dev/null 2>&1 & echo $!; wait",
	} {
		t.Run(name, func(t *testing.T) {
			cmd := command(script)
			cmd.Timeout = 500 * time.Millisecond
			cmd.StopGrace = 500 * time.Millisecond

			res, out := mustRun(t, context.Background(), cmd)
			child := pid(t, out)

			if res.Outcome != TimedOut {
				t.Errorf("Outcome = %q, want %q", res.Outcome, TimedOut)
			}
			if !endsWithin(child, 2*time.Second) {
				t.Errorf("child %d is still running", child)
			}
		})
	}
}

func TestRunDoesNotStartWhenAlreadyCancelled(t *testing.T) {
	ctx, cancel := context.WithCancel(context.Background())
	cancel()

	cmd := command("echo started")
	res, out := mustRun(t, ctx, cmd)

	if res.Outcome != Cancelled {
		t.Errorf("Outcome = %q, want %q", res.Outcome, Cancelled)
	}
	if out.stdout.Len() > 0 {
		t.Error("the command was started")
	}
}

// Not waiting for what a command leaves in the background, and not stopping it.
// This is how `pm2 start` keeps a site running.

func TestRunLeavesBackgroundProcess(t *testing.T) {
	cmd := command("sleep 30 & echo $!")
	cmd.DrainWait = 300 * time.Millisecond

	start := time.Now()
	res, out := mustRun(t, context.Background(), cmd)
	took := time.Since(start)
	child := pid(t, out)

	if res.Outcome != Exited || res.ExitCode != 0 || res.Signal != 0 {
		t.Errorf("Result = %+v, want a normal exit with code 0", res)
	}
	if took > 3*time.Second {
		t.Errorf("Run took %v, want it to stop reading after DrainWait", took)
	}
	if !alive(child) {
		t.Errorf("background process %d was stopped", child)
	}
}

// The time limit is for the command, which has ended; not for reading the rest of its output.
func TestRunTimeoutWhileDraining(t *testing.T) {
	cmd := command("sleep 30 & echo $!")
	cmd.Timeout = 500 * time.Millisecond
	cmd.DrainWait = time.Second

	res, out := mustRun(t, context.Background(), cmd)
	child := pid(t, out)

	if res.Outcome != Exited {
		t.Errorf("Outcome = %q, want %q", res.Outcome, Exited)
	}
	if !alive(child) {
		t.Errorf("background process %d was stopped", child)
	}
}

// A background process that never stops writing must not keep Run busy, and one that
// holds stdin without reading must not block it.
func TestRunReturnsDespiteBusyBackgroundProcess(t *testing.T) {
	for name, script := range map[string]string{
		"writes forever":      "(while :; do echo noise >&2; done) & echo $!",
		"does not read stdin": "exec 3<&0; sleep 30 <&3 >/dev/null 2>&1 & echo $!",
	} {
		t.Run(name, func(t *testing.T) {
			cmd := command(script)
			cmd.Stdin = bytes.Repeat([]byte("x"), 512*1024)
			cmd.DrainWait = 300 * time.Millisecond

			start := time.Now()
			res, out := mustRun(t, context.Background(), cmd)
			took := time.Since(start)
			pid(t, out)

			if res.Outcome != Exited {
				t.Errorf("Outcome = %q, want %q", res.Outcome, Exited)
			}
			if took > 3*time.Second {
				t.Errorf("Run took %v", took)
			}
		})
	}
}

// Helpers.

type output struct{ stdout, stderr bytes.Buffer }

func command(script string) Command {
	return Command{
		Shell:     "/bin/sh",
		Script:    script,
		Dir:       "/",
		Env:       []string{"PATH=/usr/local/bin:/usr/bin:/bin"},
		Timeout:   10 * time.Second,
		StopGrace: time.Second,
		DrainWait: time.Second,
	}
}

func mustRun(t *testing.T, ctx context.Context, cmd Command) (Result, *output) {
	t.Helper()

	// Not locked on purpose: Run promises not to call onOutput concurrently, and -race
	// reports it if it does.
	out := &output{}
	res, err := Run(ctx, cmd, func(stream Stream, data []byte) {
		switch stream {
		case Stdout:
			out.stdout.Write(data)
		case Stderr:
			out.stderr.Write(data)
		default:
			t.Errorf("unknown stream %q", stream)
		}
	})
	if err != nil {
		t.Fatalf("Run: %v", err)
	}
	return res, out
}

// pid reads the process ID a script printed, and stops that process after the test.
func pid(t *testing.T, out *output) int {
	t.Helper()

	id, err := strconv.Atoi(strings.TrimSpace(out.stdout.String()))
	if err != nil || id <= 1 {
		t.Fatalf("script did not print a process ID: %q", out.stdout.String())
	}
	t.Cleanup(func() { _ = syscall.Kill(id, syscall.SIGKILL) })
	return id
}

func alive(pid int) bool { return syscall.Kill(pid, 0) == nil }

func endsWithin(pid int, limit time.Duration) bool {
	for deadline := time.Now().Add(limit); time.Now().Before(deadline); time.Sleep(20 * time.Millisecond) {
		if !alive(pid) {
			return true
		}
	}
	return !alive(pid)
}
