#!/usr/bin/env bash
#
# Generates the LAN certificate the app container serves over HTTPS.
# Usage: bin/mkcert-lan.sh [hostname] [lan-ip]
# Defaults come from APP_HOSTNAME and LAN_BIND_IP in .env.

set -euo pipefail

root="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
certs="$root/docker/certs"

env_value() {
    grep -E "^$1=" "$root/.env" 2>/dev/null | tail -n1 | cut -d= -f2- | tr -d '"' || true
}

hostname="${1:-$(env_value APP_HOSTNAME)}"
lan_ip="${2:-$(env_value LAN_BIND_IP)}"

if ! command -v mkcert > /dev/null; then
    echo "mkcert is not installed; see docs/operations/setup.md" >&2
    exit 1
fi

if [[ -z "$hostname" || -z "$lan_ip" ]]; then
    echo "Usage: $0 <hostname> <lan-ip> (or set APP_HOSTNAME and LAN_BIND_IP in .env)" >&2
    exit 1
fi

mkdir -p "$certs"
mkcert -install
mkcert -cert-file "$certs/lan.pem" -key-file "$certs/lan-key.pem" "$hostname" "$lan_ip" localhost 127.0.0.1
chmod 644 "$certs/lan.pem"
chmod 600 "$certs/lan-key.pem"

echo "Certificate for $hostname and $lan_ip written to docker/certs/."
echo "Root CA to install on your phone: $(mkcert -CAROOT)/rootCA.pem"
