/**
 * The participant phone's camera (docs/features/online-competitions/README.md §5.5 "Browser realities"): open it, keep
 * it, open it again - the evidence photos and the finish bursts come from it.
 *
 * - Front or back, the choice remembered on the device (STORAGE_FACING). The front camera is the default: the screen
 *   then faces the puzzler, who sees the clock and their own framing.
 * - 1080p asked as `ideal` (no browser caps it; the real size is read back - settings()), 30 fps.
 * - The back camera on Android: Chrome opens the highest-index back lens for facingMode - on phones with several back
 *   lenses often the ultra-wide without autofocus - so the main one ("camera 0, facing back") is picked by its label
 *   and remembered under the barcode scanner's key (STORAGE_BACK_LENS, its exact meaning: a deviceId, or 'facing' =
 *   the facingMode choice is right on this phone) - one lens choice for the whole site.
 * - The track's `mute` / `unmute` / `ended` go to onTrackEvent: iOS mutes the camera whenever the page is hidden,
 *   Android releases it when the screen turns off - the page logs them (camera.lost / camera.back) and opens it again.
 * - The camera that came is checked, not assumed (Switch camera on an iPhone, 2026-12-21): a track that says it looks
 *   the other way (`getSettings().facingMode`) is stopped first - an iPhone holds one camera at a time - and asked again
 *   with `facingMode: {exact}`; a device without that camera keeps the one it has and `facing` says which (the mirror,
 *   the reports and the next tap follow the real camera). A browser that does not say which way its camera looks
 *   (desktop webcams) is taken at its word, as before.
 * - open() again while one is opening: the later call wins, the earlier stream is stopped as soon as it arrives.
 * - A copy of the track that live video sends (track_copies.js) is let go first: a phone that holds one camera only
 *   would refuse the other lens while the copy still has the old one. Without a copy nothing is waited for.
 *
 * No DOM: navigator.mediaDevices, the storage and the user agent are injected - pinned by
 * tests/online-devices-harness.mjs. The page attaches `stream` to its <video>.
 */

import { releaseTrackCopies } from './track_copies.js';

export const STORAGE_FACING = 'msp-compete-facing';
// Shared with assets/controllers/barcode_scanner_controller.js (STORAGE_CAMERA there) - same values, same meaning
export const STORAGE_BACK_LENS = 'msp-scan-camera';
export const FACING_FRONT = 'user';
export const FACING_BACK = 'environment';
export const DEFAULT_FACING = FACING_FRONT;
export const VIDEO_CONSTRAINTS = { width: { ideal: 1920 }, height: { ideal: 1080 }, frameRate: { ideal: 30 } };
// The camera asked for again a moment later: a phone may still be letting the other one go
export const RETRY_WAIT_MS = 300;

/**
 * Whether "Switch camera" has another camera to go to: a phone or a tablet has its front and back ones (an iPad says
 * "Macintosh" with a touch screen); anything else - a laptop's one webcam - only when the browser lists two cameras or
 * more (`videoInputs`, null = not counted yet): a tap there would only restart the one webcam, call it the back one and
 * turn the mirror off.
 */
export function offersCameraSwitch({ videoInputs = null, userAgent = '', maxTouchPoints = 0 } = {}) {
    if (/iPhone|iPad|iPod|Android/i.test(userAgent) || (/Macintosh/i.test(userAgent) && maxTouchPoints > 1)) {
        return true;
    }

    return videoInputs !== null && videoInputs >= 2;
}

/**
 * What a failed getUserMedia means for the participant.
 *
 * @returns {'denied'|'unavailable'|'busy'|'error'}
 */
export function cameraErrorStatus(error) {
    switch (error?.name) {
        case 'NotAllowedError':
        case 'SecurityError':
        case 'PermissionDeniedError':
            return 'denied';
        case 'NotFoundError':
        case 'DevicesNotFoundError':
        case 'OverconstrainedError':
        case 'ConstraintNotSatisfiedError':
            return 'unavailable';
        case 'NotReadableError':
        case 'TrackStartError':
        case 'AbortError':
            return 'busy';
        default:
            return 'error';
    }
}

/**
 * Android names its cameras "camera 0, facing back" (Chrome 139+) or "camera2 0, facing back"; 0 is the main lens.
 * Null: keep the camera that is open (it is the main one, or no label says which is).
 */
export function mainBackCamera(devices, currentDeviceId) {
    const main = (devices ?? []).find((device) => device?.kind === 'videoinput' && /^camera2? 0\b.*facing back/i.test(device.label ?? ''));

    return main && main.deviceId !== currentDeviceId ? main : null;
}

