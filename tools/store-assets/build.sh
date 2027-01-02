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
# Two languages at a time, three side by side: a third of the time. Each part draws in a folder of its own (the backgrounds
# have the same names in every language)
draw() {
    local part="out/.part-$1"
    rm -rf "$part"
    "${py[@]}" slides.py --captures captures/ios --out "$part/ios" --locales "$@" ${ios[@]+"${ios[@]}"}
    # The iPad's five, once its screenshots were taken (capture/all.py --ipad)
    [ ! -d captures/ipad ] || "${py[@]}" slides.py --device ipad --captures captures/ipad --out "$part/ipad" --locales "$@" ${ios[@]+"${ios[@]}"}
    "${py[@]}" play.py --captures captures/android --out "$part/android" --locales "$@" ${android[@]+"${android[@]}"}
    for platform in ios ipad android; do
        [ -d "$part/$platform" ] || continue
        for code in "$@"; do
            mkdir -p "out/$platform"
            rm -rf "out/$platform/$code"
            mv "$part/$platform/$code" "out/$platform/$code"
        done
    done
    rm -rf "$part"
}
parts=()
for pair in "en cs" "de es" "fr ja"; do
    # shellcheck disable=SC2086
    (set -e; draw $pair) & parts+=($!)
done
failed=
for part in "${parts[@]}"; do wait "$part" || failed=1; done
[ -z "$failed" ] || { echo "Not every picture was drawn, see above." >&2; exit 1; }
