#!/usr/bin/env bash
#
# Checks, against the running Compose stack, that the application connects
# to PostgreSQL under its own login and that the login cannot change the
# database's rules. CI runs it after a start and after a restore, and so
# can an operator. It changes nothing.
#
#   scripts/check-database-login.sh

set -euo pipefail

cd "$(dirname "$0")/.."

# The login is read from the application's own container, so that the
# check follows whatever .env names.
login="$(docker compose exec -T app printenv DB_USERNAME)"

sql() {
    docker compose exec -T postgres \
        psql --username donoros --dbname donoros --no-psqlrc --quiet --tuples-only --no-align --command "$1"
}

# The worker and the scheduler hold a connection while they run.
connected="$(sql "SELECT DISTINCT usename FROM pg_stat_activity WHERE datname = 'donoros' AND backend_type = 'client backend' AND pid <> pg_backend_pid()")"

if [[ "$connected" != "$login" ]]; then
    echo "The stack should be connected as $login alone, and is connected as: ${connected:-nobody}." >&2
    exit 1
fi

if [[ "$(sql "SELECT rolsuper OR rolcreaterole OR rolcreatedb FROM pg_roles WHERE rolname = '$login'")" != f ]]; then
    echo "$login holds a privilege over the whole server." >&2
    exit 1
fi

# As the login itself: it may read and write rows, and may not touch a rule.
as_login() {
    sql "SET ROLE $login; $1" > /dev/null 2>&1
}

if ! as_login "SELECT count(*) FROM gifts"; then
    echo "$login cannot read the ledger." >&2
    exit 1
fi

for statement in \
    "DROP TRIGGER gifts_guard ON gifts" \
    "ALTER TABLE gifts DISABLE TRIGGER ALL" \
    "TRUNCATE gifts CASCADE" \
    "CREATE TABLE made_by_the_application (id integer)"; do
    if as_login "BEGIN; $statement; ROLLBACK"; then
        echo "$login was allowed to: $statement" >&2
        exit 1
    fi
done

echo "The application connects as $login, which cannot change the database's rules."
