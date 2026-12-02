package gateway

import (
	"errors"

	"github.com/omotolaawokunle/helix-deploy/apps/agent/internal/protocol"
)

// Why a worker's stream ended before the command did.
const (
	reasonDisconnected = "agent_disconnected"
	reasonTooSlow      = "too_slow"
	reasonReplaced     = "replaced"
	reasonStopping     = "gateway_stopping"
)

var errEnded = errors.New("the session has ended")

// subscription is a worker that reads the events of a command. Its fields other than
// events are protected by session.mu.
type subscription struct {
	// Closed after the last message. Then interrupted is set, if the command has not ended,
	// and does not change any more.
	events      chan protocol.Message
	interrupted string

	// Events of an earlier subscription can still arrive after this one starts. They are
	// recognised by their number, and by coming before the answer to our request.
	request  string // The type of the request that started it.
	accepted bool   // Or nothing to wait for.
	next     uint64 // The number of the next event.
}

// take decides whether a message is for the worker, and whether it is the last one.
func (sub *subscription) take(m protocol.Message) (ok, last bool) {
	switch m := m.(type) {
	case *protocol.Accepted:
		if sub.accepted {
			return false, false
		}
		sub.accepted = true
		return true, false

	case *protocol.Output:
		if !sub.accepted || m.Seq != sub.next {
			return false, false
		}
		sub.next++
		return true, false

	case *protocol.Exit:
		// Lower is possible after a power cut on the server.
		ok := sub.accepted && m.Seq <= sub.next
		return ok, ok

	case *protocol.Rejected:
		// Refusing to cancel or release a command does not end reading it.
		ok := m.Request == sub.request
		return ok, ok
	}
	return false, false
}

// subscribe sends a request to the agent and returns its answers. It replaces an earlier
// subscription for the same command.
func (s *session) subscribe(id string, after uint64, request protocol.Message, data []byte) (*subscription, error) {
	kind := protocol.Type(request)
	_, isExec := request.(*protocol.Exec)
	sub := &subscription{
		events:   make(chan protocol.Message, s.gateway.queue),
		request:  kind,
		accepted: !isExec,
		next:     after + 1,
	}

	s.requesting.Lock()
	defer s.requesting.Unlock()

	s.mu.Lock()
	if s.subscriptions == nil {
		s.mu.Unlock()
		return nil, errEnded
	}
	if previous := s.subscriptions[id]; previous != nil {
		s.finish(id, previous, reasonReplaced)
	}
	s.subscriptions[id] = sub
	s.mu.Unlock()

	if err := s.writeRaw(s.ctx, data); err != nil {
		// The agent may have got it all the same, so the worker has to ask again.
		s.unsubscribe(id, sub)
		s.cancel(err)
		return nil, err
	}
	return sub, nil
}

// unsubscribe is for a worker that has stopped reading.
func (s *session) unsubscribe(id string, sub *subscription) {
	s.mu.Lock()
	defer s.mu.Unlock()

	if s.subscriptions[id] == sub {
		s.finish(id, sub, reasonReplaced)
	}
}

// deliver passes a message to the worker that reads this command, if there is one. It
// never waits: that would hold up the agent's other commands.
func (s *session) deliver(id string, m protocol.Message) {
	s.mu.Lock()
	defer s.mu.Unlock()

	sub := s.subscriptions[id]
	if sub == nil {
		return
	}
	ok, last := sub.take(m)
	if !ok {
		return
	}

	select {
	case sub.events <- m:
	default:
		// The worker can continue after the last event it got.
		s.finish(id, sub, reasonTooSlow)
		return
	}
	if last {
		s.finish(id, sub, "")
	}
}

func (s *session) endSubscriptions(reason string) {
	s.mu.Lock()
	defer s.mu.Unlock()

	for id, sub := range s.subscriptions {
		s.finish(id, sub, reason)
	}
	s.subscriptions = nil
}

// finish ends a subscription that is in s.subscriptions. s.mu must be held.
func (s *session) finish(id string, sub *subscription, interrupted string) {
	delete(s.subscriptions, id)
	sub.interrupted = interrupted
	close(sub.events)
}
