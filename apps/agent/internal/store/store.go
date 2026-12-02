// Package store keeps commands and their output on disk, so that a command is never run
// twice and its output can be read again after a dropped connection or a restart.
//
// Each command has a directory named after its ID:
//
//	command.json  what is known about it; its existence means "never run this ID again"
//	output        the output so far; removed on release
//
// Scripts and their input are never stored. The promises this package has to keep are in
// PROTOCOL.md.
package store

import (
	"errors"
	"fmt"
	"io/fs"
	"os"
	"path/filepath"
	"regexp"
	"sync"
	"syscall"
	"time"

	"github.com/omotolaawokunle/helix-deploy/apps/agent/internal/diskfile"
)

var (
	ErrInvalidID    = errors.New("command ID is not a lower-case UUID")
	ErrExists       = errors.New("command already exists")
	ErrNotFound     = errors.New("command not found")
	ErrFinished     = errors.New("command has ended")
	ErrStillRunning = errors.New("command has not ended")
	ErrReleased     = errors.New("command was released")
	ErrLocked       = errors.New("store is in use by another process")
)

// Retention is how long a command is remembered after it ended.
const Retention = 24 * time.Hour

// IDs become directory names, so nothing else may get through.
var validID = regexp.MustCompile(`^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$`)

// Store is a directory of commands. It is safe for concurrent use.
type Store struct {
	dir  string
	lock *os.File

	mu       sync.Mutex
	commands map[string]*Command
}

// Open reads the store in dir, creating it if needed. Only one process can have it open.
//
// Commands that were running when the last process stopped are in Unfinished.
func Open(dir string) (_ *Store, err error) {
	if err := os.MkdirAll(dir, 0o700); err != nil {
		return nil, fmt.Errorf("create store: %w", err)
	}

	lock, err := lockDir(dir)
	if err != nil {
		return nil, err
	}
	defer func() {
		if err != nil {
			_ = lock.Close()
		}
	}()

	entries, err := os.ReadDir(dir)
	if err != nil {
		return nil, fmt.Errorf("read store: %w", err)
	}

	s := &Store{dir: dir, lock: lock, commands: make(map[string]*Command)}
	for _, entry := range entries {
		id := entry.Name()
		if !entry.IsDir() || !validID.MatchString(id) {
			continue
		}

		cmd, err := load(id, filepath.Join(dir, id))
		if errors.Is(err, fs.ErrNotExist) {
			// Creating or deleting it was interrupted. Either way it is not running.
			if err := os.RemoveAll(filepath.Join(dir, id)); err != nil {
				return nil, fmt.Errorf("clean up command %s: %w", id, err)
			}
			continue
		}
		if err != nil {
			return nil, fmt.Errorf("load command %s: %w", id, err)
		}
		s.commands[id] = cmd
	}
	return s, nil
}

// Close lets another process open the store. Commands must not be used after it.
func (s *Store) Close() error {
	return s.lock.Close()
}

// Create records a new command. Once it returns without an error, the ID is known even
// after a power cut, and the command may be started.
//
// ErrExists means that the command was started before and must not be started again. With
// any other error, nothing was recorded and the command must not be started either.
func (s *Store) Create(id string) (*Command, error) {
	if !validID.MatchString(id) {
		return nil, ErrInvalidID
	}

	// Held while writing, so that two requests with the same ID cannot both succeed.
	s.mu.Lock()
	defer s.mu.Unlock()

	if _, ok := s.commands[id]; ok {
		return nil, ErrExists
	}

	dir := filepath.Join(s.dir, id)
	cmd, err := create(id, dir)
	if err == nil {
		err = diskfile.SyncDir(s.dir)
	}
	if err != nil {
		if cmd != nil {
			_ = cmd.output.Close()
		}
		// If this fails too, the ID is reported as lost after a restart. That is safe.
		_ = os.RemoveAll(dir)
		return nil, fmt.Errorf("record command: %w", err)
	}

	s.commands[id] = cmd
	return cmd, nil
}

// Get returns a command that was created before, or ErrNotFound.
func (s *Store) Get(id string) (*Command, error) {
	s.mu.Lock()
	defer s.mu.Unlock()

	cmd, ok := s.commands[id]
	if !ok {
		return nil, ErrNotFound
	}
	return cmd, nil
}

// Unfinished returns the commands that have not ended. Right after Open, these are the
// ones the last process left behind: stop what is left of them, then Finish them as Lost.
func (s *Store) Unfinished() []*Command {
	s.mu.Lock()
	defer s.mu.Unlock()

	var unfinished []*Command
	for _, cmd := range s.commands {
		if _, ended := cmd.finishedAt(); !ended {
			unfinished = append(unfinished, cmd)
		}
	}
	return unfinished
}

// DeleteExpired forgets commands that ended more than Retention before now.
func (s *Store) DeleteExpired(now time.Time) error {
	s.mu.Lock()
	defer s.mu.Unlock()

	var errs []error
	for id, cmd := range s.commands {
		at, ended := cmd.finishedAt()
		if !ended || now.Sub(at) <= Retention {
			continue
		}
		if err := os.RemoveAll(cmd.dir); err != nil {
			errs = append(errs, fmt.Errorf("delete command %s: %w", id, err))
			continue
		}
		delete(s.commands, id)
	}
	return errors.Join(errs...)
}

// lockDir makes sure that two agents do not use the same store. The lock ends with the
// process, however it ends.
func lockDir(dir string) (*os.File, error) {
	f, err := os.OpenFile(filepath.Join(dir, "lock"), os.O_CREATE|os.O_RDWR, 0o600)
	if err != nil {
		return nil, fmt.Errorf("open lock: %w", err)
	}

	if err := syscall.Flock(int(f.Fd()), syscall.LOCK_EX|syscall.LOCK_NB); err != nil {
		_ = f.Close()
		if errors.Is(err, syscall.EWOULDBLOCK) {
			return nil, ErrLocked
		}
		return nil, fmt.Errorf("lock store: %w", err)
	}
	return f, nil
}
