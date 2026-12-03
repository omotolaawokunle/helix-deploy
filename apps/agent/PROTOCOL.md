# HelixDeploy agent protocol

**Status: draft, version 1.** The agent, the gateway, the Laravel API and the user interface exist.

This describes how HelixDeploy runs commands on a server that has the agent installed, instead of connecting to it over SSH. It is for people working on the agent, the gateway or the Laravel side.

"Must" marks a rule that another part relies on.

## Parts

```
 user's server                         HelixDeploy
┌─────────────┐   WebSocket over TLS  ┌─────────┐   HTTP, internal   ┌────────┐
│ helix-agent │ ────────────────────► │ gateway │ ◄───────────────── │ worker │
└─────────────┘   opened by the agent └────┬────┘      network       └────────┘
                                           │ may this agent connect?
                                           ▼
                                       ┌────────┐
                                       │  API   │
                                       └────────┘
```

- **Agent**: a systemd service on the server. It runs commands and keeps their output until told it is no longer needed.
- **Gateway**: a service in the Docker Compose stack. It checks who the agent is and passes messages on. It stores nothing.
- **Worker**: a Laravel queue worker or API process. It decides what to run and how far it has read the output.
- **API**: Laravel over HTTP. It enrols agents and tells the gateway which ones may connect.

Because the gateway stores nothing, it can restart without losing a command. The agent has the output and the worker knows its position in it.

Version 1 assumes one gateway process. Running several would need a way to find the gateway that holds a given agent.

### Why workers do not use Redis to reach the gateway

Commands contain secrets, such as `.env` files and Git tokens. Our Redis writes everything it receives to disk (`--appendonly yes`). Direct HTTP keeps commands in memory, and a streamed response is enough for the output.

## What the protocol promises

1. **A command runs at most once.** Sending the same command ID again never starts it a second time.
2. **Output arrives complete and in order**, up to a size limit, even if connections drop on the way.
3. **A dropped connection does not stop a command.** It keeps running and its result can be collected later.
4. **Every command ends.** The agent stops it when its time is up, whether or not anyone is connected.
5. **An unknown result is reported as unknown**, never as success or failure. This happens when the agent stops while a command runs.

Promise 1 is about command IDs. If Laravel retries a whole job, the new attempt uses new IDs and runs its commands again, as it does over SSH.

## Installing

The install script and the agent come from the user's own panel, so servers need no other internet access and the agent fits the panel's version:

```
curl -fsSL https://panel.example.com/agent/install.sh | sudo HELIX_TOKEN=… sh
```

The gateway serves `/agent/install.sh` and the binaries at `/agent/v1/download/linux/amd64` and `/agent/v1/download/linux/arm64`. They are part of its image. Nothing here is secret, so no token is needed to download.

Running the script again without a token updates the agent and keeps its key and configuration. The script takes these variables:

| Variable | Meaning |
|---|---|
| `HELIX_TOKEN` | Enrols the server. Needed the first time. |
| `HELIX_USERS` | Users that commands may run as, for example `deploy,root`. The default is `deploy`, or what is already configured. The panel adds `root` to the command for a server that will be provisioned. |
| `HELIX_CA_FILE` | Certificates to trust instead of the system's, for a panel with a private certificate authority. |
| `HELIX_UPDATE=now` | Update at once, which stops running commands. See "Updating". |

On the server:

| Path | Content |
|---|---|
| `/usr/local/bin/helix-agent` | The agent |
| `/etc/helix-agent/config.json` | `users` and `ca_file`, for the owner of the server to change |
| `/var/lib/helix-agent/identity.json` | The agent's ID, its private key and the panel's address |
| `/var/lib/helix-agent/commands/` | Commands and their output |
| `/etc/systemd/system/helix-agent.service` | The service. An update overwrites it. |

## Enrolment

Enrolment connects an agent to a server record. It happens once, over HTTPS.

1. A user adds a server. Laravel creates an enrolment token and shows it once, inside the install command.
2. The installer runs `helix-agent enroll`, which generates an Ed25519 key pair. The private key is stored in a file only root can read and never leaves the server. It is stored before step 3, so that the same key can be sent again if the answer is lost.
3. The agent sends:

