#!/usr/bin/env bash
# Deploy `main` to the production server. Run from the Mac, from the repo root.
# Requires DEPLOY_HOST (e.g. ubuntu@host) and DEPLOY_KEY (path to the SSH key) in the environment.
# Keep those values out of git: put them in memory.local.md or your shell profile.
set -euo pipefail

: "${DEPLOY_HOST:?Set DEPLOY_HOST, e.g. ubuntu@host}"
: "${DEPLOY_KEY:?Set DEPLOY_KEY, the path to the SSH private key}"
APP_DIR=/var/www/eanda
# A dropped connection must fail the deploy, not hang it. Keepalives detect a dead link in about a minute.
SSH_OPTS=(-i "$DEPLOY_KEY" -o ConnectTimeout=15 -o ServerAliveInterval=15 -o ServerAliveCountMax=4)
SSH=(ssh "${SSH_OPTS[@]}" "$DEPLOY_HOST")

[ "$(git rev-parse --abbrev-ref HEAD)" = "main" ] || { echo "Check out main first (git checkout main)."; exit 1; }
[ -z "$(git status --porcelain --untracked-files=no)" ] || { echo "Uncommitted changes. Commit or stash first."; exit 1; }
# Give up if GitHub stops sending data for 20 seconds, instead of waiting forever.
GIT_HTTP_LOW_SPEED_LIMIT=1000 GIT_HTTP_LOW_SPEED_TIME=20 git fetch -q origin
[ "$(git rev-parse origin/main)" = "$(git rev-parse main)" ] || { echo "Local main differs from origin/main. Push or pull first."; exit 1; }

echo "==> Building assets"
export PATH="/opt/homebrew/opt/node@24/bin:$PATH"   # Node 25 is broken on this Mac
npm run build >/dev/null
echo "==> Copying assets"
rsync -az --delete --timeout=60 -e "ssh ${SSH_OPTS[*]}" public/build/ "$DEPLOY_HOST:$APP_DIR/public/build/"

echo "==> Updating the server"
"${SSH[@]}" bash -s <<REMOTE
set -euo pipefail
cd $APP_DIR
git fetch -q origin && git checkout -q main && git merge --ff-only origin/main
composer install --no-dev --optimize-autoloader --no-interaction --no-progress 2>&1 | tail -1
sudo -u www-data php artisan down --retry=30 || true
sudo -u www-data php artisan migrate --force
sudo -u www-data php artisan config:cache
sudo -u www-data php artisan route:cache
sudo -u www-data php artisan view:cache
sudo -u www-data php artisan event:cache
sudo systemctl restart eanda-queue
sudo systemctl reload php8.5-fpm
sudo -u www-data php artisan up
REMOTE
echo "==> Done"
