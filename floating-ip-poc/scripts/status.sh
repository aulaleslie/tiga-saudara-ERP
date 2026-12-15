#!/usr/bin/env bash
set -Eeuo pipefail

for server in server1 server2; do
    echo "=== $server ==="
    if ! running=$(docker inspect --format '{{.State.Running}}' "$server"); then
        exit 1
    fi
    if [[ $running == true ]]; then
        docker exec "$server" ip -4 addr show dev eth0
    else
        echo "Container stopped"
    fi
done
echo "=== Host HTTP request ==="
curl --noproxy '*' -fsS --max-time 2 http://172.30.0.7/
