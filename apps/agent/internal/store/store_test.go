package store

import (
	"bufio"
	"bytes"
	"context"
	"errors"
	"fmt"
	"io"
	"os"
	"os/exec"
	"path/filepath"
	"slices"
	"strings"
	"sync"
	"testing"
	"time"

	"github.com/omotolaawokunle/helix-deploy/apps/agent/internal/runner"
)

const (
	id1 = "11111111-1111-4111-8111-111111111111"
	id2 = "22222222-2222-4222-8222-222222222222"
)

var exited = Exit{Outcome: runner.Exited, ExitCode: 3, Duration: time.Second}

func TestCreate(t *testing.T) {
	s := open(t, t.TempDir())
	create1 := mustCreate(t, s, id1)

	if _, err := s.Create(id1); !errors.Is(err, ErrExists) {
		t.Errorf("second Create: %v, want ErrExists", err)
	}
	if got, err := s.Get(id1); err != nil || got != create1 {
		t.Errorf("Get = %v, %v, want the created command", got, err)
	}
	if _, err := s.Get(id2); !errors.Is(err, ErrNotFound) {
		t.Errorf("Get of an unknown ID: %v, want ErrNotFound", err)
	}
}

func TestCreateRefusesOtherNames(t *testing.T) {
	s := open(t, t.TempDir())
	for _, id := range []string{"", ".", "..", "lock", "../" + id1, id1 + "/x", id1 + "\n", strings.ToUpper("aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa")} {
		if _, err := s.Create(id); !errors.Is(err, ErrInvalidID) {
			t.Errorf("Create(%q): %v, want ErrInvalidID", id, err)
		}
	}
}

func TestCreateSucceedsOnceWhenConcurrent(t *testing.T) {
	s := open(t, t.TempDir())
	results := make(chan error, 20)
	for range cap(results) {
		go func() {
			_, err := s.Create(id1)
			results <- err
		}()
	}

	created := 0
	for range cap(results) {
		if err := <-results; err == nil {
			created++
		} else if !errors.Is(err, ErrExists) {
			t.Errorf("Create: %v", err)
		}
	}
	if created != 1 {
		t.Errorf("created %d times, want 1", created)
	}
}

func TestCreateThatFailsIsNotRemembered(t *testing.T) {
	if os.Getuid() == 0 {
		t.Skip("root may write anywhere")
	}
	dir := t.TempDir()
	s := open(t, dir)

	chmod(t, dir, 0o500)
	if _, err := s.Create(id1); err == nil {
		t.Fatal("Create succeeded in a read-only directory")
	}
	chmod(t, dir, 0o700)
	mustCreate(t, s, id1)
}

func TestReadEvents(t *testing.T) {
	s := open(t, t.TempDir())
	cmd := mustCreate(t, s, id1)
	mustAppend(t, cmd, runner.Stdout, "one")
	mustAppend(t, cmd, runner.Stderr, "\xff\x00")
	mustAppend(t, cmd, runner.Stdout, "") // Not an event.
	mustAppend(t, cmd, runner.Stdout, "three")
	mustFinish(t, cmd, exited)

	all := []string{"1 stdout one", "2 stderr \xff\x00", "3 stdout three", "4 exit exited"}
	for after, want := range map[uint64][]string{
		0:  all,
		2:  all[2:],
		3:  all[3:],
		4:  all[3:], // The exit is always sent,
		99: all[3:], // also when more was seen than is on disk.
	} {
		if got := readAll(t, cmd, after); !equal(got, want) {
			t.Errorf("after %d: got %q, want %q", after, got, want)
		}
	}
}

func TestLargeOutputIsSplit(t *testing.T) {
	s := open(t, t.TempDir())
	cmd := mustCreate(t, s, id1)
	data := bytes.Repeat([]byte("0123456789"), 10_000)
	if err := cmd.Append(runner.Stdout, data); err != nil {
		t.Fatal(err)
	}
	mustFinish(t, cmd, exited)

	r := reader(t, cmd, 0)
	var got []byte
	for {
		ev := next(t, r)
		if ev.Exit != nil {
			break
		}
		if len(ev.Data) > maxData {
			t.Errorf("event of %d bytes", len(ev.Data))
		}
		got = append(got, ev.Data...)
	}
	if !bytes.Equal(got, data) {
		t.Error("the data changed")
	}
}

