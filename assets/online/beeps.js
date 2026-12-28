/**
 * The participant page's sounds (docs/features/online-competitions/README.md §5.5): the last three seconds of the
 * countdown, GO, the time's-up alarm and the chime of a detected finish - WebAudio, unlocked by the "I'm ready" tap (browsers play nothing before a
 * tap), with vibration as a bonus where it exists (never on iOS).
 *
 * The countdown is scheduled on the audio clock from the server-time distance to each beep (countdownPlan()), so a
 * beep lands on its second even while the page renders slowly; a new start (a cancel, a reschedule) cancels the plan.
 * The phones' own beeps are the timing reference - a spoken countdown over the call arrives late (README §5.12).
 *
 * No DOM at import: the AudioContext constructor and vibrate are injected - pinned by tests/online-devices-harness.mjs.
 */

// The beeps before GO, in ms before the start
export const COUNTDOWN_BEEPS_MS = [3000, 2000, 1000];
// How far ahead beeps are put on the audio clock
export const LOOKAHEAD_MS = 4000;
// A beep this late is still played (a frame or two)
export const LATE_TOLERANCE_MS = 120;

export const TONES = {
    tick: { frequency: 880, durationMs: 150, gain: 0.35 },
    go: { frequency: 1320, durationMs: 600, gain: 0.45 },
    alarm: { frequency: 1046, durationMs: 220, gain: 0.45 },
    chime: { frequency: 988, durationMs: 180, gain: 0.35 },
};

// A finish candidate (Phase 2, `on` mode): two rising tones - B5, then E6 a fifth up
export const CHIME_PATTERN = [{ offsetMs: 0, frequency: 988 }, { offsetMs: 170, frequency: 1319 }];
export const CHIME_VIBRATION = [80, 60, 80];
// A host's message (venue-parts.md §2, messages_panel.js): three falling tones - E6, C6, G5 - unlike every round sound
export const NOTICE_PATTERN = [{ offsetMs: 0, frequency: 1319 }, { offsetMs: 200, frequency: 1047 }, { offsetMs: 400, frequency: 784 }];
export const NOTICE_VIBRATION = [120, 80, 120];

// The alarm: three double tones
export const ALARM_PATTERN_MS = [0, 280, 700, 980, 1400, 1680];
export const GO_VIBRATION = [250];
export const ALARM_VIBRATION = [400, 150, 400, 150, 700];

/**
 * The countdown's beeps still ahead (and not more than LOOKAHEAD_MS away): `{atMs, kind}` on the server's clock.
 *
 * @param {number} startedAtMs
 * @param {number} serverNowMs
 * @returns {{atMs: number, kind: 'tick'|'go'}[]}
 */
export function countdownPlan(startedAtMs, serverNowMs, { lookaheadMs = LOOKAHEAD_MS, lateToleranceMs = LATE_TOLERANCE_MS } = {}) {
    if (!Number.isFinite(startedAtMs) || !Number.isFinite(serverNowMs)) {
        return [];
    }

    return [
        ...COUNTDOWN_BEEPS_MS.map((beforeMs) => ({ atMs: startedAtMs - beforeMs, kind: 'tick' })),
        { atMs: startedAtMs, kind: 'go' },
    ].filter((beep) => beep.atMs >= serverNowMs - lateToleranceMs && beep.atMs <= serverNowMs + lookaheadMs);
}

export class Beeps {
    /**
     * @param {object} [options]
     * @param {function(new: AudioContext)|null} [options.AudioContext]
     * @param {function(number[]): boolean|null} [options.vibrate]
     */
    constructor({
        AudioContext = globalThis.AudioContext ?? globalThis.webkitAudioContext ?? null,
        vibrate = typeof globalThis.navigator?.vibrate === 'function' ? (pattern) => globalThis.navigator.vibrate(pattern) : null,
    } = {}) {
        this.AudioContextClass = AudioContext;
        this.vibrateFunction = vibrate;
        this.context = null;
        // The countdown on the audio clock: its start and the beeps put there (by atMs)
        this.plan = { startedAtMs: null, scheduled: new Map() };
    }

    /**
     * The context runs again: `suspended` (no tap yet, or suspended by us) and WebKit's `interrupted` (the page was in the
     * background, a call, Siri - iOS lets it resume without a tap once the page is back). Harmless to call any time;
     * a page calls it when it is shown again
     */
    resume() {
        const state = this.context?.state;

        if ((state === 'suspended' || state === 'interrupted') && typeof this.context.resume === 'function') {
            this.context.resume().catch?.(() => {});
        }
    }

    /**
     * Inside a tap: creates / resumes the audio context and plays a silent buffer (iOS unlocks on a sound started by a
     * gesture). Harmless to call on every tap.
     */
    unlock() {
        if (this.AudioContextClass === null) {
            return false;
        }

        try {
            if (this.context === null) {
                this.context = new this.AudioContextClass();
            }

            this.resume();

            const buffer = this.context.createBuffer(1, 1, 22050);
            const source = this.context.createBufferSource();
            source.buffer = buffer;
            source.connect(this.context.destination);
            source.start(0);
        } catch (e) {
            return false;
        }

        return true;
    }

