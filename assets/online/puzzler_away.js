/**
 * The puzzler's page when the phone switches apps (docs/features/online-competitions/join-link.md "As built: the
 * puzzler's page in the background", the iOS background research of 2026-12-22; the hosts' side is host_away.js). iOS
 * mutes the camera of a hidden page and may suspend the page within seconds; Safari keeps an open microphone capturing;
 * Android releases the camera and freezes the page after a minute. So, while the page is hidden:
 *
 * - **away at once** (every platform): the page sends one beat with `visible: false` the moment it is hidden (and on
 *   `pagehide`), as a keepalive request - the control room says "page hidden" now instead of "solving, camera ok"
 *   until the beats stop. The beat's keys are the pinned set (the controller's heartbeatBody()), nothing new;
 * - **on a phone every open microphone stops** (the lounge's Microphone, the studio on air - compete_video_runtime.js
 *   pageAway()): the track is stopped, not muted - nothing of the pocket is heard, the phone may let the page sleep.
 *   A computer's hidden tab keeps its microphone, as the hosts' pages and calls do (Jan, 2026-12-22);
 * - on a phone **the lounge's and the talk's sound pauses** (the page's voice AudioContext suspended). The beeps keep
 *   their own context: GO and time's up are still heard;
 *
 * and when it is shown again (every platform):
 * - the sound resumes without a tap where the browser lets it (`suspended`, WebKit's `interrupted`); a countdown put on
 *   a context that stood still is planned again from the server's clock once the context runs;
 * - back within BACK_BY_ITSELF_MS: the microphones open again by themselves as they were, and a camera still `muted`
 *   CAMERA_RECHECK_MS after the page shows is taken again; later (iOS asks again for a capture idle over a minute, and a
 *   prompt nobody tapped for is a surprise) one tap: the camera banner says "Tap to turn your camera back on", the
 *   Microphone / Unmute button opens the microphone again. In our apps nothing prompts, so the camera comes back by
 *   itself whatever the while; the microphones still wait for the tap after a long while (a microphone opening by
 *   itself in a pocket is the one surprise worse than a tap).
 *
 * The server's rules stay as they are (a page silent for 62 s loses its lounge microphone and camera, a studio guest is
 * ended - OnlinePresence::GONE_AFTER_MS, LostStudioGuests).
 *
 * The iPhone's silent switch (Jan, 2026-12-22): the page plays through it only around GO and time's up - the audio
 * session is `playback` from LOUD_BEFORE_MS before the first beep until LOUD_AFTER_MS after GO, and for the time's-up
 * alarm (`play-and-record` if a microphone is open then), and the default again right after. The rest of the time the
 * page follows the switch and mixes with the puzzler's own music: the hosts' voices, the lounge, the talk. Where
 * `navigator.audioSession` is missing (Chrome, Firefox, older iOS) nothing is set. The Beeps switch stays.
 *
 * A microphone changes the iPhone's sound for good: WebKit goes to `play-and-record` (the volume of a call, sometimes
 * the earpiece) and stays there as long as anything sounds, also with the microphone closed again (WebKit bugs 236219,
 * 295889). So every microphone of the page says here when it opens and closes, and after the last one the session is
 * `playback` for AFTER_MICROPHONE_MS, then the default. And WebKit refuses a microphone while the session is `playback`:
 * whoever opens one says so BEFORE asking for it.
 *
 * No DOM at import: the controller (`host`), the timers and the navigator come in - tests/online-compete-harness.mjs.
 */

import { ALARM_PATTERN_MS, COUNTDOWN_BEEPS_MS, TONES } from './beeps.js';
import { HOST_VOICE_COUNTS_AS_ALARM } from './host_sound.js';
import { isMobileDevice } from './mobile_device.js';
import { resumeContext } from './page_voice.js';

// Back by itself only before the iPhone asks again for a capture idle over a minute (WebKit
// UserMediaPermissionRequestManagerProxy: > 1 min) - with CAMERA_RECHECK_MS after it, still under that minute.
// The twins of host_away.js AUTO_BACK_MS / RECHECK_MS
export const BACK_BY_ITSELF_MS = 50_000;
// iOS gives the camera back by itself on return, mostly at once; still muted after this = taken again
export const CAMERA_RECHECK_MS = 2_000;

export const SESSION_PLAYBACK = 'playback';
export const SESSION_PLAY_AND_RECORD = 'play-and-record';
// The silent switch is passed this long before the countdown's first beep (iOS reconfigures its session first) and
// until this long after GO / the alarm's last tone
export const LOUD_BEFORE_MS = 2_000;
export const LOUD_AFTER_MS = 1_500;
// After the last microphone closed: long enough for iOS to let go of the capture, which ends a moment after stop()
export const AFTER_MICROPHONE_MS = 1_000;
const COUNTDOWN_LOUD_FROM_MS = Math.max(...COUNTDOWN_BEEPS_MS) + LOUD_BEFORE_MS;
const ALARM_LOUD_MS = Math.max(...ALARM_PATTERN_MS) + TONES.alarm.durationMs + LOUD_AFTER_MS;
const GO_LOUD_MS = TONES.go.durationMs + LOUD_AFTER_MS;