func TestReaderWaitsForNewEvents(t *testing.T) {
	s := open(t, t.TempDir())
	cmd := mustCreate(t, s, id1)

	const events = 500
	var readers sync.WaitGroup
	for range 4 {
		r := reader(t, cmd, 0)
		readers.Go(func() {
			for want := uint64(1); want <= events+1; want++ {
				ev, err := r.Next(t.Context())
				if err != nil || ev.Seq != want || (ev.Exit != nil) != (want == events+1) {
					t.Errorf("event %d: got %+v, %v", want, ev, err)
					return
				}
			}
		})
	}

	for i := range events {
		mustAppend(t, cmd, runner.Stdout, fmt.Sprint(i))
	}
	mustFinish(t, cmd, exited)
	readers.Wait()
}

func TestReaderStopsWaitingWhenCancelled(t *testing.T) {
	s := open(t, t.TempDir())
	r := reader(t, mustCreate(t, s, id1), 0)

	ctx, cancel := context.WithTimeout(t.Context(), 50*time.Millisecond)
	defer cancel()
	if _, err := r.Next(ctx); !errors.Is(err, context.DeadlineExceeded) {
		t.Errorf("Next: %v, want DeadlineExceeded", err)
	}
}

func TestFinishCountsOnce(t *testing.T) {
	s := open(t, t.TempDir())
	cmd := mustCreate(t, s, id1)
	mustFinish(t, cmd, exited)

	if err := cmd.Finish(Exit{Outcome: runner.Cancelled}); !errors.Is(err, ErrFinished) {
		t.Errorf("second Finish: %v, want ErrFinished", err)
	}
	if err := cmd.Append(runner.Stdout, []byte("late")); !errors.Is(err, ErrFinished) {
		t.Errorf("Append: %v, want ErrFinished", err)
	}
	if err := cmd.SetProcess(Process{PID: 1}); !errors.Is(err, ErrFinished) {
		t.Errorf("SetProcess: %v, want ErrFinished", err)
	}
	if got, want := readAll(t, cmd, 0), []string{"1 exit exited"}; !equal(got, want) {
		t.Errorf("got %q, want %q", got, want)
	}
}

func TestOutputLimit(t *testing.T) {
	s := open(t, t.TempDir())
	cmd := mustCreate(t, s, id1)
	mustAppend(t, cmd, runner.Stdout, "first")
	cmd.size = maxOutput - 20 // Rather than writing 64 MiB.

	if err := cmd.Append(runner.Stdout, make([]byte, 100)); err != nil {
		t.Errorf("Append over the limit: %v, want no error", err)
	}
	// Would fit, but must not follow after a gap.
	mustAppend(t, cmd, runner.Stdout, "x")

	if cmd.events != 1 {
		t.Errorf("%d events, want 1", cmd.events)
	}
	mustFinish(t, cmd, exited)
	if !cmd.state.Exit.Truncated {
		t.Error("exit is not marked as truncated")
	}
}

func TestOutputWriteFailure(t *testing.T) {
	s := open(t, t.TempDir())
	cmd := mustCreate(t, s, id1)
	mustAppend(t, cmd, runner.Stdout, "kept")

	// Make writing fail, and nothing else.
	readOnly, err := os.Open(filepath.Join(cmd.dir, outputFile))
	if err != nil {
		t.Fatal(err)
	}
	_ = cmd.output.Close()
	cmd.output = readOnly

	if err := cmd.Append(runner.Stdout, []byte("fails")); err == nil {
		t.Error("the first failure was not reported")
	}
	mustAppend(t, cmd, runner.Stdout, "thrown away")
	mustFinish(t, cmd, exited)

	if got, want := readAll(t, cmd, 0), []string{"1 stdout kept", "2 exit exited truncated"}; !equal(got, want) {
		t.Errorf("got %q, want %q", got, want)
	}
}

func TestRelease(t *testing.T) {
	dir := t.TempDir()
	s := open(t, dir)
	cmd := mustCreate(t, s, id1)
	mustAppend(t, cmd, runner.Stdout, "secret")

	if err := cmd.Release(); !errors.Is(err, ErrStillRunning) {
		t.Errorf("Release while running: %v, want ErrStillRunning", err)
	}
	mustFinish(t, cmd, exited)
	for range 2 {
		if err := cmd.Release(); err != nil {
			t.Fatalf("Release: %v", err)
		}
	}

	check := func(s *Store) {
		t.Helper()
		cmd, err := s.Get(id1)
		if err != nil {
			t.Fatal(err)
		}
		if _, err := cmd.NewReader(0); !errors.Is(err, ErrReleased) {
			t.Errorf("NewReader: %v, want ErrReleased", err)
		}
		if _, err := s.Create(id1); !errors.Is(err, ErrExists) {
			t.Errorf("Create: %v, want ErrExists", err)
		}
	}
	check(s)
	check(reopen(t, s, dir))

	_ = filepath.WalkDir(dir, func(path string, d os.DirEntry, _ error) error {
		if data, _ := os.ReadFile(path); !d.IsDir() && bytes.Contains(data, []byte("secret")) {
			t.Errorf("output is still in %s", path)
		}
		return nil
	})
}

