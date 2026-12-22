#!/usr/bin/env bash
# WayBack14 native Linux web server launcher.
#
# Must be started as root so Apache can bind the configured HTTP port (80) and
# the local HTTPS port (443). Apache's worker/PHP processes drop to the desktop
# user (the invoking sudo user, or the owner of this folder) so the SQLite
# database, sessions, asset cache and logs remain writable by WayBack.exe.
#
# Usage:
#   sudo ./wayback-server.sh run       foreground (default; Ctrl-C stops it)
#   sudo ./wayback-server.sh start     background daemon
#   sudo ./wayback-server.sh stop
#   sudo ./wayback-server.sh status
#   sudo ./wayback-server.sh restart

set -u

ROOT="$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")" && pwd -P)"
SERVER="$ROOT/dist/server-linux"
DATA="$ROOT/dist/data"
LINUX="$DATA/linux"
RUNDIR="$LINUX/run"
HTTPD="$SERVER/bin/httpd"
PHP="$SERVER/bin/php"
CTL="$SERVER/tools/wayback-ctl.php"
CONF="$LINUX/httpd.conf"
PIDFILE="$RUNDIR/httpd.pid"

die() {
    echo "wayback-server: $*" >&2
    exit 1
}

if [ "$(id -u)" -ne 0 ]; then
    die "this script must be run as root: sudo $0 ${1:-run}"
fi

[ -x "$HTTPD" ] || die "missing native Apache binary: $HTTPD"
[ -x "$PHP" ] || die "missing bundled PHP binary: $PHP"
[ -f "$CTL" ] || die "missing helper: $CTL"

# The user Apache drops workers to. Never run PHP workers as root: that would
# leave root-owned files in dist/data that the game/launcher cannot update.
REAL_USER="${SUDO_USER:-}"
if [ -z "$REAL_USER" ] || [ "$REAL_USER" = "root" ]; then
    REAL_USER="$(stat -c '%U' "$ROOT" 2>/dev/null || true)"
fi
if [ -z "$REAL_USER" ] || [ "$REAL_USER" = "root" ]; then
    die "cannot determine the desktop user; run this via 'sudo ./wayback-server.sh' as your normal user"
fi
REAL_GROUP="$(id -gn "$REAL_USER" 2>/dev/null)" || die "unknown user: $REAL_USER"
REAL_UID="$(id -u "$REAL_USER" 2>/dev/null)" || die "unknown user: $REAL_USER"
REAL_GID="$(id -g "$REAL_USER" 2>/dev/null)" || die "unknown user: $REAL_USER"
REAL_HOME="$(getent passwd "$REAL_USER" 2>/dev/null | cut -d: -f6)"
[ -n "$REAL_HOME" ] || REAL_HOME="/tmp"

run_as_user() {
    if command -v setpriv >/dev/null 2>&1; then
        setpriv --reuid="$REAL_UID" --regid="$REAL_GID" --init-groups \
            env HOME="$REAL_HOME" USER="$REAL_USER" LOGNAME="$REAL_USER" "$@"
    else
        su -s /bin/sh "$REAL_USER" -c "$(printf '%q ' "$@")"
    fi
}

prepare_dirs() {
    mkdir -p "$LINUX" "$RUNDIR" "$DATA/sessions" "$DATA/tmp" "$DATA/ssl" \
        "$DATA/mapcache" "$DATA/asset" "$DATA/asset-miss" "$ROOT/dist/avatars"
    local p
    for p in "$LINUX" "$RUNDIR" "$DATA/sessions" "$DATA/tmp" "$DATA/ssl" \
             "$DATA/mapcache" "$DATA/asset" "$DATA/asset-miss" "$ROOT/dist/avatars"; do
        [ -e "$p" ] && chown "$REAL_USER:$REAL_GROUP" "$p"
    done
    touch "$DATA/apache-error.log" "$DATA/apache-access.log" \
          "$DATA/php-error.log" "$DATA/https.log"
    chown "$REAL_USER:$REAL_GROUP" \
          "$DATA/apache-error.log" "$DATA/apache-access.log" \
          "$DATA/php-error.log" "$DATA/https.log"
}

render_config() {
    prepare_dirs
    if ! run_as_user env \
        LD_LIBRARY_PATH="$SERVER/lib" \
        PHP_INI_SCAN_DIR="$SERVER/conf/no-scan" \
        WB14_WINE_PREFIX="$ROOT/proton-data/pfx" \
        "$PHP" -n "$CTL" render "--user=$REAL_USER" "--group=$REAL_GROUP"; then
        die "could not generate Linux Apache/PHP configuration"
    fi
}

