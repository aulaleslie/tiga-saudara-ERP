#!/usr/bin/env bash
set -Eeuo pipefail

case "${SERVER_NAME:-}:${KEEPALIVED_CONFIG:-}" in
    SERVER-1:server1|SERVER-2:server2) ;;
    *) echo "Invalid server configuration" >&2; exit 1 ;;
esac

cat > /tmp/nginx.conf <<EOF
user root root;
pid /tmp/nginx.pid;
error_log /dev/stderr info;
events { worker_connections 128; }
http {
    access_log /dev/stdout;
    client_body_temp_path /tmp/client_body;
    proxy_temp_path /tmp/proxy;
    fastcgi_temp_path /tmp/fastcgi;
    uwsgi_temp_path /tmp/uwsgi;
    scgi_temp_path /tmp/scgi;
    server {
        listen 80;
        default_type text/plain;
        location / { return 200 'Hello from ${SERVER_NAME}\n'; }
    }
}
EOF

nginx -e /dev/stderr -c /tmp/nginx.conf -g 'daemon off; master_process off;' &
nginx_pid=$!
keepalived --dont-fork --log-console --vrrp --use-file "/etc/keepalived/poc/${KEEPALIVED_CONFIG}/keepalived.conf" &
keepalived_pid=$!

cleanup() {
    trap - EXIT TERM INT
    kill "$nginx_pid" "$keepalived_pid" 2>/dev/null || true
    wait "$nginx_pid" "$keepalived_pid" 2>/dev/null || true
}
trap cleanup EXIT
trap 'exit 143' TERM
trap 'exit 130' INT

set +e
wait -n "$nginx_pid" "$keepalived_pid"
status=$?
set -e
echo "A server process exited (status $status); stopping container" >&2
exit 1
