#!/usr/bin/env bash
set -euo pipefail

: "${ESPO_URL:?Set ESPO_URL to the test EspoCRM base URL.}"
: "${CC_KEY:?Set CC_KEY to the test access key.}"
: "${ESPO_ADMIN_API_KEY:?Set ESPO_ADMIN_API_KEY to a test API key with read access to Calls and Users.}"
command -v curl >/dev/null
command -v jq >/dev/null

agent=${AGENT:-operator1}
agent2=${AGENT2:-operator2}
delay=${DELAY:-0}
base=${ESPO_URL%/}
script_dir=$(cd -- "$(dirname -- "$0")" && pwd)
umask 077
workdir=$(mktemp -d)
trap 'rm -rf -- "$workdir"' EXIT
printf 'X-Api-Key: %s\n' "$ESPO_ADMIN_API_KEY" > "$workdir/header"

get_record() {
    local path=$1
    local status
    status=$(curl --silent --show-error --output "$workdir/record" --write-out '%{http_code}' \
        -H "@$workdir/header" "$base/api/v1/$path")
    [[ $status == 200 ]] || { echo "Record API request failed: HTTP $status." >&2; return 1; }
    jq -e 'type == "object"' "$workdir/record" >/dev/null
}

for scenario in answered missed rona finesse-only withheld duplicate unknown-agent; do
    "$script_dir/simulate-call.sh" "$scenario" --agent "$agent" --agent2 "$agent2" --delay "$delay" \
        > "$workdir/output"
    call_id=$(sed -n 's|^Call: .*/||p' "$workdir/output")
    [[ $call_id =~ ^[A-Za-z0-9_-]+$ ]] || { echo "Missing or invalid Call ID." >&2; exit 1; }
    get_record "Call/$call_id"
    case "$scenario" in
        missed)
            jq -e '.status == "Not Held" and .callConnectorMissed == true and (.assignedUserId // "") == ""' \
                "$workdir/record" >/dev/null ;;
        unknown-agent)
            jq -e '.status == "Held" and .callConnectorMissed == false and (.assignedUserId // "") == ""' \
                "$workdir/record" >/dev/null ;;
        *)
            jq -e '.status == "Held" and .callConnectorMissed == false and (.assignedUserId | type == "string" and length > 0)' \
                "$workdir/record" >/dev/null
            user_id=$(jq -r '.assignedUserId' "$workdir/record")
            [[ $user_id =~ ^[A-Za-z0-9_-]+$ ]] || { echo "Invalid assigned user ID." >&2; exit 1; }
            get_record "User/$user_id"
            expected=$agent
            [[ $scenario == rona ]] && expected=$agent2
            jq -e --arg expected "$expected" '.userName == $expected' "$workdir/record" >/dev/null ;;
    esac
    printf '%s: verified %s\n' "$scenario" "$call_id"
done