/**
 * Which way the stream's camera looks - null when the browser does not say (desktop webcams, most fakes).
 *
 * @returns {'user'|'environment'|null}
 */
export function facingOf(stream) {
    try {
        const mode = stream?.getVideoTracks?.()[0]?.getSettings?.()?.facingMode;

        return mode === FACING_FRONT || mode === FACING_BACK ? mode : null;
    } catch (e) {
        return null;
    }
}

/**
 * A lens that focuses by itself - or one that does not say (most do not list focus modes at all).
 */
function focusesContinuously(track) {
    try {
        const modes = typeof track?.getCapabilities === 'function' ? track.getCapabilities()?.focusMode : undefined;

        return !Array.isArray(modes) || modes.includes('continuous');
    } catch (e) {
        return true;
    }
}

function readStorage(storage, key) {
    try {
        return storage?.getItem(key) ?? null;
    } catch (e) {
        return null;
    }
}

function writeStorage(storage, key, value) {
    try {
        if (value === null) {
            storage?.removeItem(key);
        } else {
            storage?.setItem(key, value);
        }
    } catch (e) {
        // A private window - chosen again next time
    }
}

function stopStream(stream) {
    try {
        stream?.getTracks?.().forEach((track) => track.stop());
    } catch (e) {
        // Already gone
    }
}

export class Camera {
    /**
     * @param {object} options
     * @param {MediaDevices|null} [options.mediaDevices]
     * @param {Storage|null} [options.storage]
     * @param {string} [options.userAgent]
     * @param {function(Camera): void} [options.onChange]                  status / stream changed
     * @param {function({type: 'mute'|'unmute'|'ended'}): void} [options.onTrackEvent]
     */
    constructor({
        mediaDevices = globalThis.navigator?.mediaDevices ?? null,
        storage = null,
        userAgent = globalThis.navigator?.userAgent ?? '',
        onChange = () => {},
        onTrackEvent = () => {},
        wait = (ms) => new Promise((resolve) => setTimeout(resolve, ms)),
    } = {}) {
        this.mediaDevices = mediaDevices;
        this.wait = wait;
        this.storage = storage;
        this.userAgent = userAgent;
        this.onChange = onChange;
        this.onTrackEvent = onTrackEvent;

        /** @type {'idle'|'opening'|'live'|'muted'|'ended'|'denied'|'unavailable'|'busy'|'error'} */
        this.status = 'idle';
        this.error = null;
        this.stream = null;
        this.track = null;
        // The cameras the browser lists (countCameras()), null = not counted yet
        this.videoInputs = null;
        // How the lens was chosen: 'front', 'facingMode', 'remembered main lens', 'main lens' - and 'exact facingMode'
        // when the browser gave the other camera first
        this.pick = null;
        this.session = 0;
        this.listeners = null;

        const remembered = readStorage(storage, STORAGE_FACING);
        this.facing = remembered === FACING_BACK || remembered === FACING_FRONT ? remembered : DEFAULT_FACING;
    }

    isSupported() {
        return typeof this.mediaDevices?.getUserMedia === 'function';
    }

    /**
     * The real size and lens of the open track (what the page reports) - empty while none is open.
     *
     * @returns {{width?: number, height?: number, frameRate?: number, deviceId?: string, facingMode?: string}}
     */
    settings() {
        try {
            return this.track && typeof this.track.getSettings === 'function' ? (this.track.getSettings() ?? {}) : {};
        } catch (e) {
            return {};
        }
    }

    /**
     * Opens the camera (the remembered facing, or the one given - then remembered). Resolves with the status.
     *
     * @param {{facing?: string}} [options]
     * @returns {Promise<string>}
     */
    async open({ facing = null } = {}) {
        if (facing === FACING_FRONT || facing === FACING_BACK) {
            this.facing = facing;
            writeStorage(this.storage, STORAGE_FACING, facing);
        }

        const session = ++this.session;
        const copies = this.release();

        if (!this.isSupported()) {
            this.setStatus('unavailable', null);

            return this.status;
        }

        this.setStatus('opening', null);

        if (copies !== null) {
            await copies;

            // Stopped, or opened again, meanwhile
            if (session !== this.session) {
                return this.status;
            }
        }

        let opened;

        try {
            opened = await this.openStream(session);
        } catch (error) {
            if (session === this.session) {
                this.setStatus(cameraErrorStatus(error), error);
            }

            return this.status;
        }

        // Stopped, or opened again, meanwhile
        if (session !== this.session) {
            stopStream(opened.stream);

            return this.status;
        }

        this.stream = opened.stream;
        this.pick = opened.pick;

        // The other camera did not come: the page says the camera it has (the mirror, the reports, the next tap) - and
        // remembers it only when this device has no other (a laptop's only one), never after a moment's refusal
        if (opened.facing !== undefined && opened.facing !== this.facing) {
            this.facing = opened.facing;

            if (opened.remember === true) {
                writeStorage(this.storage, STORAGE_FACING, opened.facing);
            }
        }

        this.track = opened.stream.getVideoTracks?.()[0] ?? null;

        if (this.track === null) {
            stopStream(opened.stream);
            this.stream = null;
            this.setStatus('unavailable', null);

            return this.status;
        }

        this.listen(this.track);
        this.setStatus(this.track.readyState === 'ended' ? 'ended' : (this.track.muted ? 'muted' : 'live'), null);

        return this.status;
    }

