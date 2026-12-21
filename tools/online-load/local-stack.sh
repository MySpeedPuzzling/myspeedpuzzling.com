#!/usr/bin/env bash
# The local stack the load script runs against (README.md "Local run") - throwaway containers on the dev Docker
# network, every name prefixed NAME_PREFIX, nothing of the shared services' data touched:
#   <prefix>-web       FrankenPHP in worker mode the way production runs it (APP_ENV=prod, OPcache without timestamp
#                      checks, `num WORKERS` workers, max_requests 500 - lily.srv apps/myspeedpuzzling/compose.yaml)
#   <prefix>-consumer  messenger:consume async (VerifyOnlineMedia - the HEAD after every upload)
#   <prefix>-redis     the cache (db 1) and the state (db 2: presence, the breaker's counters) - its own instance
#   <prefix>-mercure   the Mercure image production runs (same digest), anonymous subscribers allowed
#   <prefix>-store     the primary evidence store (Garage, path-style, region us-east-1), bucket <prefix>-primary - key
#                      and bucket from GARAGE_DEFAULT_*, the bucket's CORS rule for the site's origin by the app's command
#                      (MinIO until 2026-11: its image is gone from Docker Hub)
#   <prefix>-garage    the second store (Garage, path-style; bucket + key made with the garage CLI)
#
# Usage: DATABASE_URL=postgresql://…/<db>_test… local-stack.sh up
#        local-stack.sh down|reload-app|status|stats|block-primary|unblock-primary|console <command…>
#   - the database must be a throwaway copy (named …_test_<suffix>, e.g. a copy of a test database's template) - never
#     the dev database, never a test suite's own
#   - APP_DIR (default: this repository) is mounted at /app; VENDOR_DIR / BUILD_DIR default to its vendor/ and
#     public/build/ (a worktree without them: point both at the main checkout's)
#   - generated secrets and configuration live in out/stack-<prefix>/ (gitignored), the stack's own internal API token
#     among them (seed.mjs reads it there; INTERNAL_API_REVIEWER_PLAYER_ID: the fixtures' admin unless set)
#   - VIDEO_ENV_FILE: an env file with the three REALTIMEKIT_* keys of a development RealtimeKit app (read by Docker
#     straight from where it lives - never copied, never printed); without it the stack has no live video
#   - every container has a CPU and memory cap (WEB_CPUS / WEB_MEMORY for the web container; a shared Mac)
set -euo pipefail

PREFIX="${NAME_PREFIX:-online-load}"
NETWORK="${NETWORK:-speedpuzzlingcz_default}"
DIR="$(cd "$(dirname "$0")" && pwd)"
APP_DIR="${APP_DIR:-$(cd "$DIR/../.." && pwd)}"
VENDOR_DIR="${VENDOR_DIR:-$APP_DIR/vendor}"
BUILD_DIR="${BUILD_DIR:-$APP_DIR/public/build}"
WORKERS="${WORKERS:-32}"
STATE_DIR="$DIR/out/stack-$PREFIX"
WEB_CPUS="${WEB_CPUS:-4}"
WEB_MEMORY="${WEB_MEMORY:-4g}"
# The fixtures' admin (tests/DataFixtures/PlayerFixture.php PLAYER_ADMIN): the internal API adds events as this player
REVIEWER_PLAYER_ID="${INTERNAL_API_REVIEWER_PLAYER_ID:-018d0000-0000-0000-0000-000000000003}"
VIDEO_ENV_FILE="${VIDEO_ENV_FILE:-}"
SMALL_CAP=(--cpus 1 --memory 512m)

# The app's containers: the stack's env file, then the video keys when given (a later --env-file wins) - bash 3.2
# (macOS) has no mapfile, so a fixed array
ENV_FILES=(--env-file "$STATE_DIR/app.env")

if [ -n "$VIDEO_ENV_FILE" ]; then
  [ -r "$VIDEO_ENV_FILE" ] || { echo "local-stack.sh: VIDEO_ENV_FILE is not readable" >&2; exit 1; }
  ENV_FILES+=(--env-file "$VIDEO_ENV_FILE")
fi

PHP_IMAGE="${PHP_IMAGE:-ghcr.io/myspeedpuzzling/web-base-php85:main}"
# Production's hub (lily.srv: dunglas/mercure v1.1.6 = Mercure 1.1.6, protocol 1.0)
MERCURE_IMAGE="${MERCURE_IMAGE:-dunglas/mercure@sha256:27845c71dd26878bfb77bb0723fd3ea26e55d07ad0025b1c0948533ac30a5afc}"
REDIS_IMAGE="${REDIS_IMAGE:-redis:7.2}"
GARAGE_IMAGE="${GARAGE_IMAGE:-dxflrs/garage:v2.6.0}"

