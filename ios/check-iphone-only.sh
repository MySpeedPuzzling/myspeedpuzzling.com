#!/bin/bash
# Fails unless every app and extension bundle under the given folder is iPhone only (UIDeviceFamily = [1]).
# Apple never lets an app drop the iPad once a released version supported it, and asks for iPad screenshots before that.
# XcodeGen writes "1,2" into every iOS target unless the target itself says otherwise (project.yml).
set -euo pipefail
found=0
while IFS= read -r plist; do
    found=$((found + 1))
    family=$(plutil -extract UIDeviceFamily json -o - "$plist")
    echo "$family  $plist"
    if [ "$family" != "[1]" ]; then
        echo "::error::$plist supports the device families $family, expected [1] (iPhone only)"
        exit 1
    fi
done < <(find "$1" \( -path '*/MySpeedPuzzling.app/Info.plist' -o -path '*/MySpeedPuzzling.app/PlugIns/MySpeedPuzzlingWidget.appex/Info.plist' \))
[ "$found" -ge 2 ] || { echo "::error::expected the app and its widget under $1, found $found"; exit 1; }
