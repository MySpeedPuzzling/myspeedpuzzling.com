/**
 * Who speaks now, by the level of the voices a page plays (docs/features/online-competitions/venue-parts.md §3 "As built:
 * two hosts") - the ring on a host's tile on the stage, the hosts' preview and the watch page. RealtimeKit's own active
 * speaker never comes in its MANUAL mode (the SDK skips it there, 2.2.0), so every page measures what it already receives:
 * nothing more is subscribed, nothing is sent, no sample is kept - one number per voice, compared with LOUD_FROM.
 *
 * follow([{key, track}]) - the voices to watch now (a MediaStreamTrack each; `key` = whose tile it marks, e.g. a host's
 * stage id - a host heard by stage and call is one key); speaking() - the keys heard within SPEAKING_FOR_MS (words have
 * gaps); onChange() when that set changes; stretches() - from when until when each was last heard, gaps between words within
 * it (call_plan.js: who has talked for a second, not who coughed). It measures every LEVEL_EVERY_MS only while it follows
 * somebody, and lets go of a voice that left. No DOM at import; the analysers (lounge_sound.js streamAnalysers()), the stream maker and the timers
 * are injected (tests/online-stage-harness.mjs).
 */

import { LEVEL_EVERY_MS, levelHeard, SPEAKING_FOR_MS, streamAnalysers } from './lounge_sound.js';

export { LEVEL_EVERY_MS, SPEAKING_FOR_MS };

const defaultTimers = { set: (task, ms) => setTimeout(task, ms), clear: (timer) => clearTimeout(timer), now: () => Date.now() };

function defaultStream(track) {
    return typeof globalThis.MediaStream === 'function' ? new globalThis.MediaStream([track]) : null;
}

export class VoiceActivity {
    /**
     * @param {object} [options]
     * @param {function(): {level: function(object): number, forget: function(object): void, close: function(): void}} [options.createAnalysers]
     * @param {function(object): object|null} [options.makeStream]   a MediaStream of one track
     * @param {{set: function, clear: function, now: function(): number}} [options.timers]
     * @param {function(Set<string>): void} [options.onChange]
     */
    constructor({ createAnalysers = () => streamAnalysers(), makeStream = defaultStream, timers = defaultTimers, onChange = () => {} } = {}) {
        this.createAnalysers = createAnalysers;
        this.makeStream = makeStream;
        this.timers = timers;
        this.onChange = onChange;
        this.analysers = null;
        // key → {track, stream}
        this.voices = new Map();
        this.loudAt = new Map();
        this.loudFrom = new Map();
        this.heard = new Set();
        this.timer = null;
        this.stopped = false;
    }

    /** The voices to watch now - the rest are let go */
    follow(list = []) {
        if (this.stopped) {
            return;
        }

        const wanted = new Map();

        for (const { key, track } of Array.isArray(list) ? list : []) {
            if (typeof key === 'string' && key !== '' && track && !wanted.has(key)) {
                wanted.set(key, track);
            }
        }

        for (const [key, voice] of [...this.voices]) {
            if (wanted.get(key) !== voice.track) {
                this.forget(key);
            }
        }

        for (const [key, track] of wanted) {
            if (!this.voices.has(key)) {
                let stream = null;

                try {
                    stream = this.makeStream(track);
                } catch (e) {
                    // Not measured: never marked
                }

                this.voices.set(key, { track, stream });
            }
        }

        this.settle();
        this.watch();
    }

    /** The keys heard just now */
    speaking() {
        return new Set(this.heard);
    }

    /** @returns {Map<string, {fromMs: number, untilMs: number}>} the last time each was heard, gaps between words within it */
    stretches() {
        return new Map([...this.loudAt].map(([key, untilMs]) => [key, { fromMs: this.loudFrom.get(key), untilMs }]));
    }

    stop() {
        this.stopped = true;
        this.timers.clear(this.timer);
        this.timer = null;
        [...this.voices.keys()].forEach((key) => this.forget(key));

        try {
            this.analysers?.close();
        } catch (e) {
            // Closed already
        }

        this.analysers = null;
        this.heard = new Set();
    }

    forget(key) {
        const voice = this.voices.get(key);
        this.voices.delete(key);
        this.loudAt.delete(key);
        this.loudFrom.delete(key);

        if (voice?.stream) {
            try {
                this.analysers?.forget(voice.stream);
            } catch (e) {
                // Gone already
            }
        }
    }

    watch() {
        if (this.voices.size === 0 || this.stopped) {
            this.timers.clear(this.timer);
            this.timer = null;

            return;
        }

        this.timer ??= this.timers.set(() => {
            this.timer = null;
            this.measure();
            this.watch();
        }, LEVEL_EVERY_MS);
    }

    measure() {
        const now = this.timers.now();

        for (const [key, { stream }] of this.voices) {
            if (stream === null) {
                continue;
            }

            let level = 0;

            try {
                this.analysers ??= this.createAnalysers();
                level = this.analysers.level(stream);
            } catch (e) {
                level = 0;
            }

            if (levelHeard(level)) {
                if (!(now - this.loudAt.get(key) <= SPEAKING_FOR_MS)) {
                    this.loudFrom.set(key, now);
                }

                this.loudAt.set(key, now);
            }
        }

        this.settle();
    }

    // The set from the last loud moments - told only when it changed
    settle() {
        const now = this.timers.now();
        const heard = new Set([...this.voices.keys()].filter((key) => now - (this.loudAt.get(key) ?? -Infinity) <= SPEAKING_FOR_MS));

        if (heard.size !== this.heard.size || [...heard].some((key) => !this.heard.has(key))) {
            this.heard = heard;

            try {
                this.onChange(this.speaking());
            } catch (e) {
                // A page's drawing never stops the measuring
            }
        }
    }
}
