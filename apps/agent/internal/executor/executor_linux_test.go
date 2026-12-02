package executor

import (
	"bufio"
	"log/slog"
	"os"
	"os/exec"
	"os/user"
	"path/filepath"
	"strconv"
	"strings"
	"syscall"
	"testing"
	"time"

	"github.com/omotolaawokunle/helix-deploy/apps/agent/internal/store"
)

func TestParseStat(t *testing.T) {
	const rest = " S 1 2 3 0 -1 4194560 1 2 3 4 5 6 7 8 20 0 1 0 987654 1 2 3"
	for _, name := range []string{"(sh)", "(a b)", "(a) R 1 (b)", "())"} {
		state, start, err := parseStat("42 " + name + rest)
		if state != "S" || start != 987654 || err != nil {
			t.Errorf("%s: got %q, %d, %v", name, state, start, err)
		}
	}
	for _, stat := range []string{"", "42 (sh", "42 (sh) S 1"} {
		if _, _, err := parseStat(stat); err == nil {
			t.Errorf("%q: no error", stat)
		}
	}
}

// What a new agent does with the processes of the last one.
func TestRecover(t *testing.T) {
	tests := []struct {
		name      string
		change    func(*store.Process)
		wantAlive bool
	}{
		{name: "same process", change: func(*store.Process) {}},
		{name: "process ID was reused", change: func(p *store.Process) { p.StartTime-- }, wantAlive: true},
		{name: "server was restarted", change: func(p *store.Process) { p.BootID = "other" }, wantAlive: true},
	}

	for _, tt := range tests {
		t.Run(tt.name, func(t *testing.T) {
			proc := exec.Command("sleep", "30")
			proc.SysProcAttr = &syscall.SysProcAttr{Setsid: true}
			if err := proc.Start(); err != nil {
				t.Fatal(err)
			}
			ended := make(chan struct{})
			go func() { _ = proc.Wait(); close(ended) }()
			t.Cleanup(func() { _ = proc.Process.Kill(); <-ended })

			dir := t.TempDir()
			s := openStore(t, dir)
			cmd, err := s.Create(id(1))
			if err != nil {
				t.Fatal(err)
			}
			p, err := identify(proc.Process.Pid)
			if err != nil {
				t.Fatal(err)
			}
			tt.change(&p)
			if err := cmd.SetProcess(p); err != nil {
				t.Fatal(err)
			}
			_ = s.Close()

			e := newTest(t, dir)
			if _, exit := result(t, e, id(1)); exit.Outcome != store.Lost {
				t.Errorf("Outcome = %q, want lost", exit.Outcome)
			}
			select {
			case <-ended:
				if tt.wantAlive {
					t.Error("an unrelated process was stopped")
				}
			case <-time.After(300 * time.Millisecond):
				if !tt.wantAlive {
					t.Error("the process is still running")
				}
			}
		})
	}
}

// Kills a real agent. The command it ran has to be stopped by the next one, but not what
// earlier commands left in the background, as PM2 does.
func TestAgentIsKilled(t *testing.T) {
	if dir := os.Getenv("EXECUTOR_TEST_DIR"); dir != "" {
		runUntilKilled(dir)
	}

	dir := t.TempDir()
	agent := exec.Command(os.Args[0], "-test.run=^TestAgentIsKilled$")
	agent.Env = append(os.Environ(), "EXECUTOR_TEST_DIR="+dir)
	stdout, err := agent.StdoutPipe()
	if err != nil {
		t.Fatal(err)
	}
	if err := agent.Start(); err != nil {
		t.Fatal(err)
	}
	lines := bufio.NewScanner(stdout)
	if !lines.Scan() {
		t.Fatal("the agent did not start")
	}
	_ = agent.Process.Kill()
	_ = agent.Wait()

	readPID := func(name string) int {
		data, err := os.ReadFile(filepath.Join(dir, name))
		if err != nil {
			t.Fatal(err)
		}
		pid, err := strconv.Atoi(strings.TrimSpace(string(data)))
		if err != nil || pid <= 1 {
			t.Fatalf("%s: %q", name, data)
		}
		t.Cleanup(func() { _ = syscall.Kill(pid, syscall.SIGKILL) })
		return pid
	}
	daemon, command, child := readPID("daemon"), readPID("command"), readPID("child")
	for _, pid := range []int{daemon, command, child} {
		if !running(pid) {
			t.Fatalf("process %d did not survive the agent", pid)
		}
	}

	e := newTest(t, filepath.Join(dir, "store"))
	if _, exit := result(t, e, id(2)); exit.Outcome != store.Lost {
		t.Errorf("Outcome = %q, want lost", exit.Outcome)
	}
	if running(command) || running(child) {
		t.Error("the command is still running")
	}
	if !running(daemon) {
		t.Error("the background process was stopped")
	}
	if duplicate, err := e.Exec(request(2, "true")); !duplicate || err != nil {
		t.Errorf("Exec = %v, %v, want a duplicate", duplicate, err)
	}
}

func runUntilKilled(dir string) {
	s, err := store.Open(filepath.Join(dir, "store"))
	if err != nil {
		panic(err)
	}
	u, err := user.Current()
	if err != nil {
		panic(err)
	}
	e := New(s, []string{u.Username}, slog.New(slog.DiscardHandler))
	scripts := []string{
		"setsid sleep 60 >/dev/null 2>&1 & echo $! > " + dir + "/daemon",
		"sleep 60 & echo $! > " + dir + "/child; echo $$ > " + dir + "/command; wait",
	}
	for i, script := range scripts {
		if _, err := e.Exec(request(i+1, script)); err != nil {
			panic(err)
		}
	}
	for _, name := range []string{"daemon", "command"} {
		for {
			if data, _ := os.ReadFile(filepath.Join(dir, name)); len(data) > 0 {
				break
			}
			time.Sleep(5 * time.Millisecond)
		}
	}
	os.Stdout.WriteString("ready\n")
	select {}
}

// running is false for zombies, which only wait to be noticed.
func running(pid int) bool {
	p, err := identify(pid)
	return err == nil && isRunning(p)
}

// Needs root, and a user with a home directory who is also in group www-data:
//
//	useradd -m -s /bin/bash -G www-data deploy
func TestOtherUser(t *testing.T) {
	deploy, err := user.Lookup("deploy")
	if os.Geteuid() != 0 || err != nil {
		t.Skip("not root, or no user deploy")
	}
	e := newTest(t, t.TempDir())
	e.allowedUsers = []string{"deploy"}

	run := func(n int, script string) (string, store.Exit) {
		req := request(n, script)
		req.User = "deploy"
		mustExec(t, e, req)
		return result(t, e, req.ID)
	}

	want := "deploy deploy\ndeploy www-data\n" + deploy.HomeDir + "\n" + deploy.HomeDir + " /bin/bash bash\n"
	if got, exit := run(1, `echo $(id -un) $(id -gn); id -Gn; pwd; echo $HOME $SHELL ${BASH_VERSION:+bash}`); got != want {
		t.Errorf("got %q, want %q (%+v)", got, want, exit)
	}
	if _, exit := run(2, "cat /etc/shadow"); exit.ExitCode == 0 {
		t.Error("deploy can read a file that is for root")
	}

	// The way uploads work.
	req := request(3, "cat > ~/uploaded")
	req.User, req.Stdin = "deploy", []byte("content")
	mustExec(t, e, req)
	result(t, e, req.ID)
	if got, _ := run(4, `stat -c '%U %a' ~/uploaded; cat ~/uploaded`); got != "deploy 644\ncontent" {
		t.Errorf("uploaded file: %q", got)
	}
}
