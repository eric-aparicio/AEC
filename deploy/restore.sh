#!/bin/sh
# Restore an AEC backup made by deploy/backup.sh.
#   ./deploy/restore.sh /var/backups/aec/20261208-023000
# REPLACES the current database and uploaded files.
set -eu

cd "$(dirname "$0")/.."

SOURCE="${1:?Usage: deploy/restore.sh <backup folder>}"
COMPOSE="docker compose -f docker-compose.yml -f docker-compose.prod.yml"

(cd "$SOURCE" && sha256sum -c SHA256SUMS)

printf "This replaces the current database and files with %s. Type RESTORE to continue: " "$SOURCE"
read -r answer
[ "$answer" = "RESTORE" ] || { echo "Cancelled."; exit 1; }

echo "Stopping the worker and scheduler..."
$COMPOSE stop worker scheduler

echo "Restoring the database..."
gzip -dc "$SOURCE/database.sql.gz" \
    | $COMPOSE exec -T db sh -c 'exec mysql -u aec -p"$MYSQL_PASSWORD" aec'

echo "Restoring uploaded files..."
$COMPOSE exec -T app sh -c 'rm -rf /var/www/html/storage/app/* && tar xzf - -C /var/www/html/storage && chown -R www-data:www-data /var/www/html/storage/app' \
    < "$SOURCE/storage-app.tar.gz"

echo "Applying pending migrations and restarting..."
$COMPOSE exec -T app php artisan migrate --force
$COMPOSE start worker scheduler

echo "Done. Open the Audit page and check that the audit chain is shown as intact."