```http
POST /api/v1/agent/enroll

{
  "token": "…",
  "public_key": "<base64, 32 bytes>",
  "signature": "<base64, 64 bytes>",
  "agent_version": "0.1.0",
  "hostname": "web-1",
  "os": "linux",
  "arch": "arm64"
}
```

```json
{ "agent_id": "<uuid>", "connect_url": "wss://panel.example.com/agent/v1/connect" }
```

The signature proves that the agent holds the private key. It covers these lines, joined by `\n` with none at the end:

```
helix-agent-enroll-v1
<token>
<public_key, as sent>
```

Rules:

- A token is 32 random bytes, belongs to one server, works once and expires after 30 minutes. Laravel stores only its SHA-256 hash.
- Repeating a request with the same token **and** the same key before it expires must return the same answer. Otherwise a lost response would leave the server half enrolled.
- A used token with a different key gets `409`. An unknown or expired token gets `401`.
- Enrolling a server again replaces its key, gives it a new `agent_id` and closes the old agent's session.
- From then on Laravel uses the agent for that server, also if it used SSH before. Revoking the agent goes back to SSH if the server still has a key.
- `connect_url` must have the same host as the URL the agent enrolled with. If not, the agent refuses it.

## Connecting

The agent opens the WebSocket. It must check the TLS certificate, against the system's certificate authorities or a file named in its configuration. It refuses `http` and `ws` URLs unless the host is loopback, which allows local development.

Every message is one JSON text frame with a `type`.

```
gateway → agent   challenge   { "protocols": [1], "nonce": "<base64, 32 random bytes>" }
agent → gateway   hello       { "protocol": 1, "agent_id": "…", "agent_version": "0.1.0", "signature": "…" }
gateway → agent   welcome     { "session_id": "…" }
```

The signature covers:

```
helix-agent-connect-v1
<origin, for example https://panel.example.com>
<agent_id>
<nonce, as sent>
```

The agent takes the origin from the panel URL it was enrolled with and the gateway takes it from its own. This stops a fake panel from passing a real panel's nonce to an agent and reusing the answer. Both write it in lower case, without a trailing slash and without the default port.

The gateway gets the agent's public key from Laravel and checks the signature:

```http
POST http://api:8000/api/internal/agents/{agent_id}/authorize
Authorization: Bearer <HELIX_GATEWAY_SECRET>

{ "agent_version": "0.1.0", "remote_ip": "203.0.113.7" }
```

`200` returns `{ "public_key": "…" }`. `404` means unknown or revoked. This request does not show that the agent is online, because the signature has not been checked yet.

Neither side may send other messages before `welcome`. The gateway closes a connection that has not finished this within 10 seconds.

### Close codes

| Code | Meaning | What the agent does |
|---|---|---|
| `1001` | Gateway is stopping | Reconnects as usual |
| `1013` | Gateway cannot check the agent now, for example because it cannot reach Laravel | Reconnects as usual |
| `4400` | Broken message, or sent at the wrong time | Logs an error, reconnects as usual |
| `4401` | Unknown agent, revoked agent or wrong signature | Logs an error, tries again every 15 minutes |
| `4406` | No protocol version in common | Logs an error, tries again every 15 minutes |
| `4409` | Another connection with the same key took over | Logs an error, tries again after 5 minutes |

Unknown, revoked and wrongly signed agents get the same code, so the answer does not show which IDs exist.

### Staying connected

- The gateway sends a WebSocket ping every 20 seconds. This also keeps reverse proxies from closing an idle connection; nginx does so after 60 seconds by default.
- Either side closes the connection if it has received nothing for 60 seconds.
- To reconnect, the agent waits a random time between 0 and a limit. The limit starts at 1 second and doubles up to 60 seconds. It returns to 1 second after a connection has lasted 60 seconds. The randomness keeps all agents from returning at once after a gateway restart.

When the agent stops, it first stops its commands, sends the remaining events for at most 5 seconds, and closes with `1001`.

The agent does not follow redirects, because another address is not the panel the user chose.

