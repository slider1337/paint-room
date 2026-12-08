#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."
docker network inspect benna-web >/dev/null
if [[ ! -s htpasswd ]]; then
    read -rsp 'Paint Room password for benna: ' PAINT_PASSWORD
    echo
    PAINT_PASSWORD="$PAINT_PASSWORD" bash deploy/password.sh
    unset PAINT_PASSWORD
fi
docker compose up -d --build --wait --wait-timeout 90
docker compose ps
