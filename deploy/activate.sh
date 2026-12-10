#!/usr/bin/env bash
set -euo pipefail
root=/opt/paint-room
cd "$1"
# Keep operator-managed OAuth settings outside versioned release directories.
if [[ -f "$root/auth.env" ]]; then
    export COMPOSE_ENV_FILES="$PWD/.env,$root/auth.env"
fi
docker compose config -q
start() {
    docker compose up -d --no-build --pull never --wait --wait-timeout 90
}
if ! start; then
    echo "Paint Room failed its health checks." >&2
    if [[ -L $root/current ]]; then
        echo "Restoring previous release." >&2
        cd "$root/current"
        if [[ -f "$root/auth.env" ]]; then export COMPOSE_ENV_FILES="$PWD/.env,$root/auth.env"; fi
        start
    fi
    exit 1
fi
ln -sfnT "$1" "$root/current"
docker compose ps
