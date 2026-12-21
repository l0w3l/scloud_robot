#!/bin/bash
set -e

export HOME=/var/www
export NVM_DIR="$HOME/.nvm"
export COMPOSER_HOME="${COMPOSER_HOME:-/tmp/composer}"
export NPM_CONFIG_CACHE="${NPM_CONFIG_CACHE:-/tmp/npm-cache}"
mkdir -p "$COMPOSER_HOME" "$NPM_CONFIG_CACHE"

log() {
    echo "[$(date +'%Y-%m-%d %H:%M:%S')] $1"
}

rm -f /var/www/html/.setup_done

scripts_folder=/usr/local/bin/scripts

log "Starting setup..."

# Drop stale caches before Composer scripts boot the updated application.
rm -f /var/www/html/bootstrap/cache/routes-*.php /var/www/html/bootstrap/cache/config.php /var/www/html/bootstrap/cache/events.php

# Composer
if [ -f "composer.json" ]; then
    log "Installing composer dependencies..."
    bash "$scripts_folder"/setups/composer.sh
fi

# NPM / Build (only if package.json exists)
if [ -f "package.json" ]; then
    if [ "$APP_VITE_DEV" = "true" ]; then
        log "Dev mode detected, skipping heavy npm build (vite will handle it)"
    else
        log "Installing npm dependencies and building assets..."
        bash "$scripts_folder"/setups/npm.sh
    fi
fi

# Laravel specific
log "Running Laravel optimizations..."
cd /var/www/html
php artisan migrate --force
php artisan config:cache
php artisan route:cache
php artisan view:cache

log "Updating yt-dlp..."
php artisan ytdlp:update || log "WARNING: yt-dlp update failed; continuing with the current binary"

touch /var/www/html/.setup_done
log "Setup completed successfully."
