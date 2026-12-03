# HelixDeploy

Open source, self-hosted, multi-tenant deployment and infrastructure orchestration platform.

HelixDeploy gives platform engineers and DevOps teams a single control plane to register servers, provision stacks, deploy applications, manage cron jobs and daemons, and audit every sensitive change — without SaaS lock-in. It reaches servers over SSH, or through an optional agent. Inspired by Laravel Forge and Ploi, but fully open source, framework agnostic, and architected for multi-organisation self-hosting.

- **API** — Laravel 12 control and execution plane (`apps/api`)
- **Frontend** — Vue 3 TypeScript SPA (`apps/frontend`)
- **Infrastructure** — Docker Compose stack (`infrastructure/`)

---

## Table of contents

- [Features](#features)
- [Architecture](#architecture)
- [Quick start (Docker)](#quick-start-docker)
- [First steps after install](#first-steps-after-install)
- [Configuration](#configuration)
- [Operations](#operations)
- [Local development](#local-development)
- [Testing](#testing)
- [Contributing](#contributing)
- [Security](#security)
- [License](#license)
- [Project status](#project-status)

---

## Features

### Authentication and organisations

- User registration with email verification
- Sanctum SPA auth (httpOnly cookie + CSRF) and Bearer API tokens for CI/CLI
- Multi-organisation membership with org switching
- Member invitations with role assignment (owner, admin, developer, viewer)
- Profile and password management
- API token management with scoped abilities

### Teams, projects, and environments

- Teams with member roles and optional project scoping
- Projects as logical groupings of servers and sites
- Environments per project (development, staging, production, custom)
- Production environment guards throughout the UI (badges, confirmation dialogs)

### Servers and provisioning

- Agentless SSH management via phpseclib — no daemon on target servers
- Or an agent that connects out to the panel, without stored keys or an open SSH port (see [Servers with an agent](#servers-with-an-agent))
- ED25519 key pair generation or import; Trust-On-First-Use fingerprint verification
- Managed mode (panel controls deploys) and observe mode (monitor only)
- Server groups, tags, and connectivity health checks
- Cloud provider integration: import instances from Hetzner, DigitalOcean, and AWS EC2
- Modular provisioning scripts (Nginx, PHP, Node.js, Go, Python, PostgreSQL, Redis, Supervisor, Docker, and more)
- Reusable org-scoped provisioning templates with system defaults
- Real-time provisioning log streaming via SSE

### Sites and deployments

- Site runtimes: PHP, Node.js, Python, Go, static, and Docker
- Deploy modes: Git repository or Docker image
- Git provider integration (GitHub, GitLab, Bitbucket) with encrypted PAT storage
- Nginx config generation, viewing, and editing with test-before-apply
- Maintenance mode for any runtime, with a message for visitors and a preview link for the team
- Encrypted per-site environment variables synced to `shared/.env` on deploy
- Release directory pattern with atomic symlink swap and configurable retention
- Deployment strategies:
  - **On server** — clone, build, and deploy on the target (default)
  - **Build runner** — compile on a dedicated runner; transfer artifact via SCP with sha256 verification
- Pre-deploy, post-deploy, and pre-build script hooks
- One-click rollback with mandatory reason on production
- Deploy the latest commit on a branch, a specific commit or a tag, and redeploy an earlier commit
- Optional health check after each deploy, with optional automatic rollback (not for Docker sites)
- Email notifications for successful and failed deploys and rollbacks (**Settings → Notifications**; needs a mail server, see `MAIL_*` in `.env`)
- Deployment cancellation with SSH interrupt between steps
- Real-time deployment logs via SSE (separate Build and Deploy phase views for runner strategy)
- Deployment history with full step-by-step output retention

### Build runners

- Register dedicated build machines with concurrency limits and runtime support flags
- Redis-based slot semaphore prevents over-committing runners
- Automatic runner selection by free slots; 503 + `Retry-After` when pool is saturated
- Live slot gauges via Laravel Reverb (no polling)
- Watchdog jobs for stuck builds and offline runners

### Pipelines

- Configurable ordered pipeline stages: deploy, migrate, health check, script, approve, notify
- Conditional stage execution and per-stage retry configuration
- Approval gates pause execution until an authorised user approves or rejects
- Pipeline builder UI with stage configuration forms

### DNS, SSL, and integrations

- Cloudflare DNS: connect org token, assign zones to projects, auto-create A records on site creation
- Apex and subdomain support with optional `www` companion records
- Let's Encrypt SSL via certbot (HTTP-01 default; DNS-01 when Cloudflare is linked)
- Scheduled certificate renewal
- DigitalOcean DNS zone listing for project assignment

### Day-to-day operations

- Cron job management with expression validation and server sync
- Supervisor daemon management: create, start, stop, restart, view logs
- Remote command runner with dangerous-command blocklist, SSE streaming, cancellation, and full audit trail
- Server metrics collection (CPU, memory, disk) via scheduled SSH jobs
- Operations dashboard with deployment activity and server health

### Governance

- Append-only audit log with `before_state` / `after_state` snapshots on every sensitive mutation
- Audit log search, filtering, and CSV export (owner only)
- libsodium envelope encryption for all secrets; `APP_KEY` rotation support via `credentials:rekey`
- SSH fingerprint mismatch is a hard abort — never silently accepted

---

## Architecture

HelixDeploy is a **modular monolith**: domain logic lives in self-contained modules under `apps/api/app/Modules/`, communicating through events and service interfaces rather than cross-module model queries.

### Control plane vs execution plane

This separation is a hard architectural constraint.

| Layer                        | Responsibility                                                          |
| ---------------------------- | ----------------------------------------------------------------------- |
| **Control plane** (HTTP)     | Auth, RBAC, tenancy, orchestration, audit logging, job dispatch         |
| **Execution plane** (queues) | SSH sessions, deployments, provisioning, builds, metrics, log streaming |

Controllers dispatch jobs and return immediately. SSH, deployments, and provisioning never run inside HTTP requests.

```mermaid
flowchart TB
  subgraph browser [Browser]
    SPA[Vue 3 SPA]
  end

  subgraph control [Control Plane]
    API[Laravel API]
    Reverb[Laravel Reverb]
  end

  subgraph data [Data Layer]
    PG[(PostgreSQL 16)]
    Redis[(Redis 7)]
  end

  subgraph workers [Execution Plane]
    WBuilds[worker-builds]
    WDeploy[worker-deployments]
    WProv[worker-provisioning]
    WBackup[worker-backups]
    WDefault[worker-default]
  end

  subgraph targets [Target Infrastructure]
    Servers[Linux VPS / Cloud Instances]
  end

  SPA -->|REST + SSE| API
  SPA -->|WebSocket| Reverb
  API --> PG
  API --> Redis
  API -->|dispatch jobs| Redis
  Redis --> WBuilds & WDeploy & WProv & WDefault
  WBuilds & WDeploy & WProv & WDefault -->|phpseclib SSH| Servers
  WBuilds & WDeploy & WProv & WDefault -->|broadcast| Reverb
```

### Repository layout

```
apps/
  api/                  Laravel 12 API — modules, jobs, packages
  frontend/             Vue 3 TypeScript SPA
  agent/                Go agent for servers, and the gateway it connects to
infrastructure/         Docker Compose, production .env.example
```

**API domain modules:** Auth, Organizations, Teams, Projects, Servers, Sites, Deployments, BuildRunners, Pipelines, Provisioning, Credentials, CronJobs, Daemons, Commands, Monitoring, Audit, Integrations

**Shared packages** (`apps/api/packages/`): Execution, SSH, Encryption, Artifacts, Provisioning, Realtime

### Technology stack

| Concern                  | Technology                                                            |
| ------------------------ | --------------------------------------------------------------------- |
| Backend                  | Laravel 12, PHP 8.3+, strict types                                    |
| Frontend                 | Vue 3, TypeScript (strict), Vite, Pinia, Shadcn/Vue, Tailwind CSS     |
| Auth                     | Laravel Sanctum (SPA cookie + Bearer tokens)                          |
| Database                 | PostgreSQL 16 (UUID primary keys)                                     |
| Cache / queue / sessions | Redis 7                                                               |
| Queue workers            | Laravel Horizon (local) or dedicated `queue:work` containers (Docker) |
| Realtime                 | Laravel Reverb (push events) + SSE (log streaming)                    |
| SSH                      | phpseclib 3 — no system SSH binary                                    |
| Encryption               | libsodium envelope encryption                                         |
| Testing                  | Pest (API), Vitest (frontend)                                         |

### Queue topology

| Queue                               | Worker                | Work                                    |
| ----------------------------------- | --------------------- | --------------------------------------- |
| `builds`                            | `worker-builds`       | Build runner compile, artifact transfer |
| `deployments`                       | `worker-deployments`  | Deploy and rollback execution           |
| `provisioning`                      | `worker-provisioning` | Server provisioning, DNS, SSL           |
| `backups`                           | `worker-backups`      | Database backups and restores           |
| `commands`, `monitoring`, `default` | `worker-default`      | Remote commands, metrics, misc          |

Workers use `queue:work` in Docker because only one Horizon instance should run per Redis namespace. For local debugging with Horizon, run `php artisan horizon` in a separate terminal and stop the split workers first.

The `builds` and `deployments` workers share a 30-minute job timeout (`BUILD_TIMEOUT` / `helixdeploy.build_timeout_minutes`).

### Docker services

| Service               | Role                                                                                    |
| --------------------- | --------------------------------------------------------------------------------------- |
| `api`                 | Laravel HTTP API (`artisan serve` on port 8000)                                         |
| `worker-builds`       | `builds` queue                                                                          |
| `worker-deployments`  | `deployments` queue                                                                     |
| `worker-provisioning` | `provisioning` queue                                                                    |
| `worker-backups`      | `backups` queue                                                                         |
| `worker-default`      | `commands`, `monitoring`, and `default` queues                                          |
| `scheduler`           | `schedule:work` for cron-style tasks                                                    |
| `reverb`              | Laravel Reverb WebSocket server (port 8080)                                             |
| `gateway`             | Connects to the agents on servers; needs `HELIX_GATEWAY_SECRET`                         |
| `frontend`            | Nginx serving the SPA; proxies `/api/`, `/sanctum/`, SSE streams, `/app/` to Reverb and `/agent/` to the gateway |
| `postgres`            | PostgreSQL 16                                                                           |
| `redis`               | Redis 7 (AOF persistence, password protected)                                           |

Scale build throughput by adding `worker-builds` replicas. Total worker processes should roughly match the sum of `max_concurrent_builds` across your registered runners.

---

## Quick start (Docker)

### Prerequisites

- Docker and Docker Compose
- Ports 80, 443, and 8080 available on the host

### Install

1. Clone the repository:

   ```bash
   git clone https://github.com/your-org/helix-deploy
   cd helix-deploy/infrastructure
   ```

2. Copy the environment file:

   ```bash
   cp .env.example .env
   ```

3. Generate `APP_KEY` (run once, paste into `.env`):

   ```bash
   docker compose run --rm api php artisan key:generate --show
   ```

4. Fill in `.env`:
   - `DB_PASSWORD`
   - `REDIS_PASSWORD`
   - `HELIX_GATEWAY_SECRET`, if servers will use the agent (`openssl rand -hex 32`)
   - `REVERB_APP_KEY` and `REVERB_APP_SECRET` (random strings; keep `REVERB_APP_KEY` in sync with the frontend build arg if you rebuild after changing it)

5. Start the stack:

   ```bash
   docker compose up -d --build
   ```

   By default the frontend is published on `127.0.0.1:8085` (for a host reverse proxy). For a direct bind on port 80:

   ```bash
   # in infrastructure/.env
   FRONTEND_PUBLISH_BIND=0.0.0.0
   FRONTEND_PUBLISH_PORT=80
   ```

   To also publish Reverb on host port 8080 (local only):

   ```bash
   docker compose -f docker-compose.yml -f docker-compose.dev.yml up -d --build
   ```

6. Run migrations and seed the database:

   ```bash
   docker compose exec api php artisan migrate --seed
   ```

7. Open the app (default [http://127.0.0.1:8085](http://127.0.0.1:8085), or [http://localhost](http://localhost) if you bound port 80) and register your first account.

All `docker compose` commands below assume your current directory is `infrastructure/`.

---

## First steps after install

After registering your account:

1. **Create an organisation** — your first org is created automatically on registration.
2. **Add a server** — register a Linux VPS with SSH credentials. HelixDeploy records the host fingerprint on first connect (TOFU).
3. **Provision the server** (optional) — choose a provisioning template or select individual services (Nginx, PHP, Node.js, etc.).
4. **Create a project and environment** — group servers and sites under a project; assign staging or production environments.
5. **Create a site** — connect a Git repository or Docker image, configure the runtime, and optionally enable Cloudflare DNS and Let's Encrypt SSL.
6. **Deploy** — trigger a manual deployment and watch logs stream in real time. Roll back to any retained release if needed.

**Node.js and Go sites** must listen on the port in the `PORT` variable, which is the site's application port. A deployment fails if nothing listens there within 30 seconds.

- Node.js sites need a `start` script in `package.json`. PM2 runs it.
- Go sites need their `main` package in the root of the repository. systemd runs the program; `journalctl -u <service>` shows its log.
- A PM2 process or systemd service that you set up yourself is only reloaded or restarted.
- Servers that were provisioned before HelixDeploy did this need **Deploy user** and **Node.js** or **Go** provisioned again.

For build-runner deployments, register at least one build runner under **Build Runners**, set the site build strategy to **Runner**, then deploy.

---

## Configuration

Environment variables are defined in `infrastructure/.env.example` (Docker) and `apps/api/.env.example` (local API). Key settings:

| Variable                               | Purpose                                                 |
| -------------------------------------- | ------------------------------------------------------- |
| `APP_KEY`                              | Laravel app key; encrypts organisation master keys      |
| `APP_URL` / `SPA_URL` / `VERIFICATION_URL_ROOT` | Public site URL — must match what users open in the browser (include `https://` on VPS) |
| `DB_*`                                 | PostgreSQL connection                                   |
| `REDIS_*`                              | Cache, sessions, queues, and Reverb                     |
| `REVERB_*`                             | WebSocket server credentials and host                   |
| `REVERB_BROADCAST_*`                   | Internal host for API→Reverb publish (Docker: `reverb`) |
| `VITE_REVERB_*`                        | Baked into the frontend image at build time             |
| `FRONTEND_PUBLISH_BIND` / `FRONTEND_PUBLISH_PORT` | Host bind for the frontend container (default `127.0.0.1:8085`) |
| `SANCTUM_STATEFUL_DOMAINS`             | Domains allowed for SPA cookie auth                     |
| `HELIX_GATEWAY_SECRET`                 | Shared by the API, workers and gateway; at least 32 characters. Agents are off without it |
| `HELIX_PANEL_URL`                      | Address that agents connect to, if it is not `APP_URL`; must use `https://` |
| `RELEASE_RETENTION`                    | Number of release directories kept on disk (default: 5) |
| `DEPLOYMENT_TIMEOUT` / `BUILD_TIMEOUT` | Job timeout in minutes (default: 30)                    |
| `BACKUP_TIMEOUT`                        | Time limit for one database backup or restore, in minutes (default: 60) |
| `SSH_TIMEOUT`                          | Per-command SSH timeout in minutes                      |
| `PING_INTERVAL` / `STUCK_THRESHOLD`    | Server ping and stuck-deployment watchdog intervals     |

Frontend build-time variables (`apps/frontend/.env.example`):

| Variable        | Purpose                                         |
| --------------- | ----------------------------------------------- |
| `VITE_API_URL`  | API base URL (empty in Docker — same origin)    |
| `VITE_REVERB_*` | Reverb connection settings for realtime updates |

### Production checklist

- Set `APP_DEBUG=false` and `APP_ENV=production`
- Use strong `DB_PASSWORD`, `REDIS_PASSWORD`, and `REVERB_APP_SECRET`
- Terminate TLS at your reverse proxy; set `APP_URL`, `SPA_URL`, `VERIFICATION_URL_ROOT`, and `SANCTUM_STATEFUL_DOMAINS` to your public `https://` domain (all three URL vars must use the same scheme, host, and port)
- Set `VITE_REVERB_HOST` / `VITE_REVERB_PORT` / `VITE_REVERB_SCHEME` to that same public origin (e.g. `your-domain.example`, `443`, `https`) and rebuild the frontend image after changing them
- Keep `FRONTEND_PUBLISH_BIND=127.0.0.1` and `FRONTEND_PUBLISH_PORT=8085` when a host Nginx/Caddy terminates TLS (do not publish container 80/443 on a shared VPS)
- Do not publish Reverb on the host; the frontend nginx proxies `/app/` to the `reverb` service
- Rebuild the frontend container after nginx changes so `/email/` verification links proxy correctly
- Restart API and queue workers after env changes, then resend verification emails (old signed links cannot be fixed retroactively)
- Back up PostgreSQL and Redis volumes regularly
- Keep worker containers running; monitor queue depth via Horizon or logs

---

## Operations

### Updating

On the server, in `infrastructure/`:

```bash
./deploy.sh
```

It gets the latest code, builds it, saves the database to `~/helix-backups`, updates the database, restarts every service in `docker-compose.yml`, and checks that they run. That includes `gateway`, if `HELIX_GATEWAY_SECRET` is set. The panel is away for a few seconds during the restart.

- It stops before it changes anything if a deployment, or a database backup or restore, is running. `--force` skips that check, and stops what is running.
- If you started the panel with your own project name, use the same one: `COMPOSE_PROJECT_NAME=myname ./deploy.sh`.
- If updating the database fails, the old version keeps running.

### APP_KEY rotation

Organisation master keys are encrypted with `APP_KEY`. Rotating the application key requires re-encrypting stored credentials:

1. Generate a new key and update `APP_KEY` in `.env` (keep the previous key value handy).
2. Rekey credentials using the old key:

   ```bash
   docker compose exec api php artisan credentials:rekey --old-key="{OLD_APP_KEY}"
   ```

3. Restart API and worker containers:

   ```bash
   docker compose restart api worker-builds worker-deployments worker-provisioning worker-backups worker-default
   ```

Individual secret values are not re-encrypted — envelope encryption limits the blast radius to one record per organisation.

### Servers with an agent

Instead of SSH, a server can run the HelixDeploy agent, which connects to the panel itself. The panel then stores no key for the server. SSH stays available, and each server uses one or the other.

To turn agents on:

1. Set `HELIX_GATEWAY_SECRET` in `.env` to the output of `openssl rand -hex 32`.
2. Run `docker compose up -d --build`, and then `docker compose restart frontend`, so that nginx finds the new containers.
3. Run `docker compose exec api php artisan migrate`.
4. If your own reverse proxy is in front of the panel, let it pass on WebSockets under `/agent/`, as it does for `/app/`.

Then, as an owner or admin:

- **New server:** choose **Install the HelixDeploy agent** when you add it, and run the command that you get on the server. The panel shows when the server is connected.
- **Server that uses SSH:** open it and choose **Switch to the agent** under **Connection**. SSH stays in use until the agent is installed. After that you can delete the old key there.
- **Stop using the agent:** choose **Revoke agent** in the same place. The server goes back to SSH if its key is still stored.

The same over the API:

| Request | What it does |
| --- | --- |
| `POST /api/v1/organizations/{org}/servers` with `"authMethod": "agent"` | Adds a server and returns the install command. Use `"sshUser": "root"` for a server that will be provisioned |
| `POST /api/v1/servers/{server}/agent` | Returns a new install command, also for a server that uses SSH now. It changes to the agent once the command has run. `"allowRoot": true` allows provisioning |
| `DELETE /api/v1/servers/{server}/agent` | Stops trusting the agent. The server goes back to SSH if it still has a key |
| `DELETE /api/v1/servers/{server}/ssh-key` | Deletes the stored SSH key of a server that uses the agent. It cannot go back to SSH after that |

An install command works once, for 30 minutes. See [`apps/agent/README.md`](apps/agent/README.md) for what happens on the server.

### Useful artisan commands

```bash
# Check build runner slot usage
docker compose exec api php artisan runners:check-slots --org={org_id}

# Force-release orphaned runner slots
docker compose exec api php artisan runners:check-slots --fix

# Ping a specific build runner
docker compose exec api php artisan runners:ping {runner_id}
```

### Horizon (local debugging)

```bash
docker compose exec api php artisan horizon
```

Stop the split worker containers first to avoid duplicate job processing.

---

## Local development

HelixDeploy can be developed without Docker. See also:

- [`apps/api/README.md`](apps/api/README.md) — API setup, queues, artisan commands
- [`apps/frontend/README.md`](apps/frontend/README.md) — SPA setup, env vars, tests

### Prerequisites

- PHP 8.3+ with extensions: `pdo_pgsql`, `redis`, `sodium`, `mbstring`, `openssl`
- Composer 2
- Node.js 22 (`nvm use 22` before frontend commands)
- PostgreSQL 16 and Redis 7 running locally

### API

```bash
cd apps/api
cp .env.example .env
composer install
php artisan key:generate
php artisan migrate --seed
```

Start the development stack (API, queue worker, log tail, Reverb, and Vite frontend in one command):

```bash
composer dev
```

The bundled queue listener covers `deployments`, `provisioning`, `commands`, `monitoring`, and `default`. For build-runner work, run a separate listener:

```bash
php artisan queue:work redis --queue=builds --timeout=1800
```

Or use Horizon, which includes all queues including `builds`.

### Frontend (standalone)

```bash
cd apps/frontend
nvm use 22
cp .env.example .env
npm install
npm run dev
```

Set `VITE_API_URL=http://localhost:8000` and matching `VITE_REVERB_*` values. Ensure `SANCTUM_STATEFUL_DOMAINS` in the API `.env` includes `localhost:5173`.

With Laravel Valet, the API is typically available at `https://helix-deploy.test` — adjust URLs accordingly.

---

## Testing

### API (Pest)

```bash
cd apps/api
php artisan test
```

All SSH-related tests use `FakeSSHConnection` — no real SSH connections are made in the test suite.

Code style and static analysis:

```bash
./vendor/bin/pint
./vendor/bin/phpstan analyse
```

### Frontend (Vitest)

```bash
cd apps/frontend
nvm use 22
npm run test
```

---

## Contributing

HelixDeploy is open source. When contributing:

1. Architecture invariants — controllers dispatch jobs, SSH goes through phpseclib only, secrets use libsodium envelope encryption, audit logs are append-only.
2. Follow the modular monolith pattern: one module per domain under `app/Modules/{Domain}/`.
3. Every API endpoint needs a Form Request, Policy, API Resource, feature test, tenancy isolation test (cross-org → 403), and audit logging for sensitive mutations.
4. SSH tests must use `FakeSSHConnection` only.
5. Frontend: TypeScript strict mode, feature-driven folders under `src/features/`, loading/empty/error states, production guards on destructive actions.

Run tests before opening a pull request. Do not commit `.env` files or credentials.

---

## Security

- **Secrets** — Each organisation has a libsodium master key. Per-secret envelope encryption uses a fresh nonce on every write. Secrets are never returned in API responses or logs.
- **SSH** — Host fingerprints are recorded on first connection (TOFU) and verified on every subsequent connection. A mismatch aborts the session and alerts the organisation; fingerprints are never silently updated.
- **Tenancy** — `organization_id` is always resolved from the authenticated user's current organisation — never from the request body.
- **Audit** — Append-only immutable records with `before_state` / `after_state` snapshots. No update or delete paths exist at any layer.
- **Production guards** — Deployments, rollbacks, and remote commands on production environments require explicit confirmation.

Report security vulnerabilities responsibly by opening a private security advisory on GitHub rather than a public issue.

---

## License

HelixDeploy is open-source software licensed under the [MIT License](https://opensource.org/licenses/MIT).

---

## Project status

HelixDeploy v1 is feature-complete for self-hosted deployment orchestration. The implementation covers projects, teams, pipelines, build runners, cloud provider import, Git integration, monitoring, and governance.

See [BACKLOG.md](BACKLOG.md) for what is being worked on next.

**Planned for v2:**

- Git webhook auto-deploy triggers
- Slack, Discord and webhook notifications
- 2FA (TOTP) and OAuth login (GitHub, Google)
- Visual pipeline builder and YAML pipeline definitions
- S3/R2/MinIO artifact storage and rollback-without-rebuild
- External artifact upload build strategy
