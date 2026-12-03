package connection

import (
	"context"
	"errors"
	"fmt"
	"math"
	"sync"
	"time"

	"github.com/coder/websocket"

	"github.com/omotolaawokunle/helix-deploy/apps/agent/internal/executor"
	"github.com/omotolaawokunle/helix-deploy/apps/agent/internal/protocol"
	"github.com/omotolaawokunle/helix-deploy/apps/agent/internal/runner"
	"github.com/omotolaawokunle/helix-deploy/apps/agent/internal/store"
)

var errIdle = errors.New("nothing was received from the gateway")

// session is one connection. Commands outlive it.
type session struct {
	client *Client
	conn   *websocket.Conn

	// Ends with the connection; its cause is why.
	ctx  context.Context
	end  context.CancelCauseFunc
	idle *time.Timer

	sending sync.WaitGroup
	mu      sync.Mutex
	streams map[string]*stream
}

// stream sends the events of one command.
type stream struct {
	cancel context.CancelFunc
	done   chan struct{}
}

func newSession(c *Client) *session {
	// Not a child of Run's context: after that is cancelled, the last events still go out.
	ctx, end := context.WithCancelCause(context.Background())
	return &session{
		client:  c,
		ctx:     ctx,
		end:     end,
		idle:    time.AfterFunc(c.handshake+c.timings.idle, func() { end(errIdle) }),
		streams: make(map[string]*stream),
	}
}

// close ends the session and waits for its goroutines.
func (s *session) close() {
	s.idle.Stop()
	s.end(nil)
	s.sending.Wait()
}

// received notes that the gateway is still there. Pings count too.
func (s *session) received() { s.idle.Reset(s.client.timings.idle) }

// run handles messages until the connection ends, and returns why it did.
func (s *session) run(ctx context.Context, conn *websocket.Conn) error {
	s.conn = conn
	s.received()

	stop := context.AfterFunc(ctx, func() {
		s.drain()
		_ = conn.Close(websocket.StatusGoingAway, "agent is stopping")
	})
	defer stop()

	for {
		m, err := read(s.ctx, conn)
		if err != nil {
			if cause := context.Cause(s.ctx); cause != nil {
				return cause // Says more than "context cancelled".
			}
			return err
		}
		s.received()

		if err := s.handle(m); err != nil {
			return err
		}
	}
}

func (s *session) handle(m protocol.Message) error {
	exec := s.client.exec

	switch m := m.(type) {
	case *protocol.Exec:
		duplicate, err := exec.Exec(executor.Request{
			ID:      m.ID,
			Script:  m.Script,
			User:    m.User,
			Timeout: milliseconds(m.TimeoutMS),
			Stdin:   m.Stdin,
		})
		if err != nil {
			s.reject(m, m.ID, err)
			return nil
		}
		s.stream(m, m.ID, 0, &protocol.Accepted{ID: m.ID, Duplicate: duplicate})

	case *protocol.Resume:
		s.stream(m, m.ID, m.After, nil)

	case *protocol.Cancel:
		if err := exec.Cancel(m.ID); err != nil {
			s.reject(m, m.ID, err)
		}

	case *protocol.Release:
		if err := exec.Release(m.ID); err != nil {
			s.reject(m, m.ID, err)
		}

	default:
		_ = s.conn.Close(protocol.CloseMalformed, "unexpected message")
		return fmt.Errorf("got %T, which is not for agents", m)
	}
	return nil
}

// stream starts sending the events of a command after number after, as asked by request.
// They follow first if it is not nil. It takes over from an earlier stream of the command.
func (s *session) stream(request protocol.Message, id string, after uint64, first protocol.Message) {
	ctx, cancel := context.WithCancel(s.ctx)
	this := &stream{cancel: cancel, done: make(chan struct{})}

	s.mu.Lock()
	previous := s.streams[id]
	s.streams[id] = this
	s.mu.Unlock()

	s.sending.Go(func() {
		defer func() {
			cancel()
			s.mu.Lock()
			if s.streams[id] == this {
				delete(s.streams, id)
			}
			s.mu.Unlock()
			close(this.done)
		}()

		// Wait here and not in the caller, which has to keep reading messages.
		if previous != nil {
			previous.cancel()
			<-previous.done
		}

		s.sendEvents(ctx, request, id, after, first)
	})
}

