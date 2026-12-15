# Docker floating-IP failover proof of concept

Two Linux containers run Nginx and Keepalived on one Docker bridge. The Ubuntu
host connects directly to `http://172.30.0.7/`; there are no published ports,
load balancers, or extra containers.

| Component | Address |
| --- | --- |
| Bridge / gateway | `172.30.0.0/24` / `172.30.0.1` |
| Server 1 | `172.30.0.9` |
| Server 2 | `172.30.0.8` |
| Floating IP (VIP) | `172.30.0.7` |
| Docker dynamic allocation | `172.30.0.128/25` |

Both Keepalived instances start as BACKUP, exchange unicast VRRP advertisements
every second, and send gratuitous ARP on promotion. Server 1 has priority 150;
Server 2 has priority 100. `nopreempt` keeps the recovered primary in standby.
Compose waits for Server 1 to own the VIP before starting Server 2. The
primary's health check is specifically an initial-ownership check: it will
report unhealthy while Server 1 is legitimately a standby after recovery; it
does not restart either container. A tmpfs for `/run` prevents stale Keepalived
PID files after an abrupt kill.

Both containers drop Docker's default capabilities and add only `NET_ADMIN`
and `NET_RAW`; privileged mode is not used. Nginx runs as root in its container
to avoid granting additional filesystem capabilities. This is a demonstration,
not a hardened production image. Each server runs in its own network namespace.

## Prerequisites and conflict checks

Use Ubuntu with a working Docker Engine, Docker Compose plugin, Bash, curl,
iproute2, and permission to use Docker. Run all commands on the Ubuntu host,
not inside a container. Docker network administration affects the host; verify
the names and addresses are free before starting:

```bash
ip -4 route show table all
ip -4 addr show
docker network ls
docker network inspect $(docker network ls -q) --format '{{.Name}} {{json .IPAM.Config}}'
docker ps -a --format '{{.Names}}'
```

If `172.30.0.0/24` overlaps any route, interface or Docker subnet, do not run
the default configuration. Choose an unused subnet and consistently update the
addresses and allocation range in Compose, both Keepalived configurations, the
health check, scripts, and commands below. The VIP and static server IPs must
remain outside the dynamic range. Similarly, resolve any existing `server1`
or `server2` container-name conflicts first. Do not delete unrelated resources.

## Run and test

From the repository root:

```bash
cd floating-ip-poc
docker compose up -d --build
bash scripts/status.sh
curl --noproxy '*' http://172.30.0.7/
bash scripts/test-failover.sh /tmp/floating-ip-requests.tsv
```

The test log path must not already exist. Supply a different path for each
run; without an argument, the script writes `failover-requests.tsv` in the
current directory. It records a timestamp, epoch time, and response or failure
for every probe. Probes have a 0.5-second timeout and a 0.2-second pause
between attempts. Each reported transition gap is the time between the starts
of the last successful request to the old server and the first successful
request to the new server, **not** an exact outage duration. Request spacing,
timeouts, and scheduling affect this estimate.

The test kills Server 1, confirms Server 2 owns and serves the VIP, restarts
Server 1, checks that both are running and Server 2 still owns the VIP, then
kills Server 2 and verifies Server 1 takes over. It leaves Server 1 running
and Server 2 stopped. To rejoin Server 2 as standby and inspect both:

```bash
docker start server2
bash scripts/status.sh
```

For a fresh test with Server 1 starting first, remove only this Compose
project's containers and network and then start it again:

```bash
docker compose down
docker compose up -d --build
bash scripts/test-failover.sh /tmp/floating-ip-requests-next.tsv
```

`docker compose down` is also the cleanup command. It does not remove the
request log or unrelated Docker projects. For manual observation, use
`docker kill server1`, `docker start server1`, and `docker kill server2` in
that order, with `bash scripts/status.sh` and
`curl --noproxy '*' http://172.30.0.7/` after each step. Wait for Server 1 to
rejoin as standby before killing Server 2.

## Observed run

On 2026-12-13, Ubuntu 26.04.1, Docker Engine 29.10.1 and Compose 5.8.1:

| Check | Result |
| --- | --- |
| Initial host request and exclusive ownership | Server 1 |
| Abrupt Server 1 kill | Server 2 acquired VIP and served host |
| Server 1 restart | Both running; VIP and response remained on Server 2 |
| Abrupt Server 2 kill | Server 1 acquired VIP and served host |
| Server 1 to Server 2 | 3.806 s between successful probes; 5 failed probes |
| Server 2 to Server 1 | 3.807 s between successful probes; 5 failed probes |

The successful run recorded 46 successful requests (11 from Server 1 and
35 from Server 2) and 10 failed requests. Both measured gaps were under the
approximately 5-second target on this host; this is not a guarantee for other
hosts or runs. An earlier test exposed a stale PID file after `docker kill`
and failed reverse failover; the `/run` tmpfs corrected it before the
successful run above.

## Limitations

- Both containers share one physical host; host failure takes down both.
- VRRP alone cannot guarantee split-brain prevention during partitions; there
  is no quorum or fencing.
- Existing TCP connections may be interrupted; zero downtime is not guaranteed.
- Only container-level failure is tested. There are no application health
  checks, database replication or promotion, or file synchronization.
- Linux container failover does not validate Windows Server Failover Clustering.
- A Docker bridge does not validate a physical LAN, router, or IndiHome network.
- The bridge is isolated from other Docker networks by Docker's bridge rules,
  but is not configured as an air-gapped network.
