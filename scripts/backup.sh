#!/usr/bin/env bash
#
# Back up the DonorOS database of the Docker Compose stack.
#
#   scripts/backup.sh [directory]
#
# Writes donoros-<date>-<time>.dump, in UTC, to the directory given, or to
# backups/ beside docker-compose.yml. The file is a complete copy of the
# database in PostgreSQL's custom format, which scripts/restore.sh reads.
#
# Everything DonorOS keeps is in the database. Store the file somewhere
# other than this server, encrypted. A restored installation needs the same
# APP_KEY to read the secrets it has stored, so keep a copy of .env as
# well, apart from the backups: the two together are all an intruder needs.

set -euo pipefail

cd "$(dirname "$0")/.."

directory="${1:-backups}"
file="$directory/donoros-$(date -u +%Y%m%d-%H%M%S).dump"

running="$(docker compose ps --status running --services)"

if ! grep -qx postgres <<< "$running"; then
    echo "The postgres service is not running. Start it with: docker compose up -d postgres" >&2
    exit 1
fi

# A backup holds donors' details, so only its owner may read it.
umask 077
mkdir -p "$directory"

# Written under another name first, so that a file with the final name is
# always a complete backup.
trap 'rm -f "$file.partial"' EXIT

docker compose exec -T postgres \
    pg_dump --username donoros --dbname donoros --format custom --no-owner --no-privileges \
    < /dev/null > "$file.partial"

# A file that pg_restore cannot read is not a backup.
docker compose exec -T postgres pg_restore --list < "$file.partial" > /dev/null

mv "$file.partial" "$file"

echo "Saved $file ($(du -h "$file" | cut -f1))."
