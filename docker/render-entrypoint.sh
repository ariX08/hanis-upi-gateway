#!/bin/sh
set -eu

PORT="${PORT:-10000}"
case "$PORT" in
    ''|*[!0-9]*) echo "Invalid PORT value." >&2; exit 1 ;;
esac

# Laravel needs a stable encryption key across Render restarts. Render's
# generated APP_KEY_SEED is kept in service environment variables; derive a
# valid 32-byte Laravel key from it unless APP_KEY is explicitly supplied.
if [ -z "${APP_KEY:-}" ]; then
    if [ -z "${APP_KEY_SEED:-}" ]; then
        echo "Set APP_KEY_SEED (or APP_KEY) in the Render environment." >&2
        exit 1
    fi
    APP_KEY="$(php -r 'echo "base64:".base64_encode(hash("sha256", getenv("APP_KEY_SEED"), true));')"
    export APP_KEY
fi

# Keep the installer aware of the stable Render-provided key. All other
# settings are read from Render's environment variables, not this file.
# Scope the restrictive umask to this write only: a leaked 0077 umask makes
# Laravel's generated config cache unreadable to Apache's www-data workers.
if [ ! -f .env ]; then
    (
        umask 077
        printf 'APP_KEY=%s\n' "$APP_KEY" > .env
    )
fi
# The installer runs in the Apache worker context and needs to read/update
# this file. Keep it private while making www-data its owner.
chown www-data:www-data .env
chmod 600 .env

# The installer replaces .env atomically by creating a temporary file in the
# project root and renaming it over .env. Grant the Apache group directory
# write access with the sticky bit: www-data can replace its own .env/temp
# files but cannot remove or rename root-owned application source files.
chgrp www-data .
chmod 1775 .

sed -ri "s/^Listen 80$/Listen ${PORT}/" /etc/apache2/ports.conf
sed -ri "s/<VirtualHost \\*:80>/<VirtualHost *:${PORT}>/" /etc/apache2/sites-available/000-default.conf
sed -ri 's/^StartServers .*/StartServers 2/; s/^MinSpareServers .*/MinSpareServers 1/; s/^MaxSpareServers .*/MaxSpareServers 2/; s/^MaxRequestWorkers .*/MaxRequestWorkers 3/; s/^MaxConnectionsPerChild .*/MaxConnectionsPerChild 500/' /etc/apache2/mods-available/mpm_prefork.conf

mkdir -p bootstrap/cache storage/app/private storage/app/public \
    storage/framework/cache/data storage/framework/sessions storage/framework/views storage/logs
chown -R www-data:www-data bootstrap/cache storage
chmod -R ug+rwX bootstrap/cache storage

# Keep generated runtime files private by default, then explicitly transfer
# the cached config to Apache. It contains secrets but must be readable by
# the www-data worker that handles HTTP requests.
umask 0027
php artisan config:clear --no-interaction
php artisan config:cache --no-interaction
chown www-data:www-data bootstrap/cache/config.php
chmod 0640 bootstrap/cache/config.php

exec apache2-foreground
