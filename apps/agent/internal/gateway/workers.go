package gateway

import (
	"crypto/sha256"
	"crypto/subtle"
	"encoding/json"
	"errors"
	"net/http"
	"strconv"
	"time"

	"github.com/omotolaawokunle/helix-deploy/apps/agent/internal/protocol"
)

// More than any request that fits in a message to the agent.
const maxBody = 2 * protocol.MaxMessage

// WorkerHandler serves Laravel. Whoever can use it can run commands on all servers, so it
// must not be reachable from outside, and it checks the secret as well.
func (g *Gateway) WorkerHandler() http.Handler {
	mux := http.NewServeMux()
	mux.HandleFunc("GET /v1/agents/{agent}", g.serveStatus)
	mux.HandleFunc("DELETE /v1/agents/{agent}/session", g.serveDisconnect)
	mux.HandleFunc("PUT /v1/agents/{agent}/commands/{id}", g.serveExec)
	mux.HandleFunc("GET /v1/agents/{agent}/commands/{id}/events", g.serveEvents)
	mux.HandleFunc("POST /v1/agents/{agent}/commands/{id}/cancel", g.serveCancel)
	mux.HandleFunc("DELETE /v1/agents/{agent}/commands/{id}", g.serveRelease)

	want := sha256.Sum256([]byte("Bearer " + g.secret))
	return http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		// Hashes have the same length, so comparing takes the same time for every guess.
		got := sha256.Sum256([]byte(r.Header.Get("Authorization")))
		if subtle.ConstantTimeCompare(got[:], want[:]) != 1 {
			fail(w, http.StatusUnauthorized, "unauthorized")
			return
		}
		mux.ServeHTTP(w, r)
	})
}

func (g *Gateway) serveStatus(w http.ResponseWriter, r *http.Request) {
	type status struct {
		Connected    bool       `json:"connected"`
		AgentVersion string     `json:"agent_version,omitempty"`
		ConnectedAt  *time.Time `json:"connected_at,omitempty"`
	}
	answer := status{}
	if s := g.session(r.PathValue("agent")); s != nil {
		answer = status{Connected: true, AgentVersion: s.version, ConnectedAt: &s.connectedAt}
	}
	writeJSON(w, http.StatusOK, answer)
}

func (g *Gateway) serveDisconnect(w http.ResponseWriter, r *http.Request) {
	g.disconnect(r.PathValue("agent"))
	w.WriteHeader(http.StatusNoContent)
}

func (g *Gateway) serveExec(w http.ResponseWriter, r *http.Request) {
	s, id := g.target(w, r)
	if s == nil {
		return
	}

	var body struct {
		Script    string `json:"script"`
		User      string `json:"user"`
		TimeoutMS int64  `json:"timeout_ms"`
		Stdin     []byte `json:"stdin"`
	}
	err := json.NewDecoder(http.MaxBytesReader(w, r.Body, maxBody)).Decode(&body)
	var tooLarge *http.MaxBytesError
	if errors.As(err, &tooLarge) {
		refuseTooLarge(w, id)
		return
	}
	if err != nil {
		fail(w, http.StatusBadRequest, "invalid_body")
		return
	}

	g.stream(w, r, s, id, 0, &protocol.Exec{
		ID:        id,
		Script:    body.Script,
		User:      body.User,
		TimeoutMS: body.TimeoutMS,
		Stdin:     body.Stdin,
	})
}

func (g *Gateway) serveEvents(w http.ResponseWriter, r *http.Request) {
	s, id := g.target(w, r)
	if s == nil {
		return
	}
	after, err := strconv.ParseUint(r.URL.Query().Get("after"), 10, 63)
	if err != nil {
		fail(w, http.StatusBadRequest, "invalid_after")
		return
	}
	g.stream(w, r, s, id, after, &protocol.Resume{ID: id, After: after})
}

func (g *Gateway) serveCancel(w http.ResponseWriter, r *http.Request) {
	if s, id := g.target(w, r); s != nil {
		s.forward(w, &protocol.Cancel{ID: id})
	}
}

func (g *Gateway) serveRelease(w http.ResponseWriter, r *http.Request) {
	if s, id := g.target(w, r); s != nil {
		s.forward(w, &protocol.Release{ID: id})
	}
}

