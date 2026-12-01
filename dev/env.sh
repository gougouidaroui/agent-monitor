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

# Podman: project-local image/container storage and runtime dirs
export CONTAINERS_STORAGE_CONF="$L/containers/storage.conf"
export CONTAINERS_CONF="$L/containers/containers.conf"
export CONTAINERS_REGISTRIES_CONF="$PROJECT_ROOT/dev/containers/registries.conf"
mkdir -p "$L/containers/storage" "$L/containers/run" "$L/containers/tmp" "$L/containers/volumes" "$L/containers/static" \
         "$L/cache" "$L/config" "$L/data" "$L/state" "$L/bin"
chmod 700 "$L/containers/run"
if [ ! -f "$CONTAINERS_STORAGE_CONF" ]; then
  cat > "$CONTAINERS_STORAGE_CONF" <<EOF
[storage]
driver = "overlay"
graphroot = "$L/containers/storage"
runroot = "$L/containers/run"
EOF
fi
if [ ! -f "$CONTAINERS_CONF" ]; then
  cat > "$CONTAINERS_CONF" <<EOF
[engine]
static_dir = "$L/containers/static"
volume_path = "$L/containers/volumes"
tmp_dir = "$L/containers/tmp"
EOF
fi

export PATH="$PROJECT_ROOT/dev/bin:$L/bin:$PROJECT_ROOT/server/vendor/bin:$PATH"
unset L