    /**
     * The other camera (front ↔ back), remembered. A tap while a camera is opening does nothing: two cameras asked for
     * at once are one too many for an iPhone.
     */
    switchFacing() {
        if (this.status === 'opening') {
            return Promise.resolve(this.status);
        }

        return this.open({ facing: this.facing === FACING_FRONT ? FACING_BACK : FACING_FRONT });
    }

    /**
     * Counts the cameras the browser lists - with the camera allowed, so an iPhone lists them too (Safari lists none
     * before). Null: it could not tell.
     *
     * @returns {Promise<number|null>}
     */
    async countCameras() {
        try {
            const devices = await this.mediaDevices?.enumerateDevices?.();
            this.videoInputs = Array.isArray(devices) ? devices.filter((device) => device?.kind === 'videoinput').length : null;
        } catch (e) {
            this.videoInputs = null;
        }

        return this.videoInputs;
    }

    /**
     * offersCameraSwitch() for this device
     */
    offersSwitch() {
        return offersCameraSwitch({ videoInputs: this.videoInputs, userAgent: this.userAgent, maxTouchPoints: globalThis.navigator?.maxTouchPoints ?? 0 });
    }

    reopen() {
        return this.open();
    }

    /**
     * Turns the camera off; an open() still under way is dropped when it arrives.
     */
    stop() {
        this.session += 1;
        this.release();
        this.setStatus('idle', null);
    }

    // ---- internals

    /**
     * @returns {Promise<void>|null} the copies of the track being let go (track_copies.js) - null when there is none
     */
    release() {
        const copies = releaseTrackCopies(this.track);

        if (this.track !== null && this.listeners !== null) {
            for (const [type, listener] of Object.entries(this.listeners)) {
                try {
                    this.track.removeEventListener(type, listener);
                } catch (e) {
                    // Gone with its stream
                }
            }
        }

        this.listeners = null;
        stopStream(this.stream);
        this.stream = null;
        this.track = null;

        return copies;
    }

    listen(track) {
        this.listeners = {
            mute: () => this.trackEvent('mute'),
            unmute: () => this.trackEvent('unmute'),
            ended: () => this.trackEvent('ended'),
        };

        for (const [type, listener] of Object.entries(this.listeners)) {
            try {
                track.addEventListener(type, listener);
            } catch (e) {
                // A track without events - the page's own checks still see it end
            }
        }
    }

    trackEvent(type) {
        if (this.status === 'idle') {
            return;
        }

        if (type === 'mute') {
            this.setStatus('muted', null);
        } else if (type === 'unmute') {
            this.setStatus('live', null);
        } else if (type === 'ended') {
            this.setStatus('ended', null);
        }

        try {
            this.onTrackEvent({ type });
        } catch (e) {
            // The page's listener must never break the camera
        }
    }

    setStatus(status, error) {
        this.status = status;
        this.error = error;

        try {
            this.onChange(this);
        } catch (e) {
            // The page's listener must never break the camera
        }
    }

    constraints(camera) {
        return { audio: false, video: { ...camera, ...VIDEO_CONSTRAINTS } };
    }

