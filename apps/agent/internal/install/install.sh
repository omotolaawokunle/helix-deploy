#!/bin/sh
# Installs the HelixDeploy agent, or updates it if it is already installed.
#
#   HELIX_TOKEN    Connects this server to the panel. From the panel; needed the first time.
#   HELIX_USERS    Users that commands may run as, for example "deploy,root". The default is
#                  "deploy". Can be changed later in /etc/helix-agent/config.json.
#   HELIX_CA_FILE  Certificates to trust instead of the system's, if the panel uses a private
#                  certificate authority. The file has to stay where it is.
#   HELIX_UPDATE   "now" restarts the agent at once, which stops its running commands.
#                  Otherwise an update waits until no command has run for 10 seconds.
set -eu

PANEL='{{PANEL}}'
BINARY=/usr/local/bin/helix-agent
UNIT=/etc/systemd/system/helix-agent.service
IDENTITY=/var/lib/helix-agent/identity.json

fail() {
    echo "helix-agent: $*" >&2
    exit 1
}

write_unit() {
    cat > "$UNIT" <<'UNIT_END'
[Unit]
Description=HelixDeploy agent
Wants=network-online.target
After=network-online.target
StartLimitIntervalSec=0

[Service]
ExecStart=/usr/local/bin/helix-agent run
# Restarts once no command has run for 10 seconds.
ExecReload=/bin/kill -HUP $MAINPID
Restart=always
RestartSec=2

# Deploy commands start sites, for example with PM2, and those must survive the agent. So
# systemd may stop only the agent itself, and not limit or stop what it started.
KillMode=process
OOMPolicy=continue
TasksMax=infinity
# Commands get 10 seconds to stop, and then their results are sent.
TimeoutStopSec=60

[Install]
WantedBy=multi-user.target
UNIT_END
}

# In a function, so that nothing runs if only part of this file arrives.
main() {
    [ "$(uname -s)" = Linux ] || fail "this works on Linux only"
    [ "$(id -u)" = 0 ] || fail "run this as root, for example with sudo"
    [ -d /run/systemd/system ] || fail "this server does not use systemd, which the agent needs"
    command -v curl > /dev/null || fail "curl is needed"
    case "$(uname -m)" in
        x86_64 | amd64) arch=amd64 ;;
        aarch64 | arm64) arch=arm64 ;;
        *) fail "there is no agent for $(uname -m)" ;;
    esac
    if [ -z "${HELIX_TOKEN:-}" ] && [ ! -f "$IDENTITY" ]; then
        fail "HELIX_TOKEN is missing; copy the whole command from the panel"
    fi

    # In the same directory, because a file can only be replaced in one step there.
    mkdir -p "$(dirname "$BINARY")"
    new=$(mktemp "$BINARY.XXXXXX")
    trap 'rm -f "$new"' EXIT
    set -- -fsS --retry 3 -o "$new"
    if [ -n "${HELIX_CA_FILE:-}" ]; then
        set -- "$@" --cacert "$HELIX_CA_FILE"
    fi
    echo "Downloading the agent from $PANEL"
    curl "$@" "$PANEL/agent/v1/download/linux/$arch" || fail "the download failed"
    chmod 755 "$new"
    version=$("$new" version) || fail "the downloaded agent does not work on this server"

    # Before replacing anything, so that a wrong token does not change a working agent.
    if [ -n "${HELIX_TOKEN:-}" ]; then
        export HELIX_TOKEN
        "$new" enroll --panel "$PANEL" --users "${HELIX_USERS:-}" --ca-file "${HELIX_CA_FILE:-}" ||
            fail "this server was not connected to the panel"
    fi

    mv -f "$new" "$BINARY"
    write_unit
    systemctl daemon-reload
    systemctl enable --quiet helix-agent

    if [ -n "${HELIX_TOKEN:-}" ] || [ "${HELIX_UPDATE:-}" = now ] || ! systemctl --quiet is-active helix-agent; then
        # After enrolling, the running agent still has its old identity.
        systemctl restart helix-agent
        echo "$version is installed and running."
    else
        systemctl reload helix-agent
        echo "$version is installed. It starts once no command has run for 10 seconds."
    fi
    echo "To see what it does: journalctl -u helix-agent"
}

main
