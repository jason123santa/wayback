#!/usr/bin/env bash
# Launch WayBack.exe under Proton against the already-running native Linux
# web server. This does not start or stop the web server itself.
#
# Start the server first in another terminal:
#   sudo ./wayback-server.sh run

set -u

ROOT="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd -P)"
SERVER="$ROOT/dist/server-linux"
PHP="$SERVER/bin/php"
CTL="$SERVER/tools/wayback-ctl.php"
PROTON_DIR="${PROTON_DIR:-}"
PROTON="${PROTON_PATH:-}"

die() {
    echo "wayback-launcher: $*" >&2
    exit 1
}

if [ -z "$PROTON" ]; then
    [ -n "$PROTON_DIR" ] || die "Proton is not configured: set PROTON_PATH to the Proton executable or PROTON_DIR to the directory containing it"
    PROTON="${PROTON_DIR%/}/proton"
fi
[ -x "$PHP" ] || die "missing bundled PHP: $PHP"
[ -f "$CTL" ] || die "missing helper: $CTL"
[ -x "$PROTON" ] || die "Proton script not found: $PROTON (set PROTON_PATH or PROTON_DIR)"
[ -f "$ROOT/dist/WayBack.exe" ] || die "WayBack.exe not found in $ROOT/dist"

if ! LD_LIBRARY_PATH="$SERVER/lib" "$PHP" -n "$CTL" ping >/dev/null 2>&1; then
    PORT="$(LD_LIBRARY_PATH="$SERVER/lib" "$PHP" -n "$CTL" port 2>/dev/null || echo 80)"
    die "the WayBack web server is not answering on port $PORT.
Start it first in another terminal:
    sudo $ROOT/wayback-server.sh run"
fi

export STEAM_COMPAT_DATA_PATH="$ROOT/proton-data"
export STEAM_COMPAT_CLIENT_INSTALL_PATH="$ROOT"
export DISPLAY="${DISPLAY:-:0}"
export WB14_WINE_PREFIX="$ROOT/proton-data/pfx"

cd "$ROOT" || die "cannot enter $ROOT"
exec "$PROTON" run "$ROOT/dist/WayBack.exe" "$@"