// target returns the session and the command that a request is for. If it returns nil, it
// has answered the request.
func (g *Gateway) target(w http.ResponseWriter, r *http.Request) (*session, string) {
	id := r.PathValue("id")
	if !protocol.ValidID(id) {
		fail(w, http.StatusBadRequest, "invalid_id")
		return nil, ""
	}
	s := g.session(r.PathValue("agent"))
	if s == nil {
		fail(w, http.StatusServiceUnavailable, "agent_not_connected")
	}
	return s, id
}

// forward sends a message that gets no answer.
func (s *session) forward(w http.ResponseWriter, m protocol.Message) {
	if err := s.write(s.ctx, m); err != nil {
		fail(w, http.StatusServiceUnavailable, "agent_not_connected")
		return
	}
	w.WriteHeader(http.StatusAccepted)
}

// stream sends a request to the agent and its answers to the worker, one JSON object per
// line, until the command has ended or either side is gone.
func (g *Gateway) stream(w http.ResponseWriter, r *http.Request, s *session, id string, after uint64, request protocol.Message) {
	data, err := protocol.Marshal(request)
	if err != nil {
		fail(w, http.StatusBadRequest, "invalid_body")
		return
	}
	// The agent closes the connection when a message is larger, which would interrupt all
	// its other commands.
	if len(data) > protocol.MaxMessage {
		refuseTooLarge(w, id)
		return
	}

	sub, err := s.subscribe(id, after, request, data)
	if errors.Is(err, errEnded) {
		fail(w, http.StatusServiceUnavailable, "agent_not_connected")
		return
	}
	lines := newLineWriter(w, g.write)
	if err != nil {
		// Not the same as above: the agent may have received the request.
		lines.interrupted(reasonDisconnected)
		return
	}
	defer s.unsubscribe(id, sub)

	if !lines.send(nil) { // Sends the headers, so that the worker knows it got through.
		return
	}
	keepAlive := time.NewTicker(g.keepAlive)
	defer keepAlive.Stop()

	for {
		select {
		case m, ok := <-sub.events:
			if !ok {
				if sub.interrupted != "" {
					lines.interrupted(sub.interrupted)
				}
				return
			}
			line, err := protocol.Marshal(m)
			if err != nil || !lines.send(line) {
				return
			}
		case <-keepAlive.C:
			if !lines.send(nil) {
				return
			}
		case <-r.Context().Done():
			return
		}
	}
}

// lineWriter sends lines at once, and gives up on a worker that does not read them.
type lineWriter struct {
	w       http.ResponseWriter
	control *http.ResponseController
	timeout time.Duration
}

func newLineWriter(w http.ResponseWriter, timeout time.Duration) *lineWriter {
	w.Header().Set("Content-Type", "application/x-ndjson")
	w.Header().Set("Cache-Control", "no-store")
	return &lineWriter{w: w, control: http.NewResponseController(w), timeout: timeout}
}

// send returns whether it succeeded.
func (l *lineWriter) send(line []byte) bool {
	if err := l.control.SetWriteDeadline(time.Now().Add(l.timeout)); err != nil {
		return false
	}
	if _, err := l.w.Write(append(line, '\n')); err != nil {
		return false
	}
	return l.control.Flush() == nil
}

func (l *lineWriter) interrupted(reason string) {
	l.send([]byte(`{"type":"interrupted","reason":"` + reason + `"}`))
}

// refuseTooLarge answers as the agent would, so that workers have one case to handle.
func refuseTooLarge(w http.ResponseWriter, id string) {
	line, err := protocol.Marshal(&protocol.Rejected{
		ID:      id,
		Request: protocol.Type(&protocol.Exec{}),
		Code:    "too_large",
		Message: "the script and stdin do not fit in one message",
	})
	if err != nil {
		fail(w, http.StatusInternalServerError, "internal")
		return
	}
	newLineWriter(w, time.Minute).send(line)
}

func fail(w http.ResponseWriter, status int, code string) {
	writeJSON(w, status, map[string]string{"error": code})
}

func writeJSON(w http.ResponseWriter, status int, v any) {
	w.Header().Set("Content-Type", "application/json")
	w.WriteHeader(status)
	// Fails only if the worker is gone.
	_ = json.NewEncoder(w).Encode(v)
}