/**
 * The audio session of the competition pages (navigator.audioSession, Safari 16.4+, also in WKWebView): `playback`
 * while loud (around GO, time's up), `play-and-record` if a microphone is open then, else what it was before - with
 * `playback` for a moment after the last microphone closed.
 */
export class AudioSessionHold {
    /**
     * @param {object|null} nav
     * @param {object} [options]
     * @param {boolean} [options.hostVoiceIsLoud]   a talking host plays through silent mode (host_sound.js)
     */
    constructor(nav = globalThis.navigator, {
        hostVoiceIsLoud = HOST_VOICE_COUNTS_AS_ALARM,
        setTimer = (task, ms) => setTimeout(task, ms),
        clearTimer = (timer) => clearTimeout(timer),
    } = {}) {
        this.session = nav?.audioSession ?? null;
        this.hostVoiceIsLoud = hostVoiceIsLoud;
        this.setTimer = setTimer;
        this.clearTimer = clearTimer;
        // What the site had before this page changed it (the default, `auto`)
        this.before = null;
        this.loud = false;
        this.hostTalking = false;
        // Who holds a microphone open: the video, a microphone test
        this.microphones = new Set();
        // The last microphone closed a moment ago
        this.settling = false;
        this.settleTimer = null;
        // The page hidden on a phone
        this.away = false;
    }

    supported() {
        return this.session !== null && typeof this.session === 'object' && typeof this.session.type === 'string';
    }

    /** Playing through the silent switch now (or no longer) */
    loudNow(on) {
        this.loud = on === true;
        this.apply();
    }

    /** A host's voice plays on this page now (or no longer) */
    hostTalks(on) {
        this.hostTalking = on === true;
        this.apply();
    }

    /**
     * A microphone of this page is open (or no longer) - said before it is asked for: a session on `playback` refuses it
     *
     * @param {boolean} open
     * @param {*} [holder]   whose it is; each says so for itself
     */
    microphoneOpen(open, holder = 'video') {
        if (this.microphones.has(holder) === (open === true)) {
            return;
        }

        if (open === true) {
            this.microphones.add(holder);
            this.settled();
        } else {
            this.microphones.delete(holder);

            // While loud the session goes to `playback` right here
            if (this.microphones.size === 0 && !this.isLoud()) {
                this.settling = true;
                this.settle();
            }
        }

        this.apply();
    }

    /**
     * The page hidden on a phone (or shown again): nothing but the beeps' own windows holds `playback` in the
     * background, where its timer may stand still - a microphone closed by the hiding settles once the page is back
     */
    awayNow(on) {
        this.away = on === true;

        if (this.away) {
            this.clearTimer(this.settleTimer);
        } else if (this.settling) {
            this.settle();
        }

        this.apply();
    }

    settle() {
        this.clearTimer(this.settleTimer);

        if (!this.away) {
            this.settleTimer = this.setTimer(() => {
                this.settled();
                this.apply();
            }, AFTER_MICROPHONE_MS);
        }
    }

    settled() {
        this.clearTimer(this.settleTimer);
        this.settleTimer = null;
        this.settling = false;
    }

    isLoud() {
        return this.loud || (this.hostVoiceIsLoud && this.hostTalking && !this.away);
    }

    type() {
        const loud = this.isLoud();

        if (this.microphones.size > 0) {
            return loud ? SESSION_PLAY_AND_RECORD : (this.before ?? 'auto');
        }

        return loud || (this.settling && !this.away) ? SESSION_PLAYBACK : (this.before ?? 'auto');
    }

    apply() {
        if (!this.supported()) {
            return;
        }

        try {
            this.before ??= this.session.type;

            if (this.session.type !== this.type()) {
                this.session.type = this.type();
            }
        } catch (e) {
            // A browser that refuses the type plays as before
        }
    }

    /** The page goes: the default again */
    release() {
        this.microphones.clear();
        this.settled();
        this.loud = false;
        this.hostTalking = false;
        this.apply();
    }
}

// The compete page has one: its microphones (the video's chunk) tell it here
export const audioSession = new AudioSessionHold();

// A camera not tried again yet: iOS still holds it (`muted`), Android let it go (`ended`) or it never opened (`idle`) -
// the reopen comes (600 ms, CAMERA_RECHECK_MS) or iOS gives it back by itself
const NOT_TRIED_YET = ['muted', 'ended', 'idle'];

