#!/bin/bash
# Draws the store pictures - App Store slides, Google Play pictures, banners, six languages - into out/ from the screenshots
# in captures/, which capture/capture.py takes (README "The store pictures on a new computer").
#   tools/store-assets/build.sh             draw, change nothing else
#   tools/store-assets/build.sh --install   draw and write them into ios/fastlane and android/fastlane
#   tools/store-assets/build.sh --banners   only the Google Play banners, no screenshots needed (also with --install)
set -euo pipefail
cd "$(dirname "$0")"
ios=() android=() banners=
for arg in "$@"; do
    case "$arg" in
        --install) ios=(--install ../../ios/fastlane/screenshots) android=(--install) ;;
        --banners) banners=1 ;;
        *) echo "Unknown: $arg" >&2; exit 1 ;;
    esac
done
[ -x .venv/bin/python ] || ./setup.sh
py=(.venv/bin/python -B)
if [ -n "$banners" ]; then
    "${py[@]}" play.py --out out/android ${android[@]+"${android[@]}"}
    exit
fi
for needed in captures/ios/board.json captures/ios/ja/activity.png captures/android/ja/activity.png; do
    [ -f "$needed" ] || { echo "No $needed: take the screenshots first (README \"Take the screenshots\")." >&2; exit 1; }
done
"${py[@]}" slides.py --captures captures/ios --out out/ios ${ios[@]+"${ios[@]}"}
"${py[@]}" play.py --captures captures/android --out out/android ${android[@]+"${android[@]}"}
