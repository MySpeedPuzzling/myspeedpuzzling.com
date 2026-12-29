/**
 * The call's microphone, heard on this page only (venue-parts.md §3 "As built: choose camera and microphone"): a live
 * level for the bar's Mic button and Meet's "You're muted" hint. **Nothing is sent or kept** - a number from 0 to 1.
 *
 * - MicMeter: follows the call's microphone track through a clone of its own (always enabled - a muted call disables
 *   or unpublishes its track, and the hint must still hear the host talking). A new track (another device, back from
 *   away) = a new clone, the old one stopped; follow(null) / stop() stop the clone and close the audio context.
 * - MutedSpeech: muted + loud for about 1.5 s (short pauses between words count as talking) = "show"; unmuted, or
 *   4 s of quiet = "hide". Pure: feed(level, muted, nowMs).
 *
 * No DOM; the AudioContext and the timers are injected (tests/online-call-devices-harness.mjs).
 */

import { LEVEL_EVERY_MS, levelOf } from './mic_level.js';

export const SPEECH_LEVEL = 0.12;
export const SPEECH_FOR_MS = 1500;
// A pause between words is still talking
export const SPEECH_GAP_MS = 400;
export const HINT_QUIET_MS = 4000;

export class MicMeter {
    constructor({
        AudioContext = globalThis.AudioContext ?? globalThis.webkitAudioContext ?? null,
        onLevel,
        timers = { set: (task, ms) => setInterval(task, ms), clear: (timer) => clearInterval(timer) },
        everyMs = LEVEL_EVERY_MS,
    }) {
        this.AudioContext = AudioContext;
        this.onLevel = onLevel;
        this.timers = timers;
        this.everyMs = everyMs;
        this.source = null;
        this.clone = null;
        this.context = null;
        this.node = null;
        this.ticker = null;
    }

    /** The call's microphone now (null: none - the meter stops) */
    follow(track) {
        if (track !== null && track?.readyState !== 'live') {
            track = null;
        }

        if (track === this.source && (track === null || this.clone !== null)) {
            return;
        }

        this.release();
        this.source = track;

        if (track === null || track.readyState === 'ended' || typeof track.clone !== 'function' || this.AudioContext === null) {
            return;
        }

        try {
            this.context ??= new this.AudioContext();
            this.context.resume?.()?.catch?.(() => {});
            this.clone = track.clone();
            this.clone.enabled = true;
            const MediaStreamClass = globalThis.MediaStream;
            const stream = typeof MediaStreamClass === 'function' ? new MediaStreamClass([this.clone]) : { getTracks: () => [this.clone] };
            const input = this.context.createMediaStreamSource(stream);
            const analyser = this.context.createAnalyser();
            analyser.fftSize = 512;
            input.connect(analyser);
            this.node = { input, analyser };
            const samples = new Uint8Array(analyser.fftSize);
            this.ticker = this.timers.set(() => {
                // The call's microphone stopped (away, Leave, another device): its clone too - never a microphone
                // held open by the meter alone
                if (this.source?.readyState !== 'live') {
                    this.release();

                    return;
                }

                analyser.getByteTimeDomainData(samples);
                // A suspended context (iOS outside a tap) gives silence: a level nobody measured
                this.tell(levelOf(samples), this.context?.state === undefined || this.context.state === 'running');
            }, this.everyMs);
        } catch (e) {
            // No level on this browser: the call goes on, the bar shows none
            this.release();
            this.source = track;
        }
    }

    /** iOS starts an audio context made outside a tap suspended: the next tap of the bar wakes it */
    wake() {
        this.context?.resume?.()?.catch?.(() => {});
    }

    tell(level, measured = false) {
        try {
            this.onLevel(level, measured);
        } catch (e) {
            // The page went
        }
    }

    release() {
        if (this.ticker !== null) {
            this.timers.clear(this.ticker);
            this.ticker = null;
        }

        try {
            this.node?.input?.disconnect?.();
        } catch (e) {
            // Gone already
        }

        this.node = null;
        this.clone?.stop?.();
        this.clone = null;
        this.source = null;
        this.tell(0);
    }

    stop() {
        this.release();

        try {
            this.context?.close?.();
        } catch (e) {
            // Closed already
        }

        this.context = null;
    }
}

export class MutedSpeech {
    constructor() {
        this.since = null;
        this.loudAt = null;
        this.shown = false;
    }

    /** @returns {'show'|'hide'|null} what changes now */
    feed(level, muted, nowMs) {
        if (!muted) {
            this.since = null;
            this.loudAt = null;

            return this.set(false);
        }

        if (level >= SPEECH_LEVEL) {
            if (this.since === null || this.loudAt === null || nowMs - this.loudAt > SPEECH_GAP_MS) {
                this.since = nowMs;
            }

            this.loudAt = nowMs;

            if (nowMs - this.since >= SPEECH_FOR_MS) {
                return this.set(true);
            }

            return null;
        }

        if (this.shown && this.loudAt !== null && nowMs - this.loudAt >= HINT_QUIET_MS) {
            this.since = null;

            return this.set(false);
        }

        return null;
    }

    set(shown) {
        if (this.shown === shown) {
            return null;
        }

        this.shown = shown;

        return shown ? 'show' : 'hide';
    }
}
