#!/usr/bin/env bash
#
# Restore the DonorOS database of the Docker Compose stack from a backup
# made by scripts/backup.sh.
#
#   scripts/restore.sh <backup file> [--yes]
#
# Everything in the database is replaced by what the backup holds. The
# backup is restored into a database of its own first, and takes the place
# of the current one only once it has been read to the end, so a file that
# cannot be restored changes nothing. The database as it was is saved to
# backups/ before it is replaced.
#
# --yes skips the question, for use where no one is there to answer it.

set -euo pipefail

cd "$(dirname "$0")/.."

usage() {
    echo "Usage: scripts/restore.sh <backup file> [--yes]" >&2
    exit 64
}

file=""
confirmed=no

for argument in "$@"; do
    case "$argument" in
        --yes) confirmed=yes ;;
        -*) usage ;;
        *) [[ -z "$file" ]] || usage; file="$argument" ;;
    esac
done

[[ -n "$file" ]] || usage

if [[ ! -f "$file" ]]; then
    echo "There is no backup at $file." >&2
    exit 1
fi

# Run a statement as the database's owner, from outside the database that
# is being replaced.
sql() {
    docker compose exec -T --env PGOPTIONS=--client-min-messages=warning postgres \
        psql --username donoros --dbname postgres --no-psqlrc --quiet --tuples-only --no-align \
        --set ON_ERROR_STOP=1 --command "$1" < /dev/null
}

docker compose up --detach --wait postgres

# Read the file before anything is stopped or changed.
if ! docker compose exec -T postgres pg_restore --list < "$file" > /dev/null; then
    echo "$file is not a backup that pg_restore can read. Nothing was changed." >&2
    exit 1
fi

if [[ "$confirmed" != yes ]]; then
    if [[ ! -t 0 ]]; then
        echo "Restoring replaces everything in the database. Run it again with --yes to go ahead." >&2
        exit 1
    fi

    echo "This replaces everything in the DonorOS database with the contents of $file."
    read -r -p "Type restore to go ahead: " answer

    if [[ "$answer" != restore ]]; then
        echo "Nothing was changed."
        exit 1
    fi
fi

echo "Stopping DonorOS."
docker compose stop app worker scheduler

if [[ "$(sql "SELECT count(*) FROM pg_database WHERE datname = 'donoros'")" == 1 ]]; then
    echo "Saving the database as it is now."
    scripts/backup.sh
fi

echo "Restoring $file."
sql "DROP DATABASE IF EXISTS donoros_restore WITH (FORCE)"
sql "CREATE DATABASE donoros_restore OWNER donoros"

docker compose exec -T postgres \
    pg_restore --username donoros --dbname donoros_restore --no-owner --no-privileges --exit-on-error \
    < "$file"

# The backup was read to the end. Put it in place of the current database.
sql "DROP DATABASE IF EXISTS donoros WITH (FORCE)"
sql "ALTER DATABASE donoros_restore RENAME TO donoros"

echo "Starting DonorOS."
docker compose up --detach --wait

echo "Restored $file."
