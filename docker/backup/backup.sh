#!/bin/sh
# Database backups for production (#45), run by the `backup` service of compose.prod.yml.
#   backup.sh --once   one backup now
#   backup.sh --loop   one backup every day at BACKUP_HOUR (UTC), forever (the service)
#
# Each backup: pg_dump (custom format) into /backups/db, then a restore of that dump into a
# scratch database to prove it can be restored, then the old dumps are deleted. The result
# is written to /backups/last-backup.txt ("ok ..." or "FAILED ...").
# Connection: the standard PGHOST, PGUSER, PGPASSWORD and PGDATABASE variables.
set -eu

BACKUP_DIR="${BACKUP_DIR:-/backups}"
BACKUP_HOUR="${BACKUP_HOUR:-3}"
BACKUP_KEEP_DAYS="${BACKUP_KEEP_DAYS:-14}"
CHECK_DB="${PGDATABASE}_restore_check"
STATUS_FILE="$BACKUP_DIR/last-backup.txt"

log() { echo "[backup] $(date -u '+%Y-%m-%d %H:%M:%S') $*"; }

# Number of rows of a table, or of tables in the public schema.
count() { psql -d "$1" -tAc "$2"; }

# Gives the files to whoever owns the backups directory (the deploy user, when deploy.sh
# created it), so they can be read and copied off the VPS without sudo.
hand_over() { chown "$(stat -c '%u:%g' "$BACKUP_DIR")" "$@"; }

write_status() {
    echo "$1" > "$STATUS_FILE"
    chmod 644 "$STATUS_FILE" # no personal data in it
    hand_over "$STATUS_FILE"
}

backup() {
    stamp="$(date -u '+%Y%m%d-%H%M%S')"
    # Whatever stops this function (set -e included) leaves a FAILED status, not the last "ok".
    # shellcheck disable=SC2154 # status is set inside the trap
    trap 'status=$?; [ "$status" -eq 0 ] || grep -qs "^FAILED $stamp" "$STATUS_FILE" || write_status "FAILED $stamp: exit code $status, see docker compose logs backup"' EXIT
    file="$BACKUP_DIR/db/${PGDATABASE}-${stamp}.dump"
    mkdir -p "$BACKUP_DIR/db"
    hand_over "$BACKUP_DIR/db"
    umask 077 # the dumps hold personal data

    log "dumping $PGDATABASE"
    pg_dump --format=custom --file="$file.tmp" "$PGDATABASE"
    mv "$file.tmp" "$file"
    hand_over "$file"

    # The restore check: a dump that cannot be restored is no backup.
    log "restoring it into $CHECK_DB"
    dropdb --if-exists --force "$CHECK_DB"
    createdb "$CHECK_DB"
    pg_restore --no-owner --no-privileges --exit-on-error --dbname="$CHECK_DB" "$file"

    tables_sql="select count(*) from information_schema.tables where table_schema = 'public'"
    live_tables="$(count "$PGDATABASE" "$tables_sql")"
    restored_tables="$(count "$CHECK_DB" "$tables_sql")"
    restored_users="$(count "$CHECK_DB" "select count(*) from users")"
    dropdb --force "$CHECK_DB"

    if [ "$restored_tables" != "$live_tables" ]; then
        write_status "FAILED $stamp: the restored copy has $restored_tables tables, the database $live_tables"
        log "restore check failed: $restored_tables tables restored, $live_tables expected"
        return 1
    fi

    # Only once this backup is proven: delete the old ones.
    find "$BACKUP_DIR/db" -name '*.dump' -mtime "+$BACKUP_KEEP_DAYS" -delete

    size="$(du -h "$file" | cut -f1)"
    write_status "ok $stamp $(basename "$file") $size, $restored_tables tables, $restored_users users restored"
    log "done: $(cat "$STATUS_FILE")"
}

# Seconds until the next BACKUP_HOUR:00 UTC.
seconds_until_next_run() {
    now="$(date -u +%s)"
    next=$(( now - now % 86400 + BACKUP_HOUR * 3600 ))
    if [ "$next" -le "$now" ]; then
        next=$(( next + 86400 ))
    fi
    echo $(( next - now ))
}

case "${1:-}" in
    --once)
        backup
        ;;
    --loop)
        log "daily backups at ${BACKUP_HOUR}:00 UTC, kept $BACKUP_KEEP_DAYS days, in $BACKUP_DIR/db"
        while true; do
            sleep "$(seconds_until_next_run)"
            # Its own process, so `set -e` applies (it does not to a function called inside `if`).
            # A failed night leaves a FAILED status; the service keeps running.
            "$0" --once || log "backup failed, see $STATUS_FILE"
        done
        ;;
    *)
        echo "usage: $0 --once | --loop" >&2
        exit 2
        ;;
esac
