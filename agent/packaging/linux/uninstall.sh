#!/usr/bin/env bash
# Remove lanmon-agent systemd service from a Linux host. Pass --purge to also delete config and state.
set -euo pipefail

PURGE=0
[ "${1:-}" = "--purge" ] && PURGE=1

[ "$(id -u)" -eq 0 ] || { echo "run as root (sudo)" >&2; exit 1; }

if systemctl list-unit-files lanmon-agent.service >/dev/null 2>&1; then
  systemctl disable --now lanmon-agent.service || true
fi
rm -f /etc/systemd/system/lanmon-agent.service
systemctl daemon-reload || true
rm -rf /opt/lanmon-agent

if [ "$PURGE" -eq 1 ]; then
  rm -rf /etc/lanmon-agent /var/lib/lanmon-agent
  if id -u lanmon >/dev/null 2>&1; then
    userdel lanmon || true
  fi
fi

echo "lanmon-agent removed (purge=$PURGE)"
