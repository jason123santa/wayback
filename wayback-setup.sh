#!/usr/bin/env bash
# WayBack14 native Linux one-time setup.
#
# Prepares folders, the local HTTPS certificate, Linux /etc/hosts entries and
# the Proton prefix's certificate trust. Safe to re-run.
#
# Usage:
#   ./wayback-setup.sh                 (uses sudo only for /etc/hosts if needed)
#   sudo ./wayback-setup.sh            (also works entirely as root; user files
#                                       are still written as the desktop user)
#   ./wayback-setup.sh --skip-hosts    (do not edit /etc/hosts)

set -u

ROOT="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd -P)"
SERVER="$ROOT/dist/server-linux"
DATA="$ROOT/dist/data"
LINUX="$DATA/linux"
RUNDIR="$LINUX/run"
PHP="$SERVER/bin/php"
CTL="$SERVER/tools/wayback-ctl.php"
PROTON_DIR="${PROTON_DIR:-}"
PREFIX="$ROOT/proton-data/pfx"
SKIP_HOSTS=0
[ "${1:-}" = "--skip-hosts" ] && SKIP_HOSTS=1

die() {
    echo "wayback-setup: $*" >&2
    exit 1
}

[ -x "$PHP" ] || die "missing bundled PHP: $PHP"
[ -f "$CTL" ] || die "missing helper: $CTL"
[ -f "$SERVER/tools/wayback-trust.exe" ] || die "missing Wine certificate helper"
[ -f "$SERVER/conf/httpd.conf.template" ] || die "missing Linux Apache template"
[ -n "$PROTON_DIR" ] || die "PROTON_DIR is not set (set it to the Proton directory containing files/bin/wine)"


# Work out which normal desktop user should own data files and run Wine.
if [ "$(id -u)" -eq 0 ]; then
    if [ -n "${SUDO_USER:-}" ] && [ "$SUDO_USER" != "root" ]; then
        REAL_USER="$SUDO_USER"
    else
        REAL_USER="$(stat -c '%U' "$ROOT" 2>/dev/null || true)"
    fi
    if [ -z "$REAL_USER" ] || [ "$REAL_USER" = "root" ]; then
        die "run this via 'sudo ./wayback-setup.sh' from your normal user account"
    fi
else
    REAL_USER="$(id -un)"
fi
REAL_GROUP="$(id -gn "$REAL_USER" 2>/dev/null)" || die "unknown user: $REAL_USER"
REAL_UID="$(id -u "$REAL_USER" 2>/dev/null)" || die "unknown user: $REAL_USER"
REAL_GID="$(id -g "$REAL_USER" 2>/dev/null)" || die "unknown user: $REAL_USER"
REAL_HOME="$(getent passwd "$REAL_USER" 2>/dev/null | cut -d: -f6)"
[ -n "$REAL_HOME" ] || REAL_HOME="/tmp"

as_user() {
    if [ "$(id -u)" -eq 0 ] && [ "$REAL_UID" -ne 0 ]; then
        if command -v setpriv >/dev/null 2>&1; then
            setpriv --reuid="$REAL_UID" --regid="$REAL_GID" --init-groups \
                env HOME="$REAL_HOME" USER="$REAL_USER" LOGNAME="$REAL_USER" "$@"
        else
            su -s /bin/sh "$REAL_USER" -c "$(printf '%q ' "$@")"
        fi
    else
        env HOME="$REAL_HOME" USER="$REAL_USER" LOGNAME="$REAL_USER" "$@"
    fi
}

php_helper() {
    as_user env \
        LD_LIBRARY_PATH="$SERVER/lib" \
        PHP_INI_SCAN_DIR="$SERVER/conf/no-scan" \
        WB14_WINE_PREFIX="$PREFIX" \
        "$PHP" -n "$CTL" "$@"
}

# ---------------------------------------------------------------------------
# 1. Folders, ownership and generated configs/certificate
# ---------------------------------------------------------------------------
mkdir -p "$LINUX" "$RUNDIR" "$DATA/sessions" "$DATA/tmp" "$DATA/ssl" \
    "$DATA/mapcache" "$DATA/asset" "$DATA/asset-miss" "$ROOT/dist/avatars"

if [ "$(id -u)" -eq 0 ]; then
    for p in "$LINUX" "$RUNDIR" "$DATA/sessions" "$DATA/tmp" "$DATA/ssl" \
             "$DATA/mapcache" "$DATA/asset" "$DATA/asset-miss" "$ROOT/dist/avatars"; do
        [ -e "$p" ] && chown "$REAL_USER:$REAL_GROUP" "$p"
    done
fi

# Render Linux configs and create the certificate if it is missing.
if ! php_helper render "--user=$REAL_USER" "--group=$REAL_GROUP"; then
    die "could not render Linux Apache/PHP configuration (check config.ini)"
fi

CERT="$DATA/ssl/wayback.crt"
[ -f "$CERT" ] || die "certificate was not created: $CERT"

