#!/usr/bin/env bash

set -e

ENVIRONMENT="${APP_ENV:-dev}"

if [[ "$ENVIRONMENT" == "dev" ]]
then
    echo "== Clearing cache and installing composer =="
    # Delete temp, it might be incompatible with current changes
    rm -rf var/cache/*

    # Always have up to date dependencies
    composer install --no-interaction
fi

wait-for-it ${REDIS_URI:-"redis:6379"} --timeout=15

## Database setup

# Wait until the database answers a query, not just until its port is open:
# during crash recovery Postgres accepts TCP and refuses every login. After the
# host's hard reset on 2026-09-03 that took 14 s, and both web containers
# crash-looped through four failed migrations each (8 CRITICALs) in the meantime.
# Bounded - a database that stays down still fails the container, after 60 s.
if [[ "$ENVIRONMENT" == "dev" ]] || [[ "$SKIP_DATABASE_MIGRATIONS" != "true" ]]; then
    php bin/wait-for-database 60
fi

if [[ "$SKIP_DATABASE_MIGRATIONS" != "true" ]]; then
    # Under a database-wide advisory lock: a blue-green rollout boots two web containers in the same
    # second, and both used to start the very same migration (2026-09-20: the loser logged a CRITICAL
    # "duplicate key ... pg_type_typname_nsp_index"). The second one now waits, then finds nothing to do.
    time php bin/migrate-database 300
else
    echo "== Skipping database migrations =="
fi

mkdir -p var/cache

# The recursive chmod is for the bind-mounted environments only: dev and test
# mount the repo at /app, so host- and container-created files under var/ must
# stay mutually writable. In production var/ is not a mount at all - it is the
# image's own overlayfs layer, private to each container - and every process in
# the stack (web, api, messenger-consumer and the one-off cron containers) runs
# as root, so 777 buys nothing there. It costs plenty: chmod makes overlayfs copy
# up all ~3.5k build-warmed cache files (~58 MB) on EVERY container start, which
# measured 37-66s under I/O contention. That was the entire container start
# latency and it blew the deploy health gate three times on 2026-08-19.
if [[ "$ENVIRONMENT" != "prod" ]]; then
    echo "== Setting 777 permission to var/ =="
    time chmod -R 777 var
fi

# Failed S3 uploads spool here until the retry cron drains them; in production
# this is a persistent named volume mounted outside of /app
SPOOL_DIR="${UPLOAD_SPOOL_DIR:-var/upload-spool}"
mkdir -p "$SPOOL_DIR"
chmod 777 "$SPOOL_DIR"

# Local object storage (compose service `garage`): the bucket's CORS rule lets the browser PUT photos and import files
# straight into it by presigned URLs (production's bucket has the same rule, set once by hand). Written on every dev
# start - idempotent, and a fresh .docker-data/garage has none. Skipped when the store is not on the network (a one-off
# `docker compose run --no-deps web …`) and never fatal. Origins: DEV_S3_CORS_ORIGINS (compose.yml).
if [[ "$ENVIRONMENT" == "dev" ]] && getent hosts garage > /dev/null 2>&1; then
    echo "== Setting the local bucket's CORS rule =="
    ORIGIN_OPTIONS=()
    for origin in ${DEV_S3_CORS_ORIGINS:-http://localhost:8080}; do
        ORIGIN_OPTIONS+=(--origin "$origin")
    done
    wait-for-it garage:3900 --timeout=30 \
        && php bin/console myspeedpuzzling:online-media:cors --apply "${ORIGIN_OPTIONS[@]}" \
        || echo "!! Could not set the local bucket's CORS rule - browser uploads will fail until the next start"
fi
