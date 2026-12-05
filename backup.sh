#!/usr/bin/env bash
# flixy daily DB & .env backup — runs via root crontab (/opt/flixy/backup.sh).
# Keeps only the last 5 days so backups stay ~15-20 MB total.
set -euo pipefail

APP_DIR="/opt/flixy"
ENV_FILE="${APP_DIR}/.env"
BACKUP_DIR="/opt/backup/flixy"
MYSQL_CONTAINER="${MYSQL_CONTAINER:-1Panel-mysql-dL1a}"
STAMP="$(date '+%Y%m%d-%H%M%S')"

if [ ! -f "$ENV_FILE" ]; then
  echo "$(date '+%F %T') ERROR: $ENV_FILE not found"
  exit 1
fi

read_env() {
  local key="$1"
  grep -E "^${key}=" "$ENV_FILE" | head -n 1 | cut -d= -f2- | tr -d '\r"'
}

DB_NAME="$(read_env DB_DATABASE)"
DB_USER="$(read_env DB_USERNAME)"
DB_PASS="$(read_env DB_PASSWORD)"

if [ -z "$DB_NAME" ] || [ -z "$DB_USER" ]; then
  echo "$(date '+%F %T') ERROR: DB_DATABASE or DB_USERNAME missing in $ENV_FILE"
  exit 1
fi

mkdir -p "$BACKUP_DIR"

OUT_SQL="${BACKUP_DIR}/flixy-${STAMP}.sql.gz"
OUT_ENV="${BACKUP_DIR}/env-${STAMP}.bak"

docker exec -e MYSQL_PWD="$DB_PASS" "$MYSQL_CONTAINER" \
  mysqldump -u"$DB_USER" --single-transaction --quick --no-tablespaces "$DB_NAME" \
  | gzip -c > "$OUT_SQL"

cp "$ENV_FILE" "$OUT_ENV"
chmod 600 "$OUT_SQL" "$OUT_ENV"

# prune backups older than 5 days
find "$BACKUP_DIR" -type f -mtime +5 -delete 2>/dev/null || true

echo "$(date '+%F %T') backup ok: $OUT_SQL ($(du -h "$OUT_SQL" | awk '{print $1}'))"
