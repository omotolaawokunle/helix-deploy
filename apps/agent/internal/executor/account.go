package executor

import (
	"bufio"
	"fmt"
	"os"
	"os/user"
	"strconv"
	"strings"
	"syscall"
)

const (
	passwdFile   = "/etc/passwd"
	defaultShell = "/bin/sh" // What passwd(5) says an empty shell means.

	searchPath = "/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin:/snap/bin"
)

// account is what is needed to run a command as a user, the way SSH would.
type account struct {
	name       string
	home       string
	shell      string
	credential *syscall.Credential // Nil if it is the user we already are.
}

func lookupAccount(name string) (account, error) {
	u, err := user.Lookup(name)
	if err != nil {
		return account{}, fmt.Errorf("look up user: %w", err)
	}
	uid, err := parseID(u.Uid)
	if err != nil {
		return account{}, fmt.Errorf("user ID: %w", err)
	}
	shell, err := loginShell(passwdFile, name)
	if err != nil {
		return account{}, fmt.Errorf("look up shell: %w", err)
	}

	acc := account{name: name, home: u.HomeDir, shell: shell}
	// Only root can set these, even to what they already are.
	if int(uid) == os.Geteuid() {
		return acc, nil
	}

	gid, err := parseID(u.Gid)
	if err != nil {
		return account{}, fmt.Errorf("group ID: %w", err)
	}
	ids, err := u.GroupIds()
	if err != nil {
		return account{}, fmt.Errorf("look up groups: %w", err)
	}
	groups := make([]uint32, 0, len(ids))
	for _, id := range ids {
		group, err := parseID(id)
		if err != nil {
			return account{}, fmt.Errorf("group ID: %w", err)
		}
		groups = append(groups, group)
	}

	acc.credential = &syscall.Credential{Uid: uid, Gid: gid, Groups: groups}
	return acc, nil
}

func (a account) environment() []string {
	return []string{
		"HOME=" + a.home,
		"USER=" + a.name,
		"LOGNAME=" + a.name,
		"SHELL=" + a.shell,
		"LANG=C.UTF-8",
		"PATH=" + searchPath,
	}
}

// workingDir is the home directory, or / if there is none, as with SSH.
func (a account) workingDir() string {
	if info, err := os.Stat(a.home); err != nil || !info.IsDir() {
		return "/"
	}
	return a.home
}

// loginShell reads a user's shell from a passwd file, as os/user does not tell it. Users
// that are not in the file get the default.
func loginShell(path, name string) (string, error) {
	f, err := os.Open(path)
	if err != nil {
		return "", err
	}
	defer f.Close()

	lines := bufio.NewScanner(f)
	for lines.Scan() {
		// name:password:uid:gid:comment:home:shell
		fields := strings.Split(lines.Text(), ":")
		if len(fields) == 7 && fields[0] == name && fields[6] != "" {
			return fields[6], nil
		}
	}
	return defaultShell, lines.Err()
}

func parseID(s string) (uint32, error) {
	id, err := strconv.ParseUint(s, 10, 32)
	return uint32(id), err
}
