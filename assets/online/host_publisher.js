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
 * - letCameraGo() / cameraBack(): the platform took only the camera of a hidden page (a tablet, a computer): the microphone
 *   goes on, the camera counts as off until the page is in front again;
 * - pause() / resume(): away on a hidden page while the platform holds the camera (cameraStoppedByPlatform()) - the
 *   microphone stopped, then a new one muted as it was, the camera again when the platform did not give it back;
 * - useDevice(kind, id): another camera / microphone in the same publication, never off the air (call_devices.js);
 *   `devices` = the ones this browser chose, asked `exact` by every start, each kind falling back alone (open());
 * - share(): the screen (the browser's own "Stop sharing" unpublishes it - onChange);
 * - stop(kind) / stopAll(): unpublished and the track stopped; lost(): the session went, the tracks stay;
 * - canShare(): a computer's browser that can share a screen - phones cannot (no getDisplayMedia).
 *
 * No DOM; `media` (navigator.mediaDevices), `session()` and `onChange` / `onError` are injected
 * (tests/online-stage-harness.mjs).
 */

import { SOURCE_CAMERA, SOURCE_MICROPHONE, SOURCE_SCREEN_SHARE } from './live_session.js';
import { releaseTrackCopies } from './track_copies.js';

export const KINDS = Object.freeze(['camera', 'microphone', 'screen']);
const SOURCES = { camera: SOURCE_CAMERA, microphone: SOURCE_MICROPHONE, screen: SOURCE_SCREEN_SHARE };
export const CAMERA_CONSTRAINTS = Object.freeze({ width: { ideal: 1280 }, height: { ideal: 720 }, frameRate: { ideal: 30 } });
export const MICROPHONE_CONSTRAINTS = Object.freeze({ echoCancellation: true, noiseSuppression: true, autoGainControl: true });

// A camera chosen by the way it faces (call_devices.js: the apps' web views list a front and a back camera, often unnamed)
export const FACING_PREFIX = 'facing:';

/**
 * What getUserMedia is asked for (call_devices.js): the page's own constraints + the device (`exact`: picked now - a
 * failure is said; `ideal`: remembered - gone = another one by itself)
 *
 * @param {'camera'|'microphone'} kind
 * @param {string|null} id     a deviceId, `facing:user` / `facing:environment`, or null = the browser's choice
 * @param {{exact?: boolean}} [options]
 */
export function constraintFor(kind, id, { exact = false } = {}) {
    const base = kind === 'camera' ? { ...CAMERA_CONSTRAINTS } : { ...MICROPHONE_CONSTRAINTS };

    if (typeof id !== 'string' || id === '') {
        return base;
    }

    const how = exact ? 'exact' : 'ideal';

    if (kind === 'camera' && id.startsWith(FACING_PREFIX)) {
        return { ...base, facingMode: { [how]: id.slice(FACING_PREFIX.length) } };
    }

    return { ...base, deviceId: { [how]: id } };
}

export function cameraError(error) {
    if (error?.name === 'NotAllowedError' || error?.name === 'SecurityError') {
        return 'camera_denied';
    }

    return error?.name === 'NotFoundError' || error?.name === 'OverconstrainedError' ? 'camera_missing' : 'camera_failed';
}

/** A remembered device that cannot be opened (gone, or busy elsewhere) - never a refusal, which stays a refusal */
function relaxable(error) {
    return ['OverconstrainedError', 'NotFoundError', 'NotReadableError'].includes(error?.name);
}

/** Tracks of two asks as one stream (what start() / resume() read) */
function streamOf(tracks) {
    return {
        getTracks: () => [...tracks],
        getVideoTracks: () => tracks.filter((track) => track.kind === 'video'),
        getAudioTracks: () => tracks.filter((track) => track.kind === 'audio'),
    };
}

export class HostPublisher {
    constructor({ media = globalThis.navigator?.mediaDevices ?? null, session = () => null, onChange = () => {}, onError = () => {}, devices = {}, phone = () => false } = {}) {
        this.media = media;
        // A phone opens one camera at a time (useDevice())
        this.phone = phone;
        // The camera and microphone this browser chose (call_devices.js) - asked `exact`, gone = another one
        this.chosen = { camera: devices.camera ?? null, microphone: devices.microphone ?? null };
        this.session = session;
        this.onChange = onChange;
        this.onError = onError;
        this.local = { camera: null, microphone: null, screen: null };
        this.micMuted = false;
        // The host turned the camera off (the track kept, disabled) / hides from the stage (the track sent to nobody)
        this.cameraOff = false;
        this.cameraHeld = false;
        // A hidden page whose camera the platform took, the microphone going on (host_away.js, a tablet or a computer)
        this.cameraTaken = false;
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
                // Kept aside: another device takes the same place in the room (useDevice())
                this.local[kind].endedPublication = this.local[kind].publication;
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
            return this.cameraIsOn() && !this.cameraHeld && !this.cameraTaken && this.published('camera') && this.local.camera.muted !== true;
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
            const stream = await this.open({ camera, microphone: true });
            this.local.camera = camera ? { track: stream.getVideoTracks()[0] ?? null, publication: null } : null;
            this.local.microphone = { track: stream.getAudioTracks()[0] ?? null, publication: null };
            this.watch('camera', this.local.camera?.track);
            this.watch('microphone', this.local.microphone.track);
            this.micMuted = muted;
            this.cameraOff = !camera;
            this.cameraTaken = false;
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
            if (kind === 'camera' && (this.cameraOff || this.cameraHeld || this.cameraTaken)) {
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
            const stream = await this.open({ camera: true });
            await this.replaceCamera(stream.getVideoTracks()[0] ?? null);
            this.cameraOff = false;
            await this.followCamera();

            return true;
        } catch (e) {
            this.onError(cameraError(e) === 'camera_denied' ? 'camera_denied' : 'camera_failed');

            return false;
        }
    }

    /** What getUserMedia is asked for: the page's constraints + the chosen device */
    constraint(kind, { exact = false, id = this.chosen[kind] } = {}) {
        return constraintFor(kind, id, { exact });
    }

    /**
     * The camera / microphone this browser chose, asked as `exact` (Chrome leaves an `ideal` device id aside and opens
     * the system's default - measured 2026-12-22); gone, or busy elsewhere = whatever the browser gives - **per kind**:
     * one remembered device gone never costs the other one (the error does not say which failed, so each is asked alone)
     */
    async open({ camera = false, microphone = false }) {
        const exact = { camera: camera && this.chosen.camera !== null, microphone: microphone && this.chosen.microphone !== null };
        const ask = (video, audio) => this.media.getUserMedia({
            video: video === null ? false : this.constraint('camera', { exact: video }),
            audio: audio === null ? false : this.constraint('microphone', { exact: audio }),
        });
        const both = (how) => ask(camera ? how.camera : null, microphone ? how.microphone : null);

        if (!exact.camera && !exact.microphone) {
            return both(exact);
        }

        try {
            return await both(exact);
        } catch (e) {
            if (!relaxable(e)) {
                throw e;
            }
        }

        // One kind asked exactly: that one failed - relaxed, the other one asked as before
        if (!(exact.camera && exact.microphone)) {
            return both({ camera: false, microphone: false });
        }

        // Both remembered: each alone, exact first, the browser's own only for the one that failed
        const alone = async (kind) => {
            const once = (how) => (kind === 'camera' ? ask(how, null) : ask(null, how));

            try {
                return await once(true);
            } catch (e) {
                if (!relaxable(e)) {
                    throw e;
                }

                return once(false);
            }
        };
        const video = await alone('camera');
        let audio;

        try {
            audio = await alone('microphone');
        } catch (e) {
            video.getTracks().forEach((track) => track.stop());

            throw e;
        }

        return streamOf([...video.getVideoTracks(), ...audio.getAudioTracks()]);
    }

    /**
     * Another camera or microphone (the bar's menus, call_devices.js), **without leaving the air**: the new track goes
     * into the same publication (the session's replaceTrack(): watchers keep their subscription, a muted microphone or a
     * held camera stays so), the old track is stopped after. Nothing open yet, or away: remembered for the next start.
     * `exact`: picked by the host - a device that cannot open is said and the old one kept; a fallback (unplugged) is
     * asked as `ideal`. A Leave, away or a new session during the switch: the new track goes again (`error: null`).
     * `{ok}` / `{ok: false, error}` - `camera_lost`: a phone's camera stopped for the try and none came back
     */
    async useDevice(kind, id, { exact = true } = {}) {
        if (kind !== 'camera' && kind !== 'microphone') {
            return { ok: false, error: 'camera_failed' };
        }

        const before = this.chosen[kind];
        this.chosen[kind] = typeof id === 'string' && id !== '' ? id : null;
        const old = this.local[kind];

        if (this.paused || !old?.track) {
            return { ok: true };
        }

        const ask = () => this.media.getUserMedia(kind === 'camera' ? { video: this.constraint(kind, { exact }) } : { audio: this.constraint(kind, { exact }) });
        let stream;
        // A phone opens one camera at a time (iOS, many Android phones): the old one is stopped first there - a blink
        // of black for the others instead of a refusal. A computer never: its camera busy in another app is a refusal,
        // and the working camera stays
        let stoppedFirst = false;

        try {
            stream = await ask();
        } catch (e) {
            if (kind === 'camera' && e?.name === 'NotReadableError' && this.phone() && old.track.readyState === 'live' && this.local[kind] === old) {
                // The SDK's clone holds the lens too (track_copies.js): let go first, or the other lens is refused again
                const copies = releaseTrackCopies(old.track);

                if (copies !== null) {
                    await copies;
                }

                old.track.stop?.();
                stoppedFirst = true;

                try {
                    stream = await ask();
                } catch (again) {
                    // The old camera is gone now: back to it as it was (the ended path), the host is told
                    return this.deviceFailed(kind, before, again, old);
                }
            } else {
                return this.deviceFailed(kind, before, e, null);
            }
        }

        const track = (kind === 'camera' ? stream.getVideoTracks() : stream.getAudioTracks())[0] ?? null;

        // Changed meanwhile (another pick, away, the page went): this one is nobody's
        if (track === null || this.local[kind] !== old || this.paused) {
            stream.getTracks?.().forEach((one) => one.stop());

            if (track === null) {
                this.chosen[kind] = before;
            }

            if (stoppedFirst && this.local[kind] === old) {
                await this.lose(kind, old);
            }

            return { ok: false, error: track === null ? 'camera_missing' : null };
        }

        // As the old one was: a camera turned off stays dark, a muted microphone silent
        track.enabled = kind === 'camera' ? !this.cameraOff : old.track.readyState === 'live' ? old.track.enabled : !this.micMuted;
        const session = this.session();
        // Published, or published until the device went (unplugged): the new track takes the same place in the room
        const known = old.publication ?? old.endedPublication ?? null;
        let publication = null;

        if (known && session !== null && typeof session.replaceTrack === 'function') {
            try {
                publication = await session.replaceTrack(old.track, track);
            } catch (e) {
                // Published from nothing below - the old one taken out first
                await session.unpublish(old.track).catch(() => {});
                publication = null;
            }
        } else if (known && session !== null) {
            await session.unpublish(old.track).catch(() => {});
        }

        // A Leave, away or a new session while the room took the new track: the room has the new one now (the old
        // one's unpublish found nothing) - it goes, never a live track left published or a microphone open while away
        if (this.local[kind] !== old || this.paused || this.session() !== session) {
            if (session !== null) {
                await session.unpublish(track).catch(() => {});
            }

            track.stop?.();
            this.chosen[kind] = before;

            if (this.local[kind] === old) {
                // Published again from nothing when it comes back (resume(), the new session's publish())
                if (old.publication === known) {
                    old.publication = null;
                    old.muted = false;
                }

                old.endedPublication = null;

                if (stoppedFirst) {
                    await this.lose(kind, old);
                }
            }

            return { ok: false, error: null };
        }

        // The room's state of the place (a muted microphone, a held camera stays so), then the host's wish on top
        this.local[kind] = { track, publication: publication ?? null, muted: publication?.isMuted === true };
        this.watch(kind, track);

        if (!stoppedFirst) {
            old.track.stop?.();
        }

        if (!publication) {
            await this.publish();
        }

        if (kind === 'camera') {
            await this.followCamera();
        } else if (publication && (publication.isMuted === true) !== this.micMuted) {
            await this.setMuted(this.micMuted);
        }

        this.onChange(`${kind}_switched`);

        return { ok: true };
    }

    /**
     * A device that would not open: the choice before stays (`before`); a camera stopped for the try (`stopped`) comes
     * back as the one before. Not even that one: `camera_lost` - nothing is on, and nothing says otherwise
     */
    async deviceFailed(kind, before, error, stopped) {
        this.chosen[kind] = before;

        if (stopped !== null && kind === 'camera') {
            if (this.local.camera !== stopped) {
                return { ok: false, error: null };
            }

            try {
                const again = await this.open({ camera: true });
                const track = again.getVideoTracks()[0] ?? null;

                if (track === null || this.local.camera !== stopped || this.paused) {
                    again.getTracks().forEach((one) => one.stop());

                    throw Object.assign(new Error('No camera'), { name: 'NotFoundError' });
                }

                await this.replaceCamera(track);
                await this.followCamera();
            } catch (e) {
                await this.lose('camera', stopped);

                // A Leave or away meanwhile: nothing to say - the page went, or the way back opens a camera
                return { ok: false, error: this.local.camera === stopped && !this.paused ? 'camera_lost' : null };
            }
        }

        return { ok: false, error: cameraError(error) };
    }

    /**
     * A track stopped by the page itself is gone (stop() fires no `ended`): out of the room as the ended path does it -
     * the beat says no camera, the bar shows it off, the Camera button opens one again
     */
    async lose(kind, entry) {
        if (this.local[kind] === entry) {
            const session = this.session();

            if ((entry.publication || entry.endedPublication) && session !== null) {
                await session.unpublish(entry.track).catch(() => {});
            }

            entry.publication = null;
            entry.endedPublication = null;
            entry.muted = false;
            this.onChange(`${kind}_ended`);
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
            const stream = await this.open({ camera, microphone: true });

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

    /** The platform took the camera of a hidden page and the microphone goes on: the camera counts as off, no black picture */
    async letCameraGo() {
        this.cameraTaken = true;
        await this.followCamera();
    }

    /**
     * The page is in front again: the camera as the platform gave it back, else taken anew (`fresh`; not where the browser
     * would ask the host without a tap). Not to be had: off, and the bar's Camera button opens one. The microphone is never touched
     */
    async cameraBack({ fresh = true } = {}) {
        this.cameraTaken = false;
        const before = this.local.camera;

        if (!this.cameraStoppedByPlatform()) {
            await this.followCamera();

            return;
        }

        const changed = () => this.local.camera !== before || this.cameraTaken || this.cameraOff || this.paused;
        let track = null;
        let error = null;

        if (fresh) {
            try {
                track = (await this.open({ camera: true })).getVideoTracks()[0] ?? null;
            } catch (e) {
                error = cameraError(e) === 'camera_denied' ? 'camera_denied' : 'camera_failed';
            }
        }

        // Hidden again, switched or left while the device was asked: nothing of it is kept
        if (changed()) {
            track?.stop();

            return;
        }

        if (track !== null) {
            await this.replaceCamera(track);
            await this.followCamera();

            return;
        }

        before.track.stop?.();
        await this.lose('camera', before);

        if (error !== null) {
            this.onError(error);
        }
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

        const wanted = !this.cameraOff && !this.cameraHeld && !this.cameraTaken && !this.paused;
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
        this.cameraTaken = false;

        for (const kind of KINDS) {
            this.local[kind]?.track?.stop?.();
            this.local[kind] = null;
        }
    }
}