func TestDeleteExpired(t *testing.T) {
	dir := t.TempDir()
	s := open(t, dir)
	mustFinish(t, mustCreate(t, s, id1), exited)
	mustCreate(t, s, id2) // Still running, so it never expires.

	delete := func(after time.Duration) {
		t.Helper()
		if err := s.DeleteExpired(time.Now().Add(after)); err != nil {
			t.Fatal(err)
		}
	}

	delete(Retention - time.Minute)
	if _, err := s.Get(id1); err != nil {
		t.Errorf("deleted too early: %v", err)
	}
	delete(Retention + time.Minute)
	s = reopen(t, s, dir)
	if _, err := s.Get(id1); !errors.Is(err, ErrNotFound) {
		t.Errorf("Get: %v, want ErrNotFound", err)
	}
	if _, err := s.Get(id2); err != nil {
		t.Errorf("running command was deleted: %v", err)
	}
}

func TestOpenTwice(t *testing.T) {
	dir := t.TempDir()
	open(t, dir)
	if _, err := Open(dir); !errors.Is(err, ErrLocked) {
		t.Errorf("second Open: %v, want ErrLocked", err)
	}
}

func TestFilesArePrivate(t *testing.T) {
	dir := filepath.Join(t.TempDir(), "state")
	s := open(t, dir)
	mustFinish(t, mustCreate(t, s, id1), exited)

	_ = filepath.WalkDir(dir, func(path string, d os.DirEntry, err error) error {
		info, err := d.Info()
		if err != nil {
			t.Error(err)
		} else if info.Mode().Perm()&0o077 != 0 {
			t.Errorf("%s has mode %v", path, info.Mode())
		}
		return nil
	})
}

func TestReopenFinished(t *testing.T) {
	dir := t.TempDir()
	s := open(t, dir)
	cmd := mustCreate(t, s, id1)
	mustAppend(t, cmd, runner.Stdout, "hello")
	mustFinish(t, cmd, exited)

	s = reopen(t, s, dir)
	if got := s.Unfinished(); len(got) != 0 {
		t.Errorf("%d unfinished commands, want 0", len(got))
	}
	cmd, err := s.Get(id1)
	if err != nil {
		t.Fatal(err)
	}
	if got, want := readAll(t, cmd, 0), []string{"1 stdout hello", "2 exit exited"}; !equal(got, want) {
		t.Errorf("got %q, want %q", got, want)
	}
	if got := *cmd.state.Exit; got != exited {
		t.Errorf("Exit = %+v, want %+v", got, exited)
	}
}

// What an agent finds after it, or the server, stopped while a command was running.
func TestReopenUnfinished(t *testing.T) {
	frame := func(data string) []byte {
		f, err := encodeFrame(runner.Stdout, []byte(data))
		if err != nil {
			t.Fatal(err)
		}
		return f
	}
	damaged := frame("damaged")
	damaged[len(damaged)-1] ^= 1

	kept := []string{"1 stdout one", "2 stdout two"}
	tests := map[string]struct {
		tail []byte
		want []string
	}{
		"complete":            {nil, kept},
		"part of a header":    {frame("three")[:5], kept},
		"part of the data":    {frame("three")[:11], kept},
		"header without data": {frame("three")[:frameHeader], kept},
		"zeroes":              {make([]byte, 4096), kept},
		"damaged data":        {append(damaged, frame("after it")...), kept},
		"one more event":      {frame("three"), append(kept[:2:2], "3 stdout three")},
	}

	for name, tt := range tests {
		t.Run(name, func(t *testing.T) {
			dir := t.TempDir()
			s := open(t, dir)
			cmd := mustCreate(t, s, id1)
			process := Process{PID: 42, StartTime: 1 << 60, BootID: "boot"}
			if err := cmd.SetProcess(process); err != nil {
				t.Fatal(err)
			}
			mustAppend(t, cmd, runner.Stdout, "one")
			mustAppend(t, cmd, runner.Stdout, "two")
			if _, err := cmd.output.WriteAt(tt.tail, cmd.size); err != nil {
				t.Fatal(err)
			}

			s = reopen(t, s, dir)
			unfinished := s.Unfinished()
			if len(unfinished) != 1 || unfinished[0].ID() != id1 {
				t.Fatalf("Unfinished = %v, want the one command", unfinished)
			}
			cmd = unfinished[0]
			if got, ok := cmd.Process(); !ok || got != process {
				t.Errorf("Process = %+v, %v, want %+v", got, ok, process)
			}
			mustFinish(t, cmd, Exit{Outcome: Lost})

			want := append(tt.want[:len(tt.want):len(tt.want)], fmt.Sprintf("%d exit lost truncated", len(tt.want)+1))
			if got := readAll(t, cmd, 0); !equal(got, want) {
				t.Errorf("got %q, want %q", got, want)
			}

			// And it stays that way.
			s = reopen(t, s, dir)
			cmd, err := s.Get(id1)
			if err != nil {
				t.Fatal(err)
			}
			if got := readAll(t, cmd, 0); !equal(got, want) {
				t.Errorf("after reopening: got %q, want %q", got, want)
			}
		})
	}
}

