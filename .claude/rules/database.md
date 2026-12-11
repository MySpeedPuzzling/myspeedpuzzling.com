---
paths:
  - "migrations/**"
  - "tests/bootstrap.php"
  - "src/Services/Doctrine/**"
  - "src/Entity/**"
  - "docs/database-indexes.md"
  - "assets/uuid_v7.js"
  - "tests/SqlCreatedIdsCoverageTest.php"
  - ".claude/postgres-puzzle-query-optimization.md"
---

# Database, migrations and custom indexes

## Database
- Database runs in Docker on port 5432 (postgres/postgres): **Postgres 18.7 + pgvector 1.0.0**
  (`ghcr.io/myspeedpuzzling/postgres-pgvector`, the official 18.7 Debian image + the extension, lily.srv D119) in development
  (`compose.yml`), in CI and on production (upgraded from 16.14 on 2026-11-16, data checksums on).
- The data lives in the volume `postgres18-data`, mounted at `/var/lib/postgresql` (the 18 image refuses a mount at the
  old `/var/lib/postgresql/data`). One volume per major version: the Postgres 16 volume `postgres-data` of a checkout
  stays on disk untouched, and `tools/migrate-local-postgres-to-18.sh` copies its databases over (roles + every
  non-test database, row counts compared, never over a database that holds tables unless `--replace`; local Docker
  only). Keep the service name `postgres`, its port and the network - other tools reach it as `postgres:5432`.
- From Postgres 17 on, `CREATE INDEX` / `REINDEX` / `ANALYZE` run index-expression functions with a restricted
  `search_path`: a function used in an index must schema-qualify what it calls (`immutable_unaccent()` does -
  `public.unaccent('public.unaccent'::regdictionary, $1)`).
- Adminer available at localhost:8000
- Migrations are in `migrations/` directory

## Custom Database Indexes
Indexes that Doctrine cannot manage (e.g., GIN trigram indexes, expression indexes) are handled via a custom `SchemaManagerFactory`:
1. **Named with `custom_` prefix** - e.g., `custom_puzzle_name_trgm`
2. **Created in migrations** - add them manually to migration files
3. **Mirrored in `tests/bootstrap.php`** - The `createPostgresExtensions()` function must create any required extensions/functions
4. **Automatically ignored by Doctrine** - `CustomIndexFilteringSchemaManagerFactory` filters out `custom_*` indexes during schema introspection, so Doctrine will NOT generate `DROP INDEX` statements for them
5. **Registered in `docs/database-indexes.md`** - every custom index with the query it serves and what it measured

Example custom index (from `Version20260102200000.php`):
```sql
-- GIN trigram index for ILIKE with wildcards
CREATE INDEX custom_puzzle_name_trgm ON puzzle USING GIN (name gin_trgm_ops);
```

An expression index whose expression comes from code (`custom_player_name_key` = `ParticipantNameKey::sql('name')`)
keeps the text word for word in its migration (a constant), is built in `tests/bootstrap.php` from the code itself, and a
test compares the two - a query uses the index only with exactly that expression.

The `immutable_unaccent()` function is a custom wrapper around PostgreSQL's `unaccent()` that is marked IMMUTABLE (required for index expressions). Use it in queries that should leverage accent-insensitive trigram indexes.

## Ids created in SQL: `gen_uuid_v7()`
PHP creates ids with `Uuid::uuid7()`. A set-based statement that creates rows by itself (`INSERT ... SELECT`) cannot
take them from PHP - it calls **`gen_uuid_v7()`, never `gen_random_uuid()`**. The function shipped one release before
its first callers, the nine INSERTs of the insights recalculation (`PuzzleIntelligenceRecalculator`): a function must
be on production before any code calls it - a cron container runs a new image as soon as it is pulled, before the new
web container has migrated. The same goes for any later change of it.

- Why: a random version 4 id lands on a random page of the primary key index, and the first write to a page after a
  checkpoint puts the whole page into the WAL. On production (1-16 Nov 2026) the `player_rating_snapshot` upsert wrote
  ~3,500 full page images and 13 MB of WAL per 15-minute run, a third of all WAL. Version 7 ids start with the time,
  so the rows of one day sit together. Measured on a copy of that table's shape (Postgres 16.14): the day's first
  insert 171 MB → 105 MB of WAL, a later run about a quarter less. The indexes that start with `player_id` scatter as
  before - that part of the WAL is not about the id.
