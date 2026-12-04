#!/usr/bin/env bash
#
# Puts the release it came with on the air. deploy.ps1 runs it on the server.
# Everything is prepared beside the running site, which changes over only at
# the end: a release that fails before that changes nothing for visitors.
set -euo pipefail

APP=/var/www/tannour
RELEASE=$(cd "$(dirname "$0")/.." && pwd -P)
cd "$RELEASE"

artisan() { runuser -u www-data -- php artisan "$@"; }

# Files packed on Windows carry no useful rights: root owns the code, and the
# site may write to its storage and cache only.
chown -R root:root .
chmod -R u=rwX,go=rX .
chown -R www-data:www-data bootstrap/cache

# What outlives a release.
rm -rf storage
ln -s "$APP/storage" storage
ln -s "$APP/.env" .env

COMPOSER_ALLOW_SUPERUSER=1 composer install --no-dev --no-scripts --no-plugins --no-interaction --no-progress --optimize-autoloader
artisan package:discover
artisan optimize

ln -sfn "$RELEASE" "$APP/next"
mv -T "$APP/next" "$APP/current"
systemctl reload php8.5-fpm

# The demo's tables and data always match its code. It refuses any other database.
artisan demo:reset

# The last three stay, to go back to.
find "$APP/releases" -mindepth 1 -maxdepth 1 -type d | sort -r | tail -n +4 | xargs -r rm -rf

echo 'The new release is on the air.'
