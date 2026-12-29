/**
 * One Stage tab (docs/features/online-competitions/venue-parts.md §3 "As built: one live sign"): the control room opens
 * the Stage in a tab of its own and brings that same tab to the front from then on - **never a new address in it**: a live
 * Stage that loads again takes its host off.
 *
 * - StageTab: the Stage page's side. It answers "is there a Stage tab?" on the browser's own channel (BroadcastChannel,
 *   one per event day), says when its sign changed, and shows itself when asked.
 * - StageDoor: the control room's side. It asks every ASK_EVERY_MS (an answer comes at once also from a tab in the
 *   background, whose own timers the browser slows down). open() is called inside the click:
 *   1. the tab this page opened and still holds: asked to show itself, brought to the front;
 *   2. a Stage tab though this page holds none (the control room was loaded again): found by its name, with an empty
 *      address, so nothing loads in it. One that answers and is not found that way (opened from another page) =
 *      'elsewhere' - the page says so in words, no second Stage is opened;
 *   3. no tab: the Stage opens.
 *
 * No channel in the browser: nothing is known of a tab that is not found by its name. The window is injected (tests/online-live-sign-harness.mjs).
 */

export const channelName = (day) => `msp:stage-tab:${day}`;
export const windowName = (day) => `msp-stage-${String(day).replace(/[^A-Za-z0-9]/g, '-')}`;
export const ASK_EVERY_MS = 4_000;
// Silent for longer: the tab is gone (closed without a word, crashed)
export const HERE_FOR_MS = 10_000;
// Firefox drops a focus given while the tab is only just coming to the front
export const FOCUS_AGAIN_MS = [0, 50, 250, 1_000];

/**
 * The focus on the button of a tab that comes to the front: asked again a few times, also when the button already looks
 * focused (Firefox may say so before its keys arrive) - until another part of the page has it
 */
export function focusUntilHeld(button, { win = window } = {}) {
    const page = button.ownerDocument;
    let last = page.activeElement;
    const ask = () => {
        button.focus({ focusVisible: true });
        last = page.activeElement;
    };
    let left = false;
    ask();

    for (const ms of FOCUS_AGAIN_MS) {
        win.setTimeout(() => {
            left = left || page.activeElement !== last || button.hidden;

            if (!left) {
                ask();
            }
        }, ms);
    }
}

function channelOf(win, day) {
    try {
        return typeof win.BroadcastChannel === 'function' ? new win.BroadcastChannel(channelName(day)) : null;
    } catch (e) {
        return null;
    }
}

export class StageTab {
    /**
     * @param {object} options
     * @param {function(): void} options.onShow   the control room's tap: put the focus where the host needs it
     */
    constructor({ win = window, day, onShow }) {
        this.win = win;
        this.channel = channelOf(win, day);
        this.said = null;
        this.went = false;

        if (this.channel === null) {
            return;
        }

        this.channel.onmessage = (event) => {
            if (event.data?.type === 'who') {
                // Asked while the page is on its way out: silent
                if (!this.went) {
                    this.here();
                }
            } else if (event.data?.type === 'show') {
                this.win.focus();
                onShow();
            }
        };
        this.here();
    }

    here() {
        this.went = false;
        this.channel?.postMessage({ type: 'here' });
    }

    /** The sign changed and the server knows: the control room reads it now, not with its next poll */
    changed(sign) {
        if (sign !== this.said) {
            this.said = sign;
            this.channel?.postMessage({ type: 'changed' });
        }
    }

    /** The page goes (closed, another page in this tab): said at once */
    gone() {
        this.went = true;
        this.channel?.postMessage({ type: 'gone' });
    }

    close() {
        this.gone();
        this.channel?.close();
        this.channel = null;
    }
}

export class StageDoor {
    /**
     * @param {object} options
     * @param {function(): void} options.onChange   the Stage tab's sign changed, or a tab came or went
     */
    constructor({ win = window, day, onChange = () => {}, now = () => Date.now() }) {
        this.win = win;
        this.name = windowName(day);
        this.now = now;
        this.onChange = onChange;
        this.tab = null;
        this.hereAt = null;
        this.wasOpen = false;
        this.channel = channelOf(win, day);

        // This very tab was the Stage before: its name would lead the Stage into this page
        if (win.name === this.name) {
            win.name = '';
        }

        if (this.channel === null) {
            return;
        }

        this.channel.onmessage = (event) => this.heard(event.data?.type);
        this.timer = win.setInterval(() => {
            this.ask();
            this.look();
        }, ASK_EVERY_MS);
        this.ask();
    }

    ask() {
        this.channel?.postMessage({ type: 'who' });
    }

    heard(type) {
        if (type === 'here' || type === 'changed') {
            this.hereAt = this.now();
        } else if (type === 'gone') {
            // Another Stage tab, if there is one, answers at once
            this.hereAt = null;
            this.ask();
        }

        if (!this.look() && type === 'changed') {
            this.onChange();
        }
    }

    /** @returns {boolean} whether a tab came or went (told) */
    look() {
        const open = this.isOpen();

        if (open === this.wasOpen) {
            return false;
        }

        this.wasOpen = open;
        this.onChange();

        return true;
    }

    /** Whether this page can know about the browser's other tabs */
    get knows() {
        return this.channel !== null;
    }

    /** A Stage tab of this browser is there now */
    isOpen() {
        return this.hereAt !== null && this.now() - this.hereAt <= HERE_FOR_MS;
    }

    holds() {
        return this.tab !== null && this.tab.closed !== true;
    }

    /**
     * @param {string} url
     * @returns {'opened'|'shown'|'elsewhere'|'blocked'}
     */
    open(url) {
        if (this.holds() && this.isStage(this.tab, url)) {
            return this.bringUp();
        }

        // The host went on to another page in the tab: that page stays, the Stage gets a tab of its own
        if (this.holds()) {
            unname(this.tab);
        }

        // An empty address never loads anything into a tab that is there: a live Stage found by its name stays as it is
        const found = this.win.open('', this.name);

        if (found === null) {
            return 'blocked';
        }

        if (this.isStage(found, url)) {
            this.tab = found;

            return this.bringUp();
        }

        if (!isEmpty(found)) {
            // The name led to a tab with another page in it
            unname(found);
            this.tab = this.win.open(url, this.name);

            return this.tab === null ? 'blocked' : 'opened';
        }

        if (this.isOpen()) {
            // A Stage tab answers, but the browser does not lead there and made an empty one
            found.close();
            this.show();

            return 'elsewhere';
        }

        this.tab = found;
        found.location.href = new URL(url, this.win.location.href).href;

        return 'opened';
    }

    bringUp() {
        this.show();
        this.tab.focus();

        return 'shown';
    }

    show() {
        this.channel?.postMessage({ type: 'show' });
    }

    /** The Stage's page - or the one still on its way there (about:blank right after the click) */
    isStage(tab, url) {
        try {
            const at = tab.location.href;

            return (at === 'about:blank' && tab === this.tab) || new URL(at).pathname === new URL(url, this.win.location.href).pathname;
        } catch (e) {
            return false;
        }
    }

    close() {
        this.win.clearInterval(this.timer);
        this.channel?.close();
        this.channel = null;
    }
}

/** The tab this very click made: nothing in it yet */
function isEmpty(tab) {
    try {
        return tab.location.href === 'about:blank';
    } catch (e) {
        // Another site's page
        return false;
    }
}

function unname(tab) {
    try {
        tab.name = '';
    } catch (e) {
        // Another site's page by now: it lost the name by itself
    }
}
