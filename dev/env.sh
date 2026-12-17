# Source this file before any dev command:  source dev/env.sh
# It sends every tool's cache, config and data into ./.local, so nothing gets written to $HOME or the system.

export PROJECT_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
L="$PROJECT_ROOT/.local"

# Catch-all for XDG-aware tools (psysh/tinker, uv, pip, podman, etc.)
export XDG_CACHE_HOME="$L/cache"
export XDG_CONFIG_HOME="$L/config"
export XDG_DATA_HOME="$L/data"
export XDG_STATE_HOME="$L/state"

# Python (uv): use the system interpreter read-only, never download Pythons or install tools globally
export UV_CACHE_DIR="$L/cache/uv"
export UV_PYTHON_INSTALL_DIR="$L/uv-python"
export UV_TOOL_DIR="$L/uv-tools"
export UV_TOOL_BIN_DIR="$L/bin"
export UV_PYTHON_PREFERENCE=only-system
export PIP_CACHE_DIR="$L/cache/pip"
export PIP_REQUIRE_VIRTUALENV=1
export PYTHONDONTWRITEBYTECODE=1

# PHP / Composer
export COMPOSER_HOME="$L/composer"
export COMPOSER_CACHE_DIR="$L/cache/composer"

# Node (for the optional React UI later)
export npm_config_cache="$L/cache/npm"
export npm_config_prefix="$L/npm-global"

# Podman: keep overlay storage outside $HOME/repo so rootless subuid layers don't break `du -sh ~` or `rm -rf`
PODMAN_ROOT="${LANMON_PODMAN_ROOT:-/var/tmp/lanmon-podman-${USER:-$(id -un)}}"
export CONTAINERS_STORAGE_CONF="$L/containers/storage.conf"
export CONTAINERS_CONF="$L/containers/containers.conf"
export CONTAINERS_REGISTRIES_CONF="$PROJECT_ROOT/dev/containers/registries.conf"
mkdir -p "$L/containers" "$PODMAN_ROOT/storage" "$PODMAN_ROOT/run" "$PODMAN_ROOT/tmp" "$PODMAN_ROOT/volumes" "$PODMAN_ROOT/static" \
         "$L/cache" "$L/config" "$L/data" "$L/state" "$L/bin"
chmod 700 "$PODMAN_ROOT/run"
cat > "$CONTAINERS_STORAGE_CONF" <<EOF
[storage]
driver = "overlay"
graphroot = "$PODMAN_ROOT/storage"
runroot = "$PODMAN_ROOT/run"
EOF
cat > "$CONTAINERS_CONF" <<EOF
[engine]
static_dir = "$PODMAN_ROOT/static"
volume_path = "$PODMAN_ROOT/volumes"
tmp_dir = "$PODMAN_ROOT/tmp"
EOF

export PATH="$PROJECT_ROOT/dev/bin:$L/bin:$PROJECT_ROOT/server/vendor/bin:$PATH"
unset L PODMAN_ROOT
