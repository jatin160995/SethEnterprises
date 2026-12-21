#!/usr/bin/env bash
#
# Deploys the latest code from GitHub on the Oracle VM. Run as the "ubuntu" user:
#   bash /var/www/seth/deploy/oracle/update.sh
#
# Keeps the database, logins and .env. The site shows a short maintenance page while updating.

set -euo pipefail

APP_DIR="${APP_DIR:-/var/www/seth}"
BRANCH="${BRANCH:-main}"
APP_HOME="/var/lib/seth-home"

as_app() { sudo -u www-data env HOME="$APP_HOME" COMPOSER_HOME="$APP_HOME/.composer" "$@"; }

cd "$APP_DIR"
PHP_VERSION="$(php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;')"

echo "==> Backing up the database first"
sudo -u www-data sqlite3 database/database.sqlite ".backup '/var/backups/seth/db-before-update-$(date +%F-%H%M).sqlite'"

echo "==> Fetching the latest code"
as_app git fetch --quiet origin "$BRANCH"
if [[ "$(as_app git rev-parse HEAD)" == "$(as_app git rev-parse "origin/$BRANCH")" ]]; then
    echo "Already up to date ($(as_app git log -1 --format='%h %s'))."
    exit 0
fi

as_app php artisan down --retry=15 >/dev/null
trap 'as_app php artisan up >/dev/null' EXIT

as_app git merge --ff-only --quiet "origin/$BRANCH"
as_app composer install --no-dev --optimize-autoloader --no-interaction --no-progress
as_app php artisan migrate --force
as_app php artisan optimize
as_app php artisan filament:optimize
sudo systemctl reload "php${PHP_VERSION}-fpm"

echo "==> Updated to $(as_app git log -1 --format='%h %s')"
