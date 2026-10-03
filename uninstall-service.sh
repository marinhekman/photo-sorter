#!/usr/bin/env bash
# uninstall-service.sh — removes the photo-sorter systemd service
# Usage: sudo ./uninstall-service.sh

set -euo pipefail

SERVICE_NAME="photo-sorter"
UNIT_FILE="/etc/systemd/system/${SERVICE_NAME}.service"

# ── Colours ───────────────────────────────────────────────────────────────────
RED='\033[0;31m'; GREEN='\033[0;32m'; YELLOW='\033[1;33m'; NC='\033[0m'
info()  { echo -e "${GREEN}[info]${NC}  $*"; }
warn()  { echo -e "${YELLOW}[warn]${NC}  $*"; }
error() { echo -e "${RED}[error]${NC} $*"; exit 1; }

# ── Checks ────────────────────────────────────────────────────────────────────
[[ "$EUID" -ne 0 ]] && error "Please run as root: sudo ./uninstall-service.sh"
command -v systemctl >/dev/null || error "systemctl not found. This script requires systemd."

[[ -f "$UNIT_FILE" ]] || {
    warn "Service unit not found at $UNIT_FILE — already uninstalled?"
    exit 0
}

# ── Stop and disable ──────────────────────────────────────────────────────────
if systemctl is-active --quiet "$SERVICE_NAME"; then
    info "Stopping ${SERVICE_NAME}"
    systemctl stop "$SERVICE_NAME"
fi

if systemctl is-enabled --quiet "$SERVICE_NAME" 2>/dev/null; then
    info "Disabling ${SERVICE_NAME}"
    systemctl disable "$SERVICE_NAME"
fi

# ── Remove unit file ──────────────────────────────────────────────────────────
info "Removing $UNIT_FILE"
rm -f "$UNIT_FILE"

info "Reloading systemd daemon"
systemctl daemon-reload
systemctl reset-failed 2>/dev/null || true

# ── Summary ───────────────────────────────────────────────────────────────────
echo ""
echo -e "${GREEN}✓ Photo Sorter service uninstalled${NC}"
echo ""
echo "  The project files have not been removed."
echo "  To run manually: php bin/console app:serve <source> --output <output>"
echo ""