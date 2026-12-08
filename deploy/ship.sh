#!/usr/bin/env bash
set -euo pipefail

missing=()
for name in DEPLOY_USER DEPLOY_SSH_KNOWN_HOSTS DEPLOY_SSH_KEY; do
    [[ -n ${!name:-} ]] || missing+=("$name")
done
if (( ${#missing[@]} )); then
    echo "::error::No deployment. Configure these GitHub Actions settings and rerun: ${missing[*]}"
    exit 1
fi
[[ $DEPLOY_HOST =~ ^[a-zA-Z0-9][a-zA-Z0-9.-]*$ ]]
[[ $DEPLOY_USER =~ ^[a-z_][a-z0-9_-]*$ && $DEPLOY_PORT =~ ^[0-9]+$ ]]
[[ $PAINT_TAG =~ ^[0-9a-f]{40}$ ]]
release="$PAINT_TAG-$GITHUB_RUN_ID-$GITHUB_RUN_ATTEMPT"
[[ $release =~ ^[0-9a-f]{40}-[0-9]+-[0-9]+$ ]]

umask 077
tmp=$(mktemp -d)
trap 'rm -rf -- "$tmp"' EXIT
printf '%s\n' "$DEPLOY_SSH_KEY" > "$tmp/key"
printf '%s\n' "$DEPLOY_SSH_KNOWN_HOSTS" > "$tmp/hosts"
unset DEPLOY_SSH_KEY
cp compose.yaml "$tmp/"
printf 'PAINT_TAG=%s\n' "$PAINT_TAG" > "$tmp/.env"
remote=(ssh -i "$tmp/key" -o BatchMode=yes -o IdentitiesOnly=yes -o StrictHostKeyChecking=yes
    -o "UserKnownHostsFile=$tmp/hosts" -o ConnectTimeout=15 -p "$DEPLOY_PORT" "$DEPLOY_USER@$DEPLOY_HOST")
root=$("${remote[@]}" 'if test -d /opt/paint-room || test -w /opt; then echo /opt/paint-room; else echo paint-room; fi')
[[ $root == /opt/paint-room || $root == paint-room ]]
dir="$root/releases/$release"
"${remote[@]}" "set -e; umask 077; docker network inspect benna-web >/dev/null; mkdir -p '$root/releases'; mkdir '$dir'"
docker save "paint-room-worker:$PAINT_TAG" "paint-room-web:$PAINT_TAG" | gzip -1 | "${remote[@]}" 'docker load'
tar -C "$tmp" -czf - compose.yaml .env | "${remote[@]}" "cd '$dir' && tar -xzf -"
"${remote[@]}" "bash -s -- '$dir'" < deploy/activate.sh
