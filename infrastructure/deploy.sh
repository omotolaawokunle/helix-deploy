#!/usr/bin/env bash
# Updates a running HelixDeploy panel to the latest commit of its branch.
#
#   ./deploy.sh           Stops if a deployment, or a backup or restore, is running.
#   ./deploy.sh --force   Does not check that. Restarting the workers stops what is running.
#
# Settings, from the environment:
#   COMPOSE_PROJECT_NAME   The project that the panel was started with, if it was not the default.
#   HELIX_BACKUP_DIR       Where the database is saved before an update. Default: ~/helix-backups
#
# The services come from docker-compose.yml, so a new service needs no change here.
set -euo pipefail

cd "$(dirname "${BASH_SOURCE[0]}")"

BACKUP_DIR=${HELIX_BACKUP_DIR:-$HOME/helix-backups}
KEEP_BACKUPS=5

say() { printf '\n== %s\n' "$*"; }
fail() { printf 'deploy: %s\n' "$*" >&2; exit 1; }

docker_() {
    if [ -n "${USE_SUDO:-}" ]; then sudo -E docker "$@"; else docker "$@"; fi
}

# Works with "docker compose" and with the older docker-compose. Input is closed, because
# "exec" and "run" would otherwise read the rest of a script that is piped to a shell.
compose() {
    if [ -n "${USE_COMPOSE_V1:-}" ]; then
        if [ -n "${USE_SUDO:-}" ]; then sudo -E docker-compose "$@"; else docker-compose "$@"; fi
    else
        docker_ compose "$@"
    fi < /dev/null
}

find_docker() {
    docker info > /dev/null 2>&1 || USE_SUDO=1
    docker_ info > /dev/null 2>&1 || fail "Docker does not answer"
    docker_ compose version > /dev/null 2>&1 || USE_COMPOSE_V1=1
    compose version > /dev/null 2>&1 || fail "Docker Compose is not installed"
}

# Everything that runs our code: all services but the database and Redis. The gateway does not
# start without its secret, so it is left out while agents are off.
app_services() {
    local service
    for service in $(compose config --services); do
        case "$service" in
            postgres | redis) ;;
            gateway) ! grep -qE '^HELIX_GATEWAY_SECRET=.+' .env || echo "$service" ;;
            *) echo "$service" ;;
        esac
    done
}

query() {
    compose exec -T postgres sh -c 'psql -v ON_ERROR_STOP=1 -At -U "$POSTGRES_USER" -d "$POSTGRES_DB" -c "$1"' sh "$1"
}

check_nothing_runs() {
    local deployments databases
    deployments=$(query "select count(*) from deployments where status in ('pending','building','built','running')")
    databases=$(query "select (select count(*) from database_backups where status in ('pending','running'))
        + (select count(*) from database_operations where status in ('pending','running'))")
    [ "$deployments" = 0 ] && [ "$databases" = 0 ] ||
        fail "running now: $deployments deployments, and $databases database backups, restores or changes. Wait for them, or use --force"
}

save_database() {
    local file
    mkdir -p "$BACKUP_DIR"
    chmod 700 "$BACKUP_DIR"
    file="$BACKUP_DIR/panel-$(date +%Y%m%d-%H%M%S).dump"
    (
        umask 077
        compose exec -T postgres sh -c 'pg_dump -Fc -U "$POSTGRES_USER" "$POSTGRES_DB"' > "$file.part"
    )
    mv "$file.part" "$file"
    echo "$file"
    # The names have the time in them, so this is the order of age.
    find "$BACKUP_DIR" -maxdepth 1 -name 'panel-*.dump' | sort -r | tail -n +$((KEEP_BACKUPS + 1)) |
        while read -r old; do rm -- "$old"; done
}

# Prints what is wrong, or nothing.
problems() {
    local service id state
    for service in "$@"; do
        id=$(compose ps -q "$service")
        state=$([ -z "$id" ] || docker_ inspect -f '{{.State.Status}} {{.RestartCount}}' "$id")
        [ "$state" = "running 0" ] || echo "$service"
    done
    compose exec -T frontend wget -q -T 5 -O /dev/null http://api:8000/up > /dev/null 2>&1 || echo "api (no answer)"
    compose exec -T frontend wget -q -T 5 -O /dev/null http://127.0.0.1/ > /dev/null 2>&1 || echo "frontend (no answer)"
}

main() {
    local force='' pulled='' services wrong
    for argument in "$@"; do
        case "$argument" in
            --force) force=1 ;;
            --pulled) pulled=1 ;;
            *) fail "unknown option: $argument" ;;
        esac
    done

    [ -f .env ] || fail "there is no .env here. The README explains how to install HelixDeploy"
    find_docker
    # With the wrong project name, Compose would start a second panel with an empty database.
    [ -n "$(compose ps -q postgres)" ] ||
        fail "no running panel found. If it has its own project name, set COMPOSE_PROJECT_NAME"
    [ -n "$force" ] || check_nothing_runs

    if [ -z "$pulled" ]; then
        say "Getting the latest code"
        git pull --ff-only
        # This file may have changed as well.
        exec ./deploy.sh --pulled "$@"
    fi

    services=$(app_services)
    say "Building: $(echo $services)"
    # A service without its own Dockerfile uses the image of the API, and is skipped.
    compose build $services

    say "Saving the database"
    save_database

    # A build takes minutes, so something may have started.
    [ -n "$force" ] || check_nothing_runs

    say "Updating the database"
    compose run --rm --no-deps -T api php artisan migrate --force

    say "Restarting"
    # Removed first, because docker-compose v1 cannot replace containers of a newer Docker. The
    # frontend is last: its nginx looks up the other services when it starts. The gateway is named
    # because it must also stop when agents were turned off.
    compose rm -s -f $services gateway
    compose up -d --no-deps $(echo "$services" | grep -vx frontend)
    compose up -d --no-deps frontend

    say "Checking"
    for _ in 1 2 3 4 5 6; do
        sleep 10
        wrong=$(problems $services)
        [ -n "$wrong" ] || break
    done
    compose ps
    [ -z "$wrong" ] || fail "not healthy: $(echo $wrong). See the logs with: docker compose logs <service>"
    say "Done: $(git log -1 --format='%h %s')"
}

main "$@"
