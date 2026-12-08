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
