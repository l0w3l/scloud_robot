#!/bin/bash
set -e

echo "[$(date +'%Y-%m-%d %H:%M:%S')] Waiting for setup to complete..."

waited=0
while [ ! -f /var/www/html/.setup_done ]; do
  if [ "$waited" -ge "${SETUP_WAIT_TIMEOUT:-600}" ]; then
    echo "[$(date +'%Y-%m-%d %H:%M:%S')] Setup did not complete within ${SETUP_WAIT_TIMEOUT:-600}s" >&2
    exit 1
  fi
  sleep 2
  waited=$((waited + 2))
done

echo "[$(date +'%Y-%m-%d %H:%M:%S')] Setup finished! Proceeding..."
