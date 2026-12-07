#!/bin/sh
set -e

# Only the web container runs migrations and caches config
if [ "$1" = "apache2-foreground" ]; then
    php artisan migrate --force
    php artisan config:cache
    php artisan route:cache
    php artisan view:cache
fi

exec "$@"
