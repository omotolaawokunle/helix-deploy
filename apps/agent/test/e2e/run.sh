#!/bin/bash
# Installs the agent on a server with systemd and checks what only shows there: the install
# script, updates, crashes and reboots. Needs Docker.
#
#   test/e2e/run.sh [base image]     for example ubuntu:20.04; the default is debian:13
#
# The server is a privileged container, because systemd needs that.
set -euo pipefail
cd "$(dirname "$0")/../.."

BASE=${1:-debian:13}
NAME=helix-e2e-$$
SECRET=e2e-secret-e2e-secret-e2e-secret-
LABEL=helix-e2e=$NAME
failures=0

cleanup() {
    docker ps -aq --filter "label=$LABEL" | xargs docker rm -f > /dev/null 2>&1 || true
    docker network rm "$NAME" > /dev/null 2>&1 || true
    docker volume rm "$NAME" > /dev/null 2>&1 || true
}
trap cleanup EXIT

on_server() { docker exec "$NAME-server" "$@"; }
# install [VARIABLE=value...] runs the command that a user copies from the panel.
install() {
    on_server env HELIX_CA_FILE=/ca/ca.pem "$@" \
        sh -c 'curl -fsS --cacert /ca/ca.pem https://panel.test/agent/install.sh | sh' 2>&1
}
agent_pid() { on_server systemctl show -p MainPID --value helix-agent; }

# gateway METHOD PATH [BODY]
gateway() {
    curl -sS -X "$1" -H "Authorization: Bearer $SECRET" "http://$GATEWAY/v1/agents/$AGENT$2" ${3:+-d "$3"}
}
command_id() { printf '00000000-0000-4000-9000-%012d' "$1"; }
# run NUMBER USER SCRIPT prints the output and then the last line. The script must not
# contain quotes or backslashes.
run() {
    gateway PUT "/commands/$(command_id "$1")" "{\"user\":\"$2\",\"timeout_ms\":60000,\"script\":\"$3\"}" | show
}
show() {
    while IFS= read -r line; do
        case $line in
            *'"type":"output"'*) sed 's/.*"data":"\([^"]*\)".*/\1/' <<< "$line" | base64 -d ;;
            *'"type":"accepted"'* | '') ;;
            *) echo "$line" ;;
        esac
    done
}
connected() { gateway GET "" | grep -q '"connected":true'; }

check() { # check DESCRIPTION TEXT PATTERN
    if grep -qE -- "$3" <<< "$2"; then
        echo "ok    $1"
    else
        echo "FAIL  $1"
        echo "      want: $3"
        sed 's/^/      got:  /' <<< "$2"
        failures=$((failures + 1))
    fi
}
wait_for() { # wait_for SECONDS COMMAND...
    local end=$((SECONDS + $1))
    shift
    until "$@"; do
        [ $SECONDS -lt $end ] || { echo "FAIL  waited too long for: $*"; on_server journalctl -u helix-agent --no-pager | tail -30; exit 1; }
        sleep 0.2
    done
}
has_new_pid() { local pid; pid=$(agent_pid); [ "$pid" != 0 ] && [ "$pid" != "$1" ]; }

echo "Building"
docker build -q -t helix-gateway:e2e . > /dev/null
docker build -q -t "helix-e2e-server:${BASE//[:\/]/-}" --build-arg BASE="$BASE" - < test/e2e/server.Dockerfile > /dev/null
docker network create "$NAME" > /dev/null
docker volume create "$NAME" > /dev/null

start() { docker run -d --network "$NAME" --label "$LABEL" "$@" > /dev/null; }
start --name "$NAME-panel" --network-alias panel.test --network-alias api -e HELIX_GATEWAY_SECRET=$SECRET \
    -v "$NAME:/ca" -v "$PWD:/src:ro" -w /src golang:1.27 go run ./test/e2e/panel
start --name "$NAME-gateway" --network-alias gateway -p 127.0.0.1::8091 \
    -e HELIX_PANEL_URL=https://panel.test -e HELIX_GATEWAY_SECRET=$SECRET helix-gateway:e2e
start --name "$NAME-server" --privileged --cgroupns=private --tmpfs /run --tmpfs /run/lock \
    -v "$NAME:/ca:ro" "helix-e2e-server:${BASE//[:\/]/-}"
GATEWAY=$(docker port "$NAME-gateway" 8091)
AGENT=00000000-0000-4000-8000-000000000001

wait_for 120 on_server sh -c 'curl -fsS --cacert /ca/ca.pem https://panel.test/agent/install.sh > /dev/null 2>&1'
wait_for 60 on_server sh -c 'systemctl is-system-running 2> /dev/null | grep -qE "running|degraded"'
echo "Server: $(on_server sh -c '. /etc/os-release; echo $PRETTY_NAME'), $(on_server systemctl --version | head -1)"

