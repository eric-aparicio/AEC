#!/bin/sh
# Daily AEC backup: MySQL dump + uploaded evidence (storage/app).
# Run from the folder that holds docker-compose.yml, e.g. from cron:
#   30 2 * * * cd /opt/aec && ./deploy/backup.sh >> /var/log/aec-backup.log 2>&1
# Copy BACKUP_DIR off the server too (another disk, S3, rsync...):
# a backup on the same machine does not survive losing that machine.
set -eu

cd "$(dirname "$0")/.."

# Read BACKUP_DIR / BACKUP_KEEP_DAYS from .env if they are set there
if [ -f .env ]; then
    BACKUP_DIR="${BACKUP_DIR:-$(grep -E '^BACKUP_DIR=' .env | cut -d= -f2- | tr -d '"')}"
    BACKUP_KEEP_DAYS="${BACKUP_KEEP_DAYS:-$(grep -E '^BACKUP_KEEP_DAYS=' .env | cut -d= -f2- | tr -d '"')}"
fi
BACKUP_DIR="${BACKUP_DIR:-/var/backups/aec}"
BACKUP_KEEP_DAYS="${BACKUP_KEEP_DAYS:-14}"

COMPOSE="docker compose -f docker-compose.yml -f docker-compose.prod.yml"
STAMP="$(date +%Y%m%d-%H%M%S)"
TARGET="$BACKUP_DIR/$STAMP"

mkdir -p "$TARGET"
chmod 700 "$BACKUP_DIR"

echo "[$(date)] Dumping database..."
$COMPOSE exec -T db sh -c 'exec mysqldump --single-transaction --no-tablespaces --routines --triggers -u aec -p"$MYSQL_PASSWORD" aec' \
    | gzip > "$TARGET/database.sql.gz"

echo "[$(date)] Archiving uploaded files..."
$COMPOSE exec -T app tar czf - -C /var/www/html/storage app > "$TARGET/storage-app.tar.gz"

# Refuse to keep an obviously broken backup
gzip -t "$TARGET/database.sql.gz"
gzip -t "$TARGET/storage-app.tar.gz"
if ! gzip -dc "$TARGET/database.sql.gz" | grep -q 'CREATE TABLE `audit_logs`'; then
    echo "Database dump looks incomplete" >&2
    exit 1
fi

(cd "$TARGET" && sha256sum database.sql.gz storage-app.tar.gz > SHA256SUMS)

echo "[$(date)] Removing backups older than $BACKUP_KEEP_DAYS days..."
find "$BACKUP_DIR" -mindepth 1 -maxdepth 1 -type d -mtime "+$BACKUP_KEEP_DAYS" -exec rm -rf {} +

echo "[$(date)] Backup written to $TARGET"
