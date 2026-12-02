package store

import (
	"context"
	"errors"
	"fmt"
	"io"
	"os"
	"path/filepath"

	"github.com/omotolaawokunle/helix-deploy/apps/agent/internal/runner"
)

// Event is a piece of output or, as the last one, the exit.
type Event struct {
	Seq uint64 // Counts from 1 for each command, without gaps.

	Stream runner.Stream
	Data   []byte

	Exit *Exit // Nil for output.
}

// Reader returns the events of one command in order. Several readers can read the same
// command, but each is for one goroutine.
type Reader struct {
	cmd   *Command
	file  *os.File
	after uint64

	seq  uint64
	pos  int64
	done bool
}

// NewReader returns a reader for the events after number after; 0 means all. Close it
// when done.
func (c *Command) NewReader(after uint64) (*Reader, error) {
	c.mu.Lock()
	defer c.mu.Unlock()

	if c.released {
		return nil, ErrReleased
	}
	// Once open, the file stays readable even if the command is released. It also keeps
	// using disk space until the reader is closed.
	f, err := os.Open(filepath.Join(c.dir, outputFile))
	if err != nil {
		return nil, fmt.Errorf("open output: %w", err)
	}
	return &Reader{cmd: c, file: f, after: after}, nil
}

// Next returns the next event, waiting for it if the command is still running. After the
// exit it returns io.EOF.
//
// The exit is always returned, even if its number is not above after. Following a power
// cut there can be fewer events on disk than were sent before it.
func (r *Reader) Next(ctx context.Context) (Event, error) {
	for {
		if err := ctx.Err(); err != nil {
			return Event{}, err
		}

		r.cmd.mu.Lock()
		size, exit, changed := r.cmd.size, r.cmd.state.Exit, r.cmd.changed
		r.cmd.mu.Unlock()

		if r.pos < size {
			stream, data, err := readFrame(r.file)
			if errors.Is(err, io.EOF) {
				err = errBadFrame // There should be more. io.EOF would look like the normal end.
			}
			if err != nil {
				return Event{}, fmt.Errorf("read output: %w", err)
			}
			r.pos += frameSize(data)
			r.seq++
			if r.seq > r.after {
				return Event{Seq: r.seq, Stream: stream, Data: data}, nil
			}
			continue
		}

		if exit != nil {
			if r.done {
				return Event{}, io.EOF
			}
			r.done = true
			last := *exit
			return Event{Seq: r.seq + 1, Exit: &last}, nil
		}

		select {
		case <-changed:
		case <-ctx.Done():
		}
	}
}

// Close closes the reader.
func (r *Reader) Close() error { return r.file.Close() }
