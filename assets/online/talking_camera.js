/**
 * A simple timer's talking camera (docs/features/online-competitions/venue-parts.md §3 "As built: A4"): a simple-timer
 * round has no puzzle camera (camera.js never opens one there), so the Lounge's Camera and a guest on the Stage need a
 * camera of their own - the front one, at the Lounge camera's size. It lives in the video chunk, never in camera.js: no
 * frame grabber, no evidence, no photo consent reads it.
 *
 * - **Opened only by the person's own tap** (open(), the Lounge's Camera after its line "Everybody in the event may see
 *   you. Not recorded."), so the browser's permission prompt comes exactly then and never before - nothing here opens it
 *   by itself, not after a reload either.
 * - **Closed** (stop()) once nothing holds it (compete_video_page.js: the Lounge does not show it, the person does not
 *   stand on the Stage) and always at the countdown - the lens light goes off. The copies the video SDK holds go first
 *   (track_copies.js: a clone keeps the lens busy after the original stopped).
 * - A track that ends by itself (the system took the camera, unplugged) = closed; the Lounge's Camera opens it again.
 *
 * No DOM at import; getUserMedia, the release and the clock are injected (tests/online-compete-video-harness.mjs).
 */

import { releaseTrackCopies } from './track_copies.js';

// The Lounge camera's size (compete_video_runtime.js LOUNGE_CAMERA_SIZE) - the server's top layer of a lounge camera
export const TALKING_CAMERA_CONSTRAINTS = Object.freeze({
    facingMode: 'user',
    width: { ideal: 640 },
    height: { ideal: 360 },
    frameRate: { ideal: 24, max: 30 },
});
// After the tap the server has to show it (ShowLoungeCamera, then a venue read): the camera is kept open this long
// meanwhile, then it closes unless the Lounge or the Stage holds it
export const OPENED_GRACE_MS = 20_000;

/**
 * What a failed open means for the person: `denied` (the permission refused), `none` (no camera here), `failed`
 */
export function openFailure(error) {
    const name = typeof error?.name === 'string' ? error.name : '';

    if (name === 'NotAllowedError' || name === 'SecurityError' || name === 'PermissionDeniedError') {
        return 'denied';
    }

    if (name === 'NotFoundError' || name === 'OverconstrainedError' || name === 'DevicesNotFoundError') {
        return 'none';
    }

    return 'failed';
}

export class TalkingCamera {
    /**
     * @param {object} [options]
     * @param {function(object): Promise<MediaStream>} [options.getUserMedia]
     * @param {function(MediaStreamTrack): (Promise|null)} [options.release]  track_copies.js releaseTrackCopies
     * @param {function(): number} [options.now]
     * @param {function(): void} [options.onChange]
     */
    constructor({
        getUserMedia = (constraints) => globalThis.navigator.mediaDevices.getUserMedia(constraints),
        release = (track) => releaseTrackCopies(track),
        now = () => Date.now(),
        onChange = () => {},
    } = {}) {
        this.getUserMedia = getUserMedia;
        this.release = release;
        this.now = now;
        this.onChange = onChange;
        this.track = null;
        this.opening = null;
        this.openedAt = null;
        // Each stop() starts a new one: a camera the browser hands over for an older one (the page left, the countdown
        // came while it asked) is stopped on arrival - never a lens left on that nothing holds
        this.generation = 0;
        // How the last open ended: null, 'denied', 'none', 'failed'
        this.error = null;
    }

    /** The camera is open and sends pictures */
    isLive() {
        return this.track !== null && this.track.readyState !== 'ended';
    }

    /** Opened by a tap a moment ago - kept while the server has not shown it yet (OPENED_GRACE_MS) */
    justOpened() {
        return this.isLive() && this.openedAt !== null && this.now() - this.openedAt < OPENED_GRACE_MS;
    }

    /**
     * The person's tap: the browser asks for the camera now. Resolves 'ok' or the failure (openFailure()), 'stopped' when
     * stop() came while the browser asked (its camera is stopped on arrival); never throws.
     *
     * @returns {Promise<'ok'|'denied'|'none'|'failed'|'stopped'>}
     */
    open() {
        if (this.isLive()) {
            this.openedAt = this.now();

            return Promise.resolve('ok');
        }

        if (this.opening !== null) {
            return this.opening;
        }

        this.error = null;
        const generation = this.generation;
        const opening = Promise.resolve()
            .then(() => this.getUserMedia({ video: { ...TALKING_CAMERA_CONSTRAINTS }, audio: false }))
            .then((stream) => {
                // Stopped while the browser asked: nothing of it is kept
                if (generation !== this.generation) {
                    for (const any of stream?.getTracks?.() ?? []) {
                        try {
                            any.stop?.();
                        } catch (e) {
                            // Stopped already
                        }
                    }

                    return 'stopped';
                }

                const track = stream?.getVideoTracks?.()[0] ?? null;

                // Any other track of the stream is not ours to keep
                for (const other of stream?.getTracks?.() ?? []) {
                    if (other !== track) {
                        other.stop?.();
                    }
                }

                if (track === null) {
                    this.error = 'none';

                    return 'none';
                }

                this.track = track;
                this.openedAt = this.now();
                track.addEventListener?.('ended', () => {
                    if (this.track === track) {
                        this.track = null;
                        this.openedAt = null;
                        this.onChange();
                    }
                });

                return 'ok';
            })
            .catch((error) => {
                if (generation !== this.generation) {
                    return 'stopped';
                }

                this.error = openFailure(error);

                return this.error;
            })
            .finally(() => {
                // A newer tap's question (after a stop()) is its own
                if (this.opening === opening) {
                    this.opening = null;
                }

                this.onChange();
            });
        this.opening = opening;

        return opening;
    }

    /** Closes it: the SDK's copies first, then the lens. While the browser still asks, its answer is stopped on arrival */
    stop() {
        this.generation++;
        // A tap after this one asks the browser anew - never handed the stopped question's answer
        this.opening = null;
        const track = this.track;

        if (track === null) {
            return;
        }

        this.track = null;
        this.openedAt = null;

        const stopLens = () => {
            try {
                track.stop();
            } catch (e) {
                // Stopped already
            }
        };

        let released = null;

        try {
            released = this.release(track);
        } catch (e) {
            released = null;
        }

        if (released !== null && typeof released?.then === 'function') {
            released.then(stopLens, stopLens);
        } else {
            stopLens();
        }

        this.onChange();
    }
}
