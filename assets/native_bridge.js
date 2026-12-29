/**
 * Native features in the apps come only through Hotwire Native bridge components (docs/features/mobile-apps/README.md
 * D1, D3) - never from "this is the app". A shell advertises the components it implements: the bridge adapter sets
 * `<html data-bridge-components="a b">`, and the user agent carries `bridge-components: [a b]`.
 * A feature asks for its component by name and falls back to the web version when the shell does not have it.
 */

// The bridge component name a shell registers for a native barcode reader. No shell has it yet, so the web scanner
// runs in the apps too.
export const NATIVE_SCANNER_COMPONENT = 'barcode-scanner';

// Messages that wait for the bridge library
let waiting = 0;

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

/**
 * Sends one message to a bridge component of the shell, outside a BridgeComponent controller (e.g. `share` from the
 * share buttons). The bridge library loads only here, only in an app that has the component - never for web visitors.
 * Returns false when the shell does not advertise the component (the caller keeps its web behaviour).
 * `onReply` (optional) gets the data of the shell's reply to this very message (e.g. `image-actions` answers `copy` /
 * `save` with {result}) - the bridge library keeps the callback by the message's id.
 */
export async function sendToNative(component, event, data = {}, onReply = null) {
    if (!hasNativeBridgeComponent(component)) {
        return false;
    }

    // There already: the message leaves at once. An import waits for its turn behind whatever the page draws, 50 ms and more
    // - but never before one that still waits
    if (!window.HotwireNative?.web || waiting > 0) {
        waiting++;

        try {
            await import('@hotwired/hotwire-native-bridge');
        } finally {
            waiting--;
        }
    }

    if (!window.HotwireNative?.web) {
        return false;
    }

    const message = data.imageUrl === undefined ? data : { ...data, imageUrl: sitePathOf(data.imageUrl) };

    const callback = typeof onReply === 'function' ? (reply) => onReply(reply?.data ?? {}) : undefined;

    window.HotwireNative.web.send({ component, event, data: { ...message, metadata: { url: window.location.href } }, callback });

    return true;
}

/**
 * A question to the shell: its first answer, or an error after `wait` ms of silence. The bridge library keeps every callback,
 * and what it closes over, until the page is gone - here it is let go, so a picture sent in parts does not stay in memory.
 */
export async function askNative(component, event, data = {}, wait = 10000) {
    if (!hasNativeBridgeComponent(component)) {
        throw new Error(`The app has no ${component}`);
    }

    await import('@hotwired/hotwire-native-bridge');
    const bridge = window.HotwireNative.web;
    let id = null;
    let timer;

    try {
        return await new Promise((resolve, reject) => {
            timer = setTimeout(() => reject(new Error(`The app did not answer ${component} ${event}`)), wait);
            id = bridge.send({ component, event, data: { ...data, metadata: { url: window.location.href } }, callback: (reply) => resolve(reply?.data ?? {}) });
        });
    } finally {
        clearTimeout(timer);
        bridge.removeCallbackFor?.(id);
    }
}

/**
 * The shells' `share` downloads an image only from a path of the app's own site (never a URL a page hands over -
 * android ShareComponent.kt `ShareUrls.isSitePath`, ios ShareComponent.swift `downloadImage`), and a full URL there was
 * dropped without a word: the story card and the Puzzled card are built as absolute URLs (they are signed and fetched
 * outside the page too), so Share did nothing in both apps (Android tester, 2026-12-11). An address of this site goes
 * as its path + query; any other stays as it is - the shell refuses it, as before.
 */
export function sitePathOf(url) {
    if (typeof url !== 'string' || url === '') {
        return url;
    }

    let parsed;

    try {
        parsed = new URL(url, window.location.href);
    } catch (e) {
        return url;
    }

    if (parsed.origin !== window.location.origin) {
        return url;
    }

    return parsed.pathname + parsed.search;
}
