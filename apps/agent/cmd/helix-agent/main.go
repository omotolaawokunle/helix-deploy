// Helix-agent runs commands on this server for a HelixDeploy panel.
package main

import (
	"context"
	"errors"
	"flag"
	"fmt"
	"io"
	"log/slog"
	"os"
	"os/signal"
	"os/user"
	"strings"
	"syscall"

	"github.com/omotolaawokunle/helix-deploy/apps/agent/internal/agent"
	"github.com/omotolaawokunle/helix-deploy/apps/agent/internal/version"
)

const usage = `Usage:
  helix-agent enroll --panel <url>   Connect this server to a panel. HELIX_TOKEN has the token.
  helix-agent run                    Run the agent. systemd does this.
  helix-agent version

Use "helix-agent <command> -h" for the options.
`

var errUsage = errors.New("wrong usage")

func main() {
	ctx, stop := signal.NotifyContext(context.Background(), syscall.SIGTERM, syscall.SIGINT)
	defer stop()

	err := start(ctx, os.Args[1:], os.Stdout, os.Stderr)
	switch {
	case err == nil || errors.Is(err, flag.ErrHelp):
	case errors.Is(err, errUsage):
		os.Exit(2) // The problem was already shown.
	default:
		fmt.Fprintln(os.Stderr, "helix-agent:", err)
		os.Exit(1)
	}
}

func start(ctx context.Context, args []string, stdout, stderr io.Writer) error {
	command := ""
	if len(args) > 0 {
		command, args = args[0], args[1:]
	}
	switch command {
	case "enroll":
		return enroll(ctx, args, stdout, stderr)
	case "run":
		return run(ctx, args, stderr)
	case "version":
		_, err := fmt.Fprintln(stdout, "helix-agent", version.Version)
		return err
	default:
		fmt.Fprint(stderr, usage)
		return errUsage
	}
}

func enroll(ctx context.Context, args []string, stdout, stderr io.Writer) error {
	flags, paths := newFlags("enroll", stderr)
	panel := flags.String("panel", "", "`address` of the panel, for example https://panel.example.com")
	users := flags.String("users", "", "`users` that commands may run as, separated by commas (default: keep the configured ones, or deploy)")
	caFile := flags.String("ca-file", "", "`file` with the certificates to trust instead of the system's")
	if err := parse(flags, args); err != nil {
		return err
	}

	cfg, err := agent.Enroll(ctx, *paths, agent.Enrolment{
		PanelURL: *panel,
		Token:    os.Getenv("HELIX_TOKEN"), // Others can see arguments, but not this.
		Users:    splitList(*users),
		CAFile:   *caFile,
	})
	if err != nil {
		return err
	}

	fmt.Fprintf(stdout, "This server is enrolled. Commands can run as: %s\n", strings.Join(cfg.Users, ", "))
	for _, name := range cfg.Users {
		if _, err := user.Lookup(name); err != nil {
			fmt.Fprintf(stdout, "Note: there is no user %q on this server yet.\n", name)
		}
	}
	return nil
}

func run(ctx context.Context, args []string, stderr io.Writer) error {
	flags, paths := newFlags("run", stderr)
	if err := parse(flags, args); err != nil {
		return err
	}

	hangup := make(chan os.Signal, 1)
	signal.Notify(hangup, syscall.SIGHUP)
	defer signal.Stop(hangup)
	restart := make(chan struct{})
	go func() {
		<-hangup
		close(restart)
	}()

	return agent.Run(ctx, *paths, restart, newLogger(stderr))
}

func newFlags(name string, stderr io.Writer) (*flag.FlagSet, *agent.Paths) {
	paths := agent.DefaultPaths
	flags := flag.NewFlagSet("helix-agent "+name, flag.ContinueOnError)
	flags.SetOutput(stderr)
	flags.StringVar(&paths.Config, "config", paths.Config, "configuration `file`")
	flags.StringVar(&paths.Data, "data", paths.Data, "`directory` for the identity and the commands")
	return flags, &paths
}

func parse(flags *flag.FlagSet, args []string) error {
	if err := flags.Parse(args); err != nil {
		if errors.Is(err, flag.ErrHelp) {
			return err
		}
		return errUsage
	}
	if flags.NArg() > 0 {
		fmt.Fprintf(flags.Output(), "unexpected argument %q\n", flags.Arg(0))
		return errUsage
	}
	return nil
}

func splitList(s string) []string {
	var list []string
	for item := range strings.SplitSeq(s, ",") {
		if item = strings.TrimSpace(item); item != "" {
			list = append(list, item)
		}
	}
	return list
}

// newLogger leaves out the time, as the journal adds it.
func newLogger(w io.Writer) *slog.Logger {
	return slog.New(slog.NewTextHandler(w, &slog.HandlerOptions{
		ReplaceAttr: func(groups []string, a slog.Attr) slog.Attr {
			if len(groups) == 0 && a.Key == slog.TimeKey {
				return slog.Attr{}
			}
			return a
		},
	}))
}