### One session per agent

A new session replaces the old one, which is closed with `4409`. Normally the old one is already dead and only the gateway had not noticed.

If a server is cloned together with its key, the two copies will keep replacing each other. Commands may then reach the wrong machine, so a repeated `4409` must be visible to the user. The fix is to enrol the copy again.

## Commands

### Messages to the agent

| Type | Fields | Meaning |
|---|---|---|
| `exec` | `id`, `script`, `user`, `timeout_ms`, `stdin`? | Run a script. `stdin` is base64. |
| `resume` | `id`, `after` | Send the events after number `after`, then continue live. |
| `cancel` | `id` | Stop the command. |
| `release` | `id` | The result has been read; delete the output. |

### Messages from the agent

| Type | Fields | Meaning |
|---|---|---|
| `accepted` | `id`, `duplicate` | The command is recorded and will run, or did already. |
| `output` | `id`, `seq`, `stream`, `data` | Base64 output. `stream` is `stdout` or `stderr`. |
| `exit` | `id`, `seq`, `outcome`, `exit_code`?, `signal`?, `duration_ms`, `truncated`, `message`? | The command ended. Always the last event. |
| `rejected` | `id`, `request`, `code`, `message` | The request was refused. `request` is its type, for example `release`. Without it, refusing to release a command would look like the command itself being refused. |

`output` and `exit` are the command's **events**. Each command numbers its own events from 1, without gaps. Output is base64 because it may contain any bytes, and a chunk may end in the middle of a character or line.

### Outcomes

| `outcome` | Meaning |
|---|---|
| `exited` | Ended by itself. `exit_code` is set, or `signal` (its number) if a signal ended it. |
| `timed_out` | The agent stopped it because its time was up. |
| `cancelled` | The agent stopped it because of `cancel`. |
| `start_failed` | It never started, for example because the user does not exist. |
| `lost` | The agent stopped while the command was running, or just before it started. It may have done all, some or none of its work. |

If a command ends by itself just as it is cancelled or times out, whichever the agent records first is the outcome. There is only ever one `exit`.

### Reasons for `rejected`

| `code` | Sent for | Meaning |
|---|---|---|
| `user_not_allowed` | `exec` | The agent's own configuration does not allow this user. |
| `busy` | `exec` | Too many commands are running. |
| `too_large` | `exec` | The script or stdin is over the limit. |
| `invalid` | any | A field is missing or wrong. |
| `stopping` | `exec` | The agent is shutting down. |
| `storage_failed` | `exec`, `resume`, `release` | Reading or writing failed, for example because the disk is full. |
| `released` | `exec`, `resume` | This command was already released. |
| `unknown_command` | `resume`, `cancel` | The agent has no record of this ID. Releasing one does nothing. |
| `still_running` | `release` | The command has not ended. |

A rejected `exec` has not run and will not run. The exception is `released`: that command ran earlier.

## How the agent runs a command

### Starting

On `exec` the agent must do this in order:

1. If it knows the ID, do not run anything. Answer `accepted` with `duplicate: true` and send the events from the start, or `rejected` with `released`.
2. Check the limits and the user.
3. Write a record of the ID to disk and flush it (`fsync` the file and its directory).
4. Send `accepted`.
5. Start the process.

Step 3 comes before step 5 because of promise 1. If the agent stops between them, the command is reported as `lost` and not run again.

The record must not contain the script or stdin.

### The process

Existing Laravel code expects what SSH does, so the agent copies it:

- It runs `<login shell of the user> -c <script>`, in the user's home directory, with the user's own groups.
- The environment is only `HOME`, `USER`, `LOGNAME`, `SHELL`, `LANG=C.UTF-8` and `PATH=/usr/local/sbin:/usr/local/bin:/usr/sbin:/usr/bin:/sbin:/bin:/snap/bin`. Nothing is inherited from the agent.
- There is no terminal. Stdin is the given bytes and then end of file, or empty.
- Each command is a separate process. A `cd` in one does not affect the next.
- Each command gets its own session and process group, so that all of it can be stopped together.

