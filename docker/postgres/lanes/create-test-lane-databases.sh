#!/bin/sh
set -eu

prefix="$1"
count="$2"
i=1

while [ "$i" -le "$count" ]; do
    psql -v ON_ERROR_STOP=1 --username "$POSTGRES_USER" --dbname "$POSTGRES_DB" \
        -v database="${prefix}_${i}" \
        -v owner="$ITHILDIN_TEST_USERNAME" <<'SQL'
SELECT format('CREATE DATABASE %I OWNER %I', :'database', :'owner')
WHERE NOT EXISTS (SELECT FROM pg_database WHERE datname = :'database')\gexec
SQL
    i=$((i + 1))
done
