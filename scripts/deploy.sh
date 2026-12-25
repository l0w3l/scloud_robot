#!/usr/bin/env bash
set -Eeuo pipefail

project_dir=${1:?Usage: deploy.sh /absolute/project/path commit-sha}
revision=${2:?Missing commit SHA}
[[ "$project_dir" = /* && "$project_dir" =~ ^[a-zA-Z0-9_./-]+$ ]]
[[ "$revision" =~ ^[a-f0-9]{40}$ ]]
cd "$project_dir"
exec 9>.deploy.lock
flock -n 9 || { echo 'Another deployment is running'; exit 1; }
[[ -f .env && -f docker/.env ]]
grep -q '^HOST_UID=' docker/.env && grep -q '^HOST_GID=' docker/.env || { echo 'Set HOST_UID and HOST_GID in docker/.env'; exit 1; }
[[ -z "$(git status --porcelain --untracked-files=no)" ]] || { echo 'Tracked files have local modifications'; exit 1; }
compose=(docker compose --env-file docker/.env -f docker/compose.yaml)
if [[ -f docker/compose.server.yaml ]]; then
    compose+=(-f docker/compose.server.yaml)
fi
git fetch --no-tags origin main
git cat-file -e "${revision}^{commit}"
git merge-base --is-ancestor "$revision" origin/main
previous=$(git rev-parse HEAD)
backup=""
echo "Deploying $revision (previous: $previous)"
trap 'echo "Deploy failed. Services may be stopped; inspect logs. Previous revision: ${previous}. DB backup: ${backup:-not created}" >&2' ERR
# Managed yt-dlp lives outside the app bind mount; create it as the deploy user.
mkdir -p docker/ytdlp
chmod 700 docker/ytdlp
# Save the database before stopping traffic; directory is ignored by Git.
mkdir -p storage/app/backups
backup="storage/app/backups/predeploy-$(date -u +%Y%m%dT%H%M%SZ).dump"
"${compose[@]}" exec -T postgres sh -c 'pg_dump -U "$POSTGRES_USER" -d "$POSTGRES_DB" -Fc' > "$backup"
[[ -s "$backup" ]]
# The bind-mounted deployment requires downtime. Drain jobs before switching code.
"${compose[@]}" stop nginx scheduler
"${compose[@]}" stop -t 1000 queue downloads
"${compose[@]}" stop fpm
git checkout --detach "$revision"
"${compose[@]}" config --quiet
"${compose[@]}" build
"${compose[@]}" up -d postgres redis ytdlp-pot
"${compose[@]}" exec -T postgres sh -c 'for attempt in $(seq 1 60); do pg_isready -U "$POSTGRES_USER" -d "$POSTGRES_DB" >/dev/null 2>&1 && exit 0; sleep 2; done; exit 1'
"${compose[@]}" run --rm setup
"${compose[@]}" up -d --force-recreate fpm nginx queue downloads scheduler ytdlp-pot youtube-cookies
# Probe Laravel locally without depending on TLS/proxy DNS.
"${compose[@]}" exec -T nginx sh -c 'for attempt in 1 2 3 4 5 6; do wget -q -O /dev/null http://127.0.0.1/up && exit 0; sleep 5; done; exit 1'
"${compose[@]}" exec -T fpm php artisan ytdlp:status --json >/dev/null
echo "Deployment complete: $revision"
