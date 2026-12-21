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
# Usage (as root):  REF=online-load-test-plan bash bootstrap.sh
#   REPO   https://github.com/MySpeedPuzzling/myspeedpuzzling.com.git
#   REF    the branch or commit with the tools (main once merged)
#   NODE_VERSION  24.24.0 (checked against nodejs.org's SHASUMS256.txt)
set -euo pipefail

REPO="${REPO:-https://github.com/MySpeedPuzzling/myspeedpuzzling.com.git}"
REF="${REF:-main}"
NODE_VERSION="${NODE_VERSION:-24.24.0}"
BASE=/srv/load
TOOLS="$BASE/msp/tools/online-load"

[ "$(id -u)" = 0 ] || { echo "bootstrap.sh: run as root" >&2; exit 1; }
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
if [ -d "$BASE/msp/.git" ]; then
  git -C "$BASE/msp" fetch --depth 1 origin "$REF"
  git -C "$BASE/msp" checkout -q FETCH_HEAD
else
  git clone -q --depth 1 --branch "$REF" "$REPO" "$BASE/msp" 2>/dev/null \
    || { git clone -q --depth 1 "$REPO" "$BASE/msp" && git -C "$BASE/msp" fetch -q --depth 1 origin "$REF" && git -C "$BASE/msp" checkout -q FETCH_HEAD; }
fi

cd "$TOOLS"
npm ci --no-audit --no-fund --omit=dev
# The full Chromium (the runner uses its new headless mode) and every library it needs
npx --yes playwright-core install --with-deps chromium

bash build-k6.sh
bash make-clip.sh
docker run --rm -v "$TOOLS:/work" -w /work --entrypoint php ghcr.io/myspeedpuzzling/web-base-php85:main make-media.php input

chronyc -a makestep > /dev/null 2>&1 || true
echo
echo "Ready: $(nproc) vCPU, $(free -h | awk '/^Mem:/ {print $2}') RAM, node $(node --version), k6 $("$TOOLS/.bin/k6" version 2>/dev/null | head -1)"
echo "Clock: $(chronyc tracking 2>/dev/null | awk -F': ' '/System time/ {print $2}')"
echo "Next: copy input/roster.json here (scp, mode 0600), then run the commands of load-test.md §5 from $TOOLS with NODE_SH_DIRECT=1."
