#!/bin/bash
# The My puzzling widget reads the player's token from a Keychain group the app shares with it. Signed without that group,
# the widget would ask everybody to sign in and no test would notice (simulator builds carry no real signing).
# Usage: check-keychain-group.sh <folder with the signed .app> - run on the archive before the upload
# (docs/features/mobile-apps/widget.md "My puzzling on iOS")
set -euo pipefail

app=$(ls -d "$1"/*.app | head -1)
failed=0

for bundle in "$app" "$app/PlugIns/MySpeedPuzzlingWidget.appex"; do
    wanted=$(/usr/libexec/PlistBuddy -c 'Print :MSPKeychainGroup' "$bundle/Info.plist")
    entitlements=$(mktemp)
    codesign -d --entitlements - --xml "$bundle" 2>/dev/null > "$entitlements"
    groups=$(/usr/libexec/PlistBuddy -c 'Print :keychain-access-groups' "$entitlements" 2>/dev/null || true)
    rm -f "$entitlements"

    if [[ "$wanted" == *.com.myspeedpuzzling.app.shared ]] && grep -qF "    $wanted" <<< "$groups"; then
        echo "ok: $(basename "$bundle") shares $wanted"
    else
        echo "::error::$(basename "$bundle") is not signed for the shared Keychain group (Info.plist: '$wanted', signed: $(tr '\n' ' ' <<< "$groups"))"
        failed=1
    fi
done

exit $failed
