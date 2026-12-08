#!/usr/bin/env bash
set -euo pipefail
cd "$1"
release=$PWD
root=$(cd ../.. && pwd)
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
ln -sfnT "$release" "$root/current"
docker compose ps
