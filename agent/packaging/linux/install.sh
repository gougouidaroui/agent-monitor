#!/usr/bin/env bash
# Install or upgrade lanmon-agent as a systemd service on a target Linux host.
# Must be run on the target machine as root:
#   sudo ./install.sh --server-url https://monitor.lan:8443 --token enr_... --ca-file ca.crt
set -euo pipefail

SERVER_URL=""
TOKEN=""
CA_FILE=""
WHEEL=""
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"

while [ $# -gt 0 ]; do
  case "$1" in
    --server-url) SERVER_URL="$2"; shift 2 ;;
    --token)      TOKEN="$2"; shift 2 ;;
    --ca-file)    CA_FILE="$2"; shift 2 ;;
    --wheel)      WHEEL="$2"; shift 2 ;;
    -h|--help)
      echo "usage: $0 --server-url URL [--token ENR_TOKEN] [--ca-file PATH] [--wheel PATH]"
      exit 0 ;;
    *) echo "unknown option: $1" >&2; exit 2 ;;
  esac
done

[ "$(id -u)" -eq 0 ] || { echo "run as root (sudo)" >&2; exit 1; }

if [ -z "$WHEEL" ]; then
  AGENT_ROOT="$(cd "$SCRIPT_DIR/../.." && pwd)"
  SRC="$AGENT_ROOT"
else
  SRC="$WHEEL"
fi

if ! id -u lanmon >/dev/null 2>&1; then
  useradd --system --no-create-home --shell /usr/sbin/nologin lanmon
fi

install -d -m 0755 /opt/lanmon-agent
install -d -m 0750 -o root -g lanmon /etc/lanmon-agent
install -d -m 0700 -o lanmon -g lanmon /var/lib/lanmon-agent

if [ ! -d /opt/lanmon-agent/venv ]; then
  python3 -m venv /opt/lanmon-agent/venv
fi
/opt/lanmon-agent/venv/bin/pip install --upgrade --no-cache-dir "$SRC"

if [ -n "$CA_FILE" ]; then
  install -m 0644 -o root -g lanmon "$CA_FILE" /etc/lanmon-agent/ca.crt
fi

if [ ! -f /etc/lanmon-agent/agent.toml ]; then
  [ -n "$SERVER_URL" ] || { echo "--server-url is required on first install" >&2; exit 2; }
  CA_LINE=""
  [ -f /etc/lanmon-agent/ca.crt ] && CA_LINE='ca_file = "/etc/lanmon-agent/ca.crt"'
  cat > /etc/lanmon-agent/agent.toml <<EOF
server_url = "${SERVER_URL}"
enrollment_token = "${TOKEN}"
data_dir = "/var/lib/lanmon-agent"
sample_interval = 10
default_interval = 30
${CA_LINE}
request_cert = "auto"
log_level = "INFO"
EOF
  chown root:lanmon /etc/lanmon-agent/agent.toml
  chmod 0640 /etc/lanmon-agent/agent.toml
fi

if [ -n "$TOKEN" ] && [ ! -f /var/lib/lanmon-agent/identity.json ]; then
  su -s /bin/sh lanmon -c "/opt/lanmon-agent/venv/bin/lanmon-agent --config /etc/lanmon-agent/agent.toml enroll"
  # Remove one-time enrollment token from config once enrolled
  sed -i 's/^enrollment_token = .*/enrollment_token = ""/' /etc/lanmon-agent/agent.toml
fi

/opt/lanmon-agent/venv/bin/lanmon-agent --config /etc/lanmon-agent/agent.toml check-config || true

install -m 0644 "$SCRIPT_DIR/lanmon-agent.service" /etc/systemd/system/lanmon-agent.service
systemctl daemon-reload
systemctl enable --now lanmon-agent.service
systemctl status --no-pager lanmon-agent.service || true
