#!/usr/bin/env bash
set -euo pipefail
: "${PAINT_PASSWORD:?Set a non-empty PAINT_PASSWORD}"
[[ $PAINT_PASSWORD != *$'\n'* && $PAINT_PASSWORD != *$'\r'* ]]
umask 077
hash=$(printf '%s\n' "$PAINT_PASSWORD" | openssl passwd -6 -stdin)
printf 'benna:%s\n' "$hash" > htpasswd
chmod 644 htpasswd