// sendEvents sends events until the exit, until ctx is cancelled or until sending fails.
func (s *session) sendEvents(ctx context.Context, request protocol.Message, id string, after uint64, first protocol.Message) {
	if first != nil && !s.send(first) {
		return
	}

	events, err := s.client.exec.Resume(id, after)
	if err != nil {
		s.reject(request, id, err)
		return
	}
	defer events.Close()

	for {
		ev, err := events.Next(ctx)
		if ctx.Err() != nil {
			return
		}
		if err != nil {
			s.client.log.Error("cannot read output", "command", id, "error", err)
			s.reject(request, id, &executor.Rejection{Code: executor.StorageFailed, Message: "the output could not be read"})
			return
		}

		if ev.Exit != nil {
			s.send(exitMessage(id, ev))
			return
		}
		if !s.send(&protocol.Output{ID: id, Seq: ev.Seq, Stream: string(ev.Stream), Data: ev.Data}) {
			return
		}
	}
}

// send returns whether it succeeded. If not, the connection is ending.
func (s *session) send(m protocol.Message) bool {
	// Not a stream's context: cancelling a write halfway closes the whole connection.
	ctx, cancel := context.WithTimeout(s.ctx, s.client.timings.write)
	defer cancel()

	err := write(ctx, s.conn, m)
	if err != nil {
		// The gateway may have closed the connection and said why. Leave run some time to
		// read that, because it decides when to connect again.
		time.AfterFunc(s.client.timings.closing, func() { s.end(err) })
	}
	return err == nil
}

func (s *session) reject(request protocol.Message, id string, err error) {
	var rejection *executor.Rejection
	if !errors.As(err, &rejection) {
		rejection = &executor.Rejection{Code: executor.Invalid, Message: err.Error()}
	}
	s.client.log.Warn("request refused", "request", protocol.Type(request), "command", id, "code", rejection.Code)
	s.send(&protocol.Rejected{
		ID:      id,
		Request: protocol.Type(request),
		Code:    string(rejection.Code),
		Message: rejection.Message,
	})
}

// drain waits until all streams have ended, but not for long: those of running commands
// do not end.
func (s *session) drain() {
	timeout := time.After(s.client.timings.drain)
	poll := time.NewTicker(10 * time.Millisecond)
	defer poll.Stop()

	for {
		s.mu.Lock()
		left := len(s.streams)
		s.mu.Unlock()
		if left == 0 {
			return
		}

		select {
		case <-poll.C:
		case <-timeout:
			return
		case <-s.ctx.Done():
			return
		}
	}
}

func exitMessage(id string, ev store.Event) *protocol.Exit {
	m := &protocol.Exit{
		ID:         id,
		Seq:        ev.Seq,
		Outcome:    string(ev.Exit.Outcome),
		Signal:     ev.Exit.Signal,
		DurationMS: ev.Exit.Duration.Milliseconds(),
		Truncated:  ev.Exit.Truncated,
		Message:    ev.Exit.Message,
	}
	// Otherwise 0 would look like a success where there is no exit code.
	switch ev.Exit.Outcome {
	case runner.Exited, runner.TimedOut, runner.Cancelled:
		if m.Signal == 0 {
			m.ExitCode = &ev.Exit.ExitCode
		}
	}
	return m
}

// milliseconds converts without overflowing, which could turn nonsense into a valid time.
func milliseconds(ms int64) time.Duration {
	const limit = math.MaxInt64 / int64(time.Millisecond)
	return time.Duration(min(max(ms, 0), limit)) * time.Millisecond
}