/**
 * What the camera banner says after the page came back: `wait` - nothing for the first CAMERA_RECHECK_MS while the
 * camera was not tried again yet (iOS mostly gives it back by itself, Android's is reopened after 600 ms - a red
 * banner for that moment would only frighten), `back` - the calm "Tap to turn your camera back on" (a long while away:
 * only a tap may ask; or still held by iOS after the recheck), null - as ever, the red "The camera is off" (the reopen
 * was tried and failed: refused, busy, unavailable; or still gone after the recheck).
 */
export function cameraBanner({ returning, sinceShownMs, tapOnly = false, status }) {
    if (!returning || status === 'live' || status === 'opening') {
        return null;
    }

    // Also after a long while: iOS may give it back by itself
    if (NOT_TRIED_YET.includes(status) && sinceShownMs < CAMERA_RECHECK_MS) {
        return 'wait';
    }

    return tapOnly || status === 'muted' ? 'back' : null;
}

export class PuzzlerAway {
    /**
     * @param {object} options
     * @param {object} options.host  the compete controller: heartbeatBody(), api, beeps, voiceContext, videoPage, camera,
     *                               cameraIsWanted(), ensureCamera(), requestRender()
     */
    constructor({
        host,
        isHidden = () => globalThis.document?.visibilityState === 'hidden',
        nativeApp = () => globalThis.document?.documentElement?.classList?.contains('native-app') === true,
        isPhone = () => isMobileDevice(),
        now = () => Date.now(),
        setTimer = (task, ms) => setTimeout(task, ms),
        clearTimer = (timer) => clearTimeout(timer),
        session = audioSession,
    }) {
        this.host = host;
        this.isHidden = isHidden;
        this.nativeApp = nativeApp;
        this.isPhone = isPhone;
        this.now = now;
        this.setTimer = setTimer;
        this.clearTimer = clearTimer;
        this.session = session;
        // One away beat per hiding (visibilitychange and pagehide both come)
        this.awaySent = false;
        this.voicePaused = false;
        // Shown again after a hiding, until the camera is live again: {atMs, tapOnly}
        this.back = null;
        this.cameraTimer = null;
        // Through the silent switch: each window by its reason ('countdown' | 'alarm') - {untilMs, timer}
        this.windows = new Map();
        // The beeps' context asked to run again (a countdown on a context that stands still): once at a time
        this.beepsResuming = false;
    }

    /**
     * visibilitychange to hidden, pagehide: everything in this very task - the page may never run again before the
     * person is back
     */
    hidden() {
        this.clearTimer(this.cameraTimer);
        this.cameraTimer = null;
        this.back = null;

        if (!this.awaySent) {
            this.awaySent = this.sendAway();
        }

        // A window whose end passed while its timer stood still (a frozen page) never keeps `playback` in the background
        this.quietEnded();
        const phone = this.isPhone();
        this.session.awayNow(phone);
        this.call(() => this.host.videoPage?.pageAway?.(true, 0, { microphones: phone }));

        // The lounge and the talk out of the pocket; on a computer behind another tab they play on
        const voice = this.host.voiceContext ?? null;

        if (phone && voice?.state === 'running' && typeof voice.suspend === 'function') {
            this.call(() => voice.suspend()?.catch?.(() => {}));
            this.voicePaused = true;
        }
    }

    /** Shown again after `awayMs` hidden */
    shown(awayMs) {
        this.awaySent = false;
        const long = !Number.isFinite(awayMs) || awayMs > BACK_BY_ITSELF_MS;
        this.resumeSound();
        this.session.awayNow(false);
        // The microphones: after a long while by a tap, in the apps too
        this.call(() => this.host.videoPage?.pageAway?.(false, long ? Number.POSITIVE_INFINITY : awayMs));

        if (!this.host.cameraIsWanted()) {
            return;
        }

        // The camera: after a long while by a tap - not in our apps, where nothing prompts
        this.back = { atMs: this.now(), tapOnly: long && !this.nativeApp() };
        this.clearTimer(this.cameraTimer);
        this.cameraTimer = this.setTimer(() => {
            this.cameraTimer = null;
            this.recheckCamera();
        }, CAMERA_RECHECK_MS);
    }

    /** CAMERA_RECHECK_MS after the page showed: a camera iOS still holds is taken again - by itself only after a short while */
    recheckCamera() {
        const back = this.back;

        if (back === null || this.isHidden()) {
            return;
        }

        // Back by itself (no change came to say so - it never went off): the return is over
        if (this.host.camera.status === 'live') {
            this.back = null;
        } else if (!back.tapOnly && this.host.camera.status === 'muted' && this.host.cameraIsWanted()) {
            this.host.ensureCamera({ force: true });
        }

        this.host.requestRender();
    }

    /** Whether a camera that is off may be opened without a tap now (after a long while away: only by a tap) */
    camerasByItself() {
        return this.back?.tapOnly !== true;
    }

