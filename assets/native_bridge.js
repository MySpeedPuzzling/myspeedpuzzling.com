/**
 * Native features in the apps come only through Hotwire Native bridge components (docs/features/mobile-apps/README.md
 * D1, D3) - never from "this is the app". A shell advertises the components it implements: the bridge adapter sets
 * `<html data-bridge-components="a b">`, and the user agent carries `bridge-components: [a b]`.
 * A feature asks for its component by name and falls back to the web version when the shell does not have it.
 */

// The bridge component name a shell registers for a native barcode reader. No shell has it yet, so the web scanner
// runs in the apps too.
export const NATIVE_SCANNER_COMPONENT = 'barcode-scanner';

export function nativeBridgeComponents() {
    const fromAdapter = document.documentElement.dataset.bridgeComponents;

    if (fromAdapter) {
        return fromAdapter.split(/\s+/).filter(Boolean);
    }

    const fromUserAgent = (navigator.userAgent || '').match(/bridge-components: \[([^\]]*)\]/);

    return fromUserAgent ? fromUserAgent[1].split(/\s+/).filter(Boolean) : [];
}

export function hasNativeBridgeComponent(name) {
    return window.isNativeApp === true && nativeBridgeComponents().includes(name);
}
