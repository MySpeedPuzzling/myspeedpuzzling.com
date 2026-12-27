/**
 * The browser as the RealtimeKit SDK may know it (docs/features/online-competitions/venue.md §2.7). Its call statistics
 * post the list of the device's cameras, microphones and speakers to Cloudflare, and people name those after themselves
 * ("Anna's AirPods"); the ids in the list are the same on every visit, so they would tie one person's numbers of two event
 * days together. The SDK has no switch for it, so it never learns them:
 *
 * - The build puts an import of this module's `navigator` on top of the SDK's files
 *   (assets/build/realtimekit-navigator-loader.js): in the SDK, and only there, `navigator` is this one. **The page's own
 *   navigator is never touched** - camera.js and the scanner read the real devices, also while a room is live,
 *   and there is nothing to undo after it (the SDK's listeners outlive a room).
 * - The device list is built from the kinds alone, nothing is copied from a device: whatever the SDK does with it, there
 *   is no name in it. One device per kind without ids is what browsers answer before the camera is allowed.
 * - unnamedTrack(): the tracks the SDK is handed (our clones) have no device name or id either.
 *
 * No DOM at import; pinned against the real SDK by tests/online-realtimekit-sdk-harness.mjs.
 */

const NEUTRAL_LABELS = { videoinput: 'camera', audioinput: 'microphone', audiooutput: 'speaker' };

/**
 * @param {Array<{kind: string}>} devices
 * @returns {Array<{deviceId: string, groupId: string, kind: string, label: string}>} one per kind
 */
export function neutralDevices(devices) {
    return Object.entries(NEUTRAL_LABELS)
        .filter(([kind]) => devices.some((device) => device.kind === kind))
        .map(([kind, label]) => ({ deviceId: '', groupId: '', kind, label }));
}

function withoutIds(values) {
    const { deviceId, groupId, ...rest } = values ?? {};

    return Array.isArray(rest.advanced) ? { ...rest, advanced: rest.advanced.map(withoutIds) } : rest;
}

/**
 * Takes the device's name and ids off a track that only the SDK uses - never the page's own one: camera.js tells the
 * lenses apart by them. A track that cannot be changed throws, so it does not go out.
 *
 * @param {MediaStreamTrack} track
 * @returns {MediaStreamTrack} the same track
 */
export function unnamedTrack(track) {
    Object.defineProperty(track, 'label', { value: track.kind === 'audio' ? 'microphone' : 'camera', configurable: true });

    for (const name of ['getSettings', 'getConstraints', 'getCapabilities']) {
        if (typeof track[name] === 'function') {
            const read = track[name].bind(track);
            Object.defineProperty(track, name, { value: () => withoutIds(read()), configurable: true });
        }
    }

    return track;
}

// Getters and methods of the browser's objects work only on the object itself, never on a proxy of it
const reader = (replaced) => (target, name) => {
    if (Object.prototype.hasOwnProperty.call(replaced, name)) {
        return replaced[name];
    }

    const value = Reflect.get(target, name, target);

    return typeof value === 'function' ? value.bind(target) : value;
};

const writer = (target, name, value) => Reflect.set(target, name, value, target);

function quietMediaDevices(devices) {
    const unnamedStream = (name) => async (constraints) => {
        const stream = await devices[name](constraints);
        stream.getTracks().forEach(unnamedTrack);

        return stream;
    };

    return new Proxy(devices, {
        get: reader({
            enumerateDevices: async () => neutralDevices(await devices.enumerateDevices()),
            ...(typeof devices.getUserMedia === 'function' ? { getUserMedia: unnamedStream('getUserMedia') } : {}),
            ...(typeof devices.getDisplayMedia === 'function' ? { getDisplayMedia: unnamedStream('getDisplayMedia') } : {}),
        }),
        set: writer,
    });
}

/**
 * @param {Navigator|undefined} real
 * @returns {Navigator|undefined}
 */
export function quietNavigator(real) {
    if (!real) {
        return real;
    }

    return new Proxy(real, {
        get: reader({
            // The SDK asks for the place nowhere today - and never gets it
            geolocation: undefined,
            ...(real.mediaDevices ? { mediaDevices: quietMediaDevices(real.mediaDevices) } : {}),
        }),
        set: writer,
    });
}

const navigatorOfTheSdk = quietNavigator(globalThis.navigator);

export { navigatorOfTheSdk as navigator };
