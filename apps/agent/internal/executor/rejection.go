package executor

import "fmt"

// Code says why a request was refused.
type Code string

const (
	UserNotAllowed Code = "user_not_allowed"
	Busy           Code = "busy"
	TooLarge       Code = "too_large"
	Invalid        Code = "invalid"
	Stopping       Code = "stopping"
	StorageFailed  Code = "storage_failed"
	Released       Code = "released"
	UnknownCommand Code = "unknown_command"
	StillRunning   Code = "still_running"
)

// Rejection is the error for a refused request. Get it with errors.As. The message is sent
// to the panel, so it must not contain scripts or input.
type Rejection struct {
	Code    Code
	Message string
}

func (r *Rejection) Error() string { return fmt.Sprintf("%s: %s", r.Code, r.Message) }

func reject(code Code, format string, args ...any) error {
	return &Rejection{Code: code, Message: fmt.Sprintf(format, args...)}
}
