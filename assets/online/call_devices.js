/**
 * Which camera, microphone and speaker a host's call uses (docs/features/online-competitions/venue-parts.md §3 "As built:
 * choose camera and microphone") - the pure part: the lists for the bar's menus, what to ask getUserMedia for, what is
 * remembered, where to go when a device is unplugged.
 *
 * **Device names stay on this page.** The lists come from the page's own `navigator.mediaDevices` (never the SDK's: the
 * RealtimeKit build gets a navigator without names on purpose - realtimekit_navigator.js), are shown in our menu only,
 * and what the SDK gets is a clone of the chosen track without its name (track_copies.js, unnamedTrack()).
 *
 * - readDevices(): `{camera, microphone, speaker}`, each `[{id, label}]` - a device without a name (before the camera is
 *   allowed, the apps' web views) gets ours: "Front camera" / "Back camera" where the device says which way it faces,
 *   "Camera 2" else; a phone whose cameras are all unnamed gets the two choices by facing (`facing:user`,
 *   `facing:environment`) - iOS and Android web views often list only those two. Chrome's "default" entry reads
 *   "System default (MacBook Pro Microphone)", its "communications" twin is left out.
 * - constraintFor(): what getUserMedia is asked for (`exact` when the host picked it, `ideal` when it was remembered:
 *   a remembered device that is gone falls back to another by itself).
 * - storedDevices() / rememberDevice(): per browser, by deviceId (localStorage `msp:call:devices`).
 * - fallbackFor(): where an unplugged device's call goes - the system's default, else the first one left.
 * - speakerChoosable(): only where `setSinkId` exists and is no Safari / iOS (they have none, or ask for each change).
 * - looksLikeHeadset() / echoHintWanted(): "Use headphones to avoid echo" (venue-parts.md §3 "As built: two hosts") - a
 *   guess by the names of the microphone and the speaker the call uses (nothing can know it), shown until dismissed in
 *   this browser (localStorage `msp:call:echo-hint`).
 */

import { constraintFor, FACING_PREFIX } from './host_publisher.js';

export { constraintFor, FACING_PREFIX };
export const STORAGE_KEY = 'msp:call:devices';
const KIND_OF = { videoinput: 'camera', audioinput: 'microphone', audiooutput: 'speaker' };
const DEFAULT_ID = 'default';
// Android Chrome names its cameras "camera2 1, facing front"
const ANDROID_CAMERA = /^camera\d?\s*\d+,\s*facing\s+(front|back)$/i;

/**
 * @param {Array<{deviceId: string, kind: string, label: string, getCapabilities?: function}>} devices enumerateDevices()
 * @param {object} options
 * @param {function(string, object=): string} options.t     the texts (`front`, `back`, `numbered_camera`… `system_default`)
 * @param {boolean} [options.phone]                          a phone (mobile_device.js): unnamed cameras = front / back
 * @returns {{camera: Array<{id: string, label: string}>, microphone: Array<{id: string, label: string}>, speaker: Array<{id: string, label: string}>}}
 */
export function readDevices(devices, { t, phone = false }) {
    const lists = { camera: [], microphone: [], speaker: [] };
    const all = Array.isArray(devices) ? devices : [];

    for (const device of all) {
        const kind = KIND_OF[device?.kind] ?? null;

        // "communications" is Windows' second default - the same device twice in the list
        if (kind === null || device.deviceId === 'communications') {
            continue;
        }

        lists[kind].push(device);
    }

    const named = (kind, device, index) => {
        const label = String(device.label ?? '').trim();

        if (device.deviceId === DEFAULT_ID) {
            const own = label.replace(/^Default\s*-\s*/i, '');

            return own === '' ? t('system_default_plain') : t('system_default', { '%device%': own });
        }

        if (kind === 'camera') {
            const facing = facingOf(device);

            if (facing !== null && (label === '' || ANDROID_CAMERA.test(label))) {
                return t(facing === 'user' ? 'front' : 'back');
            }
        }

        return label === '' ? t(`numbered_${kind}`, { '%number%': String(index + 1) }) : label;
    };

    const result = {};

    for (const [kind, list] of Object.entries(lists)) {
        result[kind] = list.map((device, index) => {
            const label = named(kind, device, index);
            const own = String(device.label ?? '').trim().replace(/^Default\s*-\s*/i, '');

            // `name`: what a notice says ("using MacBook Pro Microphone") - the device itself, not "System default (…)"
            return { id: String(device.deviceId ?? ''), label, name: device.deviceId === DEFAULT_ID && own !== '' ? own : label };
        });
    }

    // A phone whose cameras have no names (a web view, before the camera is allowed): the two it surely has, by facing
    const unnamedCameras = lists.camera.length > 0 && lists.camera.every((device) => String(device.label ?? '').trim() === '' && facingOf(device) === null);

    if (phone && (unnamedCameras || lists.camera.length === 0)) {
        result.camera = [
            { id: `${FACING_PREFIX}user`, label: t('front'), name: t('front') },
            { id: `${FACING_PREFIX}environment`, label: t('back'), name: t('back') },
        ];
    }

    // Without ids (nothing allowed yet) a list says nothing to choose from
    for (const kind of ['microphone', 'speaker']) {
        if (result[kind].every((item) => item.id === '')) {
            result[kind] = [];
        }
    }

    if (result.camera.every((item) => item.id === '')) {
        result.camera = [];
    }

    return result;
}

