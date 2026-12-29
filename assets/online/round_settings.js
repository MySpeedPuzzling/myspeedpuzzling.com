/**
 * "While I puzzle - you can change this any time" (docs/features/online-competitions/venue-parts.md §2 "Get ready"):
 * the switches a puzzler sets on Get ready and changes in the lobby, each kept **on the device** (localStorage, not per
 * person - a device is one person's at a time), read by whoever acts on it:
 *
 * - `liveResults` (on): the live board reads and shows the round's results (board_panel.js - its own Hide / Show
 *   writes the same key);
 * - `hearTalk` (on): the Lounge's talk plays on this device - only its own speaker toggle writes it (lounge_panel.js), it is
 *   no switch of Get ready: the hosts are heard by themselves, their "Sound off" is per round (hosts_voice.js);
 * - `startBeeps` (on): the three beeps and GO before the start (compete_controller.js gates the countdown's sounds by
 *   it, on the device that has the sound - compete_flow.js devicePlan()).
 *
 * "Add my result to my profile" (part B) and "Make my time-lapse" (part G, timelapse_panel.js, on the server) are not
 * here. A storage that throws or is missing (a private window) gives the default and keeps nothing.
 */

export const SETTINGS = Object.freeze({
    liveResults: Object.freeze({ key: 'msp:compete:live-results', on: true }),
    hearTalk: Object.freeze({ key: 'msp:compete:hear-talk', on: true }),
    startBeeps: Object.freeze({ key: 'msp:compete:start-beeps', on: true }),
});

export const SETTING_NAMES = Object.freeze(Object.keys(SETTINGS));

/**
 * This device's storage, or null - a browser may throw on merely reading `localStorage` (cookies blocked, a sandboxed
 * frame); the panels take it as a default parameter, so it must never throw (the controller's browserStorage() twin).
 */
export function deviceStorage() {
    try {
        const storage = globalThis.localStorage ?? null;
        storage?.getItem('msp:compete:probe');

        return storage;
    } catch (e) {
        return null;
    }
}

function settingOf(name) {
    const setting = SETTINGS[name] ?? null;

    if (setting === null) {
        throw new TypeError(`Unknown round setting: ${String(name)}`);
    }

    return setting;
}

/**
 * Whether a switch is on on this device - its default until it was changed
 */
export function settingOn(storage, name) {
    const setting = settingOf(name);
    let stored = null;

    try {
        stored = storage?.getItem?.(setting.key) ?? null;
    } catch (e) {
        stored = null;
    }

    if (stored === 'on') {
        return true;
    }

    return stored === 'off' ? false : setting.on;
}

// Who wants to know when a switch changed on this page (the lobby's "You'll hear 3 beeps" follows Beeps at once)
const watchers = new Set();

export function saveSetting(storage, name, on) {
    const setting = settingOf(name);

    try {
        storage?.setItem?.(setting.key, on ? 'on' : 'off');
    } catch (e) {
        // A private window without storage: the switch holds for this page
    }

    for (const watcher of [...watchers]) {
        try {
            watcher(name, on === true);
        } catch (e) {
            // One watcher never stops the others nor the switch
        }
    }
}

/**
 * Hear of every switch changed on this page by saveSetting() - (name, on); returns the function that stops it. Another
 * tab's change is not heard (it shows on the next look).
 *
 * @param {(name: string, on: boolean) => void} watcher
 * @returns {() => void}
 */
export function watchSettings(watcher) {
    watchers.add(watcher);

    return () => {
        watchers.delete(watcher);
    };
}

/**
 * The countdown's beeps (3-2-1, GO) play on this device: the switch is on and the device has the sound
 *
 * @param {Storage|null} storage
 * @param {boolean} soundsHere   compete_controller.js soundsHere() - one device of a pairing has the sound
 */
export function startBeepsHere(storage, soundsHere) {
    return soundsHere === true && settingOn(storage, 'startBeeps');
}