A command has ended when its main process ends. Something it left in the background may still hold the output open, so the agent reads for at most 2 more seconds and then sends `exit`. It does not stop what was left behind: `pm2 start` relies on that. A background process that still writes to the command's output after that gets `SIGPIPE`, so it should write to a file instead, as PM2 does.

### Stopping a command

For `cancel` and for a timeout, the agent sends `SIGTERM` to the process group, waits up to 10 seconds, then sends `SIGKILL`. `cancel` for a command that has ended does nothing. The time limit counts from the start of the process.

### Output

The agent writes output to disk first and sends it from there. A slow or missing connection must never slow the command down.

After 64 MiB for one command, the agent keeps reading but throws the rest away, and sets `truncated` on `exit`.

Output can contain secrets. The directory `/var/lib/helix-agent` is readable only by root, and output is deleted on `release` or 24 hours after the command ended. The ID itself is kept for 24 hours after the command ended, so that a late duplicate is still recognised. Workers must not resend an ID after that.

### Updating

An update must not stop running commands. A deployment is also a series of commands with short gaps between them, so it is not enough that nothing runs at one moment.

After the new binary is installed, the install script uses `systemctl reload`, which sends `SIGHUP`. The agent then keeps working, and accepts new commands, until no command has run for 10 seconds. Then it exits and systemd starts the new version. The session is gone for a moment, as with any dropped connection. A command that arrives just as the agent exits is rejected with `stopping`, and the worker sends it again.

Reloading is also how to use a changed configuration without interrupting anything.

"Update now" is a separate choice (`HELIX_UPDATE=now`, which uses `systemctl restart`). It is a normal stop, described below, and ends running commands as `lost`.

### When the agent restarts

PM2 runs Node.js sites and is started by deploy commands. By default systemd stops everything a service started, so updating the agent would take those sites down. The service must therefore use `KillMode=process`. It also needs `OOMPolicy=continue`, or a build that runs out of memory would take the agent down with it.

This means commands can outlive the agent, so the agent has to clean up itself.

On a normal stop (`SIGTERM`, for example from `systemctl stop` or a reboot), it:

1. refuses new commands with `stopping`,
2. stops the running ones as for `cancel`, and records them as `lost`.

On start, before connecting, it looks for recorded commands without an `exit`. For each one it:

1. stops the process group if the command's main process is still running. It must compare the process start time and the boot ID with the record, because process IDs are reused. If the main process is gone, the command had ended, and what it left in the background stays.
2. drops an incomplete last event from the file,
3. adds an `exit` with outcome `lost`. It sets `truncated`, because it cannot know whether there was more output.

The process is recorded just after it starts. If the agent crashes in the few milliseconds between, it cannot find the process again. The command is still reported as `lost`, but it runs until it ends by itself.

### Continuing after a break

After a new session starts, the agent sends nothing about earlier commands until it gets `resume`.

`resume` with `after: 7` means "I have handled events 1 to 7". The agent sends 8 onwards. If it was already sending events of this command, it starts again from the new position.

Events sent just before the agent handled a `resume` may still be on their way. Whoever reads events must therefore keep to these rules:

- Take an `output` only if its number is the next one expected, and ignore all others.
- Take an `exit` if its number is the next one expected **or lower**, and ignore it if it is higher.
- After `exec`, ignore events until `accepted`.
- Take a `rejected` only if its `request` is the one that was sent.

The gateway does this, so workers do not have to.

The agent must always send `exit` for a finished command, even if its number is not above `after`. After a power cut, the last events may be missing on disk and the numbers may be lower than what the worker has seen.

## Worker to gateway

These requests have their own port, which only the internal Docker network can reach. Agents use another port, and nginx must pass on only that one. A mistake in an nginx path then cannot expose these requests.

Every request needs `Authorization: Bearer <HELIX_GATEWAY_SECRET>`. The secret must have at least 32 characters.