WEB="$PREFIX-web"
CONSUMER="$PREFIX-consumer"
REDIS="$PREFIX-redis"
MERCURE="$PREFIX-mercure"
STORE="$PREFIX-store"
GARAGE="$PREFIX-garage"
PRIMARY_BUCKET="$PREFIX-primary"
SECONDARY_BUCKET="$PREFIX-secondary"

die() {
  echo "local-stack.sh: $*" >&2
  exit 1
}

check_database() {
  [ -n "${DATABASE_URL:-}" ] || die "DATABASE_URL is required (a throwaway copy named …_test_<suffix>)"
  local name="${DATABASE_URL%%\?*}"
  name="${name##*/}"
  # A copy of its own: never the dev database, never a test suite's database or its template
  [[ "$name" =~ _test_[a-z0-9]+$ ]] || die "refusing database '$name': only a throwaway copy (…_test_<suffix>)"
  [[ "$name" != *_template ]] || die "refusing database '$name': a template is copied, never used"
}

secret() {
  openssl rand -hex 32
}

app_env_file() {
  # shellcheck disable=SC1091
  source "$STATE_DIR/secrets.env"
  local lock_dsn="${DATABASE_URL/postgresql:/postgresql+advisory:}"
  # Without the video keys the app's own empty value says "no live video"; with them the second env file holds them
  local video_line='REALTIMEKIT_APP_ID='
  [ -z "$VIDEO_ENV_FILE" ] || video_line='# REALTIMEKIT_* from VIDEO_ENV_FILE'
  # Real values here win over .env / .env.local (Symfony Dotenv never overrides set variables) - nothing of the
  # developer's own keys (Stripe, internal API, mailers) reaches these containers
  cat > "$STATE_DIR/app.env" <<EOF
APP_ENV=prod
APP_DEBUG=0
PHP_OPCACHE_VALIDATE_TIMESTAMPS=0
PHP_ZEND_ASSERTIONS=-1
APP_URL=http://$WEB:8080/
DATABASE_URL=$DATABASE_URL
LOCK_DSN=$lock_dsn
MESSENGER_TRANSPORT_DSN=doctrine://default
REDIS_CACHE_DSN=redis://$REDIS:6379/1
REDIS_STATE_DSN=redis://$REDIS:6379/2
MERCURE_URL=http://$MERCURE/.well-known/mercure
MERCURE_PUBLIC_URL=http://$MERCURE/.well-known/mercure
MERCURE_JWT_SECRET=$MERCURE_SECRET
S3_ENDPOINT=http://$STORE:3900
S3_REGION=us-east-1
S3_BUCKET=$PRIMARY_BUCKET
S3_ACCESS_KEY=$STORE_KEY_ID
S3_SECRET_KEY=$STORE_SECRET
UPLOADS_BASE_URL=http://$STORE:3900/$PRIMARY_BUCKET
ONLINE_MEDIA_PUBLIC_ENDPOINT=http://$STORE:3900
ONLINE_MEDIA_SECONDARY_ENDPOINT=http://$GARAGE:3900
ONLINE_MEDIA_SECONDARY_REGION=garage
ONLINE_MEDIA_SECONDARY_BUCKET=$SECONDARY_BUCKET
ONLINE_MEDIA_SECONDARY_ACCESS_KEY=${GARAGE_KEY_ID:-}
ONLINE_MEDIA_SECONDARY_SECRET_KEY=${GARAGE_SECRET_KEY:-}
ONLINE_MEDIA_SECONDARY_PATH_STYLE=1
UPLOAD_SPOOL_DIR=/var/spool/online-load
TRUSTED_PROXIES=PRIVATE_SUBNETS
SENTRY_DSN=
MAILER_TRANSACTIONAL_DSN=null://null
MAILER_NOTIFICATIONS_DSN=null://null
LISTMONK_API_TOKEN=
STRIPE_API_KEY=
STRIPE_WEBHOOK_SECRET=
INTERNAL_API_TOKEN=$INTERNAL_API_TOKEN
INTERNAL_API_REVIEWER_PLAYER_ID=$REVIEWER_PLAYER_ID
$video_line
EOF
}

php_run() {
  # A one-off PHP command with the stack's environment (cache warm-up, the app's console commands)
  # -i: a command may read stdin (myspeedpuzzling:review-account:create takes its JSON there)
  docker run --rm -i --name "$PREFIX-php-$$" --network "$NETWORK" \
    "${ENV_FILES[@]}" --cpus 2 --memory 2g \
    -v "$APP_DIR:/app" -v "$VENDOR_DIR:/app/vendor:ro" -v "$BUILD_DIR:/app/public/build:ro" \
    -w /app --entrypoint php "$PHP_IMAGE" "$@"
}

