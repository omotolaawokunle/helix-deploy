# HelixDeploy agent and gateway

Two programs that let HelixDeploy run commands on a server without SSH:

- **helix-agent** runs on the user's server. It connects to the panel and runs commands.
- **helix-gateway** runs next to Laravel. Agents connect to it, and workers send it commands over HTTP. It also serves the install script and the agent itself.

[PROTOCOL.md](PROTOCOL.md) describes how they work together and what they promise. The Laravel side is in `apps/api/packages/Agent` and the Servers module.

## Code

| Path | Purpose |
|---|---|
| `cmd/helix-agent` | `enroll`, `run` and `version` |
| `cmd/helix-gateway` | The gateway. Its settings are at the top of `main.go`. |
| `internal/agent` | The agent as a whole: configuration, enrolment, starting and stopping |
| `internal/connection` | The agent's side of the WebSocket |
| `internal/executor` | Decides which commands run |
| `internal/runner` | Runs one command |
| `internal/store` | Keeps commands and their output on disk |
| `internal/gateway` | The gateway's side: agents on one port, workers on another |
| `internal/install` | The install script and downloads |
| `internal/protocol` | Messages and signatures, used by both sides |

## Tests

```
go test -race ./...
```

Some tests are for Linux only. With Docker:

```
docker run --rm --init -v "$PWD":/src:ro -w /src golang:1.27 \
    sh -c 'useradd -m -s /bin/bash -G www-data deploy && go test -race ./...'
```

This installs the agent in a container with systemd and checks updates, crashes and power cuts. It takes about two minutes:

```
test/e2e/run.sh                # Debian 13
test/e2e/run.sh ubuntu:20.04
```

## Image

`docker build -t helix-gateway .` builds the gateway together with the agents for `amd64` and `arm64`. Change the version in `internal/version` for every release.

## On a server

```
journalctl -u helix-agent          # What it does
systemctl reload helix-agent       # Use a changed configuration, once no command has run for 10 seconds
systemctl restart helix-agent      # The same at once, which stops running commands
```

To remove the agent:

```
systemctl disable --now helix-agent
rm -r /usr/local/bin/helix-agent /etc/systemd/system/helix-agent.service /etc/helix-agent /var/lib/helix-agent
systemctl daemon-reload
```
