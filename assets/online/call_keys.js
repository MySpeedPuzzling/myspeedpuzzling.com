/**
 * The call's keys, as in Google Meet (docs/features/online-competitions/venue-parts.md §3 "As built: the host stays on
 * air"): Cmd/Ctrl+D = the microphone, Cmd/Ctrl+E = the camera - never while typing (a field, a text area, a select, an
 * editable element) and never with Alt or Shift (other shortcuts of the browser). The page prevents the browser's own
 * meaning (a bookmark, the address bar) only when it acts on the key.
 *
 * callShortcut(event) → 'microphone' | 'camera' | null. Pure (tests/online-on-air-guard-harness.mjs).
 */

const TEXT_INPUTS = ['text', 'search', 'email', 'url', 'tel', 'password', 'number', 'date', 'time', 'datetime-local', 'month', 'week'];

export function typesText(target) {
    if (target === null || typeof target !== 'object') {
        return false;
    }

    const tag = String(target.tagName ?? '').toUpperCase();

    if (tag === 'TEXTAREA' || tag === 'SELECT' || target.isContentEditable === true) {
        return true;
    }

    return tag === 'INPUT' && TEXT_INPUTS.includes(String(target.type ?? 'text').toLowerCase());
}

export function callShortcut(event = {}) {
    if (!(event.metaKey === true || event.ctrlKey === true) || event.altKey === true || event.shiftKey === true || event.repeat === true) {
        return null;
    }

    if (typesText(event.target)) {
        return null;
    }

    const key = String(event.key ?? '').toLowerCase();

    if (key === 'd' || event.code === 'KeyD') {
        return 'microphone';
    }

    return key === 'e' || event.code === 'KeyE' ? 'camera' : null;
}

/** How the page writes the keys in a tooltip: ⌘ on Apple's systems, Ctrl elsewhere */
export function shortcutLabel(letter, platform = globalThis.navigator?.platform ?? '') {
    return /Mac|iPhone|iPad/i.test(platform) ? `⌘${letter}` : `Ctrl+${letter}`;
}
