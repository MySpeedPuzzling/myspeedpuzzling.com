# Vectors in Postgres: pgvector (decided and live on the servers 2026-12-11)

## Decision: no separate vector database

- About 50-100k vectors (one or two per puzzle, later finished photos) fit comfortably in Postgres. Rethink only past
  about 5-10 M vectors or when vector search needs its own machine.
- Filters, joins and privacy rules (pieces, brand, not secret, not hidden, a player's own lists, blocklist) stay in
  **one SQL statement**: `... WHERE <filters> ORDER BY embedding <=> $q LIMIT 50`. A separate vector database would mean
  syncing data, filtering twice and a second backup and monitoring story.
- Infra plan and procedure: `~/www/lily.srv/docs/myspeedpuzzling-pgvector-plan.md`, decision **D119** and journal
  2026-12-11 in the lily.srv repo.

## The image

`ghcr.io/myspeedpuzzling/postgres-pgvector:18.7-pgvector1.0.0@sha256:8bb3cada7a4ec4358e72522af757c91d6958378b9073830f9e5f81453369983d`

- Repo MySpeedPuzzling/Docker, folder `postgres-pgvector/`: the official `postgres:18.7-trixie` pinned by digest +
  `postgresql-18-pgvector=1.0.0-1.pgdg13+1` from PGDG apt. Built by GitHub Actions for **amd64 + arm64** (lily, CI,
  Macs). No scheduled rebuild: bump the base digest and the package version on purpose.
- Same PostgreSQL 18.7 package as before, Debian 13.8, **glibc 2.41 = unchanged collation** (lily.srv D100).
- Newer options checked on 2026-12-11: no 18.8 yet. PostgreSQL 19.0 exists, but moving to it is a major upgrade
  (pg_upgrade window), and it's a .0 release, so later.
- pgvector **1.0.0** (2026-12-08) instead of 0.8.7: faster `halfvec` distance with F16C (lily's i9 has it), iterative
  HNSW scans on by default (better filtered searches), async I/O for indexes. Its upgrade notes concern existing vector
  data only, and we had none.

## Where it runs

| Where | State |
|---|---|
| Production `myspeedpuzzling` db | on the image since 2026-12-11 15:27 UTC; `vector` **available, not created** |
| Sandbox `msp-sandbox` db | same, since 2026-12-11 |
| Listmonk's database | stays on plain `postgres:18.7` |
| Dev (`compose.yml`) and CI (`.github/workflows/test.yml`) | **still `postgres:18.7`**, to switch in the app PR |
| Restores of an MSP dump | must use this image once `vector` exists (lily.srv `infra/backups/RESTORE.md`) |

Swap measured: sandbox healthy 5.5-6 s each way (forward and rollback both rehearsed); production maintenance page on
55 s (database accepting connections after 2.3 s, healthy after 7 s, the rest was warming up the web containers).

## Measured locally (M3 Max, Docker VM, default settings)

Script: [`tools/pgvector_smoke.sql`](tools/pgvector_smoke.sql). 50,000 random `halfvec(1152)` rows (SigLIP 2's size),
HNSW `halfvec_cosine_ops`, default `maintenance_work_mem` (64 MB):

| | |
|---|---|
| Table + HNSW index | 267 MB |
| Index build | 3 min 42 s (raise `maintenance_work_mem` for the build in production: much faster) |
| Top 50 nearest | 3.5-8 ms |
| Top 50 nearest with a `WHERE brand = …` filter | 21 ms |

## Next: the app PR (not started)

1. Dev and CI on the new image (`compose.yml` lines with `postgres:18.7`, `.github/workflows/test.yml`), local DB
   restarted on it.
2. Migration (custom, written by hand on request): `CREATE EXTENSION IF NOT EXISTS vector`.
3. A custom Doctrine DBAL type `halfvec` (no bundle, per the project rules).
4. Table `puzzle_embedding` (puzzle id, model/version, `halfvec(1152)`), HNSW index as a `custom_*` index created
   `CONCURRENTLY` (`.claude/rules/database.md`).
5. Fill it from the stored `embed_siglip2` analyses (derive step), then the first feature reads it.