echo "Installing"
check "refuses without a token" "$(install || true)" 'HELIX_TOKEN is missing'
check "refuses a wrong token" "$(install HELIX_TOKEN=wrong || true)" 'does not know this token'
check "changes nothing then" "$(on_server sh -c 'ls /usr/local/bin /etc/systemd/system/helix-agent.service 2>&1')" 'No such file'
check "leaves no temporary file" "$(on_server sh -c 'ls /usr/local/bin | wc -l')" '^ *0$'
check "installs" "$(install HELIX_TOKEN=token-1)" 'is installed and running'
wait_for 10 connected
check "starts at boot" "$(on_server systemctl is-enabled helix-agent)" '^enabled'
check "keeps its key private" "$(on_server stat -c '%a %U' /var/lib/helix-agent /var/lib/helix-agent/identity.json | tr '\n' ' ')" '^700 root 600 root'
check "the token is not kept" "$(on_server sh -c 'grep -rl token-1 /var/lib/helix-agent /etc/helix-agent /etc/systemd || echo none')" '^none$'

echo "Running commands"
check "as deploy" "$(run 1 deploy 'id -un; pwd; exit 3')" '^deploy$'
check "reports the exit code" "$(run 2 deploy 'exit 3')" '"exit_code":3'
check "refuses root by default" "$(run 3 root id)" '"user_not_allowed"'
on_server sh -c 'sed -i "s/\"deploy\"/\"deploy\", \"root\"/" /etc/helix-agent/config.json && systemctl restart helix-agent'
sleep 1
wait_for 10 connected
check "allows root if the owner says so" "$(run 4 root 'id -un')" '^root$'

echo "Updating"
run 10 deploy 'nohup sleep 12345 > /dev/null 2>&1 &' > /dev/null # As PM2 starts a site.
site=$(on_server pgrep -u deploy -f 'sleep 12345')
pid=$(agent_pid)
run 11 deploy 'sleep 4; echo step one' > /tmp/$NAME.out &
deployment=$!
sleep 1
check "accepts an update during a deployment" "$(install)" 'starts once no command has run'
wait $deployment
check "lets the command finish" "$(cat /tmp/$NAME.out)" '^step one$'
rm -f /tmp/$NAME.out
sleep 3
check "runs the next step of the deployment" "$(run 12 deploy 'echo step two')" '^step two$'
check "with the same agent" "$(agent_pid)" "^$pid\$"
wait_for 30 has_new_pid "$pid"
wait_for 10 connected
check "knows commands from before the update" "$(gateway GET "/commands/$(command_id 12)/events?after=0" | show)" '^step two$'
check "the site is still up" "$(on_server pgrep -u deploy -f 'sleep 12345')" "^$site\$"

pid=$(agent_pid)
run 13 deploy 'sleep 30' > /tmp/$NAME.out &
deployment=$!
sleep 1
check "updates now if asked" "$(install HELIX_UPDATE=now)" 'is installed and running'
wait $deployment || true
check "which loses the command" "$(cat /tmp/$NAME.out)" '"outcome":"lost"'
rm -f /tmp/$NAME.out
check "the site is still up" "$(on_server pgrep -u deploy -f 'sleep 12345')" "^$site\$"
wait_for 10 connected

echo "Breaking things"
pid=$(agent_pid)
run 20 deploy 'sleep 54321' > /dev/null &
sleep 1
on_server kill -9 "$pid"
wait_for 20 has_new_pid "$pid"
wait_for 30 connected
check "a crash loses the command" "$(gateway GET "/commands/$(command_id 20)/events?after=0" | show)" '"outcome":"lost"'
check "and stops it" "$(on_server sh -c 'pgrep -u deploy -f "sleep 5432[1]" || echo none')" '^none$'
check "the site is still up" "$(on_server pgrep -u deploy -f 'sleep 12345')" "^$site\$"

# Without a warning, like a power cut.
docker restart --signal KILL "$NAME-server" > /dev/null
wait_for 60 connected
check "works after a power cut" "$(run 21 deploy 'echo back')" '^back$'

check "connects to another server record" "$(install HELIX_TOKEN=token-2)" 'is installed and running'
AGENT=00000000-0000-4000-8000-000000000002
wait_for 10 connected
check "and keeps its users" "$(run 30 root 'id -un')" '^root$'
check "logs commands" "$(on_server journalctl -u helix-agent --no-pager)" 'command accepted.*user=root'
check "but not what they do" "$(on_server sh -c 'journalctl -u helix-agent --no-pager | grep -c "step two\|54321\|token-" || true')" '^0$'

if [ $failures != 0 ]; then
    echo "$failures failed"
    exit 1
fi
echo "All good"
