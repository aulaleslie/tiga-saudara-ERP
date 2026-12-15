#!/usr/bin/env bash
set -Eeuo pipefail

url=http://172.30.0.7/
log=${1:-failover-requests.tsv}
if [[ -e $log ]]; then
    echo "Refusing to overwrite existing log: $log" >&2
    exit 1
fi

owns_vip() {
    [[ $(docker inspect --format '{{.State.Running}}' "$1") == true ]] &&
        docker exec "$1" ip -4 -o addr show dev eth0 | grep -q 'inet 172\.30\.0\.7/32 '
}

assert_running() {
    if [[ $(docker inspect --format '{{.State.Running}}' "$1") != true ]]; then
        echo "FAIL: $1 is not running" >&2
        exit 1
    fi
}

assert_owner() {
    local owner=$1 other=$2
    if ! owns_vip "$owner"; then
        echo "FAIL: $owner does not own the VIP" >&2
        exit 1
    fi
    if owns_vip "$other"; then
        echo "FAIL: $other also owns the VIP" >&2
        exit 1
    fi
    echo "PASS: $owner exclusively owns the VIP"
}

wait_for_response() {
    local expected=$1 response
    for ((i=0; i<100; i++)); do
        response=$(curl --noproxy '*' -fsS --max-time 0.5 "$url" 2>/dev/null) || response=
        if [[ $response == "Hello from $expected" ]]; then
            echo "PASS: host received $response"
            return 0
        fi
        sleep 0.2
    done
    echo "FAIL: timed out waiting for $expected" >&2
    exit 1
}

assert_running server1
assert_running server2
wait_for_response SERVER-1
assert_owner server1 server2

printf 'timestamp\tepoch_seconds\tresult\n' > "$log"
(
    while :; do
        timestamp=$(date --iso-8601=ns)
        epoch=$(date +%s.%N)
        if response=$(curl --noproxy '*' -fsS --max-time 0.5 "$url" 2>/dev/null); then
            case "$response" in
                'Hello from SERVER-1'|'Hello from SERVER-2') ;;
                *) response="UNEXPECTED: $response" ;;
            esac
        else
            response=FAILED
        fi
        printf '%s\t%s\t%s\n' "$timestamp" "$epoch" "$response" >> "$log"
        sleep 0.2
    done
) &
probe_pid=$!
trap 'kill "$probe_pid" 2>/dev/null || true; wait "$probe_pid" 2>/dev/null || true' EXIT
sleep 1

echo "Killing server1 abruptly"
docker kill server1
wait_for_response SERVER-2
assert_owner server2 server1
sleep 1

echo "Restarting server1"
docker start server1
sleep 6
assert_running server1
assert_running server2
wait_for_response SERVER-2
assert_owner server2 server1

echo "Killing server2 abruptly"
docker kill server2
wait_for_response SERVER-1
assert_owner server1 server2
sleep 1

kill "$probe_pid" 2>/dev/null || true
wait "$probe_pid" 2>/dev/null || true
trap - EXIT

awk -F '\t' '
    NR == 1 { next }
    $3 == "FAILED" { failed++; next }
    $3 != "Hello from SERVER-1" && $3 != "Hello from SERVER-2" {
        print "FAIL: unexpected response: " $3 > "/dev/stderr"; bad=1; next
    }
    {
        successes++
        if (previous != "" && $3 != previous) {
            changes++
            printf "Transition %d: %s -> %s; last-success-to-first-success %.3f s; failed requests %d\n",
                changes, previous, $3, $2 - last_success, failed
            failed=0
        }
        previous=$3
        last_success=$2
    }
    END {
        printf "Total successful requests: %d\n", successes
        if (changes != 2 || bad) {
            print "FAIL: expected exactly two clean response transitions" > "/dev/stderr"
            exit 1
        }
    }
' "$log"
echo "Request log: $log"