server_env() {
    env \
        LD_LIBRARY_PATH="$SERVER/lib" \
        PHP_INI_SCAN_DIR="$SERVER/conf/no-scan" \
        WB14_WINE_PREFIX="$ROOT/proton-data/pfx" \
        "$@"
}

config_test() {
    local out
    if ! out="$(server_env "$HTTPD" -d "$SERVER" -f "$CONF" -t 2>&1)"; then
        echo "$out" >&2
        die "Apache configuration test failed"
    fi
}

server_ping() {
    server_env "$PHP" -n "$CTL" ping >/dev/null 2>&1
}

server_port() {
    server_env "$PHP" -n "$CTL" port 2>/dev/null
}

process_alive() {
    local pid="$1"
    [ -n "$pid" ] && kill -0 "$pid" 2>/dev/null
}

read_pid() {
    if [ -f "$PIDFILE" ]; then
        tr -d '[:space:]' < "$PIDFILE" 2>/dev/null || true
    fi
}

show_log_tail() {
    echo "--- last lines of $DATA/apache-error.log ---" >&2
    tail -n 30 "$DATA/apache-error.log" 2>/dev/null >&2 || true
}

do_start() {
    local pid
    pid="$(read_pid)"
    if process_alive "$pid"; then
        echo "WayBack web server is already running (pid $pid)."
        return 0
    fi
    if [ -f "$PIDFILE" ]; then
        rm -f "$PIDFILE"
    fi

    render_config
    config_test

    if ! server_env "$HTTPD" -d "$SERVER" -f "$CONF" -k start; then
        show_log_tail
        die "Apache failed to start"
    fi

    local i
    for i in $(seq 1 75); do
        if server_ping; then
            echo "WayBack web server started on port $(server_port) (pid $(read_pid))."
            echo "HTTP:  http://$(server_env "$PHP" -n "$CTL" host 2>/dev/null)"
            echo "HTTPS: https://127.0.0.1:443 (if port 443 was free)"
            return 0
        fi
        sleep 0.2
    done

    show_log_tail
    die "Apache did not answer its health check on port $(server_port)"
}

do_stop() {
    local pid
    pid="$(read_pid)"
    if ! process_alive "$pid"; then
        if [ -f "$PIDFILE" ]; then
            rm -f "$PIDFILE"
            echo "WayBack web server was not running (removed stale pid file)."
        else
            echo "WayBack web server is not running."
        fi
        return 0
    fi

    kill -TERM "$pid" 2>/dev/null || true
    local i
    for i in $(seq 1 50); do
        if ! process_alive "$pid"; then
            rm -f "$PIDFILE"
            echo "WayBack web server stopped."
            return 0
        fi
        sleep 0.2
    done
    kill -KILL "$pid" 2>/dev/null || true
    rm -f "$PIDFILE"
    echo "WayBack web server killed (did not stop gracefully)."
}

do_status() {
    local pid
    pid="$(read_pid)"
    if process_alive "$pid"; then
        if server_ping; then
            echo "running (pid $pid, port $(server_port), workers: $REAL_USER)"
            return 0
        fi
        echo "process $pid is running but the health check failed" >&2
        return 1
    fi
    if server_ping; then
        echo "another server is answering on port $(server_port), but $PIDFILE has no live pid"
        return 1
    fi
    echo "not running"
    return 1
}

do_run() {
    render_config
    config_test
    local port
    port="$(server_port)"
    echo "Starting WayBack native Apache/PHP as root (workers: $REAL_USER) on port $port..."
    echo "HTTPS listener: 127.0.0.1:443"
    echo "Press Ctrl-C to stop."
    export LD_LIBRARY_PATH="$SERVER/lib"
    export PHP_INI_SCAN_DIR="$SERVER/conf/no-scan"
    export WB14_WINE_PREFIX="$ROOT/proton-data/pfx"
    exec "$HTTPD" -d "$SERVER" -f "$CONF" -DFOREGROUND
}

case "${1:-run}" in
    run|foreground)
        do_run
        ;;
    start)
        do_start
        ;;
    stop)
        do_stop
        ;;
    restart)
        do_stop
        do_start
        ;;
    status)
        do_status
        ;;
    *)
        echo "usage: sudo $0 {run|start|stop|restart|status}" >&2
        exit 2
        ;;
esac
