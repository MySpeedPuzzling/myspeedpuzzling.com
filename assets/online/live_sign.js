/**
 * The one live sign of the hosts (docs/features/online-competitions/venue-parts.md §3 "As built: one live sign"): "Not
 * live", "Live", "Live, but muted", "No connection" - the same words on the Stage and in the control room. Pure
 * (tests/online-live-sign-harness.mjs).
 *
 * - **The Stage page** says it from what this page sends (stageSign()), never from the server's list alone: after a reload
 *   the server keeps the host for its grace, and nobody hears them.
 * - **The control room** says it from the host's own word on the server (StageHostView `me.sign`, roomSign()): a phone or
 *   another computer may be the one that is live.
 * - **Say something** (OwnVoice): until the microphone brought a first sound; still nothing after NOTHING_HEARD_MS = "We
 *   can't hear you yet" with the way to choose another one. A hint beside the sign, never a warning - a host may wait
 *   quietly for their turn - and once they were heard it never comes again in this tab, also after a reload or a new "Go
 *   live". A level nobody measures (a hidden page, no audio context) is never "nothing".
 * - **"Still live?"** after STILL_LIVE_MS of an open microphone without a word; "Stay live" asks again after SNOOZE_MS -
 *   a silent minute is ordinary while everybody puzzles.
 */

import { ONLINE_FRESH_MS } from './review_control.js';
import { SPEECH_LEVEL } from './mic_meter.js';

// Muted this long while live: the sign says what it means, not only that it is so
export const NOTHING_HEARD_MS = 8_000;
// "Go live" tapped and still no camera or microphone: the browser asks the host (a known device opens faster)
export const ASKING_SAYS_MS = 1_500;
// The first sound: half of what counts as talking - a quiet voice far from the microphone is heard too, an empty room is not
export const HEARD_LEVEL = SPEECH_LEVEL / 2;
export const STILL_LIVE_MS = 60_000;
export const SNOOZE_MS = 10 * 60_000;
// Two levels further apart than this: nobody measured in between
const MEASURED_EVERY_MS = 500;

/**
 * @param {object} facts
 * @param {boolean} facts.started     this page publishes a camera, a microphone or a screen
 * @param {boolean} facts.listed      the server has this host on the Stage
 * @param {boolean} facts.hidden      "Hide me"
 * @param {boolean} facts.away        the phone took the camera of a hidden page: nothing is sent
 * @param {boolean} facts.connected   the page is in the video
 * @param {boolean} facts.wasConnected  it was before: the connection is lost, not still being made
 * @param {boolean} facts.microphone  a microphone is published
 * @param {boolean} facts.muted       the host muted themselves
 * @returns {'off'|'lost'|'muted'|'live'}
 */
export function stageSign({ started, listed, hidden, away, connected, wasConnected = true, microphone, muted }) {
    if (!started || !listed || hidden || away) {
        return 'off';
    }

    if (!connected) {
        // Still connecting for the first time: nobody hears the host yet
        return wasConnected ? 'lost' : 'off';
    }

    return muted || !microphone ? 'muted' : 'live';
}

/**
 * The line beside the word on the Stage
 *
 * @returns {null|'asking'|'nobody_hears'|'say_something'|'nothing_heard'|'may_not_hear'}
 */
export function signLine({ sign, askingForMs = 0, voice = 'heard', mayNotHear = 0 }) {
    if (sign === 'off' && askingForMs >= ASKING_SAYS_MS) {
        return 'asking';
    }

    if (sign === 'off' || sign === 'lost' || sign === 'muted') {
        return 'nobody_hears';
    }

    if (voice !== 'heard') {
        return voice === 'nothing' ? 'nothing_heard' : 'say_something';
    }

    return mayNotHear > 0 ? 'may_not_hear' : null;
}

/** Space is only named where a keyboard is likely: a phone or a tablet has no key to hold (the style's `(hover: none)`) */
export function hasKeyboard(win = globalThis.window) {
    return win?.matchMedia?.('(hover: none)')?.matches !== true;
}

/** The control room's sign from the server's word - null: the Stage has not answered yet, nothing is claimed */
export function roomSign(sign) {
    return ['off', 'live', 'muted', 'away'].includes(sign) ? sign : null;
}

/**
 * Who of the round may not hear the hosts, by name: `waiting` for a tap (the browser's, "Hear the hosts"), `silenced` =
 * turned the sound off. From the heartbeats of pages here now (OnlineHeartbeat `hosts`; the same freshness as the
 * control room's "online")
 */
export function hearingOf(participants, serverNowMs) {
    const names = (word) => (Array.isArray(participants) ? participants : [])
        .filter((one) => one?.presence?.hosts === word && Number.isFinite(one.presence.lastSeenMs) && serverNowMs - one.presence.lastSeenMs <= ONLINE_FRESH_MS)
        .map((one) => one.name);

    return { waiting: names('waiting'), silenced: names('silenced') };
}

