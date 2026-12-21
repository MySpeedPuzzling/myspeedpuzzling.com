#!/usr/bin/env bash
# The fake camera of the browser runner (load-test.md §3.2): a synthetic clip Chromium loops as the camera
# (--use-file-for-fake-video-capture) and a silent track as the microphone. Made-up pixels only - no photo of anybody.
#
#   input/clip.y4m     1280 × 720, 30 fps, 5 s: testsrc2 (moving colour bars, a counter) + noise on every frame, so the
#                      encoder works about as hard as on a real table - a still picture would understate the load.
#                      30 fps at the source: the puzzle camera's main layer is capped at 24 by the page itself
#                      (realtimekit_session.js cameraLayers()), the host's at 30. ~207 MB raw.
#   input/silence.wav  5 s, 48 kHz mono, silent
#
# Usage: tools/online-load/make-clip.sh   (ffmpeg on the PATH; cloud/bootstrap.sh installs it)
set -euo pipefail

DIR="$(cd "$(dirname "$0")" && pwd)"
mkdir -p "$DIR/input"
command -v ffmpeg > /dev/null || { echo "make-clip.sh: ffmpeg is not installed" >&2; exit 2; }

ffmpeg -hide_banner -loglevel error -y \
  -f lavfi -i "testsrc2=size=1280x720:rate=30,noise=alls=24:allf=t+u" \
  -t 5 -pix_fmt yuv420p "$DIR/input/clip.y4m"

ffmpeg -hide_banner -loglevel error -y \
  -f lavfi -i "anullsrc=r=48000:cl=mono" -t 5 "$DIR/input/silence.wav"

ls -l "$DIR/input/clip.y4m" "$DIR/input/silence.wav"