/** Which way a camera faces, where the browser says it ("user" / "environment"), else null */
export function facingOf(device) {
    const label = String(device?.label ?? '');
    const android = ANDROID_CAMERA.exec(label);

    if (android !== null) {
        return android[1].toLowerCase() === 'front' ? 'user' : 'environment';
    }

    if (/^front camera$/i.test(label)) {
        return 'user';
    }

    if (/^back camera$/i.test(label)) {
        return 'environment';
    }

    try {
        const facing = device?.getCapabilities?.()?.facingMode ?? [];

        if (Array.isArray(facing) && facing.length === 1 && ['user', 'environment'].includes(facing[0])) {
            return facing[0];
        }
    } catch (e) {
        // Not said
    }

    return null;
}

/** Which way a live camera faces ("user" / "environment"), null where the browser does not say */
export function facingOfTrack(track) {
    try {
        const facing = track?.getSettings?.()?.facingMode;

        return facing === 'user' || facing === 'environment' ? facing : null;
    } catch (e) {
        return null;
    }
}

/** The id a live track has in the lists: its device, or its facing where the list offers facings */
export function idOfTrack(track, list = []) {
    let settings = {};

    try {
        settings = track?.getSettings?.() ?? {};
    } catch (e) {
        settings = {};
    }

    if (list.some((item) => item.id.startsWith(FACING_PREFIX)) && typeof settings.facingMode === 'string') {
        return `${FACING_PREFIX}${settings.facingMode}`;
    }

    return typeof settings.deviceId === 'string' ? settings.deviceId : null;
}

/** @returns {{camera: string|null, microphone: string|null, speaker: string|null}} */
export function storedDevices(storage) {
    const empty = { camera: null, microphone: null, speaker: null };

    try {
        const value = JSON.parse(storage?.getItem(STORAGE_KEY) ?? 'null');

        if (value === null || typeof value !== 'object') {
            return empty;
        }

        const text = (v) => (typeof v === 'string' && v !== '' && v.length <= 200 ? v : null);

        return { camera: text(value.camera), microphone: text(value.microphone), speaker: text(value.speaker) };
    } catch (e) {
        return empty;
    }
}

export function rememberDevice(storage, kind, id) {
    try {
        const value = { ...storedDevices(storage), [kind]: typeof id === 'string' && id !== '' ? id : null };
        storage?.setItem(STORAGE_KEY, JSON.stringify(value));
    } catch (e) {
        // Blocked storage: chosen for this page only
    }
}

/**
 * Where a call goes when its device is gone: the system's default, else the first device left (never the gone one) -
 * null when nothing is left
 */
export function fallbackFor(list, goneId = null) {
    const left = (list ?? []).filter((item) => item.id !== '' && item.id !== goneId);

    return left.find((item) => item.id === DEFAULT_ID) ?? left[0] ?? null;
}

/** The speaker can be chosen here: setSinkId exists, and it is no Safari or iOS (none there, or a question each time) */
export function speakerChoosable(win = globalThis) {
    const agent = String(win?.navigator?.userAgent ?? '');
    const safari = /Safari\//.test(agent) && !/Chrome\/|Chromium\/|Edg\/|Firefox\/|OPR\//.test(agent);
    // An iPad says "Macintosh" - with a touch screen
    const ios = /iPhone|iPad|iPod/.test(agent) || (/Macintosh/.test(agent) && (win?.navigator?.maxTouchPoints ?? 0) > 1);
    const element = win?.HTMLMediaElement?.prototype;

    return !safari && !ios && typeof element?.setSinkId === 'function';
}

export const ECHO_HINT_KEY = 'msp:call:echo-hint';
// What headphones, headsets and earbuds call themselves (macOS, Windows, Android, Linux): a Bluetooth audio device is
// nearly always worn - a Bluetooth speaker is the rare miss, and the hint is only a hint
const HEADSET = /head\s?(set|phone)|ear\s?(bud|phone|pod)|airpods|buds|bluetooth|hands-?free|bose|jabra|plantronics|sennheiser|beats|wh-1000|wf-1000/i;

/** The microphone or the speaker the call uses has a headset's name (labels of enumerateDevices / the track) */
export function looksLikeHeadset(labels = []) {
    return (Array.isArray(labels) ? labels : []).some((label) => typeof label === 'string' && HEADSET.test(label));
}

/**
 * "Use headphones to avoid echo": on air with a microphone, no headset by its name, never dismissed in this browser.
 * A host who has the lounge on their speakers, or two hosts in one room, hear themselves again otherwise - the
 * browser's echo cancelling (MICROPHONE_CONSTRAINTS) helps, headphones help more
 */
export function echoHintWanted({ onAir = false, labels = [], storage = null } = {}) {
    if (onAir !== true || looksLikeHeadset(labels)) {
        return false;
    }

    try {
        return storage?.getItem(ECHO_HINT_KEY) !== 'dismissed';
    } catch (e) {
        return true;
    }
}

export function dismissEchoHint(storage) {
    try {
        storage?.setItem(ECHO_HINT_KEY, 'dismissed');
    } catch (e) {
        // Blocked storage: gone for this page only
    }
}

/** The name a notice says: the device itself ("System default (X)" → X) */
export function shortName(item) {
    return String(item?.name ?? item?.label ?? '');
}
