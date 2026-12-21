#!/usr/bin/env bash
# A fresh Ubuntu 24.04 server made into a load generator of the online venue (load-test.md §4, §5 step 8) - no
# Ansible, no cloud API: whoever rented the box (Jan, or Claude with his OK) runs this once as root, by hand or as
# cloud-init user data (cloud-init.yaml next to this file). It never asks for a secret and stores none: the personal
# links (input/roster.json) and the host's password come later, by scp / the environment, from the operator.
#
# What it installs and leaves:
#   - Docker (k6 runs in grafana/k6 with the SSE build of build-k6.sh), Node 24 (the browser runner, seed.mjs),
#     Chromium + its system libraries through playwright-core (the version package-lock.json pins), ffmpeg (the clip),
#     chrony (the clock: the clock-offset numbers assume an NTP-synced box)
#   - the public repository at REF in /srv/load/msp, the k6 binary built, input/ with the clip, the silence and the
#     synthetic photo + burst (make-clip.sh, make-media.php - made-up pixels)
#   - limits for many browsers and connections: nofile 1048576, a wider local port range, somaxconn
#
# Usage (as root):  REF=<40-character commit SHA> bash bootstrap.sh
#   REPO   https://github.com/MySpeedPuzzling/myspeedpuzzling.com.git
#   REF    the exact commit with the tools - a SHA, never a branch: every box of a run gets the same code, and a push
#          to the branch while the boxes boot changes nothing (on the Mac: git rev-parse origin/<branch>)
#   NODE_VERSION  24.24.0 (checked against nodejs.org's SHASUMS256.txt)
#   MEDIA_IMAGE   the site's PHP image by digest (GD, for make-media.php) - pinned, not :main
set -euo pipefail

REPO="${REPO:-https://github.com/MySpeedPuzzling/myspeedpuzzling.com.git}"
REF="${REF:-}"
NODE_VERSION="${NODE_VERSION:-24.24.0}"
MEDIA_IMAGE="${MEDIA_IMAGE:-ghcr.io/myspeedpuzzling/web-base-php85@sha256:fb8b9a86a391950c94e0b83aa96b9159e324dc7062efb0f7dedd4377e78e1ac6}"
BASE=/srv/load
TOOLS="$BASE/msp/tools/online-load"

[ "$(id -u)" = 0 ] || { echo "bootstrap.sh: run as root" >&2; exit 1; }
[[ "$REF" =~ ^[0-9a-f]{40}$ ]] || { echo "bootstrap.sh: REF must be a full 40-character commit SHA, not \"$REF\"" >&2; exit 1; }
. /etc/os-release
[ "${ID:-}" = ubuntu ] || echo "bootstrap.sh: written for Ubuntu 24.04, this is ${PRETTY_NAME:-unknown} - going on" >&2

export DEBIAN_FRONTEND=noninteractive
apt-get update -q
apt-get install -y -q ca-certificates curl git jq xz-utils ffmpeg chrony docker.io
systemctl enable --now docker chrony

# Node from nodejs.org, checked against its published checksums
ARCH="$(dpkg --print-architecture)"
case "$ARCH" in
  amd64) NODE_ARCH=x64 ;;
  arm64) NODE_ARCH=arm64 ;;
  *) echo "bootstrap.sh: no Node build for $ARCH" >&2; exit 1 ;;
esac
NODE_TAR="node-v$NODE_VERSION-linux-$NODE_ARCH.tar.xz"
if ! node --version 2>/dev/null | grep -q "^v$NODE_VERSION$"; then
  cd /tmp
  curl -fsSLO "https://nodejs.org/dist/v$NODE_VERSION/$NODE_TAR"
  curl -fsSLO "https://nodejs.org/dist/v$NODE_VERSION/SHASUMS256.txt"
  grep " $NODE_TAR\$" SHASUMS256.txt | sha256sum -c -
  tar -xJf "$NODE_TAR" -C /usr/local --strip-components=1
  rm -f "$NODE_TAR" SHASUMS256.txt
fi

# Many browsers, many connections
cat > /etc/security/limits.d/90-load.conf <<'EOF'
* soft nofile 1048576
* hard nofile 1048576
root soft nofile 1048576
root hard nofile 1048576
EOF
cat > /etc/sysctl.d/90-load.conf <<'EOF'
net.ipv4.ip_local_port_range = 10240 65535
net.core.somaxconn = 4096
net.ipv4.tcp_tw_reuse = 1
fs.inotify.max_user_instances = 8192
EOF
sysctl --system > /dev/null

# The tools at REF (public repository - nothing private on this box)
mkdir -p "$BASE"
# Exactly that commit (GitHub serves a commit by its SHA), checked after the checkout
if [ ! -d "$BASE/msp/.git" ]; then
  git init -q "$BASE/msp"
  git -C "$BASE/msp" remote add origin "$REPO"
fi
git -C "$BASE/msp" fetch -q --depth 1 origin "$REF"
git -C "$BASE/msp" checkout -q --detach FETCH_HEAD
[ "$(git -C "$BASE/msp" rev-parse HEAD)" = "$REF" ] || { echo "bootstrap.sh: checked out $(git -C "$BASE/msp" rev-parse HEAD), not $REF" >&2; exit 1; }

# The third-party images by digest too (multi-arch indexes, linux/amd64 inside - checked 2026-12-21) and the box's
# own node: k6.sh, build-k6.sh and node.sh read this file themselves (a plain `ssh box cmd` reads no profile). Defaults
# only: what the caller set already (`K6_IMAGE=… bash k6.sh …`) stays
cat > "$TOOLS/.box.env" <<'EOF'
export K6_IMAGE="${K6_IMAGE:-grafana/k6@sha256:2dd4756ec6e14e62778916e1eb850108e4b499304c02df56760fa0bdb0fba0b8}"
export XK6_IMAGE="${XK6_IMAGE:-grafana/xk6@sha256:2bf2f319554253656a00fa9224bc7b40bc401e45b9f04041074d62e39561c084}"
export NODE_SH_DIRECT="${NODE_SH_DIRECT:-1}"
EOF
. "$TOOLS/.box.env"

cd "$TOOLS"
npm ci --no-audit --no-fund --omit=dev
# The full Chromium (the runner uses its new headless mode) and every library it needs
npx --yes playwright-core install --with-deps chromium

bash build-k6.sh
bash make-clip.sh
docker run --rm -v "$TOOLS:/work" -w /work --entrypoint php "$MEDIA_IMAGE" make-media.php input

chronyc -a makestep > /dev/null 2>&1 || true
echo
echo "Ready: $(nproc) vCPU, $(free -h | awk '/^Mem:/ {print $2}') RAM, node $(node --version), k6 $("$TOOLS/.bin/k6" version 2>/dev/null | head -1)"
echo "Clock: $(chronyc tracking 2>/dev/null | awk -F': ' '/System time/ {print $2}')"
echo "Next: copy input/roster.json here (scp, mode 0600), then run the commands of load-test.md §5 from $TOOLS with NODE_SH_DIRECT=1."
