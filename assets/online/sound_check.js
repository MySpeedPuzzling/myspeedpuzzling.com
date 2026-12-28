/**
 * The test sound of "Can you hear us?" (Get ready, the lobby) and of "Can't hear?" (docs/features/online-competitions/
 * venue-parts.md §2 "As built: four short things"): it plays the way a host's voice does - through the page's voice
 * AudioContext (page_voice.js), never through the beeps' (beeps.js) and never inside a window that plays through the
 * iPhone's silent mode (puzzler_away.js AudioSessionHold). So a silenced iPhone stays silent here too, which is the very
 * thing the question is there to find out.
 *
 * What a website can not know: silent mode and the volume. The person's own answer is the only proof.
 *
 * No DOM at import; the context and the timers are injected (tests/online-ready-todos-harness.mjs).
 */

import { playTone } from './beeps.js';

// Four soft notes up and down - nothing like the countdown (three equal ticks), the alarm or a host's message
export const TEST_NOTES = Object.freeze([
    Object.freeze({ offsetMs: 0, frequency: 523 }),
    Object.freeze({ offsetMs: 380, frequency: 659 }),
    Object.freeze({ offsetMs: 760, frequency: 784 }),
    Object.freeze({ offsetMs: 1140, frequency: 659 }),
]);
export const TEST_NOTE = Object.freeze({ durationMs: 340, gain: 0.35 });
// A context that has to be resumed first starts a moment later: the question comes after the last note, never into it
export const TEST_SOUND_MS = 1_800;

export class TestSound {
    /**
     * @param {object} options
     * @param {function(): (AudioContext|null)} options.context   the page's voice context, unlocked - called inside the tap
     * @param {function()} [options.done]                         the sound is over (never after stop())
     */
    constructor({ context, done = () => {}, setTimer = (task, ms) => setTimeout(task, ms), clearTimer = (timer) => clearTimeout(timer) }) {
        this.context = context;
        this.done = done;
        this.setTimer = setTimer;
        this.clearTimer = clearTimer;
        this.notes = [];
        this.timer = null;
    }

    isPlaying() {
        return this.timer !== null;
    }

    /** Inside a tap - a browser starts sound only from one */
    play() {
        this.stop();
        const context = this.context();

        if (context !== null && context !== undefined) {
            this.notes = TEST_NOTES
                .map(({ offsetMs, frequency }) => playTone(context, { ...TEST_NOTE, frequency }, offsetMs / 1000))
                .filter((note) => note !== null);
        }

        // Also without any sound: the question comes, and "I hear nothing" is the true answer
        this.timer = this.setTimer(() => {
            this.timer = null;
            this.notes = [];
            this.done();
        }, TEST_SOUND_MS);
    }

    /** The screen changed (a countdown came): what is left of it is never heard */
    stop() {
        this.clearTimer(this.timer);
        this.timer = null;

        for (const { oscillator, gain } of this.notes) {
            try {
                oscillator.stop();
                oscillator.disconnect();
                gain.disconnect();
            } catch (e) {
                // Played already
            }
        }

        this.notes = [];
    }
}

/**
 * What to try when nothing was heard. `silent`: the iPhone's silent mode - `iphone` surely one, `maybe` where the
 * browser does not say it surely (an iPad calls itself a Mac), `none` on Android and on a computer. `volume`: where the
 * volume is.
 *
 * @returns {{silent: 'iphone'|'maybe'|'none', volume: 'phone'|'computer'}}
 */
export function hearingHelp(nav = globalThis.navigator) {
    const agent = String(nav?.userAgent ?? '');

    if (/iPhone|iPod/.test(agent)) {
        return { silent: 'iphone', volume: 'phone' };
    }

    if (/Android/i.test(agent)) {
        return { silent: 'none', volume: 'phone' };
    }

    if (/iPad|Mobile/.test(agent) || (/Macintosh/.test(agent) && (nav?.maxTouchPoints ?? 0) > 1)) {
        return { silent: 'maybe', volume: 'phone' };
    }

    return { silent: 'none', volume: 'computer' };
}

/** Shows the lines of every help list in `root` that are for this device (templates/compete/_hearing_help.html.twig) */
export function paintHearingHelp(root, help = hearingHelp()) {
    for (const line of root.querySelectorAll('[data-hearing-silent]')) {
        line.hidden = line.dataset.hearingSilent !== help.silent;
    }

    for (const line of root.querySelectorAll('[data-hearing-volume]')) {
        line.hidden = line.dataset.hearingVolume !== help.volume;
    }
}
