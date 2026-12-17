# LanMon — Centralized LAN Supervision Platform

LanMon is a push-based LAN monitoring platform with cross-platform Python agents (Linux & Windows), a Laravel + MySQL backend, a React console, sustained-window alerting, and a built-in Private CA for mutual TLS (mTLS).

All development tooling, caches, container storage, and build artifacts stay strictly inside `./.local/` (never polluting `$HOME` or system directories).

---

## Repository layout

```
.
├── agent/                  # Python supervision agent (SQLite outbox, psutil, PKI, OS packaging)
│   ├── src/lanmon_agent/   # Agent source
│   ├── tests/              # pytest suite
│   └── packaging/
│       ├── linux/          # systemd unit, install.sh, uninstall.sh
│       └── windows/        # install.ps1, uninstall.ps1
├── server/                 # Laravel 13 backend + React console (Vite)
│   ├── app/                # Controllers, Models, Services (Checkin, Alerts, PrivateCa), Jobs, CLI
│   ├── resources/js/       # React UI (Fleet, Alerts, Enrollment)
│   └── tests/              # PHPUnit feature tests (runs against MySQL lanmon_test)
└── dev/                    # Project-local dev environment & helpers
    ├── env.sh              # Redirects uv, pip, Composer, npm, XDG, and Podman into ./.local/
    ├── bin/db              # Project-local MySQL 8.4 container (Podman, port 33061)
    ├── bin/tls-proxy       # Project-local nginx HTTPS/mTLS reverse proxy (port 18443)
    └── bin/package-agent   # Builds wheel + Linux/Windows installer bundle into ./.local/dist/
```

---

## 1. What to download on a new PC

### Server / development machine
Install these system runtimes (project dependencies themselves are installed locally inside the repo):

| Tool | Minimum version | Notes |
|---|---|---|
| **Git** | any recent | Clone the repository |
| **PHP** | 8.3+ | Required extensions: `pdo_mysql`, `openssl`, `mbstring`, `curl`, `zip`, `xml`, `ctype`, `fileinfo` |
| **Composer** | 2.x | Installs PHP packages into `server/vendor/` |
| **Node.js & npm** | Node 20+ | Installs React/Vite packages into `server/node_modules/` |
| **Python 3** | 3.11+ | With `venv` and `sqlite3` (standard library) |
| **uv** *(recommended for dev)* | 0.5+ | Manages `agent/.venv` cleanly; plain `python3 -m venv` + `pip` also works |
| **Podman** *(or MySQL 8.4)* | Podman 4+ | `dev/bin/db` runs rootless `mysql:8.4` inside `./.local/` (or point `server/.env` at an existing MySQL 8.4 server) |
| **Nginx** *(for HTTPS/mTLS)* | 1.24+ | Terminates TLS and forwards client certificates (`dev/bin/tls-proxy` in dev) |

