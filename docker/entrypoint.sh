#!/bin/sh
set -e

# Only the web container runs migrations and caches config
if [ "$1" = "apache2-foreground" ]; then
    # The database may still be starting: retry for up to ~60 s
    tries=0
    until php artisan migrate --force; do
        tries=$((tries + 1))
        if [ "$tries" -ge 30 ]; then
            echo "Database not reachable, giving up." >&2
            exit 1
        fi
        echo "Waiting for the database ($tries)..." >&2
        sleep 2
    done
    php artisan config:cache
    php artisan route:cache
    php artisan view:cache
fi

exec "$@"
