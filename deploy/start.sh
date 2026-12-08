#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")/.."
docker network inspect benna-web >/dev/null
docker compose up -d --build --wait --wait-timeout 90
docker compose ps
