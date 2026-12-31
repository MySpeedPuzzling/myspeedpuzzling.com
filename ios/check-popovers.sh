#!/bin/bash
# On an iPad a share sheet or an action sheet without a source ends the app, and on an iPhone nobody notices. So only
# SharePopover.swift makes one, and it cannot be made without a place (docs/features/mobile-apps/ipad.md).
# WebKit's own file and photo picker, alerts and page sheets need no source.
set -euo pipefail
cd "$(dirname "$0")"
found=$(grep -rnE 'UIActivityViewController\(|SharePopover\(|\.actionSheet|\.popover\b|popoverPresentationController|confirmationDialog\(|UIDocumentPickerViewController\(|UIDocumentInteractionController\(|UIImagePickerController\(|UIPrintInteractionController|ShareLink\(' \
    MySpeedPuzzling MySpeedPuzzlingWidget Shared --include='*.swift' | grep -v '^MySpeedPuzzling/SharePopover.swift:' || true)
[ -z "$found" ] || { echo "$found"; echo "::error::A popover needs a source on an iPad: make it through SharePopover"; exit 1; }
[ -f MySpeedPuzzling/SharePopover.swift ] || { echo "::error::SharePopover.swift is gone"; exit 1; }
