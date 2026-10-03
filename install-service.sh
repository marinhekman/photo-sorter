#!/usr/bin/env bash
# install-service.sh — installs photo-sorter as a systemd service
# Usage:
#   ./install-service.sh                          # interactive
#   ./install-service.sh /source/dir /output/dir  # non-interactive

set -euo pipefail

SERVICE_NAME="photo-sorter"
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PHP_BIN="$(which php)"
CONSOLE="${SCRIPT_DIR}/bin/console"

# ── Colours ───────────────────────────────────────────────────────────────────
RED='\033[0;31m'; GREEN='\033[0;32m'; YELLOW='\033[1;33m'; NC='\033[0m'
info()    { echo -e "${GREEN}[info]${NC}  $*"; }
warn()    { echo -e "${YELLOW}[warn]${NC}  $*"; }
error()   { echo -e "${RED}[error]${NC} $*"; exit 1; }

# ── Checks ────────────────────────────────────────────────────────────────────
[[ "$EUID" -ne 0 ]] && error "Please run as root: sudo ./install-service.sh"
[[ -f "$CONSOLE" ]] || error "bin/console not found. Run this from the photo-sorter project root."
command -v php >/dev/null || error "php not found in PATH."
command -v systemctl >/dev/null || error "systemctl not found. This script requires systemd."

# ── Arguments or interactive prompt ──────────────────────────────────────────
if [[ $# -ge 2 ]]; then
    SOURCE_DIR="$1"
    OUTPUT_DIR="$2"
else
    echo ""
    echo "📷  Photo Sorter — Service Installer"
    echo "────────────────────────────────────"
    echo ""
    read -rp "Source directory (photos to sort): " SOURCE_DIR
    read -rp "Output directory (where sorted folders go): " OUTPUT_DIR
fi

# Expand ~ if used
SOURCE_DIR="${SOURCE_DIR/#\~/$HOME}"
OUTPUT_DIR="${OUTPUT_DIR/#\~/$HOME}"

# Validate
[[ -d "$SOURCE_DIR" ]] || error "Source directory does not exist: $SOURCE_DIR"
[[ -d "$OUTPUT_DIR" ]] || {
    warn "Output directory does not exist, creating: $OUTPUT_DIR"
    mkdir -p "$OUTPUT_DIR"
}

SOURCE_DIR="$(realpath "$SOURCE_DIR")"
OUTPUT_DIR="$(realpath "$OUTPUT_DIR")"

# ── Read port from .env or use default ───────────────────────────────────────
PORT=8765
ENV_FILE="${SCRIPT_DIR}/.env.local"
[[ -f "$ENV_FILE" ]] || ENV_FILE="${SCRIPT_DIR}/.env"
if [[ -f "$ENV_FILE" ]]; then
    PORT_LINE="$(grep -E '^SERVER_PORT=' "$ENV_FILE" | tail -1 || true)"
    [[ -n "$PORT_LINE" ]] && PORT="${PORT_LINE#SERVER_PORT=}"
fi

# ── Determine running user ────────────────────────────────────────────────────
# Use the owner of the project directory so the service doesn't run as root
RUN_USER="$(stat -c '%U' "$SCRIPT_DIR")"
RUN_GROUP="$(stat -c '%G' "$SCRIPT_DIR")"

# ── Write systemd unit ────────────────────────────────────────────────────────
UNIT_FILE="/etc/systemd/system/${SERVICE_NAME}.service"

info "Writing systemd unit to $UNIT_FILE"

cat > "$UNIT_FILE" << EOF
[Unit]
Description=Photo Sorter Web UI
After=network.target

[Service]
Type=simple
User=${RUN_USER}
Group=${RUN_GROUP}
WorkingDirectory=${SCRIPT_DIR}
ExecStart=${PHP_BIN} ${CONSOLE} app:serve ${SOURCE_DIR} --output=${OUTPUT_DIR}
Restart=on-failure
RestartSec=5
StandardOutput=journal
StandardError=journal

[Install]
WantedBy=multi-user.target
EOF

# ── Enable and start ──────────────────────────────────────────────────────────
info "Reloading systemd daemon"
systemctl daemon-reload

info "Enabling ${SERVICE_NAME} to start on boot"
systemctl enable "$SERVICE_NAME"

info "Starting ${SERVICE_NAME}"
systemctl restart "$SERVICE_NAME"

# ── Summary ───────────────────────────────────────────────────────────────────
echo ""
echo -e "${GREEN}✓ Photo Sorter installed as a systemd service${NC}"
echo ""
echo "  Source dir : $SOURCE_DIR"
echo "  Output dir : $OUTPUT_DIR"
echo "  Web UI     : http://$(hostname -I | awk '{print $1}'):${PORT}"
echo ""
echo "  Useful commands:"
echo "    sudo systemctl status  $SERVICE_NAME"
echo "    sudo systemctl stop    $SERVICE_NAME"
echo "    sudo systemctl restart $SERVICE_NAME"
echo "    sudo journalctl -u     $SERVICE_NAME -f"
echo ""