# ---------------------------------------------------------------------------
# 2. Hosts entries
# ---------------------------------------------------------------------------
HOST_NAMES=()
while IFS= read -r line; do
    [ -n "$line" ] && HOST_NAMES+=("$line")
done < <(php_helper hosts-names 2>/dev/null)
[ "${#HOST_NAMES[@]}" -gt 0 ] || die "could not read host names from config.ini"

file_has_host() {
    local file="$1" name="$2"
    [ -f "$file" ] || return 1
    awk -v name="$name" '
        {
            sub(/#.*/, "")
            n = split($0, a, /[ \t]+/)
            for (i = 2; i <= n; i++) {
                if (a[i] != "" && tolower(a[i]) == tolower(name)) { found = 1 }
            }
        }
        END { exit(found ? 0 : 1) }
    ' "$file"
}

append_hosts() {
    local file="$1"; shift
    local names=("$@")
    {
        echo ""
        echo "# WayBack - added by wayback-setup.sh"
        local n
        for n in "${names[@]}"; do
            echo "127.0.0.1 $n"
        done
    } >> "$file"
}

add_hosts_to_system() {
    local missing=()
    local n
    for n in "${HOST_NAMES[@]}"; do
        file_has_host /etc/hosts "$n" || missing+=("$n")
    done
    if [ "${#missing[@]}" -eq 0 ]; then
        echo "Linux /etc/hosts already has all WayBack names."
        return 0
    fi
    echo "Adding to /etc/hosts: ${missing[*]}"
    if [ "$(id -u)" -eq 0 ]; then
        append_hosts /etc/hosts "${missing[@]}" || return 1
    else
        {
            echo ""
            echo "# WayBack - added by wayback-setup.sh"
            for n in "${missing[@]}"; do
                echo "127.0.0.1 $n"
            done
        } | sudo tee -a /etc/hosts >/dev/null
    fi
}

add_hosts_to_prefix() {
    local hosts="$PREFIX/drive_c/windows/system32/drivers/etc/hosts"
    [ -d "$PREFIX/drive_c/windows" ] || return 0
    local missing=()
    local n
    for n in "${HOST_NAMES[@]}"; do
        file_has_host "$hosts" "$n" || missing+=("$n")
    done
    if [ "${#missing[@]}" -eq 0 ]; then
        return 0
    fi
    if [ ! -f "$hosts" ]; then
        mkdir -p "$(dirname "$hosts")" 2>/dev/null || return 0
        if [ ! -f "$hosts" ]; then
            as_user sh -c "printf '' > \"\$1\"" sh "$hosts" 2>/dev/null || return 0
        fi
        [ "$(id -u)" -eq 0 ] && chown "$REAL_USER:$REAL_GROUP" "$hosts" 2>/dev/null || true
    fi
    echo "Adding to Proton prefix hosts: ${missing[*]}"
    if [ "$(id -u)" -eq 0 ] && [ "$REAL_UID" -ne 0 ]; then
        as_user sh -c '
            file="$1"; shift
            { echo ""; echo "# WayBack - added by wayback-setup.sh"; for n in "$@"; do echo "127.0.0.1 $n"; done; } >> "$file"
        ' sh "$hosts" "${missing[@]}"
    else
        append_hosts "$hosts" "${missing[@]}"
    fi
}

if [ "$SKIP_HOSTS" -eq 0 ]; then
    if ! add_hosts_to_system; then
        echo "wayback-setup: warning: could not update /etc/hosts (run with sudo?)" >&2
    fi
    add_hosts_to_prefix || true
else
    echo "Skipping /etc/hosts and prefix hosts (--skip-hosts)."
fi

# ---------------------------------------------------------------------------
# 3. Trust the local certificate inside the Proton prefix (Wine root store)
# ---------------------------------------------------------------------------
WINE="$PROTON_DIR/files/bin/wine"
WINESERVER="$PROTON_DIR/files/bin/wineserver"
if [ -d "$PREFIX/drive_c/windows" ] && [ -x "$WINE" ]; then
    # Wine's certutil does not implement addstore in this Proton build, so a
    # tiny .NET helper writes the same serialized certificate blob that
    # crypt32 uses for system Root certificates.
    WINE_CERT="Z:${CERT//\//\\}"
    echo "Trusting the WayBack certificate in $PREFIX ..."
    if ! as_user env WINEPREFIX="$PREFIX" WINEDEBUG=-all DISPLAY="${DISPLAY:-:0}" \
        "$WINE" "$SERVER/tools/wayback-trust.exe" "$WINE_CERT"; then
        echo "wayback-setup: warning: could not install the certificate into the Wine root store" >&2
    fi
    if [ -x "$WINESERVER" ]; then
        as_user env WINEPREFIX="$PREFIX" "$WINESERVER" -w >/dev/null 2>&1 || true
    fi
else
    echo "Skipping Wine certificate trust (Proton prefix or Wine not found)."
fi

echo
echo "Setup complete."
echo "Start the web server as root:   sudo $ROOT/wayback-server.sh run"
echo "Then launch WayBack.exe:        $ROOT/wayback-launcher.sh"
