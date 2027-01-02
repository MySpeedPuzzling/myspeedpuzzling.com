#!/bin/bash
# What an iPhone and iPad app must say in its bundle (docs/features/mobile-apps/ipad.md): the app and its widget name both
# families, the app shows every orientation and has a launch screen, and never asks for the full screen - iPadOS resizes it anyway
# (Apple's TN3192). check-devices.sh <folder> [upload]
#
# `upload`: also refuses a version below 1.6.0. Apple takes no update that runs on fewer devices than the version in the store,
# so the iPad must not slip into a repair of an older version. Such a repair is built from that version's own commit.
set -euo pipefail
fail() { echo "::error::$1"; exit 1; }
value() { plutil -extract "$1" "$2" -o - "$3" 2>/dev/null || true; }

found=0
while IFS= read -r plist; do
    found=$((found + 1))
    family=$(value UIDeviceFamily json "$plist")
    echo "$family  $plist"
    [ "$family" = "[1,2]" ] || fail "$plist supports the device families $family, expected [1,2] (iPhone and iPad)"
    case "$plist" in *.appex/*) continue ;; esac

    for orientation in Portrait PortraitUpsideDown LandscapeLeft LandscapeRight; do
        value UISupportedInterfaceOrientations json "$plist" | grep -q "\"UIInterfaceOrientation$orientation\"" \
            || fail "$plist does not list the orientation $orientation"
    done
    [ -n "$(value UILaunchScreen json "$plist")" ] || fail "$plist has no launch screen (UILaunchScreen)"
    [ -z "$(value UIRequiresFullScreen raw "$plist")" ] || fail "$plist asks for the full screen (UIRequiresFullScreen)"

    if [ "${2:-}" = upload ]; then
        version=$(value CFBundleShortVersionString raw "$plist")
        [ "$(printf '%s\n1.6.0\n' "$version" | sort -V | head -1)" = 1.6.0 ] \
            || fail "version $version would bring the iPad to the store, which starts with 1.6.0 and cannot be taken back"
    fi
done < <(find "$1" \( -path '*/MySpeedPuzzling.app/Info.plist' -o -path '*/MySpeedPuzzling.app/PlugIns/MySpeedPuzzlingWidget.appex/Info.plist' \))
[ "$found" -ge 2 ] || fail "expected the app and its widget under $1, found $found"
