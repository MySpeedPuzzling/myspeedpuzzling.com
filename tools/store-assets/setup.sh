#!/bin/bash
# Everything the store asset tools need, on a new computer (macOS or Linux). Safe to run again.
#   tools/store-assets/setup.sh            to draw: icons, splash screen, banners, store pictures
#   tools/store-assets/setup.sh --capture  also what taking the screenshots needs (macOS only)
set -euo pipefail
cd "$(dirname "$0")"

missing=()
need() { # command, Homebrew name
    command -v "$1" >/dev/null || missing+=("$2")
}
need python3 python
need rsvg-convert librsvg
need magick imagemagick
if [ "${1:-}" = "--capture" ]; then
    [ "$(uname)" = Darwin ] || { echo "The screenshots need a Mac (the iOS simulator)." >&2; exit 1; }
    need xcodegen xcodegen
    need node node
fi
if [ ${#missing[@]} -gt 0 ]; then
    command -v brew >/dev/null || { echo "Install first: ${missing[*]}" >&2; exit 1; }
    brew install "${missing[@]}"
fi

[ -x .venv/bin/python ] || python3 -m venv .venv
.venv/bin/pip install --quiet --disable-pip-version-check -r requirements.txt
./fetch-fonts.sh
.venv/bin/python -B -c 'from lib.render import chrome, font_css; font_css(); print("Chrome:", chrome())'

if [ "${1:-}" = "--capture" ]; then
    xcodebuild -version >/dev/null 2>&1 || { echo "Install Xcode from the App Store, with an iOS simulator." >&2; exit 1; }
    xcrun simctl list devicetypes | grep -q "iPhone 18 Pro Max" || echo "No \"iPhone 18 Pro Max\" here: create a 6.9\" simulator (1320 x 2868) and pass it with --device."
    xcrun simctl list devicetypes | grep -q "iPad Pro 13-inch (M5)" || echo "No \"iPad Pro 13-inch (M5)\" here: create a 13\" iPad simulator (2064 x 2752) and pass it with --device (only for the iPad set)."
    adb="$(command -v adb || echo "${ANDROID_HOME:-/opt/homebrew/share/android-commandlinetools}/platform-tools/adb")"
    [ -x "$adb" ] || echo "No Android SDK: docs/features/mobile-apps/development.md \"One-time setup\" (only for the Google Play set)."
fi
echo "Ready. Next: README \"The store pictures on a new computer\""