wait_for() {
  local what="$1"
  shift

  for _ in $(seq 1 60); do
    if "$@" > /dev/null 2>&1; then
      return 0
    fi
    sleep 1
  done

  die "$what did not come up"
}

up() {
  check_database
  [ -d "$VENDOR_DIR" ] || die "no vendor/ at $VENDOR_DIR (set VENDOR_DIR)"
  mkdir -p "$STATE_DIR"

  if [ ! -f "$STATE_DIR/secrets.env" ]; then
    cat > "$STATE_DIR/secrets.env" <<EOF
MERCURE_SECRET=$(secret)
STORE_KEY_ID=loadtest
STORE_SECRET=$(secret)
GARAGE_RPC_SECRET=$(secret)
GARAGE_ADMIN_TOKEN=$(secret)
EOF
  fi
  # A state directory from before the primary store was Garage
  if ! grep -q '^STORE_SECRET=' "$STATE_DIR/secrets.env"; then
    printf 'STORE_KEY_ID=loadtest\nSTORE_SECRET=%s\n' "$(secret)" >> "$STATE_DIR/secrets.env"
  fi
  # The stack's own internal API token (seed.mjs --target local reads it here) - a state directory from before it
  if ! grep -q '^INTERNAL_API_TOKEN=' "$STATE_DIR/secrets.env"; then
    printf 'INTERNAL_API_TOKEN=%s\n' "$(secret)" >> "$STATE_DIR/secrets.env"
  fi
  chmod 600 "$STATE_DIR/secrets.env"

  # shellcheck disable=SC1091
  source "$STATE_DIR/secrets.env"

  cat > "$STATE_DIR/garage.toml" <<EOF
metadata_dir = "/tmp/garage/meta"
data_dir = "/tmp/garage/data"
db_engine = "sqlite"
replication_factor = 1
rpc_bind_addr = "[::]:3901"
rpc_public_addr = "127.0.0.1:3901"
rpc_secret = "$GARAGE_RPC_SECRET"

[s3_api]
s3_region = "garage"
api_bind_addr = "[::]:3900"

[admin]
api_bind_addr = "[::]:3903"
admin_token = "$GARAGE_ADMIN_TOKEN"
EOF

  docker run -d --name "$REDIS" --network "$NETWORK" "${SMALL_CAP[@]}" "$REDIS_IMAGE" redis-server --save "" --appendonly no > /dev/null

  docker run -d --name "$MERCURE" --network "$NETWORK" "${SMALL_CAP[@]}" \
    -e SERVER_NAME=:80 \
    -e MERCURE_PUBLISHER_JWT_KEY="$MERCURE_SECRET" \
    -e MERCURE_SUBSCRIBER_JWT_KEY="$MERCURE_SECRET" \
    -e MERCURE_TRUSTED_ISSUERS="https://myspeedpuzzling.com" \
    -e GLOBAL_OPTIONS="metrics" \
    -e MERCURE_EXTRA_DIRECTIVES=$'cors_origins http://'"$WEB"$':8080\nanonymous' \
    "$MERCURE_IMAGE" > /dev/null

  # The primary: the same configuration in the region the app signs with, key + bucket from GARAGE_DEFAULT_*
  sed 's/^s3_region = .*/s3_region = "us-east-1"/' "$STATE_DIR/garage.toml" > "$STATE_DIR/store.toml"
  docker run -d --name "$STORE" --network "$NETWORK" "${SMALL_CAP[@]}" \
    -v "$STATE_DIR/store.toml:/etc/garage.toml:ro" \
    -e GARAGE_DEFAULT_ACCESS_KEY="$STORE_KEY_ID" -e GARAGE_DEFAULT_SECRET_KEY="$STORE_SECRET" \
    -e GARAGE_DEFAULT_BUCKET="$PRIMARY_BUCKET" \
    "$GARAGE_IMAGE" /garage server --single-node --default-bucket > /dev/null

  docker run -d --name "$GARAGE" --network "$NETWORK" "${SMALL_CAP[@]}" \
    -v "$STATE_DIR/garage.toml:/etc/garage.toml:ro" \
    "$GARAGE_IMAGE" /garage server --single-node > /dev/null

  wait_for "the primary store" docker exec "$STORE" /garage bucket info "$PRIMARY_BUCKET"

  wait_for "Garage" docker exec "$GARAGE" /garage bucket list
  docker exec "$GARAGE" /garage bucket create "$SECONDARY_BUCKET" > /dev/null
  local key
  key="$(docker exec "$GARAGE" /garage key create "$PREFIX-key")"
  GARAGE_KEY_ID="$(printf '%s\n' "$key" | sed -n 's/^Key ID:[[:space:]]*//p' | head -1)"
  GARAGE_SECRET_KEY="$(printf '%s\n' "$key" | sed -n 's/^Secret key:[[:space:]]*//p' | head -1)"
  [ -n "$GARAGE_KEY_ID" ] && [ -n "$GARAGE_SECRET_KEY" ] || die "could not read the Garage key: $key"
  docker exec "$GARAGE" /garage bucket allow --read --write --owner "$SECONDARY_BUCKET" --key "$PREFIX-key" > /dev/null

  app_env_file

  # The production cache, built once before the workers start (they would race to build it)
  php_run bin/console cache:clear --no-warmup > /dev/null
  php_run bin/console cache:warmup > /dev/null
  # The browser's presigned PUTs into the primary from the site's origin (APP_URL) - production's bucket has the same rule
  php_run bin/console myspeedpuzzling:online-media:cors --apply > /dev/null

  docker run -d --name "$WEB" --network "$NETWORK" \
    "${ENV_FILES[@]}" --cpus "$WEB_CPUS" --memory "$WEB_MEMORY" \
    -e FRANKENPHP_WORKER=1 \
    -e "FRANKENPHP_CONFIG=$(printf 'worker {\n    file /app/public/index.php\n    num %s\n}\nmax_wait_time 30s\nmax_requests 500' "$WORKERS")" \
    -v "$APP_DIR:/app" -v "$VENDOR_DIR:/app/vendor:ro" -v "$BUILD_DIR:/app/public/build:ro" \
    "$PHP_IMAGE" > /dev/null

  # --no-healthcheck: the image's check asks Caddy's metrics (:2019), which a consumer does not run - it was always
  # "unhealthy" while consuming fine
  docker run -d --name "$CONSUMER" --network "$NETWORK" --no-healthcheck \
    "${ENV_FILES[@]}" --cpus 1 --memory 1g \
    -v "$APP_DIR:/app" -v "$VENDOR_DIR:/app/vendor:ro" -v "$BUILD_DIR:/app/public/build:ro" \
    -w /app --entrypoint php "$PHP_IMAGE" bin/console messenger:consume async --time-limit=7200 --memory-limit=256M > /dev/null

  wait_for "the web container" docker exec "$WEB" curl -fsS http://localhost:8080/-/health-check/container
  status
}