    isUnlocked() {
        return this.context !== null && this.context.state !== 'closed';
    }

    /**
     * Puts the countdown's coming beeps on the audio clock - called on every render of the countdown; a beep is
     * scheduled once, a new start cancels the old plan.
     */
    scheduleCountdown(startedAtMs, serverNowMs) {
        if (this.plan.startedAtMs !== startedAtMs) {
            this.cancelCountdown();
            this.plan.startedAtMs = startedAtMs;
        }

        if (!this.isUnlocked()) {
            return 0;
        }

        let added = 0;

        for (const beep of countdownPlan(startedAtMs, serverNowMs)) {
            if (this.plan.scheduled.has(beep.atMs)) {
                continue;
            }

            const nodes = this.tone(TONES[beep.kind], Math.max(0, beep.atMs - serverNowMs) / 1000);

            if (nodes !== null) {
                this.plan.scheduled.set(beep.atMs, nodes);
                added += 1;
            }
        }

        return added;
    }

    /**
     * The start moved or was cancelled: beeps not played yet are silenced.
     */
    cancelCountdown() {
        for (const nodes of this.plan.scheduled.values()) {
            try {
                nodes.oscillator.stop();
                nodes.oscillator.disconnect();
                nodes.gain.disconnect();
            } catch (e) {
                // Played already
            }
        }

        this.plan = { startedAtMs: null, scheduled: new Map() };
    }

    /**
     * GO's vibration (the sound is part of the countdown plan).
     */
    goVibration() {
        this.vibrate(GO_VIBRATION);
    }

    /**
     * Time's up: the alarm and a long vibration.
     */
    alarm() {
        this.vibrate(ALARM_VIBRATION);

        if (!this.isUnlocked()) {
            return false;
        }

        ALARM_PATTERN_MS.forEach((offsetMs, index) => {
            const tone = index % 2 === 0 ? TONES.alarm : { ...TONES.alarm, frequency: TONES.alarm.frequency * 0.75 };
            this.tone(tone, offsetMs / 1000);
        });

        return true;
    }

    /**
     * Raised hands were recorded as the finish (README §5.7, `on` mode): a two-tone chime and a short vibration.
     */
    chime() {
        this.vibrate(CHIME_VIBRATION);

        if (!this.isUnlocked()) {
            return false;
        }

        for (const { offsetMs, frequency } of CHIME_PATTERN) {
            this.tone({ ...TONES.chime, frequency }, offsetMs / 1000);
        }

        return true;
    }

    /**
     * A host's message arrived (venue-parts.md §2): three falling tones and a vibration - false when the sound is still
     * locked (no tap yet), the screen carries it then.
     */
    notice() {
        this.vibrate(NOTICE_VIBRATION);

        if (!this.isUnlocked()) {
            return false;
        }

        for (const { offsetMs, frequency } of NOTICE_PATTERN) {
            this.tone({ ...TONES.chime, frequency }, offsetMs / 1000);
        }

        return true;
    }

    /**
     * A short confirmation (the Finished tap).
     */
    tap() {
        this.vibrate([60]);
    }

    close() {
        this.cancelCountdown();

        try {
            this.context?.close?.()?.catch?.(() => {});
        } catch (e) {
            // Closed already
        }

        this.context = null;
    }

    // ---- internals

    vibrate(pattern) {
        try {
            this.vibrateFunction?.(pattern);
        } catch (e) {
            // No vibration (iOS) - the sound and the screen carry it
        }
    }

    /**
     * One sine tone `inSeconds` from now on the audio clock of the beeps
     */
    tone(tone, inSeconds) {
        return playTone(this.context, tone, inSeconds);
    }
}

/**
 * One sine tone `inSeconds` from now on a context's audio clock, with a short fade in and out (no clicks) - null when the
 * context refused.
 */
export function playTone(context, { frequency, durationMs, gain: level }, inSeconds) {
    try {
        const at = context.currentTime + inSeconds;
        const duration = durationMs / 1000;
        const oscillator = context.createOscillator();
        const gain = context.createGain();
        oscillator.type = 'sine';
        oscillator.frequency.setValueAtTime(frequency, at);
        gain.gain.setValueAtTime(0.0001, at);
        gain.gain.exponentialRampToValueAtTime(level, at + 0.01);
        gain.gain.setValueAtTime(level, at + Math.max(0.01, duration - 0.04));
        gain.gain.exponentialRampToValueAtTime(0.0001, at + duration);
        oscillator.connect(gain);
        gain.connect(context.destination);
        oscillator.start(at);
        oscillator.stop(at + duration + 0.02);

        return { oscillator, gain, at };
    } catch (e) {
        return null;
    }
}
