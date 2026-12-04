#!/usr/bin/env bash
#
# Creates .env from .env.example with fresh secrets.
# Usage: bin/init-env.sh <app-hostname> <lan-ip> [--force]

set -euo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
target="$root/.env"

if [[ $# -lt 2 ]]; then
    echo "Usage: $0 <app-hostname> <lan-ip> [--force]" >&2
    exit 1
fi

if [[ ! "$1" =~ ^[A-Za-z0-9.-]+$ ]]; then
    echo "Invalid hostname: $1" >&2
    exit 1
fi

if [[ ! "$2" =~ ^[0-9]{1,3}(\.[0-9]{1,3}){3}$ ]]; then
    echo "Invalid IPv4 address: $2" >&2
    exit 1
fi

if [[ -f "$target" && "${3:-}" != "--force" ]]; then
    echo ".env already exists; pass --force to replace it" >&2
    exit 1
fi

app_key="base64:$(openssl rand -base64 32)"
backup_key="base64:$(openssl rand -base64 32)"

sed -e "s|^APP_KEY=.*|APP_KEY=$app_key|" \
    -e "s|^APP_HOSTNAME=.*|APP_HOSTNAME=$1|" \
    -e "s|^LAN_BIND_IP=.*|LAN_BIND_IP=$2|" \
    -e "s|^HOST_UID=.*|HOST_UID=$(id -u)|" \
    -e "s|^HOST_GID=.*|HOST_GID=$(id -g)|" \
    -e "s|^DB_PASSWORD=.*|DB_PASSWORD=$(openssl rand -hex 24)|" \
    -e "s|^NEO4J_PASSWORD=.*|NEO4J_PASSWORD=$(openssl rand -hex 24)|" \
    -e "s|^BACKUP_KEY=.*|BACKUP_KEY=$backup_key|" \
    "$root/.env.example" > "$target"
chmod 600 "$target"

echo ".env written with fresh secrets for $1 on $2."