export class OwnVoice {
    /** @param {boolean} [options.heard]  they were heard in this tab before */
    constructor({ now = () => Date.now(), heard = false } = {}) {
        this.now = now;
        this.heard = heard;
        this.start();
    }

    /** Live from now on: the silence counts anew - whoever was heard once stays heard */
    start() {
        this.silentMs = 0;
        this.at = null;
        this.snoozedUntil = 0;
    }

    /** One level of the open microphone */
    feed(level) {
        const now = this.now();
        const since = this.at === null ? 0 : now - this.at;
        this.at = now;

        if (level >= HEARD_LEVEL) {
            this.heard = true;
        }

        if (level >= SPEECH_LEVEL) {
            this.silentMs = 0;

            return;
        }

        this.silentMs += since <= MEASURED_EVERY_MS ? since : 0;
    }

    /** Muted: neither talking nor silent - counted anew once open */
    rest() {
        this.at = null;
        this.silentMs = 0;
    }

    /** @returns {'heard'|'waiting'|'nothing'} - nobody measures now: nothing is claimed ('heard') */
    state() {
        const measured = this.at !== null && this.now() - this.at <= 2 * MEASURED_EVERY_MS;

        return this.heard || !measured ? 'heard' : this.silentMs >= NOTHING_HEARD_MS ? 'nothing' : 'waiting';
    }

    /** "Still live? Nobody has talked for a minute." */
    asks() {
        return this.heard && this.silentMs >= STILL_LIVE_MS && this.now() >= this.snoozedUntil;
    }

    /** "Stay live" */
    stay() {
        this.snoozedUntil = this.now() + SNOOZE_MS;
    }
}

const NOT_TYPED = ['button', 'checkbox', 'radio', 'submit', 'reset', 'range', 'color', 'file', 'image'];
// Shorter than this on "Unmute" is a tap: the microphone stays open
export const TAP_MS = 300;

/**
 * Hold Space to talk on the Stage, while live and muted: the microphone opens the moment the key goes down and closes when
 * it goes up. What Space does elsewhere stays: typing, a menu, a dialog, and every control the host reached with the
 * keyboard (Tab, a screen reader) - there Space is its click. A button clicked with the mouse keeps the focus without
 * being meant: Space talks.
 *
 * "Unmute" focused by the control room (armed()): a tap opens the microphone for good, a hold only while it lasts.
 */
export class SpaceTalk {
    /**
     * @param {object} options
     * @param {function(): boolean} options.canTalk   live and muted
     * @param {function(boolean): void} options.hold  true: the microphone open while held, false: closed again
     * @param {function(): void} options.keep         open for good
     */
    constructor({ canTalk, hold, keep, now = () => Date.now() }) {
        this.canTalk = canTalk;
        this.hold = hold;
        this.keep = keep;
        this.now = now;
        this.downAt = null;
        this.button = null;
        this.tapKeeps = false;
    }

    /** The button the control room put the focus on - until it loses it */
    arm(button) {
        this.button = button;
    }

    disarm() {
        this.button = null;
    }

    get held() {
        return this.downAt !== null;
    }

    down(event) {
        if (!isSpace(event)) {
            return;
        }

        if (this.held) {
            // The key repeats: neither a second press nor a scroll of the page
            event.preventDefault();

            return;
        }

        const armed = this.button !== null && event.target === this.button;

        if (event.repeat === true || event.altKey === true || event.ctrlKey === true || event.metaKey === true || (!armed && spaceIsTaken(event.target)) || !this.canTalk()) {
            return;
        }

        event.preventDefault();
        this.downAt = this.now();
        this.tapKeeps = armed;
        this.hold(true);
    }

    up(event) {
        if (!this.held || !isSpace(event)) {
            return;
        }

        // The click a focused button would get from it
        event.preventDefault();
        const tapped = this.tapKeeps && this.now() - this.downAt < TAP_MS;
        this.downAt = null;

        if (tapped) {
            this.keep();
        } else {
            this.hold(false);
        }
    }

    /** The window lost the focus, the page is hidden: no key-up will come */
    release() {
        if (this.held) {
            this.downAt = null;
            this.hold(false);
        }
    }
}

function isSpace(event) {
    return event?.code === 'Space' || event?.key === ' ';
}

function spaceIsTaken(target) {
    if (target === null || typeof target !== 'object' || typeof target.closest !== 'function') {
        return false;
    }

    if (target.isContentEditable === true || target.closest('textarea, select, [role="menu"], dialog') !== null) {
        return true;
    }

    const control = target.closest('a[href], button, input, summary, audio, video, [role="button"], [tabindex]');

    if (control === null) {
        return false;
    }

    if (String(control.tagName).toUpperCase() === 'INPUT' && !NOT_TYPED.includes(String(control.type ?? 'text').toLowerCase())) {
        return true;
    }

    try {
        return control.matches(':focus-visible');
    } catch (e) {
        // A browser that can not tell: Space stays the control's click
        return true;
    }
}
