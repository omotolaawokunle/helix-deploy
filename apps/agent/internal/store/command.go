package store

import (
	"bufio"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"io/fs"
	"os"
	"path/filepath"
	"slices"
	"sync"
	"time"

	"github.com/omotolaawokunle/helix-deploy/apps/agent/internal/diskfile"
	"github.com/omotolaawokunle/helix-deploy/apps/agent/internal/runner"
)

// Outcomes that only the agent as a whole can tell, next to those of the runner.
const (
	StartFailed runner.Outcome = "start_failed"
	Lost        runner.Outcome = "lost"
)

const (
	stateFile  = "command.json"
	outputFile = "output"

	maxOutput = 64 << 20 // Per command, including a few bytes for each event.
)

// Process identifies a running process. IDs are reused, also after a reboot, so the ID
// alone is not enough to recognise one.
type Process struct {
	PID       int    `json:"pid"`
	StartTime uint64 `json:"start_time"`
	BootID    string `json:"boot_id"`
}

// Exit is how a command ended.
type Exit struct {
	Outcome  runner.Outcome `json:"outcome"`
	ExitCode int            `json:"exit_code"`
	Signal   int            `json:"signal"`
	Duration time.Duration  `json:"duration_ns"`
	Message  string         `json:"message,omitempty"`

	// Truncated means that output is missing at the end. Finish sets it.
	Truncated bool `json:"truncated"`
}

// state is the content of command.json.
type state struct {
	Process *Process `json:"process,omitempty"`

	// Set together when the command has ended.
	Exit       *Exit     `json:"exit,omitempty"`
	FinishedAt time.Time `json:"finished_at,omitzero"`
	Events     uint64    `json:"events,omitempty"` // Output events, so without the exit.
	OutputSize int64     `json:"output_size,omitempty"`
}

// Command is one command in a Store. It is safe for concurrent use.
type Command struct {
	id  string
	dir string

	mu        sync.Mutex
	state     state
	output    *os.File // Open for writing until the command has ended.
	events    uint64
	size      int64 // Bytes of complete events. Anything after it is not valid.
	truncated bool
	released  bool
	changed   chan struct{} // Closed, and replaced, when there is something new to read.
}

// ID returns the command's ID.
func (c *Command) ID() string { return c.id }

// create makes the files of a new command. The state file comes last, because it is what
// makes the command exist.
func create(id, dir string) (*Command, error) {
	// Whatever is there was never a command, or Store would know it.
	if err := os.RemoveAll(dir); err != nil {
		return nil, err
	}
	if err := os.Mkdir(dir, 0o700); err != nil {
		return nil, err
	}

	output, err := os.OpenFile(filepath.Join(dir, outputFile), os.O_CREATE|os.O_EXCL|os.O_WRONLY, 0o600)
	if err != nil {
		return nil, err
	}

	c := &Command{id: id, dir: dir, output: output, changed: make(chan struct{})}
	if err := c.save(state{}); err != nil {
		_ = output.Close()
		return nil, err
	}
	return c, nil
}

// load reads a command from an earlier process. The error is fs.ErrNotExist if dir does
// not contain one.
func load(id, dir string) (*Command, error) {
	data, err := os.ReadFile(filepath.Join(dir, stateFile))
	if err != nil {
		return nil, err
	}

	c := &Command{id: id, dir: dir, changed: make(chan struct{})}
	if err := json.Unmarshal(data, &c.state); err != nil {
		// The ID is what matters most. Without the rest, the command counts as unfinished.
		c.state = state{}
	}

	if c.state.Exit != nil {
		c.events, c.size = c.state.Events, c.state.OutputSize
		_, err := os.Stat(filepath.Join(dir, outputFile))
		if err != nil && !errors.Is(err, fs.ErrNotExist) {
			return nil, err
		}
		c.released = err != nil
		return c, nil
	}

	// It was running, so the last event may be incomplete, and there may have been more.
	c.truncated = true
	// Nothing is added to it, but Finish still has to make sure that it is on disk.
	c.output, err = os.OpenFile(filepath.Join(dir, outputFile), os.O_CREATE|os.O_RDWR, 0o600)
	if err != nil {
		return nil, fmt.Errorf("open output: %w", err)
	}
	c.events, c.size, err = countEvents(c.output)
	if err != nil {
		_ = c.output.Close()
		return nil, err
	}
	return c, nil
}

