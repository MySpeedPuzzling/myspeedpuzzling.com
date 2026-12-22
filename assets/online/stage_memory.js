/**
 * "Go back on air" (docs/features/online-competitions/venue-parts.md §3 "As built: the host stays on air"): what this
 * tab's host had on the stage, kept in sessionStorage so a reload, a deploy's full load or the app's page started again
 * brings them back in one tap - their camera on or off, their microphone muted or not, hidden or not. A camera needs a
 * tap (the browser's rule), so nothing starts by itself.
 *
 * - remember(): written on every change of the host's own buttons (a crash gives no `pagehide`);
 * - forget(): an asked Leave - nobody comes back on air by surprise after it;
 * - comeBack(): what the "Go back on air" button restores. Without a memory, but the server still lists the host on air
 *   (another tab, the app's page process gone): the same button, the microphone **muted** - never open by surprise.
 *
 * Pure: storage and the clock come in (tests/online-on-air-guard-harness.mjs).
 */

export const MEMORY_KEY = 'msp-stage-on-air';
// Older than this, a memory is a day ago: forgotten
export const KEPT_MS = 12 * 60 * 60 * 1000;

const storageOf = (storage) => {
    try {
        return storage ?? globalThis.sessionStorage ?? null;
    } catch (e) {
        // Blocked storage (a private window's rule): nothing kept
        return null;
    }
};

export function remember(storage, { day, camera, muted, hidden }, nowMs) {
    try {
        storageOf(storage)?.setItem(MEMORY_KEY, JSON.stringify({ day, camera: camera === true, muted: muted === true, hidden: hidden === true, atMs: nowMs }));
    } catch (e) {
        // Full or blocked: the page still works, the reload asks with the microphone muted
    }
}

export function forget(storage) {
    try {
        storageOf(storage)?.removeItem(MEMORY_KEY);
    } catch (e) {
        // Nothing kept anyway
    }
}

/** This day's memory - null when there is none, it is another day's, or too old */
export function recall(storage, day, nowMs) {
    let value = null;

    try {
        value = JSON.parse(storageOf(storage)?.getItem(MEMORY_KEY) ?? 'null');
    } catch (e) {
        return null;
    }

    if (value === null || typeof value !== 'object' || value.day !== day || typeof value.atMs !== 'number' || nowMs - value.atMs > KEPT_MS || value.atMs > nowMs + 60_000) {
        return null;
    }

    return { camera: value.camera === true, muted: value.muted === true, hidden: value.hidden === true, known: true };
}

/**
 * What "Go back on air" brings back: the memory, else - the server still lists this host on air - camera on and the
 * microphone muted; null = nothing to come back to (the ordinary "Start camera and microphone")
 */
export function comeBack({ memory = null, listedOnAir = false } = {}) {
    if (memory !== null) {
        return memory;
    }

    return listedOnAir ? { camera: true, muted: true, hidden: false, known: false } : null;
}
