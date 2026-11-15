#!/usr/bin/env bash
# HallVision edge installer (Docker).  Usage:
#   sudo ./install.sh --api-url https://api.example.com --code K7M2QXPD [--image hallvision/edge:1.0.0]
# Installs Docker if missing, creates /var/lib/hallvision, writes /etc/hallvision/edge.env and
# docker-compose.edge.yml, activates the device and starts it with `restart: unless-stopped`.
# Automatic updates (watchtower) are intentionally not installed: OTA is V2.
set -euo pipefail

API_URL=""
CODE=""
IMAGE="hallvision/edge:1.0.0"
DATA_DIR="/var/lib/hallvision"
CONF_DIR="/etc/hallvision"

usage() { sed -n '2,8p' "$0"; exit "${1:-0}"; }
while [[ $# -gt 0 ]]; do
  case "$1" in
    --api-url) API_URL="${2:-}"; shift 2 ;;
    --code)    CODE="${2:-}"; shift 2 ;;
    --image)   IMAGE="${2:-}"; shift 2 ;;
    -h|--help) usage 0 ;;
    *) echo "unknown argument: $1" >&2; usage 1 ;;
  esac
done
[[ -n "$API_URL" && -n "$CODE" ]] || { echo "--api-url and --code are required" >&2; usage 1; }
[[ "$(id -u)" -eq 0 ]] || { echo "run as root (sudo)" >&2; exit 1; }

if ! command -v docker >/dev/null 2>&1; then
  echo "Docker not found, installing..."
  curl -fsSL https://get.docker.com | sh
fi
systemctl enable --now docker >/dev/null 2>&1 || true

mkdir -p "$DATA_DIR" "$CONF_DIR"
chown 10001:10001 "$DATA_DIR"            # uid of the container user
chmod 750 "$DATA_DIR"

if [[ ! -f "$CONF_DIR/edge.env" ]]; then
  umask 077
  cat > "$CONF_DIR/edge.env" <<ENV
HV_API_URL=$API_URL
HV_LOG_LEVEL=INFO
HV_ONNX_PROVIDERS=CPUExecutionProvider
HV_MAX_PROCESS_FPS_TOTAL=24
HV_RING_SECONDS=90
ENV
fi

COMPOSE_FILE="$CONF_DIR/docker-compose.edge.yml"
SRC_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
cp "$SRC_DIR/docker-compose.edge.yml" "$COMPOSE_FILE"
export HV_EDGE_IMAGE="$IMAGE"

docker compose -f "$COMPOSE_FILE" pull || echo "image pull failed, using the local image if present"
docker compose -f "$COMPOSE_FILE" run --rm hv-edge activate --code "$CODE"
docker compose -f "$COMPOSE_FILE" up -d
echo "HallVision edge started. Check:  docker compose -f $COMPOSE_FILE run --rm hv-edge selftest"
