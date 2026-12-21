#!/bin/bash
set -e

scripts_folder=/usr/local/bin/scripts
bash "$scripts_folder"/wait_setup.sh

cd /var/www/html
echo "[$(date +'%Y-%m-%d %H:%M:%S')] Starting Laravel Queue Worker..."
exec php artisan queue:work --queue="${WORKER_QUEUES:-default}" --sleep=0 --verbose --tries=3 --timeout=960 --memory=256 --max-jobs=100 --max-time=3600