| Request | Purpose |
|---|---|
| `GET /v1/agents/{agent}` | `{ "connected": true, "agent_version": "…", "connected_at": "…" }` |
| `DELETE /v1/agents/{agent}/session` | Disconnect; `204`, also if it was not connected |
| `PUT /v1/agents/{agent}/commands/{id}` | Run a command and stream its events |
| `GET /v1/agents/{agent}/commands/{id}/events?after=7` | Continue reading |
| `POST /v1/agents/{agent}/commands/{id}/cancel` | Cancel; `202` |
| `DELETE /v1/agents/{agent}/commands/{id}` | Release; `202` |

Laravel must revoke a key **before** it disconnects the agent. Otherwise the agent can connect again in between. The gateway closes the session with `4401`. It also refuses agents that are connecting at that moment with `1013`, because it may have read the key before it was revoked.

`PUT` takes the fields of `exec` without `id`. The worker chooses the ID, a random UUID in lower case. The agent refuses anything else, because it uses the ID as a directory name.

`PUT` and `GET …/events` answer with `200` and one JSON object per line: the agent's messages. PHP workers must use HTTP/1.0 for them: with HTTP/1.1 the answer comes in chunks, and PHP then holds lines back until it has 8 KB. An empty line is sent at the start and every 10 seconds so that the worker can tell a quiet command from a dead connection. `rejected` is also a line, because the answer has started by then. The gateway itself sends `rejected` with `too_large` for a request that does not fit in one message, because the agent would close the connection.

Other answers have the form `{"error":"…"}`:

| Status | `error` | Meaning |
|---|---|---|
| `400` | `invalid_id`, `invalid_body`, `invalid_after` | A mistake in the request; trying again does not help |
| `401` | `unauthorized` | Wrong secret |
| `503` | `agent_not_connected` | Nothing was sent to the agent, except that a `cancel` or `release` may have arrived |

The gateway never queues a command for later.

The stream ends in one of three ways:

- after `exit` or `rejected`;
- after `{"type":"interrupted","reason":"…"}`, where the reason is `agent_disconnected`, `too_slow`, `replaced` or `gateway_stopping`;
- without a last line, if the gateway died. The worker treats this as `interrupted`.

`too_slow` means the worker did not read fast enough. The gateway holds at most 256 events per stream. When that is full it ends the stream, so that one slow worker does not hold up the agent's other commands. `replaced` means that someone else started reading the same command.

### What the worker does

1. Send `PUT`. Remember the number of the last event it handled.
2. If interrupted **before** `accepted`, send the same `PUT` again with the same ID. Promise 1 makes this safe.
3. If `rejected` with `stopping`, do the same as in step 2. The agent is restarting and has not recorded the command.
4. If interrupted **after** `accepted`, use `GET …/events?after=<last number>`.
5. Wait 1 second before trying again, then 2, then 5 each time. Give up after 5 minutes without a connection, or 10 seconds in a web request. The result is then unknown, unless the agent cannot have received the command.
6. After handling `exit`, release the command. If that fails, ignore it; the agent cleans up after 24 hours.

If `unknown_command` comes back after the command was accepted, the result is unknown too.

### `AgentConnection` in Laravel

It implements `SSHConnectionInterface`, so callers do not change.

| Method | With an agent |
|---|---|
| `connect()` | Checks that the agent is connected; throws `SSHConnectionException` if not |
| `run()` | Steps 1 to 6 above |
| `upload()` | `run()` with the script `cat > <path>` and the content as `stdin`. The file gets the same owner and permissions as over SSH, and its content is not visible in the process list. |
| `interrupt()`, `disconnect()` | Nothing to close between commands |

| Result | What `run()` does |
|---|---|
| `exited` with a code | Returns `SSHResult` |
| `exited` by a signal | Returns `SSHResult` with exit code 128 + signal number |
| `timed_out` | Throws `SSHTimeoutException` |
| `cancelled`, `start_failed`, `rejected` (other than `stopping`, see step 3) | Throws `SSHConnectionException` with the reason |
| `lost`, or unknown | Throws `SSHConnectionException` saying that the command may have partly run |

Three details of the SSH version must be kept:

- `SSHResult::$stdout` contains **both** streams, in the order they arrived, and the line callback gets both. `$stderr` contains only stderr. phpseclib does this, and callers may depend on it.
- The default time limit is 30 seconds.
- If the line callback throws, or the callback that runs about every second while a command is silent, `run()` sends `cancel` and then throws the same exception on. This is how commands and deployments are cancelled.

