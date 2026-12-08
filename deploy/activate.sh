#!/usr/bin/env bash
set -euo pipefail
root=/opt/paint-room
cd "$1"
docker compose config -q
start() {
    docker compose up -d --no-build --pull never --wait --wait-timeout 90
}
if ! start; then
    echo "Paint Room failed its health checks." >&2
    if [[ -L $root/current ]]; then
        echo "Restoring previous release." >&2
        cd "$root/current"
        start
    fi
    exit 1
fi
ln -sfnT "$1" "$root/current"
docker compose ps
