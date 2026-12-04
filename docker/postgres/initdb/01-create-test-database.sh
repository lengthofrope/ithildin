#!/bin/sh
set -eu

psql -v ON_ERROR_STOP=1 --username "$POSTGRES_USER" --dbname "$POSTGRES_DB" \
    -v dev_database="$POSTGRES_DB" \
    -v test_database="$ITHILDIN_TEST_DATABASE" \
    -v test_username="$ITHILDIN_TEST_USERNAME" \
    -v test_password="$ITHILDIN_TEST_PASSWORD" <<'SQL'
CREATE ROLE :"test_username" LOGIN PASSWORD :'test_password';
CREATE DATABASE :"test_database" OWNER :"test_username";
REVOKE CONNECT ON DATABASE :"dev_database" FROM PUBLIC;
REVOKE CONNECT ON DATABASE postgres FROM PUBLIC;
REVOKE CONNECT ON DATABASE template1 FROM PUBLIC;
SQL