down() {
  # One container per command, with its anonymous volumes - nothing else
  for name in "$CONSUMER" "$WEB" "$GARAGE" "$STORE" "$MERCURE" "$REDIS"; do
    if docker container inspect "$name" > /dev/null 2>&1; then
      docker rm -f -v "$name" > /dev/null
      echo "removed $name"
    fi
  done
}

# After a code change: the production cache again, the workers and the consumer started anew (OPcache never looks at
# the files' timestamps in production mode)
reload_app() {
  [ -f "$STATE_DIR/app.env" ] || die "no stack - run up first"
  php_run bin/console cache:clear --no-warmup > /dev/null
  php_run bin/console cache:warmup > /dev/null
  docker restart "$WEB" "$CONSUMER" > /dev/null
  wait_for "the web container" docker exec "$WEB" curl -fsS http://localhost:8080/-/health-check/container
  status
}

status() {
  docker ps -a --filter "name=^$PREFIX-" --format 'table {{.Names}}\t{{.Status}}\t{{.Image}}'
}

stats() {
  docker stats --no-stream --format 'table {{.Name}}\t{{.CPUPerc}}\t{{.MemUsage}}\t{{.NetIO}}' \
    "$WEB" "$CONSUMER" "$REDIS" "$MERCURE" "$STORE" "$GARAGE"
}

case "${1:-}" in
  up) up ;;
  down) down ;;
  reload-app) reload_app ;;
  # The app's console with the stack's environment, e.g. `console myspeedpuzzling:online-media:cors --store secondary`
  console)
    [ -f "$STATE_DIR/app.env" ] || die "no stack - run up first"
    shift
    php_run bin/console "$@"
    ;;
  status) status ;;
  stats) stats ;;
  # The primary store "down": stopped (connections refused). `unblock-primary` starts the same container again -
  # its data and bucket are kept
  block-primary) docker stop "$STORE" > /dev/null && echo "$STORE stopped" ;;
  unblock-primary) docker start "$STORE" > /dev/null && echo "$STORE started" ;;
  *) die "usage: local-stack.sh up|down|reload-app|status|stats|block-primary|unblock-primary|console <command…>" ;;
esac
