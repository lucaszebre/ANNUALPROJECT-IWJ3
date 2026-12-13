#!/bin/sh
# Restores a database backup (docker/backup/backup.sh) on the VPS (#45). Run from the project
# directory. Steps and checks: docs/backups.md.
#
#   scripts/restore-db.sh backups/db/<file>.dump
#       into a new database <DB_DATABASE>_restored, to look at it; production is not touched
#   scripts/restore-db.sh backups/db/<file>.dump --replace-live
#       replaces the production database: stops the app and the workers, restores, restarts them
#
# PG_EXEC and COMPOSE can be overridden to try the script on a throwaway database.
set -eu

COMPOSE="${COMPOSE:-docker compose -f compose.prod.yml}"
PG_EXEC="${PG_EXEC:-$COMPOSE exec -T postgres}"
APP_SERVICES="app queue queue-transcoding queue-transcription scheduler"

usage() { echo "usage: $0 <file.dump> [--replace-live]" >&2; exit 2; }

[ $# -ge 1 ] || usage
file="$1"
mode="${2:-}"
[ -f "$file" ] || { echo "No such file: $file" >&2; exit 1; }
case "$mode" in "" | --replace-live) ;; *) usage ;; esac

# Runs psql tools in the postgres container, as its user (POSTGRES_USER, POSTGRES_DB are set there).
# Not from our stdin: `exec` would swallow what is typed at the prompt below. Only pg_restore
# reads stdin (the dump), through pg_stdin.
pg() { $PG_EXEC sh -c "$1" < /dev/null; }
pg_stdin() { $PG_EXEC sh -c "$1"; }

# shellcheck disable=SC2016 # expanded in the container, not here
live="$(pg 'printf %s "$POSTGRES_DB"')"

if [ "$mode" = "--replace-live" ]; then
    target="$live"
    echo "This REPLACES the production database '$live' with $file."
    echo "The app and the workers are stopped meanwhile. Type the database name to go on:"
    answer=""
    read -r answer || true
    [ "$answer" = "$live" ] || { echo "Cancelled: '$answer' is not '$live'." >&2; exit 1; }
    # shellcheck disable=SC2086 # one word per service
    $COMPOSE stop $APP_SERVICES
else
    target="${live}_restored"
fi

echo "==> Restoring $file into '$target'"
pg "dropdb -U \"\$POSTGRES_USER\" --if-exists --force '$target' && createdb -U \"\$POSTGRES_USER\" '$target'"
pg_stdin "pg_restore -U \"\$POSTGRES_USER\" --no-owner --no-privileges --exit-on-error --dbname='$target'" < "$file"

users="$(pg "psql -U \"\$POSTGRES_USER\" -d '$target' -tAc 'select count(*) from users'")"
echo "==> Restored: $users users in '$target'"

if [ "$mode" = "--replace-live" ]; then
    # shellcheck disable=SC2086 # one word per service
    $COMPOSE up -d $APP_SERVICES
    echo "==> App and workers restarted. Check https://codecampus.fun, then log in."
else
    echo "Look at it: $COMPOSE exec postgres psql -U <user> -d '$target'"
    echo "Delete it afterwards: $COMPOSE exec postgres dropdb -U <user> '$target'"
fi
