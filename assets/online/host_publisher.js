/**
 * A host's own camera, microphone and shared screen in a video room (docs/features/online-competitions/venue-parts.md
 * §3) - what the studio (online_studio_controller.js) and the stage (online_stage_controller.js) both publish. The
 * tracks are the page's (getUserMedia / getDisplayMedia), never the SDK's: a dropped connection loses the publications,
 * publish() after the new session puts the same tracks back.
 *
 * - start(): camera + microphone in one ask (`camera: false`: the microphone alone - "Go back on air" with the camera
 *   off) - `{ok: true}` or `{ok: false, error: 'camera_denied'|'camera_missing'|'camera_failed'}`;
 * - publish(): every live track that is not published yet (after start(), after a new session);
 * - setMuted(): the microphone - its publication muted, else the track disabled;
 * - camera(on): the camera alone - off = the publication muted (the SDK's disableVideo) and the track disabled, never
 *   left and joined again; on = the same track again at once (a new one only when there is none);
 * - hold(held): the camera not sent while the host hides from the stage ("Hide me") - the own preview keeps it;
 * - sending(kind): what the others get now - the beat says it (StagePresence); `published()` = a publication of a
 *   live track (an ended or platform-muted one sends nothing: the beat must never say otherwise);
 * - watch(): a track's `ended` drops its publication, `mute` / `unmute` reach onChange (`camera_muted`…);
 * - pause() / resume(): away on a hidden page while the platform holds the camera (cameraStoppedByPlatform()) - the
 *   microphone stopped, then a new one muted as it was, the camera again when the platform did not give it back;
 * - share(): the screen (the browser's own "Stop sharing" unpublishes it - onChange);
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
        // The host turned the camera off (the track kept, disabled) / hides from the stage (the track sent to nobody)
        this.cameraOff = false;
        this.cameraHeld = false;
        // Away on a hidden page: the microphone was stopped by us (pause()) - resume() takes a new one
        this.pausedMic = null;
        // resume() under way (one at a time)
        this.resuming = null;
    }

    /**
     * The tracks tell what the platform does to them: `ended` (unplugged, taken away, Android in the background) drops
     * the publication - the session let go of its copy already - and `mute` / `unmute` (iOS in the background) are
     * told to the page (onChange) so it can say "away" at once
     */
    watch(kind, track) {
        if (!track?.addEventListener) {
            return;
        }

        const mine = () => this.local[kind]?.track === track;
        track.addEventListener('ended', () => {
            if (mine()) {
                this.local[kind].publication = null;
                this.local[kind].muted = false;
                this.onChange(`${kind}_ended`);
            }
        });
        track.addEventListener('mute', () => mine() && this.onChange(`${kind}_muted`));
        track.addEventListener('unmute', () => mine() && this.onChange(`${kind}_unmuted`));
    }

    has(kind) {
        return this.local[kind] !== null && this.local[kind].track !== null;
    }

    /** The track gives something now: live, and not muted by the platform (iOS / Android in the background) */
    live(kind) {
        const track = this.local[kind]?.track ?? null;

        return track !== null && track.readyState === 'live' && track.muted !== true;
    }

    /** Published, and its track live - a publication of an ended or platform-muted track sends nothing */
    published(kind) {
        return this.local[kind]?.publication != null && this.live(kind);
    }

    /** The camera is on (the host's own button) and its track not ended - whether anybody gets it is sending('camera') */
    cameraIsOn() {
        return this.has('camera') && !this.cameraOff && this.local.camera.track.readyState === 'live';
    }

    /**
     * The platform stopped the camera (iOS mutes it while the page is hidden, Android releases it): the track muted or
     * ended while the host had it on - the one sign a hidden page is away (a computer behind another tab keeps it)
     */
    cameraStoppedByPlatform() {
        const track = this.local.camera?.track ?? null;

        return track !== null && !this.cameraOff && (track.readyState !== 'live' || track.muted === true);
    }

    /** Away (paused()): the microphone stopped by the page itself while the platform holds the camera */
    get paused() {
        return this.pausedMic !== null;
    }

    /** What the others get now: a picture, a microphone published (muted or not), a screen */
    sending(kind) {
        // Away: nothing at all until resume() - also a camera the platform gave back by itself
        if (this.paused) {
            return false;
        }

        if (kind === 'camera') {
            return this.cameraIsOn() && !this.cameraHeld && this.published('camera') && this.local.camera.muted !== true;
        }

        return this.published(kind);
    }

    track(kind) {
        return this.local[kind]?.track ?? null;
    }

    canShare() {
        return typeof this.media?.getDisplayMedia === 'function';
    }

    /** `muted`: nobody may hear this microphone yet (the stage is off air) - never open for a moment first */
    async start({ muted = false, camera = true } = {}) {
        try {
            const stream = await this.media.getUserMedia({ video: camera ? { ...CAMERA_CONSTRAINTS } : false, audio: { ...MICROPHONE_CONSTRAINTS } });
            this.local.camera = camera ? { track: stream.getVideoTracks()[0] ?? null, publication: null } : null;
            this.local.microphone = { track: stream.getAudioTracks()[0] ?? null, publication: null };
            this.watch('camera', this.local.camera?.track);
            this.watch('microphone', this.local.microphone.track);
            this.micMuted = muted;
            this.cameraOff = !camera;
            this.pausedMic = null;
            await this.publish();

            return { ok: true };
        } catch (e) {
            this.stopAll();

            return { ok: false, error: cameraError(e) };
        }
    }

    async publish() {
        // Away (a new session meanwhile): nothing goes out before resume()
        if (this.paused) {
            return;
        }

        for (const kind of KINDS) {
            const local = this.local[kind];
            const session = this.session();

            if (!local?.track || local.track.readyState !== 'live' || local.publication || session === null) {
                continue;
            }

            // Off, or hidden from the stage: published only once it is wanted - nothing goes out first
            if (kind === 'camera' && (this.cameraOff || this.cameraHeld)) {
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

        // Away: the microphone comes back as the host leaves it now
        if (this.pausedMic !== null) {
            this.pausedMic.muted = muted;

            return;
        }

        const publication = this.local.microphone?.publication;

        if (publication) {
            await (muted ? publication.mute() : publication.unmute()).catch(() => {});
        } else if (this.local.microphone?.track) {
            this.local.microphone.track.enabled = !muted;
        }
    }

    async camera(on) {
        if (!on) {
            this.cameraOff = true;
            await this.followCamera();

            return true;
        }

        // The same track again: no new ask, no second track left running
        if (this.has('camera') && this.local.camera.track.readyState === 'live') {
            this.cameraOff = false;
            await this.followCamera();

            return true;
        }

        try {
            const stream = await this.media.getUserMedia({ video: { ...CAMERA_CONSTRAINTS } });
            await this.replaceCamera(stream.getVideoTracks()[0] ?? null);
            this.cameraOff = false;
            await this.followCamera();

            return true;
        } catch (e) {
            this.onError(cameraError(e) === 'camera_denied' ? 'camera_denied' : 'camera_failed');

            return false;
        }
    }

    /** A new camera track in place of the old one (ended, or still held by the platform): the old one unpublished first */
    async replaceCamera(track) {
        const old = this.local.camera;
        const session = this.session();

        if (old?.publication && session !== null) {
            await session.unpublish(old.track).catch(() => {});
        }

        old?.track?.stop?.();
        this.local.camera = { track, publication: null };
        this.watch('camera', track);
    }

    /**
     * Away: the page is hidden and the platform holds the camera - the microphone is **stopped** (not only muted: the
     * orange dot goes and the phone may let the page sleep; nothing of the pocket is heard). The camera is left as the
     * platform has it, its publication muted: when iOS gives the camera back by itself nothing goes out before resume().
     * Synchronous on purpose - the track stops in the hiding task itself (the page may not run again); the room hears of
     * it without being waited for
     */
    pause() {
        const mic = this.local.microphone;

        if (this.paused || !mic?.track) {
            return false;
        }

        this.pausedMic = { muted: this.micMuted };
        const publication = mic.publication;
        mic.publication = null;
        mic.track.stop?.();
        const session = this.session();

        if (publication && session !== null) {
            session.unpublish(mic.track).catch(() => {});
        }

        const camera = this.local.camera;

        if (camera?.publication && camera.muted !== true) {
            camera.muted = true;
            camera.publication.mute().catch(() => {});
        }

        return true;
    }

    /**
     * Back from away: a new microphone (muted as it was), and the camera again when the platform has not given it back
     * by itself (`freshCamera`, or the track ended) - `{ok}` or `{ok: false, error}` (a refusal without a tap: the page
     * shows its button)
     */
    resume({ freshCamera = false } = {}) {
        // One at a time: a second call (the recheck and a tap together) waits for the first - two would each take a
        // microphone and the first one's would never be stopped
        if (this.resuming === undefined || this.resuming === null) {
            this.resuming = this.resumeOnce({ freshCamera }).finally(() => {
                this.resuming = null;
            });
        }

        return this.resuming;
    }

    async resumeOnce({ freshCamera }) {
        if (!this.paused) {
            return { ok: true };
        }

        const camera = this.local.camera !== null && !this.cameraOff && (freshCamera || this.local.camera.track?.readyState !== 'live' || this.local.camera.track?.muted === true);

        try {
            const stream = await this.media.getUserMedia({ video: camera ? { ...CAMERA_CONSTRAINTS } : false, audio: { ...MICROPHONE_CONSTRAINTS } });

            // The page went (close()) while the device was asked: nothing of it is kept
            if (!this.paused) {
                stream.getTracks().forEach((track) => track.stop());

                return { ok: false, error: null };
            }

            if (camera) {
                await this.replaceCamera(stream.getVideoTracks()[0] ?? null);
            }

            this.local.microphone = { track: stream.getAudioTracks()[0] ?? null, publication: null };
            this.watch('microphone', this.local.microphone.track);
            this.micMuted = this.pausedMic.muted;
            this.pausedMic = null;
            await this.publish();
            await this.followCamera();

            return { ok: true };
        } catch (e) {
            return { ok: false, error: cameraError(e) };
        }
    }

    /** Hidden from the stage: the camera goes to nobody, the own preview keeps it (the same devices on "Show me") */
    async hold(held) {
        this.cameraHeld = held === true;
        await this.followCamera();
    }

    /**
     * The camera's publication follows what is wanted - muted (the SDK's disableVideo), unmuted, published the first
     * time; the track itself is disabled only while the camera is off (the light goes off, the preview shows nothing)
     */
    async followCamera() {
        const local = this.local.camera;

        if (!local?.track) {
            return;
        }

        const wanted = !this.cameraOff && !this.cameraHeld && !this.paused;
        const publication = local.publication;

        if (!wanted && publication && local.muted !== true) {
            local.muted = true;
            // The SDK hears of it before the track goes dark (realtimekit_session.js letGo())
            await publication.mute().catch(() => {});
        }

        local.track.enabled = !this.cameraOff;

        if (wanted && publication && local.muted === true) {
            local.muted = false;
            await publication.unmute().catch(() => {
                local.muted = true;
                this.onError('camera_failed');
            });
        } else if (wanted && !publication) {
            await this.publish();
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
                this.local[kind].muted = false;
            }
        }
    }

    /** The page goes: every track with it */
    close() {
        this.pausedMic = null;

        for (const kind of KINDS) {
            this.local[kind]?.track?.stop?.();
            this.local[kind] = null;
        }
    }
}