## Security

**Whoever controls HelixDeploy controls the servers.** The agent runs whatever the panel sends, as SSH does today. It takes away stored private keys and open SSH ports, but a compromised panel is as serious as before.

- **Which users commands may run as is decided on the server.** The agent's configuration file has the list, and no message can change it. The default is `deploy`. Provisioning needs `root`, which is allowed when installing a server that will be provisioned. Once provisioning has created the `deploy` user, Laravel uses that for everything except provisioning, unless the server already has sites. The user can then remove `root` from the file. This is a limit on mistakes more than on attackers: the `deploy` user's sudo rights already allow changing any file.
- **The agent runs as root**, because it has to switch users and stop processes started with `sudo`.
- **A leaked Laravel database does not give access to agents.** It holds public keys and hashes of tokens.
- **Anyone with `HELIX_GATEWAY_SECRET` who can reach the gateway can run commands on all agents.** The gateway must not be published on the host, and it must refuse to start without a secret.
- **A proxy that ends TLS in front of the panel can read and change commands.** Commands are not signed separately in version 1.
- The agent logs each command's ID, user, time and outcome. Neither the agent nor the gateway logs scripts, stdin, output or tokens.

In nginx, `/agent/` goes to the gateway with WebSocket headers. `/api/internal/` must return `404`, because `/api/` is public.

## Limits

| | |
|---|---|
| WebSocket message | 1 MiB |
| `script` | 100 KiB. Linux allows 128 KiB for one argument. |
| `stdin` | 512 KiB before base64. Larger files need a download link, planned for build artifacts. |
| One `output` event | 32 KiB before base64 |
| Output kept per command | 64 MiB, including 9 bytes for each event |
| Commands running per agent | 32 |
| `timeout_ms` | 1 second to 24 hours |

Both sides check the limits on what they receive.

## Versions

The gateway lists the protocol versions it supports and the agent picks the highest one it knows.

Agents are updated later than panels, so the gateway must support the previous version as well as the current one. Both sides ignore unknown fields. An agent answers an unknown message type with `4400`, so new types need a new version, and so does any field that must not be ignored.

## What happens when something breaks

Each row should become a test.

| Event | Result |
|---|---|
| Connection drops before the agent gets `exec` | Worker repeats `PUT`; the command runs once |
| Connection drops after the agent gets `exec`, before the worker sees `accepted` | Worker repeats `PUT`; the agent answers `duplicate: true`; the command runs once |
| Connection drops while output is being sent | Worker continues after its last number; nothing missing or repeated |
| Connection is down when the command ends | Worker gets the rest and `exit` after reconnecting |
| Gateway restarts | As for a dropped connection |
| Worker dies | The command runs until it ends or times out; its output is deleted 24 hours later |
| Worker stops reading | The stream ends with `too_slow`; other commands are not affected |
| Agent crashes between recording and starting | `lost`, not run |
| Agent crashes while a command runs | The command is stopped when the agent starts again; `lost` |
| Agent is updated while PM2 runs a site | The site stays up |
| Agent is updated during a deployment | The deployment finishes first |
| "Update now" during a command | The command is stopped; `lost` |
| Server loses power | `lost`, delivered even if its number is below `after` |
| Process ID was reused after a crash | The unrelated process is left alone |
| `cancel` arrives as the command ends | One `exit` |
| Command ignores `SIGTERM` | Killed after 10 seconds |
| Command leaves a background process holding the output | `exit` within 2 seconds; the background process keeps running |
| Disk is full when a command arrives | `rejected` with `storage_failed`, not run |
| Disk fills up while a command runs | As for the output limit: the command continues, `truncated` is set |
| Key is revoked | Session closes; reconnecting gives `4401` |
| Enrolment response is lost | The same request gives the same answer |

## Not in version 1

- Copying build artifacts to the server without SCP
- Updating the agent from the panel
- Letting commands continue while the agent itself is restarting
- Several gateways
- Limiting agents to fixed actions instead of any script
