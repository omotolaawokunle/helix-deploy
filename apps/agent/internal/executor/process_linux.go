package executor

import (
	"fmt"
	"os"
	"strconv"
	"strings"

	"github.com/omotolaawokunle/helix-deploy/apps/agent/internal/store"
)

// identify describes a process so that it can be recognised later, also by another agent.
func identify(pid int) (store.Process, error) {
	bootID, err := os.ReadFile("/proc/sys/kernel/random/boot_id")
	if err != nil {
		return store.Process{}, err
	}
	stat, err := os.ReadFile(fmt.Sprintf("/proc/%d/stat", pid))
	if err != nil {
		return store.Process{}, err
	}
	_, startTime, err := parseStat(string(stat))
	if err != nil {
		return store.Process{}, err
	}
	return store.Process{PID: pid, StartTime: startTime, BootID: strings.TrimSpace(string(bootID))}, nil
}

// isRunning tells whether p is running, and not another process that got its ID.
func isRunning(p store.Process) bool {
	now, err := identify(p.PID)
	if err != nil || now != p {
		return false
	}
	stat, err := os.ReadFile(fmt.Sprintf("/proc/%d/stat", p.PID))
	if err != nil {
		return false
	}
	// A zombie has ended, but its parent has not noticed yet.
	state, _, err := parseStat(string(stat))
	return err == nil && state != "Z"
}

// parseStat reads the state and the start time from /proc/<pid>/stat; see proc(5).
//
// The second field is the program's name in brackets. It can contain spaces and brackets,
// so counting starts after the last one.
func parseStat(stat string) (state string, startTime uint64, err error) {
	end := strings.LastIndexByte(stat, ')')
	if end < 0 {
		return "", 0, fmt.Errorf("unexpected process status %q", stat)
	}
	fields := strings.Fields(stat[end+1:]) // Starts at field 3, the state.
	const startTimeField = 22 - 3
	if len(fields) <= startTimeField {
		return "", 0, fmt.Errorf("unexpected process status %q", stat)
	}
	startTime, err = strconv.ParseUint(fields[startTimeField], 10, 64)
	return fields[0], startTime, err
}