    /**
     * The wanted camera, checked: a stream whose track says it looks the other way is let go and the camera asked again.
     *
     * @returns {Promise<{stream: MediaStream, pick: string, facing?: string}>} `facing` only when it is not the wanted one
     */
    async openStream(session) {
        const wanted = this.facing;
        const first = await this.openWanted();
        const got = facingOf(first.stream);

        // Said nothing, or the right one - or opened again meanwhile (open() stops it)
        if (got === null || got === wanted || session !== this.session) {
            return first;
        }

        // An iPhone holds one camera at a time: the wrong one goes before the other is asked for
        stopStream(first.stream);

        if (first.pick === 'remembered main lens') {
            // The remembered back lens looks at the user (the ids changed): picked again next time
            writeStorage(this.storage, STORAGE_BACK_LENS, null);
        }

        // Remembered only when the device has no such camera - never after a moment's refusal (the camera still busy)
        let missing = false;

        try {
            const stream = await this.mediaDevices.getUserMedia(this.constraints({ facingMode: { exact: wanted } }));

            // The one asked for (or one that does not say) - or opened again meanwhile (open() stops it)
            if (facingOf(stream) !== got || session !== this.session) {
                return { stream, pick: 'exact facingMode' };
            }

            stopStream(stream);
        } catch (e) {
            if (cameraErrorStatus(e) === 'denied') {
                throw e;
            }

            missing = cameraErrorStatus(e) === 'unavailable';
        }

        // Opened again or stopped meanwhile: nothing more is asked for
        if (session !== this.session) {
            return { stream: null, pick: null };
        }

        // None: the camera that works, said as what it is - a camera the wrong way round beats none
        const again = await this.openAgain(got, session);

        if (again === null) {
            return { stream: null, pick: null };
        }

        const facing = facingOf(again.stream) ?? (again.asked === got ? got : undefined);

        return { stream: again.stream, pick: first.pick, facing, remember: missing };
    }

    /**
     * The camera that worked a moment ago, asked for again: once more after RETRY_WAIT_MS when the phone is still busy
     * letting the other one go, then as first asked. Null: opened again or stopped meanwhile.
     *
     * @returns {Promise<{stream: MediaStream, asked: string}|null>}
     */
    async openAgain(got, session) {
        for (let attempt = 0; attempt < 2; attempt += 1) {
            if (attempt > 0) {
                await this.wait(RETRY_WAIT_MS);

                if (session !== this.session) {
                    return null;
                }
            }

            try {
                return { stream: await this.mediaDevices.getUserMedia(this.constraints({ facingMode: { ideal: got } })), asked: got };
            } catch (e) {
                if (cameraErrorStatus(e) === 'denied') {
                    throw e;
                }
            }
        }

        if (session !== this.session) {
            return null;
        }

        return { stream: (await this.openWanted()).stream, asked: this.facing };
    }

    /**
     * @returns {Promise<{stream: MediaStream, pick: string}>}
     */
    async openWanted() {
        const media = this.mediaDevices;

        if (this.facing === FACING_FRONT) {
            return { stream: await media.getUserMedia(this.constraints({ facingMode: { ideal: FACING_FRONT } })), pick: 'front' };
        }

        const remembered = readStorage(this.storage, STORAGE_BACK_LENS);

        if (remembered && remembered !== 'facing') {
            try {
                return { stream: await media.getUserMedia(this.constraints({ deviceId: { exact: remembered } })), pick: 'remembered main lens' };
            } catch (e) {
                if (cameraErrorStatus(e) === 'denied') {
                    throw e;
                }

                // Gone (cleared site data rotates the ids, another browser profile): picked again
                writeStorage(this.storage, STORAGE_BACK_LENS, null);
            }
        }

        const stream = await media.getUserMedia(this.constraints({ facingMode: { ideal: FACING_BACK } }));

        // iPhones are fine: Safari picks the virtual camera that switches lenses by itself
        if (remembered === 'facing' || !/Android/i.test(this.userAgent)) {
            return { stream, pick: 'facingMode' };
        }

        let main = null;

        try {
            const current = stream.getVideoTracks?.()[0];
            const currentId = current && typeof current.getSettings === 'function' ? current.getSettings()?.deviceId : null;
            main = mainBackCamera(await media.enumerateDevices(), currentId);
        } catch (e) {
            main = null;
        }

        if (main === null) {
            writeStorage(this.storage, STORAGE_BACK_LENS, 'facing');

            return { stream, pick: 'facingMode' };
        }

        // Several phones cannot hold two cameras open
        stopStream(stream);

        try {
            const mainStream = await media.getUserMedia(this.constraints({ deviceId: { exact: main.deviceId } }));

            // The scanner's rule for the shared key: the main lens only when it focuses by itself
            if (focusesContinuously(mainStream.getVideoTracks?.()[0])) {
                writeStorage(this.storage, STORAGE_BACK_LENS, main.deviceId);

                return { stream: mainStream, pick: 'main lens' };
            }

            stopStream(mainStream);
        } catch (e) {
            if (cameraErrorStatus(e) === 'denied') {
                throw e;
            }
        }

        writeStorage(this.storage, STORAGE_BACK_LENS, 'facing');

        return { stream: await media.getUserMedia(this.constraints({ facingMode: { ideal: FACING_BACK } })), pick: 'facingMode' };
    }
}