- What it is: a plain SQL function (`Version20261116160000`, no extension; Postgres 16 has no `uuidv7()`, 18 does) -
  48 bits of Unix milliseconds from `clock_timestamp()`, version 7, RFC variant, 74 random bits. `VOLATILE`,
  `PARALLEL SAFE`. The database's clock on purpose: the prefix orders ids and is no stored time (R2 of
  `docs/features/time-and-clock/README.md` stays - `tests/bootstrap.php` is listed in `DatabaseClockCoverageTest`
  for it).
- Not named `uuidv7()`: Postgres 18's `pg_catalog.uuidv7()` would shadow it. After that upgrade the callers can move
  to the built-in function and a migration drop this one.
- Mirrored in `tests/bootstrap.php` (`createPostgresExtensions()`), word for word - `GenUuidV7FunctionTest` compares
  the two. A change of the function is a new migration plus the mirror.
- **Ids created in the browser are version 7 too**: `uuidv7()` of `assets/uuid_v7.js` (48 bits of Unix ms, version 7,
  RFC variant, 74 bits from `crypto.getRandomValues` - no secure context needed), behind `newClientId()` of
  `official_results_api.js` (client change ids, sheet change sets, participants / participant rounds / teams typed in
  at the venue - all primary keys on the server) and the participant phone's event ids. Never `crypto.randomUUID()`
  (always version 4). The server reads client ids with `Uuid::isValid()`, any version: version 4 ids from before
  2026-11-17 (rows, and a tab still running the old script) stay valid. Admin SQL snippets in `docs/` use
  `gen_uuid_v7()` as well.
- Guard: `SqlCreatedIdsCoverageTest` fails on `gen_random_uuid()` / `uuid_generate_v*()` / `uuidv4()` and on
  `Uuid::uuid4()` / `Uuid::v4()` / `UuidV4` in `src/`, and on `randomUUID` in `assets/`. `Uuid::uuid5()` is allowed on
  purpose: a name-based id is the point where it is used (advisory lock keys, the API's `Idempotency-Key` retry
  detection in `CreateSolvingTimeProcessor`).

## Foreign keys that are nearly always NULL: a partial index, not Doctrine's
Doctrine indexes every `ManyToOne` join column with a full b-tree, NULLs included. `notification`'s 15 nullable
"what is it about" columns (`actor_player_id`, `target_*` except `target_solving_time_id`) are 99.6-100 % NULL, so
their full indexes (486 MB) were replaced by `custom_notification_fk_<column> … WHERE <column> IS NOT NULL`
(`Version20261117170000`, docs/database-indexes.md) - the foreign key's cascade lookup `WHERE $1 = <column>` still
uses them; never drop such an index outright. Doctrine stays quiet because DBAL assumes the implicit index for every
foreign key no index covers when it reads the database back - CI's `doctrine:schema:validate` after the migrations
guards that.
- **A new nullable `target_*` (or similar mostly-NULL) relation:** `migrations:diff` generates a full
  `CREATE INDEX IDX_… ON notification (…)` - replace it in the migration with a partial `custom_notification_fk_<column>`
  and mirror it in `tests/bootstrap.php` (create the partial one, drop Doctrine's by name).
- **A generated `DROP INDEX idx_…` for one of these columns** (a renamed or retyped column) targets an index that is
  gone: make it `DROP INDEX IF EXISTS`.
- An index Doctrine wants for a foreign key whose column already leads a unique index of the same table is redundant
  too (`player_rating_snapshot (player_id)`, `solving_time_prediction (time_id)` were dropped the same way).

## `custom_` is reserved for unmanaged objects
`CustomIndexFilteringSchemaManagerFactory` hides every `custom_*` index from Doctrine, so never name a table or
an index Doctrine should manage with that prefix (the custom fields tables are `player_custom_field` /
`solving_time_custom_values` for that reason - `.claude/rules/features/my-data.md`).
