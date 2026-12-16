#!/usr/bin/env bash
# Nightly backup of the database and the uploaded files.
#
# Installed on the server as /usr/local/sbin/eanda-backup and run from /etc/cron.d/eanda-backup as
# the ubuntu user. It reads the database login from the app's .env, so nothing secret is kept here.
#
#   BACKUP_DIR        where backups go (default ~/backups)
#   APP_DIR           the Laravel app (default /var/www/eanda)
#   KEEP_DAILY_DAYS   keep every nightly backup this long (default 14)
#   KEEP_WEEKLY_DAYS  keep Sunday backups this long (default 56)
#
# The result of the last run is written to $BACKUP_DIR/last-backup.status.
set -euo pipefail
umask 077

APP_DIR="${APP_DIR:-/var/www/eanda}"
DEST="${BACKUP_DIR:-$HOME/backups}"
KEEP_DAILY_DAYS="${KEEP_DAILY_DAYS:-14}"
KEEP_WEEKLY_DAYS="${KEEP_WEEKLY_DAYS:-56}"
KEEP_MANUAL_DAYS="${KEEP_MANUAL_DAYS:-30}"
STATUS="$DEST/last-backup.status"
stamp="$(date -u +%Y%m%d-%H%M%S)"

mkdir -p "$DEST"

fail() {
    echo "FAILED $(date -u +%FT%TZ) $1" > "$STATUS"
    echo "backup failed: $1" >&2
    rm -f "$DEST"/.tmp-*
    exit 1
}
trap 'fail "error near line $LINENO"' ERR

env_value() {
    # A missing line gives an empty value, which the check below reports in plain words.
    { grep -E "^$1=" "$APP_DIR/.env" || true; } | head -1 | cut -d= -f2- | sed -e 's/^"//' -e 's/"$//'
}

DB_NAME="$(env_value DB_DATABASE)"
DB_USER="$(env_value DB_USERNAME)"
DB_PASS="$(env_value DB_PASSWORD)"
DB_HOST="$(env_value DB_HOST)"
[ -n "$DB_NAME" ] && [ -n "$DB_USER" ] || fail "could not read the database login from $APP_DIR/.env"

# 1. Database. --single-transaction takes a consistent snapshot without locking the shop.
db_tmp="$DEST/.tmp-db-$stamp.sql.gz"
MYSQL_PWD="$DB_PASS" mysqldump -h "${DB_HOST:-127.0.0.1}" -u "$DB_USER" \
    --single-transaction --routines --triggers --no-tablespaces "$DB_NAME" | gzip > "$db_tmp"

# A dump that was cut short has no completion line at the end.
gzip -t "$db_tmp" || fail "the database dump is not a valid archive"
zcat "$db_tmp" | tail -n 3 | grep -q 'Dump completed' || fail "the database dump did not finish"
db_final="$DEST/eanda-db-$stamp.sql.gz"
mv "$db_tmp" "$db_final"

# 2. Uploaded files (logos, photos). The cache and logs are not worth keeping.
files_tmp="$DEST/.tmp-files-$stamp.tar.gz"
tar -czf "$files_tmp" -C "$APP_DIR/storage/app" --exclude='.gitignore' public private
gzip -t "$files_tmp" || fail "the files archive is not valid"
files_final="$DEST/eanda-files-$stamp.tar.gz"
mv "$files_tmp" "$files_final"

# 3. Retention. Everything newer than KEEP_DAILY_DAYS stays. Older Sunday backups stay for
#    KEEP_WEEKLY_DAYS. Backups taken by hand before a deploy (eanda-pre-*) go after KEEP_MANUAL_DAYS.
now_epoch="$(date -u +%s)"
for file in "$DEST"/eanda-db-*.sql.gz "$DEST"/eanda-files-*.tar.gz; do
    [ -e "$file" ] || continue
    day="$(basename "$file" | grep -oE '[0-9]{8}' | head -1)"
    [ -n "$day" ] || continue
    age_days=$(( (now_epoch - $(date -u -d "$day" +%s)) / 86400 ))
    weekday="$(date -u -d "$day" +%u)"

    if [ "$age_days" -gt "$KEEP_DAILY_DAYS" ]; then
        if [ "$weekday" != "7" ] || [ "$age_days" -gt "$KEEP_WEEKLY_DAYS" ]; then
            rm -f "$file"
        fi
    fi
done
find "$DEST" -maxdepth 1 -name 'eanda-pre-*.sql.gz' -mtime "+$KEEP_MANUAL_DAYS" -delete

# 4. Record the result, with a warning when the disk is filling up.
disk_used="$(df --output=pcent "$DEST" | tail -1 | tr -dc '0-9')"
state="OK"
[ "$disk_used" -ge 85 ] && state="WARN-DISK-${disk_used}%"
echo "$state $(date -u +%FT%TZ) db=$(du -h "$db_final" | cut -f1) files=$(du -h "$files_final" | cut -f1) kept=$(ls "$DEST"/eanda-db-*.sql.gz | wc -l) disk=${disk_used}%" > "$STATUS"
echo "backup ok: $db_final"