// countEvents counts the complete events at the start of an output file.
func countEvents(output io.Reader) (events uint64, size int64, err error) {
	r := bufio.NewReaderSize(output, 1<<20)
	for {
		_, data, err := readFrame(r)
		if errors.Is(err, io.EOF) || errors.Is(err, errBadFrame) {
			return events, size, nil
		}
		if err != nil {
			return 0, 0, fmt.Errorf("read output: %w", err)
		}
		events++
		size += frameSize(data)
	}
}

// SetProcess records which process runs the command, to find it after a crash.
func (c *Command) SetProcess(p Process) error {
	c.mu.Lock()
	defer c.mu.Unlock()

	if c.state.Exit != nil {
		return ErrFinished
	}

	next := c.state
	next.Process = &p
	if err := c.save(next); err != nil {
		return fmt.Errorf("record process: %w", err)
	}
	c.state = next
	return nil
}

// Process returns what SetProcess recorded. It is false if nothing was.
func (c *Command) Process() (Process, bool) {
	c.mu.Lock()
	defer c.mu.Unlock()

	if c.state.Process == nil {
		return Process{}, false
	}
	return *c.state.Process, true
}

// Append adds output. It does not keep data.
//
// The command must continue when this fails. Output after the first failure, or over the
// size limit, is thrown away without an error, and the exit is marked as truncated.
func (c *Command) Append(stream runner.Stream, data []byte) error {
	c.mu.Lock()
	defer c.mu.Unlock()

	if c.state.Exit != nil {
		return ErrFinished
	}

	for chunk := range slices.Chunk(data, maxData) {
		if c.truncated {
			return nil
		}
		frame, err := encodeFrame(stream, chunk)
		if err != nil {
			return err
		}
		if c.size+int64(len(frame)) > maxOutput {
			c.truncated = true
			return nil
		}
		// At a fixed place, so that what a failed write left behind is never read.
		if _, err := c.output.WriteAt(frame, c.size); err != nil {
			c.truncated = true
			return fmt.Errorf("write output: %w", err)
		}
		c.size += int64(len(frame))
		c.events++
		c.notify()
	}
	return nil
}

// Finish records how the command ended. Only the first call counts; later ones return
// ErrFinished.
//
// With any other error, the exit can be read now but is forgotten when the agent restarts.
// The command is then unfinished again, and so reported as lost.
func (c *Command) Finish(exit Exit) error {
	c.mu.Lock()
	defer c.mu.Unlock()

	if c.state.Exit != nil {
		return ErrFinished
	}

	// The output has to be on disk before the state says that it is complete.
	var syncErr error
	if c.output != nil {
		syncErr = errors.Join(c.output.Sync(), c.output.Close())
		c.output = nil
	}

	exit.Truncated = c.truncated
	c.state.Exit = &exit
	c.state.FinishedAt = time.Now().UTC()
	c.state.Events = c.events
	c.state.OutputSize = c.size
	c.notify()

	if syncErr != nil {
		return fmt.Errorf("write output: %w", syncErr)
	}
	if err := c.save(c.state); err != nil {
		return fmt.Errorf("record exit: %w", err)
	}
	return nil
}

// Release deletes the output. The ID stays known until DeleteExpired.
func (c *Command) Release() error {
	c.mu.Lock()
	defer c.mu.Unlock()

	if c.state.Exit == nil {
		return ErrStillRunning
	}
	// A missing output file is how load recognises this. Nothing has to be written, so it
	// also works when the disk is full.
	if err := os.Remove(filepath.Join(c.dir, outputFile)); err != nil && !errors.Is(err, fs.ErrNotExist) {
		return fmt.Errorf("delete output: %w", err)
	}
	c.released = true
	return nil
}

// Released tells whether the output was deleted by Release.
func (c *Command) Released() bool {
	c.mu.Lock()
	defer c.mu.Unlock()

	return c.released
}

func (c *Command) finishedAt() (_ time.Time, ended bool) {
	c.mu.Lock()
	defer c.mu.Unlock()

	return c.state.FinishedAt, c.state.Exit != nil
}

func (c *Command) save(s state) error {
	data, err := json.Marshal(s)
	if err != nil {
		return err
	}
	return diskfile.Replace(filepath.Join(c.dir, stateFile), data)
}

// notify wakes all readers. c.mu must be held.
func (c *Command) notify() {
	close(c.changed)
	c.changed = make(chan struct{})
}
