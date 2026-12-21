#!/usr/bin/env bash
# The fake camera of the browser runner (load-test.md §3.2): a synthetic clip Chromium loops as the camera
# (--use-file-for-fake-video-capture) and a silent track as the microphone. Made-up pixels only - no photo of anybody.
#
#   input/clip.y4m     1280 × 720, 30 fps, 5 s, ~207 MB raw: a still, finely detailed "table" (one frame of heavy noise
#                      on green, held) with a moving test pattern in its middle (the hands). Like a real table: lots of
#                      detail that stays put, motion in one part. It fills the puzzle camera's main layer to its
#                      bitrate cap (~900 kbit/s) at the full 24 fps the page allows.
#                      Measured 2026-12-21: noise that changes every frame (the first recipe) is incompressible - the
#                      encoder keeps the cap by dropping frames (17 fps, qualityLimitationReason "none") whatever the
#                      CPU; a plain test pattern also fills the cap at 24 fps. Never use frame-to-frame noise.
#   input/silence.wav  5 s, 48 kHz mono, silent (every browser's microphone)
#   input/tone.wav     5 s, 48 kHz mono, 440 Hz at 30 % (the stage host's microphone - browsers/run.mjs --stage)
#
# Usage: tools/online-load/make-clip.sh   (ffmpeg on the PATH; cloud/bootstrap.sh installs it)
set -euo pipefail

DIR="$(cd "$(dirname "$0")" && pwd)"
mkdir -p "$DIR/input"
command -v ffmpeg > /dev/null || { echo "make-clip.sh: ffmpeg is not installed" >&2; exit 2; }

ffmpeg -hide_banner -loglevel error -y \
  -f lavfi -i "color=c=0x4f6d3a:s=1280x720:r=30:d=1,noise=alls=60:allf=u,trim=end_frame=1,loop=loop=149:size=1:start=0,setpts=N/30/TB" \
  -f lavfi -i "testsrc2=size=640x360:rate=30:duration=5" \
  -filter_complex "[0][1]overlay=x=320:y=180:shortest=1,format=yuv420p" \
  -t 5 "$DIR/input/clip.y4m"

ffmpeg -hide_banner -loglevel error -y \
  -f lavfi -i "anullsrc=r=48000:cl=mono" -t 5 "$DIR/input/silence.wav"

# The stage host's microphone (an input - every browser's own output stays muted): a quiet 440 Hz tone, so its
# sending shows energy that silence would not
ffmpeg -hide_banner -loglevel error -y \
  -f lavfi -i "sine=frequency=440:sample_rate=48000:duration=5" -af "volume=0.3" -ac 1 "$DIR/input/tone.wav"

ls -l "$DIR/input/clip.y4m" "$DIR/input/silence.wav" "$DIR/input/tone.wav"
