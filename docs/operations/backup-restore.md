# Backup and restore

`ithildin:backup` writes two encrypted files per run to the `backups` disk (the `backups` Docker volume, mounted at `/backups`):

- `{timestamp}-postgres.dump.enc`: a custom-format `pg_dump` of the application database.
- `{timestamp}-neo4j.cypher.enc`: the whole Neo4j database as Cypher, streamed through APOC over Bolt while the database stays online (ADR-003).

The timestamp is `YYYYMMDD-HHMMSS` in the app timezone. The scheduler container runs the backup every night at 03:00 and removes backups older than `BACKUP_RETENTION_DAYS` (default 14, `config/ithildin.php`). If Neo4j or PostgreSQL cannot be dumped, the command fails and leaves no file.

## Key handling

Both files are encrypted with libsodium secretstream under `BACKUP_KEY`, a separate secret from `APP_KEY`: 32 random bytes, base64 encoded, written to `.env` by `make init-env` (`BACKUP_KEY=base64:...`).

- Keep a copy of `BACKUP_KEY` outside the machine (password manager). Without it a backup cannot be read, not even by you.
- Changing `BACKUP_KEY` makes earlier backups unreadable with the new key. Keep the old key for as long as you keep old backups.
- Copy the files in the `backups` volume off the machine as well; the volume lives on the same disk as the data it protects.

## Existing installs

The image creates the backups directory owned by the app user. A `backups` volume created before that change is owned by root; after rebuilding the image (`make build`), fix it once without deleting anything:

```sh
docker compose run --rm --user root app chown 1000:1000 /backups
```

## Take a backup now

```sh
make backup
```

It prints the timestamp of the new backup.

## Restore

The restore reads both files and decrypts them before touching a database, so a wrong `BACKUP_KEY`, a damaged or truncated file or an unknown timestamp fails with nothing changed. It refuses to run when PostgreSQL has tables or Neo4j has nodes.

1. Bring up an empty stack: `make down`, remove the data volumes (`docker volume rm ithildin_postgres_data ithildin_neo4j_data`), `make up`. Do not run `make migrate`; the dump contains the schema and the `migrations` table.
2. Make sure `.env` holds the `BACKUP_KEY` that made the backup.
3. `make restore TS=20261204-030000`.
4. Check `make artisan CMD="migrate:status"` and `/up`.

PostgreSQL is restored before Neo4j and the two are not one transaction: if the Neo4j replay fails (for example because an empty Neo4j still holds a constraint or index from the backup), PostgreSQL is already restored. Fix the cause and run the restore again with `FORCE=1`.

To replace the contents of databases that are not empty, add `FORCE=1`: PostgreSQL tables are dropped and Neo4j is cleared (nodes, constraints, indexes) before the restore.

## Restore drill log

Run the drill after every change to the backup code and at least once per release: take a backup, restore it into a fresh stack and compare row and node counts.

| Date | Backup | Result |
|------|--------|--------|
| (not yet executed on the dev stack) | | |