func TestOpenAfterInterruptedCreate(t *testing.T) {
	dir := t.TempDir()
	if err := os.MkdirAll(filepath.Join(dir, id1), 0o700); err != nil {
		t.Fatal(err)
	}
	if err := os.WriteFile(filepath.Join(dir, id1, stateFile+".tmp"), []byte("{"), 0o600); err != nil {
		t.Fatal(err)
	}

	s := open(t, dir)
	if _, err := s.Get(id1); !errors.Is(err, ErrNotFound) {
		t.Errorf("Get: %v, want ErrNotFound", err)
	}
	mustCreate(t, s, id1) // It never started, so it may run.
}

// Even if nothing else can be read, the ID must not run again.
func TestOpenWithDamagedState(t *testing.T) {
	dir := t.TempDir()
	s := open(t, dir)
	mustCreate(t, s, id1)
	if err := os.WriteFile(filepath.Join(dir, id1, stateFile), nil, 0o600); err != nil {
		t.Fatal(err)
	}

	s = reopen(t, s, dir)
	if _, err := s.Create(id1); !errors.Is(err, ErrExists) {
		t.Errorf("Create: %v, want ErrExists", err)
	}
	if got := len(s.Unfinished()); got != 1 {
		t.Errorf("%d unfinished commands, want 1", got)
	}
}

func TestMissingOutputIsNotTheEnd(t *testing.T) {
	s := open(t, t.TempDir())
	cmd := mustCreate(t, s, id1)
	mustAppend(t, cmd, runner.Stdout, "hello")
	mustFinish(t, cmd, exited)
	if err := os.Truncate(filepath.Join(cmd.dir, outputFile), 0); err != nil {
		t.Fatal(err)
	}

	_, err := reader(t, cmd, 0).Next(t.Context())
	if !errors.Is(err, errBadFrame) || errors.Is(err, io.EOF) {
		t.Errorf("Next: %v, want errBadFrame", err)
	}
}

// Kills a real process in the middle of writing. Everything it said was stored must be there.
func TestKilledWhileWriting(t *testing.T) {
	if dir := os.Getenv("STORE_TEST_WRITER"); dir != "" {
		writeUntilKilled(dir)
	}

	for round := range 5 {
		dir := t.TempDir()
		proc := exec.Command(os.Args[0], "-test.run=^TestKilledWhileWriting$")
		proc.Env = append(os.Environ(), "STORE_TEST_WRITER="+dir)
		stdout, err := proc.StdoutPipe()
		if err != nil {
			t.Fatal(err)
		}
		if err := proc.Start(); err != nil {
			t.Fatal(err)
		}

		stored := 0
		lines := bufio.NewScanner(stdout)
		for lines.Scan() {
			stored++
			if stored == 200+round*37 {
				_ = proc.Process.Kill()
			}
		}
		_ = proc.Wait()
		if stored < 200 {
			t.Fatalf("writer stopped by itself after %d events", stored)
		}

		s := open(t, dir)
		cmd, err := s.Get(id1)
		if err != nil {
			t.Fatal(err)
		}
		mustFinish(t, cmd, Exit{Outcome: Lost})

		got := readAll(t, cmd, 0)
		if len(got)-1 < stored {
			t.Errorf("%d events on disk, but %d were reported as stored", len(got)-1, stored)
		}
		for i, ev := range got[:len(got)-1] {
			if want := fmt.Sprintf("%d stdout event %d", i+1, i+1); ev != want {
				t.Fatalf("got %q, want %q", ev, want)
			}
		}
	}
}

func writeUntilKilled(dir string) {
	s, err := Open(dir)
	if err != nil {
		panic(err)
	}
	cmd, err := s.Create(id1)
	if err != nil {
		panic(err)
	}
	for i := 1; ; i++ {
		if err := cmd.Append(runner.Stdout, fmt.Appendf(nil, "event %d", i)); err != nil {
			panic(err)
		}
		fmt.Println(i)
	}
}

