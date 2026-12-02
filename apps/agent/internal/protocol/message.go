// Package protocol has what the agent and the gateway must agree on: the messages they
// exchange, what they sign and why they close a connection. See PROTOCOL.md.
package protocol

import (
	"encoding/json"
	"errors"
	"fmt"
	"regexp"

	"github.com/coder/websocket"
)

// Version is the protocol version this code speaks.
const Version = 1

// MaxMessage is the size limit for one message.
const MaxMessage = 1 << 20

// Reasons to close a connection, next to the standard ones.
const (
	CloseMalformed    websocket.StatusCode = 4400
	CloseUnauthorized websocket.StatusCode = 4401
	CloseNoVersion    websocket.StatusCode = 4406
	CloseReplaced     websocket.StatusCode = 4409
)

// ErrUnknownType is returned for messages this version does not have.
var ErrUnknownType = errors.New("unknown message type")

var validID = regexp.MustCompile(`^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$`)

// ValidID tells whether an ID of an agent or a command is a UUID in lower case. IDs end up
// in URLs and directory names, so nothing else may get through.
func ValidID(id string) bool { return validID.MatchString(id) }

// Type returns the type of a message, as it is in the JSON.
func Type(m Message) string { return m.messageType() }

// Message is one of the types below.
type Message interface{ messageType() string }

// Setting up the connection.
type (
	Challenge struct {
		Protocols []int  `json:"protocols"`
		Nonce     string `json:"nonce"`
	}
	Hello struct {
		Protocol     int    `json:"protocol"`
		AgentID      string `json:"agent_id"`
		AgentVersion string `json:"agent_version"`
		Signature    []byte `json:"signature"`
	}
	Welcome struct {
		SessionID string `json:"session_id"`
	}
)

// To the agent.
type (
	Exec struct {
		ID        string `json:"id"`
		Script    string `json:"script"`
		User      string `json:"user"`
		TimeoutMS int64  `json:"timeout_ms"`
		Stdin     []byte `json:"stdin,omitempty"`
	}
	Resume struct {
		ID    string `json:"id"`
		After uint64 `json:"after"`
	}
	Cancel struct {
		ID string `json:"id"`
	}
	Release struct {
		ID string `json:"id"`
	}
)

// From the agent.
type (
	Accepted struct {
		ID        string `json:"id"`
		Duplicate bool   `json:"duplicate"`
	}
	Output struct {
		ID     string `json:"id"`
		Seq    uint64 `json:"seq"`
		Stream string `json:"stream"`
		Data   []byte `json:"data"`
	}
	Exit struct {
		ID         string `json:"id"`
		Seq        uint64 `json:"seq"`
		Outcome    string `json:"outcome"`
		ExitCode   *int   `json:"exit_code,omitempty"`
		Signal     int    `json:"signal,omitempty"`
		DurationMS int64  `json:"duration_ms"`
		Truncated  bool   `json:"truncated"`
		Message    string `json:"message,omitempty"`
	}
	Rejected struct {
		ID      string `json:"id"`
		Request string `json:"request"` // The type of the message that was refused.
		Code    string `json:"code"`
		Message string `json:"message"`
	}
)

func (*Challenge) messageType() string { return "challenge" }
func (*Hello) messageType() string     { return "hello" }
func (*Welcome) messageType() string   { return "welcome" }
func (*Exec) messageType() string      { return "exec" }
func (*Resume) messageType() string    { return "resume" }
func (*Cancel) messageType() string    { return "cancel" }
func (*Release) messageType() string   { return "release" }
func (*Accepted) messageType() string  { return "accepted" }
func (*Output) messageType() string    { return "output" }
func (*Exit) messageType() string      { return "exit" }
func (*Rejected) messageType() string  { return "rejected" }

// Marshal encodes a message with its type.
func Marshal(m Message) ([]byte, error) {
	fields, err := json.Marshal(m)
	if err != nil {
		return nil, fmt.Errorf("encode %s: %w", m.messageType(), err)
	}
	// Every message has at least one field, so there is something after the bracket.
	return append([]byte(`{"type":"`+m.messageType()+`",`), fields[1:]...), nil
}

// Unmarshal decodes a message. Unknown fields are ignored; for an unknown type the error
// is ErrUnknownType.
func Unmarshal(data []byte) (Message, error) {
	var head struct {
		Type string `json:"type"`
	}
	if err := json.Unmarshal(data, &head); err != nil {
		return nil, fmt.Errorf("decode message: %w", err)
	}

	m := newMessage(head.Type)
	if m == nil {
		return nil, fmt.Errorf("%w %q", ErrUnknownType, head.Type)
	}
	if err := json.Unmarshal(data, m); err != nil {
		return nil, fmt.Errorf("decode %s: %w", head.Type, err)
	}
	return m, nil
}

func newMessage(messageType string) Message {
	for _, m := range []Message{
		&Challenge{}, &Hello{}, &Welcome{},
		&Exec{}, &Resume{}, &Cancel{}, &Release{},
		&Accepted{}, &Output{}, &Exit{}, &Rejected{},
	} {
		if m.messageType() == messageType {
			return m
		}
	}
	return nil
}
