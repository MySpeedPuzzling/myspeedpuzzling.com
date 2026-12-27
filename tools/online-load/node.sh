#!/usr/bin/env bash
# Runs a Node script of tools/online-load (seed.mjs, browsers/run.mjs) where it can reach its target:
#   - on a load generator (a cloud box, cloud/bootstrap.sh): straight with the box's node - NODE_SH_DIRECT=1;
#   - locally (the default): in a container on the local stack's Docker network, so http://<prefix>-web:8080 resolves.
#     browsers/run.mjs gets the Playwright image (Chromium inside), anything else node:24-alpine.
#
# Usage: tools/online-load/node.sh seed.mjs create --participants 5
#        tools/online-load/node.sh browsers/run.mjs --cameras 3 --hosts 1 --spectators 1
# The environment the scripts read is passed by name (`docker -e NAME`: the value never on a command line): TARGET,
# NAME_PREFIX, ALLOW_PRODUCTION, BASE_URL, the internal API tokens, HOST_EMAIL / HOST_PASSWORD, STAGE_HOST_EMAIL / STAGE_HOST_PASSWORD.
set -euo pipefail

DIR="$(cd "$(dirname "$0")" && pwd)"
# A load generator's settings (cloud/bootstrap.sh: NODE_SH_DIRECT=1) - read here, a plain `ssh box cmd` reads no profile
if [ -f "$DIR/.box.env" ]; then . "$DIR/.box.env"; fi
SCRIPT="${1:-}"
[ -n "$SCRIPT" ] || { echo "node.sh: which script? (seed.mjs, browsers/run.mjs)" >&2; exit 2; }
shift

if [ "${NODE_SH_DIRECT:-0}" = 1 ]; then
  cd "$DIR"
  exec node "$SCRIPT" "$@"
fi

NAME_PREFIX="${NAME_PREFIX:-online-load}"
NETWORK="${NETWORK:-speedpuzzlingcz_default}"
PASS=()
for name in TARGET NAME_PREFIX ALLOW_PRODUCTION BASE_URL INTERNAL_API_TOKEN SANDBOX_INTERNAL_API_TOKEN HOST_EMAIL HOST_PASSWORD STAGE_HOST_EMAIL STAGE_HOST_PASSWORD; do
  [ -n "${!name:-}" ] && PASS+=(-e "$name")
done

case "$SCRIPT" in
  browsers/*)
    IMAGE="${PLAYWRIGHT_IMAGE:-mcr.microsoft.com/playwright:v1.66.1-noble}"
    # A shared Mac: a fixed cap for the whole runner (BROWSERS_CPUS / BROWSERS_MEMORY), Chromium's shared memory big
    # enough for its renderers
    LIMITS=(--cpus "${BROWSERS_CPUS:-6}" --memory "${BROWSERS_MEMORY:-8g}" --shm-size 2g --init)
    [ -d "$DIR/node_modules/playwright-core" ] || docker run --rm --name "$NAME_PREFIX-npm-$$" -u "$(id -u):$(id -g)" \
      -e HOME=/tmp -v "$DIR:/work" -w /work "$IMAGE" npm install --no-audit --no-fund --omit=dev > /dev/null
    ;;
  *)
    IMAGE="${NODE_IMAGE:-node:24-alpine}"
    LIMITS=(--cpus 1 --memory 512m)
    ;;
esac

exec docker run --rm --name "$NAME_PREFIX-node-$$" --network "$NETWORK" \
  -u "$(id -u):$(id -g)" -e HOME=/tmp \
  "${LIMITS[@]}" \
  ${PASS[@]+"${PASS[@]}"} \
  -v "$DIR:/work" -w /work \
  "$IMAGE" node "$SCRIPT" "$@"
