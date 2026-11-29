#!/usr/bin/env bash
#
# Copies this checkout's OLD local object storage (MinIO's data in .docker-data/minio-data, used until 2026-11) into the
# Garage the stack uses now (compose service `garage`, data in .docker-data/garage), and verifies the copy.
#
#   tools/migrate-local-minio-to-garage.sh
#
# MinIO keeps objects in its own format (xl.meta + parts), not as plain files, so the copy goes through the S3 API of
# a running MinIO: the script
#   1. stops and removes the stack's old `minio` container if it still exists (the container only - its data stays),
#   2. starts MinIO under a private name on the project's network on the old data (no published port),
#   3. starts the `garage` service (which creates the key and the bucket on its first start),
#   4. copies every object of the bucket with rclone (copy, never sync: nothing is ever deleted on either side),
#   5. checks every object on both sides by size and MD5 (`rclone check --one-way`) and prints both totals,
#   6. stops the private MinIO.
#
# Safe to run again (rclone copies only what is missing or different). .docker-data/minio-data is only read - delete it
# yourself once the site shows your images.
#
# The MinIO image: minio/minio is no longer on Docker Hub - this uses the copy cached on this machine (MINIO_IMAGE,
# default minio/minio:latest). Without one, try MINIO_IMAGE=cgr.dev/chainguard/minio (Chainguard's free rebuild of
# the same code - not tested here).
#
# LOCAL ONLY: the Docker daemon of this machine and the development credentials of compose.yml / .env.

set -euo pipefail

cd "$(dirname "$0")/.."

MINIO_IMAGE="${MINIO_IMAGE:-minio/minio:latest}"
RCLONE_IMAGE="${RCLONE_IMAGE:-rclone/rclone:1.71.2}"
BUCKET="puzzle"
DATA_DIR="$PWD/.docker-data/minio-data"

PROJECT="$(docker compose config --format json | sed -n 's/^ *"name": "\([^"]*\)".*/\1/p' | head -1)"
[[ -n "$PROJECT" ]] || { echo "Could not read the compose project name" >&2; exit 1; }
NETWORK="${PROJECT}_default"
MINIO="${PROJECT}-minio-migrate"

die() { echo "!! $*" >&2; exit 1; }

[[ -d "$DATA_DIR/$BUCKET" ]] || die "No MinIO data in $DATA_DIR - nothing to copy."
docker image inspect "$MINIO_IMAGE" > /dev/null 2>&1 || docker pull "$MINIO_IMAGE" > /dev/null \
    || die "MinIO image $MINIO_IMAGE is not on this machine and cannot be pulled - try MINIO_IMAGE=cgr.dev/chainguard/minio"

ENV_FILE="$(mktemp)"
cleanup() {
    rm -f "$ENV_FILE"
    docker rm -f "$MINIO" > /dev/null 2>&1 || true
}
trap cleanup EXIT

echo "== 1. The stack's old minio container (its data stays)"
OLD="$(docker ps -aq --filter "label=com.docker.compose.project=$PROJECT" --filter "label=com.docker.compose.service=minio")"
if [[ -n "$OLD" ]]; then
    docker rm -f $OLD > /dev/null
    echo "removed"
else
    echo "none"
fi

echo "== 2. MinIO on the old data ($MINIO_IMAGE)"
docker network inspect "$NETWORK" > /dev/null 2>&1 || docker network create "$NETWORK" > /dev/null
docker rm -f "$MINIO" > /dev/null 2>&1 || true
docker run -d --name "$MINIO" --network "$NETWORK" \
    -e MINIO_ROOT_USER=speedpuzzling -e MINIO_ROOT_PASSWORD=speedpuzzling \
    -v "$DATA_DIR:/data" "$MINIO_IMAGE" server /data > /dev/null

echo "== 3. Garage"
docker compose up -d garage

cat > "$ENV_FILE" <<EOF
RCLONE_CONFIG_SRC_TYPE=s3
RCLONE_CONFIG_SRC_PROVIDER=Minio
RCLONE_CONFIG_SRC_ENDPOINT=http://$MINIO:9000
RCLONE_CONFIG_SRC_REGION=global
RCLONE_CONFIG_SRC_ACCESS_KEY_ID=speedpuzzling
RCLONE_CONFIG_SRC_SECRET_ACCESS_KEY=speedpuzzling
RCLONE_CONFIG_DST_TYPE=s3
RCLONE_CONFIG_DST_PROVIDER=Other
RCLONE_CONFIG_DST_ENDPOINT=http://garage:3900
RCLONE_CONFIG_DST_REGION=global
RCLONE_CONFIG_DST_FORCE_PATH_STYLE=true
RCLONE_CONFIG_DST_ACCESS_KEY_ID=speedpuzzling
RCLONE_CONFIG_DST_SECRET_ACCESS_KEY=speedpuzzling-local-dev
EOF

rclone() {
    docker run --rm --network "$NETWORK" --env-file "$ENV_FILE" --entrypoint rclone "$RCLONE_IMAGE" "$@" 2>&1 \
        | grep -v 'Config file .* not found' || true
}

wait_for() {
    local remote="$1"
    for _ in $(seq 1 30); do
        if docker run --rm --network "$NETWORK" --env-file "$ENV_FILE" --entrypoint rclone "$RCLONE_IMAGE" \
            lsd "$remote:$BUCKET" --max-depth 1 > /dev/null 2>&1; then
            return 0
        fi
        sleep 1
    done
    die "$remote does not answer"
}
wait_for src
wait_for dst

OTHER_BUCKETS="$(rclone lsd src: | awk '{print $NF}' | grep -vx "$BUCKET" || true)"
[[ -z "$OTHER_BUCKETS" ]] || echo "!! MinIO has other buckets, not copied: $OTHER_BUCKETS"

echo "== 4. Copy (this takes a while for many GB)"
rclone copy "src:$BUCKET" "dst:$BUCKET" --transfers 16 --checkers 32 --stats 30s --stats-one-line

echo "== 5. Check"
CHECK="$(rclone check "src:$BUCKET" "dst:$BUCKET" --one-way --checkers 32)"
echo "$CHECK" | tail -4
echo "-- MinIO:";  rclone size "src:$BUCKET"
echo "-- Garage:"; rclone size "dst:$BUCKET"

if echo "$CHECK" | grep -q " 0 differences found"; then
    echo "== Done: every object is on Garage. .docker-data/minio-data was left as it was - delete it when you are happy."
else
    die "The check found differences (above) - run the script again, it copies only what is missing."
fi
