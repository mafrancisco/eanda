#!/usr/bin/env bash
# Restore drill: loads the newest database backup into a scratch database and checks it against
# the live one. It never touches the live database. Run it by hand on the server:
#
#   sudo /usr/local/sbin/eanda-restore-test [path-to-backup.sql.gz]
set -euo pipefail

DEST="${BACKUP_DIR:-/home/ubuntu/backups}"
LIVE_DB="${LIVE_DB:-eanda}"
TEST_DB="eanda_restore_test"
file="${1:-$(ls -t "$DEST"/eanda-db-*.sql.gz | head -1)}"
[ -f "$file" ] || { echo "No backup found in $DEST" >&2; exit 1; }

cleanup() { mysql -e "DROP DATABASE IF EXISTS $TEST_DB" 2>/dev/null || true; }
trap cleanup EXIT

echo "Restoring $(basename "$file") into $TEST_DB ..."
mysql -e "DROP DATABASE IF EXISTS $TEST_DB; CREATE DATABASE $TEST_DB CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
zcat "$file" | mysql "$TEST_DB"

count() { mysql -N -e "SELECT COUNT(*) FROM $1.$2"; }
problems=0

live_tables="$(mysql -N -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$LIVE_DB'")"
test_tables="$(mysql -N -e "SELECT COUNT(*) FROM information_schema.tables WHERE table_schema='$TEST_DB'")"
echo "tables: live=$live_tables restored=$test_tables"
[ "$live_tables" = "$test_tables" ] || { echo "PROBLEM: table counts differ"; problems=$((problems + 1)); }

live_triggers="$(mysql -N -e "SELECT COUNT(*) FROM information_schema.triggers WHERE trigger_schema='$LIVE_DB'")"
test_triggers="$(mysql -N -e "SELECT COUNT(*) FROM information_schema.triggers WHERE trigger_schema='$TEST_DB'")"
echo "triggers (append-only guards): live=$live_triggers restored=$test_triggers"
[ "$live_triggers" = "$test_triggers" ] || { echo "PROBLEM: trigger counts differ"; problems=$((problems + 1)); }

# The restore can be older than the live data, never newer.
for table in users customers repair_jobs products inventory_movements inventory_stocks audit_logs; do
    live="$(count "$LIVE_DB" "$table")"
    restored="$(count "$TEST_DB" "$table")"
    echo "$table: live=$live restored=$restored"
    [ "$restored" -le "$live" ] || { echo "PROBLEM: $table has more rows after the restore"; problems=$((problems + 1)); }
done

if [ "$problems" -eq 0 ]; then
    echo "RESTORE TEST PASSED"
else
    echo "RESTORE TEST FAILED ($problems problem(s))" >&2
    exit 1
fi