// Needs a small file system that it may fill:
//
//	docker run --rm --tmpfs /small:size=1m -e STORE_TEST_SMALL_DISK=/small …
func TestFullDisk(t *testing.T) {
	dir := os.Getenv("STORE_TEST_SMALL_DISK")
	if dir == "" {
		t.Skip("STORE_TEST_SMALL_DISK is not set")
	}
	dir = filepath.Join(dir, "store")
	s := open(t, dir)
	cmd := mustCreate(t, s, id1)

	failures := 0
	for range 200 {
		if err := cmd.Append(runner.Stdout, bytes.Repeat([]byte("x"), maxData)); err != nil {
			failures++
		}
	}
	if failures != 1 {
		t.Errorf("%d failures reported, want 1", failures)
	}
	if err := os.WriteFile(filepath.Join(filepath.Dir(dir), "filler"), make([]byte, 1<<20), 0o600); err == nil {
		t.Fatal("the disk is not full")
	}

	if _, err := s.Create(id2); err == nil {
		t.Error("Create succeeded on a full disk")
	}
	if err := cmd.Finish(exited); err == nil {
		t.Log("the exit still fitted on the disk")
	}

	got := readAll(t, cmd, 0)
	if last := got[len(got)-1]; !strings.HasSuffix(last, "exit exited truncated") {
		t.Errorf("last event is %q", last)
	}
	if err := cmd.Release(); err != nil {
		t.Errorf("Release on a full disk: %v", err)
	}
	mustCreate(t, s, id2) // There is room again.
}

// Helpers.

func open(t *testing.T, dir string) *Store {
	t.Helper()
	s, err := Open(dir)
	if err != nil {
		t.Fatalf("Open: %v", err)
	}
	t.Cleanup(func() { _ = s.Close() })
	return s
}

// reopen does what a restarted agent does. Nothing is written when closing, so to the new
// store it looks the same as after a crash.
func reopen(t *testing.T, s *Store, dir string) *Store {
	t.Helper()
	if err := s.Close(); err != nil {
		t.Fatal(err)
	}
	return open(t, dir)
}

func mustCreate(t *testing.T, s *Store, id string) *Command {
	t.Helper()
	cmd, err := s.Create(id)
	if err != nil {
		t.Fatalf("Create: %v", err)
	}
	return cmd
}

func mustAppend(t *testing.T, cmd *Command, stream runner.Stream, data string) {
	t.Helper()
	if err := cmd.Append(stream, []byte(data)); err != nil {
		t.Fatalf("Append: %v", err)
	}
}

func mustFinish(t *testing.T, cmd *Command, exit Exit) {
	t.Helper()
	if err := cmd.Finish(exit); err != nil {
		t.Fatalf("Finish: %v", err)
	}
}

func reader(t *testing.T, cmd *Command, after uint64) *Reader {
	t.Helper()
	r, err := cmd.NewReader(after)
	if err != nil {
		t.Fatalf("NewReader: %v", err)
	}
	t.Cleanup(func() { _ = r.Close() })
	return r
}

func next(t *testing.T, r *Reader) Event {
	t.Helper()
	ctx, cancel := context.WithTimeout(t.Context(), 5*time.Second)
	defer cancel()
	ev, err := r.Next(ctx)
	if err != nil {
		t.Fatalf("Next: %v", err)
	}
	return ev
}

// readAll reads a finished command, as "<seq> <stream> <data>" and "<seq> exit <outcome>".
func readAll(t *testing.T, cmd *Command, after uint64) []string {
	t.Helper()
	r := reader(t, cmd, after)
	defer r.Close() // While it is open, Release does not free the disk space.

	var events []string
	for {
		ev := next(t, r)
		if ev.Exit == nil {
			events = append(events, fmt.Sprintf("%d %s %s", ev.Seq, ev.Stream, ev.Data))
			continue
		}
		last := fmt.Sprintf("%d exit %s", ev.Seq, ev.Exit.Outcome)
		if ev.Exit.Truncated {
			last += " truncated"
		}
		if _, err := r.Next(t.Context()); !errors.Is(err, io.EOF) {
			t.Errorf("Next after the exit: %v, want io.EOF", err)
		}
		return append(events, last)
	}
}

func chmod(t *testing.T, path string, mode os.FileMode) {
	t.Helper()
	if err := os.Chmod(path, mode); err != nil {
		t.Fatal(err)
	}
}

func equal(a, b []string) bool { return slices.Equal(a, b) }