    /** The camera changed: live again ends the return; a tap's opening lets the next refusal be asked for by a tap again */
    cameraChanged(status) {
        if (status === 'live') {
            this.back = null;
        } else if (status === 'opening' && this.back !== null) {
            this.back = { ...this.back, tapOnly: false };
        }
    }

    cameraBanner(status) {
        const back = this.back;

        return cameraBanner({
            returning: back !== null,
            sinceShownMs: back === null ? 0 : this.now() - back.atMs,
            tapOnly: back?.tapOnly === true,
            status,
        });
    }

    /**
     * The countdown's beeps (every render of a countdown, Beeps.scheduleCountdown()): never put on a context that stands
     * still (they would sound late when it runs), through the silent switch from shortly before the first beep until
     * just after GO
     */
    countdown(startedAtMs, serverNowMs) {
        const beeps = this.host.beeps;
        const state = beeps.context?.state;

        if (state !== undefined && state !== 'running') {
            // Stopped without the page being hidden (a call, Siri): asked to run again, planned by the render after it
            this.resumeBeeps();

            return;
        }

        beeps.scheduleCountdown(startedAtMs, serverNowMs);
        const toGoMs = startedAtMs - serverNowMs;

        if (beeps.isUnlocked() && toGoMs <= COUNTDOWN_LOUD_FROM_MS && toGoMs > -GO_LOUD_MS) {
            this.loudFor(toGoMs + GO_LOUD_MS, 'countdown');
        }
    }

    /**
     * No countdown (moved, cancelled, the beeps off here): its beeps silenced, its window over - an alarm still sounding
     * keeps its own
     */
    cancelCountdown() {
        this.host.beeps.cancelCountdown();
        this.quiet('countdown');
    }

    /** Time's up: the alarm through the silent switch */
    alarm() {
        if (this.host.beeps.isUnlocked()) {
            this.loudFor(ALARM_LOUD_MS, 'alarm');
        }

        return this.host.beeps.alarm();
    }

    loudFor(ms, reason) {
        const untilMs = this.now() + Math.max(0, ms);
        const open = this.windows.get(reason);

        if (open !== undefined && open.untilMs >= untilMs) {
            return;
        }

        this.clearTimer(open?.timer);
        this.windows.set(reason, { untilMs, timer: this.setTimer(() => this.quiet(reason), untilMs - this.now()) });
        this.session.loudNow(true);
    }

    /** One window over; the silent switch is followed again once none is open */
    quiet(reason) {
        const open = this.windows.get(reason);

        if (open === undefined) {
            return;
        }

        this.clearTimer(open.timer);
        this.windows.delete(reason);
        this.session.loudNow(this.windows.size > 0);
    }

    /** Every window whose end has passed (its timer may have stood still) - never one still running */
    quietEnded() {
        for (const [reason, { untilMs }] of [...this.windows]) {
            if (this.now() >= untilMs) {
                this.quiet(reason);
            }
        }
    }

    /** The beeps' context asked to run again; the render after it plans the countdown (once at a time) */
    resumeBeeps() {
        const beeps = this.host.beeps;
        const context = beeps?.context ?? null;

        if (context === null || !['suspended', 'interrupted'].includes(context.state) || this.beepsResuming) {
            return;
        }

        this.beepsResuming = true;
        this.call(() => beeps.resume());
        const done = () => {
            this.beepsResuming = false;
            this.host.requestRender();
        };

        try {
            Promise.resolve(context.resume?.()).then(done, done);
        } catch (e) {
            done();
        }
    }

    resumeSound() {
        const beeps = this.host.beeps;
        const context = beeps?.context ?? null;

        // A countdown put on a clock that stood still would beep late: dropped now, planned again from the server's
        // clock by the render once the context runs (countdown() puts nothing on a context that stands still)
        if (context !== null && context.state !== 'running' && context.state !== 'closed') {
            this.call(() => beeps.cancelCountdown());
            this.resumeBeeps();
        }

        const voice = this.host.voiceContext ?? null;

        // Resumed only when it ran before (paused here, or the platform stopped it) - never one waiting for its first tap
        if (this.voicePaused || voice?.state === 'interrupted') {
            resumeContext(voice);
        }

        this.voicePaused = false;
    }

    sendAway() {
        try {
            const body = this.host.heartbeatBody();

            if (body === null) {
                return false;
            }

            this.host.api.heartbeat({ ...body, visible: false }, { keepalive: true })?.catch?.(() => {});

            return true;
        } catch (e) {
            return false;
        }
    }

    call(task) {
        try {
            task();
        } catch (e) {
            // Nothing here may stop the page competing
        }
    }

    close() {
        this.clearTimer(this.cameraTimer);
        this.cameraTimer = null;

        for (const reason of [...this.windows.keys()]) {
            this.quiet(reason);
        }

        this.session.release();
    }
}
