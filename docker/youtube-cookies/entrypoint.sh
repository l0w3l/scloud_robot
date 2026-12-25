#!/usr/bin/env bash
set -Eeuo pipefail

export HOME="${HOME:-/home/cookies}"
export XDG_CONFIG_HOME="${XDG_CONFIG_HOME:-$HOME/.config}"
export DISPLAY="${DISPLAY:-:99}"
VNC_PORT="${VNC_PORT:-6080}"
SCREEN_WIDTH="${SCREEN_WIDTH:-1280}"
SCREEN_HEIGHT="${SCREEN_HEIGHT:-800}"
COOKIES_DIR="$(dirname "${COOKIES_FILE:-/var/www/html/storage/app/cookies.txt}")"

mkdir -p "$HOME" "${PROFILE_DIR:-/profile}" "$COOKIES_DIR" 2>/dev/null || true

DISPLAY_NUMBER="${DISPLAY#:}"
rm -f "/tmp/.X${DISPLAY_NUMBER}-lock" "/tmp/.X11-unix/X${DISPLAY_NUMBER}" 2>/dev/null || true
mkdir -p /tmp/.X11-unix 2>/dev/null || true

pids=()

cleanup() {
    trap - TERM INT
    for pid in "${pids[@]:-}"; do
        kill -TERM "$pid" 2>/dev/null || true
    done
    wait 2>/dev/null || true
}

trap 'cleanup; exit 0' TERM INT

Xvfb "$DISPLAY" -screen 0 "${SCREEN_WIDTH}x${SCREEN_HEIGHT}x24" -nolisten tcp -ac >/tmp/xvfb.log 2>&1 &
pids+=("$!")
sleep 1

openbox >/tmp/openbox.log 2>&1 &
pids+=("$!")

x11vnc -display "$DISPLAY" -forever -shared -nopw -listen 127.0.0.1 -rfbport 5900 -quiet >/tmp/x11vnc.log 2>&1 &
pids+=("$!")

websockify --web=/usr/share/novnc/ "${VNC_PORT}" 127.0.0.1:5900 >/tmp/novnc.log 2>&1 &
pids+=("$!")

echo "[youtube-cookies] noVNC listening inside the container on port ${VNC_PORT} (publish/tunnel it from the host)"

node /app/refresh.mjs &
node_pid=$!
pids+=("$node_pid")

set +e
wait "$node_pid"
exit_code=$?
set -e

cleanup
exit "$exit_code"
