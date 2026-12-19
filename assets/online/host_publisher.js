/**
 * A host's own camera, microphone and shared screen in a video room (docs/features/online-competitions/venue-parts.md
 * §3) - what the studio (online_studio_controller.js) and the stage (online_stage_controller.js) both publish. The
 * tracks are the page's (getUserMedia / getDisplayMedia), never the SDK's: a dropped connection loses the publications,
 * publish() after the new session puts the same tracks back.
 *
 * - start(): camera + microphone in one ask - `{ok: true}` or `{ok: false, error: 'camera_denied'|'camera_missing'|'camera_failed'}`;
 * - publish(): every live track that is not published yet (after start(), after a new session);
 * - mute() / unmute(): the microphone - its publication muted, else the track disabled;
 * - camera(on): the camera alone; share(): the screen (the browser's own "Stop sharing" unpublishes it - onChange);
 * - stop(kind) / stopAll(): unpublished and the track stopped; lost(): the session went, the tracks stay;
 * - canShare(): a computer's browser that can share a screen - phones cannot (no getDisplayMedia).
 *
 * No DOM; `media` (navigator.mediaDevices), `session()` and `onChange` / `onError` are injected
 * (tests/online-stage-harness.mjs).
 */

import { SOURCE_CAMERA, SOURCE_MICROPHONE, SOURCE_SCREEN_SHARE } from './live_session.js';

export const KINDS = Object.freeze(['camera', 'microphone', 'screen']);
const SOURCES = { camera: SOURCE_CAMERA, microphone: SOURCE_MICROPHONE, screen: SOURCE_SCREEN_SHARE };
export const CAMERA_CONSTRAINTS = Object.freeze({ width: { ideal: 1280 }, height: { ideal: 720 }, frameRate: { ideal: 30 } });
export const MICROPHONE_CONSTRAINTS = Object.freeze({ echoCancellation: true, noiseSuppression: true, autoGainControl: true });

export function cameraError(error) {
    if (error?.name === 'NotAllowedError' || error?.name === 'SecurityError') {
        return 'camera_denied';
    }

    return error?.name === 'NotFoundError' || error?.name === 'OverconstrainedError' ? 'camera_missing' : 'camera_failed';
}

export class HostPublisher {
    constructor({ media = globalThis.navigator?.mediaDevices ?? null, session = () => null, onChange = () => {}, onError = () => {} } = {}) {
        this.media = media;
        this.session = session;
        this.onChange = onChange;
        this.onError = onError;
        this.local = { camera: null, microphone: null, screen: null };
        this.micMuted = false;
    }

    has(kind) {
        return this.local[kind] !== null && this.local[kind].track !== null;
    }

    published(kind) {
        return this.local[kind]?.publication != null;
    }

    track(kind) {
        return this.local[kind]?.track ?? null;
    }

    canShare() {
        return typeof this.media?.getDisplayMedia === 'function';
    }

    /** `muted`: nobody may hear this microphone yet (the stage is off air) - never open for a moment first */
    async start({ muted = false } = {}) {
        try {
            const stream = await this.media.getUserMedia({ video: { ...CAMERA_CONSTRAINTS }, audio: { ...MICROPHONE_CONSTRAINTS } });
            this.local.camera = { track: stream.getVideoTracks()[0] ?? null, publication: null };
            this.local.microphone = { track: stream.getAudioTracks()[0] ?? null, publication: null };
            this.micMuted = muted;
            await this.publish();

            return { ok: true };
        } catch (e) {
            this.stopAll();

            return { ok: false, error: cameraError(e) };
        }
    }

    async publish() {
        for (const kind of KINDS) {
            const local = this.local[kind];
            const session = this.session();

            if (!local?.track || local.track.readyState !== 'live' || local.publication || session === null) {
                continue;
            }

            if (kind === 'microphone') {
                local.track.enabled = !this.micMuted;
            }

            try {
                local.publication = await session.publish(local.track, { source: SOURCES[kind], simulcastLayers: kind === 'screen' ? false : undefined });

                if (kind === 'microphone' && this.micMuted) {
                    await local.publication.mute();
                }
            } catch (e) {
                this.onError(kind === 'screen' ? 'share_failed' : 'camera_failed');
            }
        }
    }

    async setMuted(muted) {
        this.micMuted = muted;
        const publication = this.local.microphone?.publication;

        if (publication) {
            await (muted ? publication.mute() : publication.unmute()).catch(() => {});
        } else if (this.local.microphone?.track) {
            this.local.microphone.track.enabled = !muted;
        }
    }

    async camera(on) {
        if (!on) {
            await this.stop('camera');

            return true;
        }

        // Already on: never a second track left running
        if (this.has('camera')) {
            await this.publish();

            return true;
        }

        try {
            const stream = await this.media.getUserMedia({ video: { ...CAMERA_CONSTRAINTS } });
            this.local.camera = { track: stream.getVideoTracks()[0] ?? null, publication: null };
            await this.publish();

            return true;
        } catch (e) {
            this.onError(cameraError(e) === 'camera_denied' ? 'camera_denied' : 'camera_failed');

            return false;
        }
    }

    /**
     * The screen: true when it is shared now. Cancelled in the browser's picker = false, nothing said.
     */
    async share() {
        if (!this.canShare()) {
            return false;
        }

        try {
            const stream = await this.media.getDisplayMedia({ video: true, audio: false });
            const track = stream.getVideoTracks()[0] ?? null;

            if (track === null) {
                return false;
            }

            this.local.screen = { track, publication: null };
            // The browser's own "Stop sharing"
            track.addEventListener?.('ended', () => {
                if (this.local.screen?.track === track) {
                    this.stop('screen').then(() => this.onChange('screen_ended'));
                }
            });
            await this.publish();

            return this.local.screen?.track === track;
        } catch (e) {
            if (e?.name !== 'NotAllowedError' && e?.name !== 'AbortError') {
                this.onError('share_failed');
            }

            return false;
        }
    }

    async stop(kind) {
        const local = this.local[kind];

        if (!local) {
            return;
        }

        this.local[kind] = null;
        const session = this.session();

        if (local.publication && session !== null) {
            await session.unpublish(local.track).catch(() => {});
        }

        local.track?.stop?.();
    }

    async stopAll() {
        for (const kind of KINDS) {
            await this.stop(kind);
        }
    }

    /** The session went: the publications with it, the tracks stay the page's */
    lost() {
        for (const kind of KINDS) {
            if (this.local[kind]) {
                this.local[kind].publication = null;
            }
        }
    }

    /** The page goes: every track with it */
    close() {
        for (const kind of KINDS) {
            this.local[kind]?.track?.stop?.();
            this.local[kind] = null;
        }
    }
}