### Target LAN machines (running only the agent)
- **Linux:** `python3` (3.11+) with `python3-venv` (on Debian/Ubuntu: `sudo apt install python3-venv`), and `systemd`.
- **Windows:** Python 3.11+ from [python.org](https://www.python.org/downloads/windows/) — **install for all users** and check **"Add python.exe to PATH"**. `pywin32`, `psutil`, `requests`, and `cryptography` are installed automatically inside the agent's isolated venv.

---

## 2. Setting up on a new PC (development)

Always source `dev/env.sh` first in your terminal so `uv`, `pip`, `Composer`, `npm`, and `Podman` keep all caches and data inside `./.local/`:

```bash
git clone <repo-url> monitor-agent
cd monitor-agent
source dev/env.sh
```

### Step 1: Start MySQL
```bash
dev/bin/db start
```
This pulls `mysql:8.4` into `/var/tmp/lanmon-podman-$USER/` (keeping rootless Podman overlay layers out of `$HOME` and the repo), stores database files owned by your user in `./.local/mysql-data/`, exposes MySQL on `127.0.0.1:33061`, and initializes both `lanmon` and `lanmon_test` (`user=lanmon`, `password=lanmon`).

Useful DB commands: `dev/bin/db status`, `dev/bin/db logs`, `dev/bin/db shell`, `dev/bin/db stop`, `dev/bin/db destroy`.

### Step 2: Set up the Laravel backend & React UI
```bash
cd server
composer install
cp .env.example .env
php artisan key:generate
php artisan migrate
npm install
npm run build
```

> **Note:** `npm run build` downloads and self-hosts the **IBM Plex Sans** and **IBM Plex Mono** fonts into `server/public/build/assets/`, so the console works on an offline LAN with zero external font requests.

### Step 3: Set up the Python agent (local dev)
```bash
cd ../agent
uv sync
```

---

## 3. Running the platform locally

### Plain HTTP (quickest local dev)
Open three terminals (each with `source dev/env.sh`):

1. **Web server & API:**
   ```bash
   cd server && php artisan serve --host=127.0.0.1 --port=8000
   ```
   Open the React console at `http://127.0.0.1:8000`.
2. **Scheduler** (offline detection, alert evaluation, hourly rollups, pruning):
   ```bash
   cd server && php artisan schedule:work
   ```
3. **Queue worker** (async alert evaluation after check-ins):
   ```bash
   cd server && php artisan queue:work
   ```

To connect a local test agent:
```bash
# 1. Issue an enrollment token (or use the Enrollment tab in the web UI)
TOKEN=$(cd server && php artisan lanmon:enrollment-token --label=dev --uses=1 | head -n1)

# 2. Configure agent
cp agent/agent.example.toml agent/agent.toml
# Edit agent/agent.toml: set server_url = "http://127.0.0.1:8000" and enrollment_token = "<TOKEN>"

# 3. Enroll and run
cd agent
uv run python -m lanmon_agent -c agent.toml enroll
uv run python -m lanmon_agent -c agent.toml run
```

### HTTPS + Private CA + mTLS (recommended for LAN / production)
1. **Initialize the Private CA** (stored in `server/storage/app/private/ca/`, gitignored):
   ```bash
   cd server
   php artisan lanmon:ca init --san=DNS:localhost --san=IP:127.0.0.1 --san=DNS:monitor.lan --san=IP:192.168.1.10
   ```
2. **Enable mTLS** in `server/.env`:
   ```env
   LANMON_MTLS_MODE=required
   LANMON_TRUSTED_PROXIES=127.0.0.1,::1
   ```
   (`off` = bearer token only, `optional` = verify client cert if present, `required` = reject check-ins without a valid unrevoked client cert.)
3. **Start the backend and TLS proxy:**
   ```bash
   # Terminal 1: Laravel upstream on port 18080
   cd server && php artisan serve --host=127.0.0.1 --port=18080

   # Terminal 2: Project-local nginx proxy on https://127.0.0.1:18443
   dev/bin/tls-proxy start
   ```
4. **Point the agent at HTTPS with `ca.crt`:**
   Copy `server/storage/app/private/ca/ca.crt` to the agent machine, set `server_url = "https://127.0.0.1:18443"` and `ca_file = "ca.crt"` in `agent.toml`. When enrolling, the agent generates an ECDSA P-256 private key locally (the key never leaves the host), submits a CSR, saves the signed `client.crt`, and automatically renews it when `< 30` days remain.

---

## 4. Deploying the agent to LAN hosts

Build a self-contained distribution folder inside `./.local/dist/` (contains the `.whl`, `ca.crt`, and Linux/Windows installers):

```bash
source dev/env.sh
dev/bin/package-agent
```

Copy `./.local/dist/` to the target machine and issue a token from the **Enrollment** tab (or `php artisan lanmon:enrollment-token`).

### Linux (`systemd`)
```bash
sudo ./linux/install.sh \
  --wheel ./lanmon_agent-0.1.0-py3-none-any.whl \
  --server-url https://monitor.lan:8443 \
  --token enr_... \
  --ca-file ./ca.crt
```
- **Install paths:** `/opt/lanmon-agent/venv`, `/etc/lanmon-agent/agent.toml`, `/var/lib/lanmon-agent/` (SQLite DB, `identity.json`, `certs/`, `logs/`).
- **Check status & logs:**
  ```bash
  systemctl status lanmon-agent
  journalctl -u lanmon-agent -f
  ```
- **Uninstall:** `sudo ./linux/uninstall.sh` (add `--purge` to also remove `/etc/lanmon-agent`, `/var/lib/lanmon-agent`, and the `lanmon` user).

### Windows (native Windows Service)
Open **PowerShell as Administrator** inside the copied bundle folder:
```powershell
powershell -ExecutionPolicy Bypass -File .\windows\install.ps1 `
  -Wheel .\lanmon_agent-0.1.0-py3-none-any.whl `
  -ServerUrl "https://monitor.lan:8443" `
  -Token "enr_..." `
  -CaFile .\ca.crt
```
- **Install paths:** `C:\Program Files\LanMonAgent\venv`, `C:\ProgramData\LanMonAgent\` (`agent.toml`, `ca.crt`, `data\agent.db`, `data\identity.json`, `data\certs\`, `data\logs\agent.log`).
- **Check status & logs:** `Get-Service LanMonAgent`, Windows Event Viewer (Application log), or `C:\ProgramData\LanMonAgent\data\logs\agent.log`.
- **Uninstall:** `powershell -ExecutionPolicy Bypass -File .\windows\uninstall.ps1` (add `-Purge` to also delete `C:\ProgramData\LanMonAgent`).

---

## 5. Every detail to watch out for

### General & Server
- **UI authentication:** Set `LANMON_UI_TOKEN` in `server/.env` (or put the console behind reverse-proxy auth) before exposing `/api/ui/*` on a shared LAN. When unset, `/api/ui/*` stays open for local development.
- **Scheduler + Queue worker must run in production:**
  - Add `* * * * * cd /path/to/server && php artisan schedule:run >> /dev/null 2>&1` to cron (handles `lanmon:mark-offline`, `lanmon:evaluate-alerts`, `lanmon:expire-commands`, `lanmon:rollup`, `lanmon:prune`).
  - Run `php artisan queue:work` under `systemd`/Supervisor so check-ins stay fast and alerts evaluate asynchronously.
- **Trusted proxy spoofing:** `AuthenticateAgent` only trusts `X-Client-Cert` / `X-Client-Verify` headers from IPs listed in `LANMON_TRUSTED_PROXIES`. Never expose the PHP upstream port directly to the LAN—only expose the TLS reverse proxy (Nginx/Caddy).
- **Private CA key hygiene & SANs:**
  - Back up `server/storage/app/private/ca/ca.key` securely and never commit it.
  - If the server's LAN IP or hostname changes, reissue the server cert with `php artisan lanmon:ca server-cert --san=DNS:newname --san=IP:10.0.0.5` and reload Nginx.
- **Firewalls & IDS beaconing alerts:** Periodic HTTPS check-ins from every workstation to one server look like C2 beaconing to IDS/EDR tools. Use one fixed hostname/port, keep the recognizable `User-Agent: lanmon-agent/<version>`, and allowlist the server destination and agent service with your network/security team before rollout.
- **Time synchronization (NTP):** Keep NTP enabled on the server and all agents. Large clock skew (> 60s) is logged as a warning and can cause TLS cert validity failures or skewed sustained-alert windows.
- **MySQL history growth:** Adjust `LANMON_RAW_RETENTION_DAYS` (default `7`) and `LANMON_HOURLY_RETENTION_DAYS` (default `365`) in `server/.env` to match your disk budget and fleet size.

### Linux gotchas
- **`systemd` `/proc` visibility:** `lanmon-agent.service` intentionally omits `ProtectProc=invisible` and `PrivatePIDs=yes` so the `list_processes` diagnostic can inspect all host processes. Do not add those directives unless you don't need process listings.
- **Permissions on `/etc/lanmon-agent`:** The service runs as unprivileged user `lanmon`. Ensure `agent.toml` stays `root:lanmon` (`0640`), `ca.crt` is readable (`0644`), and `/var/lib/lanmon-agent` is owned by `lanmon:lanmon` (`0700`).
- **One-time enrollment token cleanup:** `install.sh` automatically strips `enrollment_token` from `agent.toml` after `enroll` succeeds. If you enroll manually, clear it yourself.
- **`list_services` requires `systemd`:** On Alpine/OpenRC/SysV hosts without `systemctl`, `list_services` will report an error (all other metrics and commands work normally).
- **SELinux / AppArmor:** On Fedora/RHEL with SELinux enforcing, Nginx may need `setsebool -P httpd_can_network_connect 1` to proxy to Laravel, and `/opt/lanmon-agent` may need appropriate bin contexts.
- **Rootless Podman (dev host):** `dev/bin/db` uses rootless Podman, which requires `/etc/subuid` and `/etc/subgid` entries for your user on Linux.

### Windows gotchas
- **Install Python for All Users:** **Critical.** If Python is installed only in your personal `%LOCALAPPDATA%\Programs\Python`, the `LanMonAgent` Windows Service (running as `LocalSystem`) may fail to start because it cannot access or execute user-profile paths reliably. Always install Python 3.11+ system-wide (`C:\Program Files\Python3xx\`).
- **Administrator & Execution Policy:** Always run `install.ps1` / `uninstall.ps1` from an **elevated** PowerShell window with `-ExecutionPolicy Bypass`.
- **`pywin32` Error 1053 on service start:** On some Windows builds, `pythonservice.exe` inside a virtualenv cannot locate `pywintypes3xx.dll` / `pythoncom3xx.dll` when launched by SCM. If `Start-Service LanMonAgent` fails with Error 1053, run inside the venv:
  ```powershell
  & "C:\Program Files\LanMonAgent\venv\Scripts\python.exe" "C:\Program Files\LanMonAgent\venv\Scripts\pywin32_postinstall.py" -install
  ```
  (or copy the two DLLs from `venv\Lib\site-packages\pywin32_system32\` into `venv\Scripts\`).
- **Offline install on air-gapped Windows PCs:** `install.ps1` runs `pip install`, which downloads `psutil`, `requests`, `cryptography`, and `pywin32` from PyPI unless you pre-download wheels (`pip download`) into a local wheelhouse folder and pass `--no-index --find-links`.
- **Windows Defender / EDR:** Allow outbound TCP to your server port and consider excluding `C:\Program Files\LanMonAgent\venv` if EDR flags Python service binaries.
- **Data directory ACLs:** `install.ps1` locks `C:\ProgramData\LanMonAgent` to `SYSTEM` and `Administrators` using `icacls` so local standard users cannot read `identity.json` or `client.key`.

---

## 6. CLI cheat sheet & running tests

### Run all tests
```bash
source dev/env.sh

# Python agent tests (offline, SQLite + PKI + check-in + commands)
cd agent && uv run --offline pytest

# Laravel backend tests (requires dev/bin/db running; uses lanmon_test DB)
cd ../server && php artisan test
```

### Useful Artisan commands (`cd server`)
```bash
php artisan lanmon:ca init                           # Initialize Private CA + server cert
php artisan lanmon:ca status                         # Show CA/server cert expiry & agent cert counts
php artisan lanmon:enrollment-token --label=lab --uses=5
php artisan lanmon:agent list                        # List enrolled hosts
php artisan lanmon:agent command <host> list_processes --wait=20
php artisan lanmon:agent revoke <host>               # Revoke host + its certificates
php artisan lanmon:alert add --name="High CPU" --metric=cpu --op=">" --threshold=90 --recover=80 --for=120 --cooldown=300 --severity=critical
php artisan lanmon:alert list                        # List firing alerts
php artisan lanmon:alert ack <alert_id>
```

### Useful Agent commands
```bash
lanmon-agent -c agent.toml check-config              # Validate config, TLS files, and write permissions
lanmon-agent -c agent.toml sample                    # Print one live metric sample as JSON
lanmon-agent -c agent.toml status                    # Show agent_id, cert expiry, and SQLite outbox count
```
