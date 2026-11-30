#!/usr/bin/env bash
set -euo pipefail

usage() {
    echo "Usage: $0 {answered|missed|rona|finesse-only|withheld|duplicate|unknown-agent|burst} [--caller NUMBER] [--agent LOGIN] [--agent2 LOGIN] [--delay SECONDS] [--count N]" >&2
    exit 2
}

[[ $# -ge 1 ]] || usage
scenario=$1
shift
caller=03123456
agent=operator1
agent2=operator2
delay=3
count=20

while [[ $# -gt 0 ]]; do
    [[ $# -ge 2 ]] || usage
    case "$1" in
        --caller) caller=$2 ;;
        --agent) agent=$2 ;;
        --agent2) agent2=$2 ;;
        --delay) delay=$2 ;;
        --count) count=$2 ;;
        *) usage ;;
    esac
    shift 2
done

case "$scenario" in answered|missed|rona|finesse-only|withheld|duplicate|unknown-agent|burst) ;; *) usage ;; esac
[[ $delay =~ ^[0-9]+([.][0-9]+)?$ && $count =~ ^[1-9][0-9]*$ && ${#count} -le 3 && $count -le 100 ]] || usage
: "${ESPO_URL:?Set ESPO_URL to the test EspoCRM base URL.}"
: "${CC_KEY:?Set CC_KEY to the test access key.}"
export CC_KEY
case "$ESPO_URL" in http://*|https://*) ;; *) echo "ESPO_URL must be an HTTP(S) URL." >&2; exit 2 ;; esac
command -v curl >/dev/null
command -v jq >/dev/null

umask 077
workdir=$(mktemp -d)
trap 'rm -rf -- "$workdir"' EXIT
printf 'X-Call-Connector-Key: %s\n' "$CC_KEY" > "$workdir/header"
base=${ESPO_URL%/}
run_id="sim-$(date +%s)-$$"

send_event() {
    local directory=$1 event=$2 external_id=$3 call_id=$4 number=$5 login=$6 body_key=$7
    local response status
    jq -cn --arg event "$event" --arg external "$external_id" --arg call "$call_id" \
        --arg number "$number" --arg agent "$login" --argjson bodyKey "$body_key" \
        '{event:$event,source:"simulator",externalCallId:$external,espoCallId:$call,
          callerNumber:$number,agentLoginId:$agent,simulated:true}
         + if $bodyKey then {accessKey:env.CC_KEY} else {} end' > "$directory/body"
    local -a headers=(-H 'Content-Type: application/json')
    if [[ $body_key == false ]]; then
        headers+=(-H "@$workdir/header")
    fi
    status=$(curl --silent --show-error --output "$directory/response" \
        --write-out '%{http_code} %{time_total}' "${headers[@]}" \
        --data-binary "@$directory/body" "$base/api/v1/CallConnector/event")
    response=$(jq -ce . "$directory/response") || { echo "Invalid JSON response." >&2; return 1; }
    printf '%s %s\n' "$event" "$response" >&2
    [[ ${status%% *} == 200 ]] || { echo "Event request failed: HTTP ${status%% *}." >&2; return 1; }
    jq -e '.ok == true and (.callId | type == "string" and length > 0)' "$directory/response" >/dev/null
    printf '%s\n' "${status#* }" >> "$directory/times"
}

run_call() {
    local directory=$1 kind=$2 external_id=$3 number=$4 first_agent=$5 second_agent=$6
    local call_id='' event duplicate=false
    mkdir "$directory"
    case "$kind" in
        answered|burst) events=(incoming ringing answered ended) ;;
        missed) events=(incoming ended) ;;
        rona) events=(incoming ringing ringing2 answered2 ended) ;;
        finesse-only) events=(answered ended) ;;
        withheld) number=''; events=(incoming answered ended) ;;
        duplicate) events=(answered answered ended) ;;
        unknown-agent) first_agent='synthetic-unknown-agent'; events=(incoming answered ended) ;;
    esac
    for event in "${events[@]}"; do
        local event_type=$event login=''
        [[ $event == ringing2 ]] && event_type=ringing
        [[ $event == answered2 ]] && event_type=answered
        case "$event" in ringing|answered) login=$first_agent ;; ringing2|answered2) login=$second_agent ;; esac
        local body_key=false
        [[ $kind == finesse-only && $event == answered ]] && body_key=true
        send_event "$directory" "$event_type" "$external_id" "$call_id" "$number" "$login" "$body_key"
        local next_id
        next_id=$(jq -r '.callId' "$directory/response")
        [[ -z $call_id || $call_id == "$next_id" ]] || { echo "Call ID changed during a scenario." >&2; return 1; }
        call_id=$next_id
        if [[ $kind == duplicate && $event == answered ]]; then
            if [[ $duplicate == true ]]; then
                jq -e '.duplicate == true' "$directory/response" >/dev/null || {
                    echo "Repeated answer was not marked duplicate." >&2; return 1;
                }
            fi
            duplicate=true
        fi
        if [[ $kind == unknown-agent && $event == answered ]]; then
            jq -e '.warnings | index("unknown_agent") != null' "$directory/response" >/dev/null || {
                echo "Missing unknown_agent warning." >&2; return 1;
            }
        fi
        [[ $delay == 0 ]] || sleep "$delay"
    done
    printf '%s\n' "$call_id" > "$directory/call-id"
    printf 'Call: %s/#Call/view/%s\n' "$base" "$call_id"
}

if [[ $scenario == burst ]]; then
    pids=()
    for ((i = 1; i <= count; i++)); do
        run_call "$workdir/$i" burst "$run_id-$i" '' "$agent" "$agent2" &
        pids+=("$!")
    done
    failed=false
    for pid in "${pids[@]}"; do
        wait "$pid" || failed=true
    done
    [[ $failed == false ]] || { echo "At least one simulated call failed." >&2; exit 1; }
    unique=$(sort -u "$workdir"/*/call-id | wc -l)
    [[ $unique -eq $count ]] || { echo "Burst calls were incorrectly correlated." >&2; exit 1; }
    sort -n "$workdir"/*/times | awk '{a[NR]=$1} END {i=int((NR*95+99)/100); printf "Requests: %d; client p95: %.1f ms\n", NR, a[i]*1000}'
else
    run_call "$workdir/call" "$scenario" "$run_id" "$caller" "$agent" "$agent2"
fi
