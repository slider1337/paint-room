# Paint Room

Draw together in a single shared browser canvas. The PHP 8.5 server uses
Workerman. The browser client uses native WebSockets, Canvas and Pointer Events.
There is no frontend build step.

## Run locally

Use Linux with PHP 8.5 CLI, pcntl, posix and Composer 2. For development also
install the PHP XML and mbstring modules and Xdebug for coverage.

```sh
composer install
PAINT_LISTEN=127.0.0.1:8080 php bin/start.php
```

In a second terminal run `php -S 127.0.0.1:8000 -t web` and open
http://127.0.0.1:8000 in two tabs. Choose distinct alphanumeric names
(1–64 characters). Draw with a mouse, touch or pen. Clear affects everyone.

## Hosting

Serve only the web/ directory. Use `composer install --no-dev` and supervise
`php bin/start.php start` in the foreground. The default listener is
0.0.0.0:8080. Bind to loopback with PAINT_LISTEN when proxying on the same host.
Workerman writes its PID and log files under bin/ which must be writable.

HTTP clients use ws://HOST:8080/paintroom. For HTTPS forward WebSocket upgrades
from /wss2/paintroom on the same origin to the worker. Both /paintroom and
/wss2/paintroom are accepted upstream. Keep the worker port private.

The room lives in one worker. Restarting it discards the picture. Strokes
accumulate in memory until a participant clears the canvas. Names are display
labels only. For a private room restrict access to both HTTP and WebSocket
traffic at the proxy. Use rate limits before exposing a public instance.

## Checks

```sh
composer validate --strict
composer audit
composer analyse
composer test
XDEBUG_MODE=coverage composer coverage
```

PHPStan level 10 checks src/, bin/ and tests/. PHPUnit measures executable
lines in src/ and fails the coverage check below 90%. The CLI entry points
and browser code are outside this metric. With a fresh local worker on port
8080, run `node --test tests/socket.mjs` (Node 24) to check both routes,
drawing and disconnect notifications. Use an isolated worker for this test
because it adds a stroke to the canvas.

## Docker behind nginx-proxy

Use an existing nginx-proxy and acme-companion on the external Docker network
`benna-web`. Point the DNS name at the proxy first. Both `paint-room.de` and `www.paint-room.de` must resolve to the proxy.

From the project directory on a server with Docker Compose v2 and OpenSSL:

```sh
bash deploy/start.sh
```

On first start enter a password for the Basic Auth account `benna`. Keep the
generated htpasswd file out of Git. The web service checks the password for
both the page and WebSocket upgrades. Each person still chooses a separate
display name. The proxy must forward Host, Origin and Upgrade unchanged and
terminate HTTPS. Only web joins benna-web and advertises VIRTUAL_HOST,
VIRTUAL_PORT and ACME_HOST. No host ports are published. The PHP worker runs
on a separate internal network shared only with web.

Check `docker compose ps` and `docker compose logs --tail=50`. An unauthenticated
HTTPS request should return 401 after certificate issuance. To rotate the password,
run `read -rsp 'New password: ' PAINT_PASSWORD` followed by
`PAINT_PASSWORD="$PAINT_PASSWORD" bash deploy/password.sh`, `unset PAINT_PASSWORD`
and `docker compose up -d --force-recreate --no-deps web`. A worker restart
clears the in-memory canvas. The container CI test uses an isolated network
and a randomly generated test password.

## Automatic deployment

After PHP, WebSocket and container checks pass, pushes to master and manual
runs on master transfer the two tested images over SSH to the production
Docker host. Pull requests run the checks without production credentials.
Each release uses a private directory under /opt/paint-room/releases.
The current symlink advances after Compose health checks pass. A health
check failure attempts to restart the preceding release. Deployment resets
the in-memory canvas. No other Compose projects are updated.

Configure GitHub Actions for this repository:

- Variables: DEPLOY_USER and DEPLOY_SSH_KNOWN_HOSTS (verified OpenSSH known_hosts
  entry for the SSH endpoint). DEPLOY_HOST defaults to server-2026.benna.me and
  DEPLOY_PORT to 22. Use the matching host key entry if overriding either.
- Secrets: DEPLOY_SSH_KEY (private SSH key) and PAINT_PASSWORD (web login for benna).
- The SSH account needs Docker Compose v2, access to the existing benna-web network
  and write access to /opt/paint-room. Provision the directory once if necessary.
- Run the PHP quality workflow on master after adding any missing settings.
  Check both HTTPS hostnames for a valid certificate and a 401 without credentials.
