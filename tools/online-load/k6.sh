#!/usr/bin/env bash
# Runs a load script in the grafana/k6 image with the k6 binary build-k6.sh made (k6 + the SSE extension).
#
# Usage: tools/online-load/k6.sh <run name> [-e TARGET=local|sandbox|production] -e … (README.md)
#   SCRIPT: participants (default: one round's phones) | evening (the whole evening: phones, second devices, hosts,
#           spectators - load-test.md §3.1)
#   input/  is mounted at /input (roster.json from seed.mjs, or links.csv; photo.jpg, burst.bin, burst.json -
#           gitignored)
#   out/<run name>/ receives report.md and summary.json (gitignored)
#   NETWORK: the Docker network to run on (default: the local stack's speedpuzzlingcz_default; bridge for the sandbox
#            and production)
#
# The target is checked twice: here (production only with ALLOW_PRODUCTION=yes in the environment AND -e
# ALLOW_PRODUCTION=yes, inside 05:00-07:00 Prague time) and by the script itself (lib/target.js, which also checks
# that the run ends before 07:00).
set -euo pipefail

DIR="$(cd "$(dirname "$0")" && pwd)"
# A load generator's settings (cloud/bootstrap.sh: the images by digest) - read here, a plain `ssh box cmd` reads no profile
if [ -f "$DIR/.box.env" ]; then . "$DIR/.box.env"; fi
NAME="${1:-}"
shift || true

case "$NAME" in
  '' | *[!a-zA-Z0-9_-]*) echo "k6.sh: the first argument is the run's name ([a-zA-Z0-9_-]+)" >&2; exit 2 ;;
esac

SCRIPT="${SCRIPT:-participants}"
case "$SCRIPT" in
  participants | evening) ;;
  *) echo "k6.sh: SCRIPT is participants or evening" >&2; exit 2 ;;
esac

TARGET=local
for arg in "$@"; do
  case "$arg" in
    TARGET=*) TARGET="${arg#TARGET=}" ;;
  esac
done

if [ "$TARGET" = production ]; then
  [ "${ALLOW_PRODUCTION:-}" = yes ] || { echo "k6.sh: TARGET=production needs ALLOW_PRODUCTION=yes in the environment (and Jan's OK for this run)" >&2; exit 2; }
  HOUR="$(TZ=Europe/Prague date +%H)"
  case "$HOUR" in
    05 | 06) ;;
    *) echo "k6.sh: production load runs only between 05:00 and 07:00 Prague time (it is $(TZ=Europe/Prague date +%H:%M) there)" >&2; exit 2 ;;
  esac
fi

DEFAULT_NETWORK=speedpuzzlingcz_default
[ "$TARGET" = local ] || DEFAULT_NETWORK=bridge
NETWORK="${NETWORK:-$DEFAULT_NETWORK}"
K6_IMAGE="${K6_IMAGE:-grafana/k6:2.3.0}"
NAME_PREFIX="${NAME_PREFIX:-online-load}"

[ -x "$DIR/.bin/k6" ] || { echo "k6.sh: no $DIR/.bin/k6 - run build-k6.sh first" >&2; exit 2; }

if [ "$SCRIPT" = participants ]; then
  [ -f "$DIR/input/links.csv" ] || [[ " $* " == *" LINKS="* ]] || { echo "k6.sh: no input/links.csv (README.md: the links page's CSV)" >&2; exit 2; }
else
  [ -f "$DIR/input/roster.json" ] || [[ " $* " == *" LINKS="* ]] || [[ " $* " == *" ROSTER="* ]] || { echo "k6.sh: no input/roster.json (seed.mjs create)" >&2; exit 2; }
fi

mkdir -p "$DIR/out/$NAME"

# k6 keeps a resolved name for 5 minutes; K6_DNS="ttl=0" resolves every request (a stopped store then fails at once)
DNS=()
[ -n "${K6_DNS:-}" ] && DNS=(-e "K6_DNS=$K6_DNS")

# The host's password reaches k6 from this environment only - `docker -e NAME` passes the value without putting it on
# a command line (k6 reads the container's environment into __ENV)
SECRETS=()
[ -n "${HOST_PASSWORD:-}" ] && SECRETS=(-e HOST_PASSWORD)

# No usage report, no extension download: the binary has what the script imports. The local stack's name prefix goes
# in, so TARGET=local finds http://<prefix>-web:8080
exec docker run --rm --name "$NAME_PREFIX-k6-$NAME" --network "$NETWORK" \
  -u "$(id -u):$(id -g)" \
  --cpus "${K6_CPUS:-4}" --memory "${K6_MEMORY:-4g}" \
  -v "$DIR:/scripts:ro" \
  -v "$DIR/input:/input:ro" \
  -v "$DIR/out/$NAME:/out" \
  -v "$DIR/.bin/k6:/usr/local/bin/k6-sse:ro" \
  -e K6_AUTO_EXTENSION_RESOLUTION=false \
  -e K6_NO_USAGE_REPORT=true \
  ${DNS[@]+"${DNS[@]}"} \
  ${SECRETS[@]+"${SECRETS[@]}"} \
  --entrypoint /usr/local/bin/k6-sse \
  "$K6_IMAGE" run --quiet -e OUT=/out -e "NAME_PREFIX=$NAME_PREFIX" "$@" "/scripts/$SCRIPT.js"
