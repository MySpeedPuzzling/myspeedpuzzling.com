/**
 * One Stage tab (docs/features/online-competitions/venue-parts.md §3 "As built: one live sign"): the control room opens
 * the Stage in a tab of its own and brings that same tab to the front from then on - **never a new address in it**: a live
 * Stage that loads again takes its host off the air.
 *
 * - StageTab: the Stage page's side. It answers "is there a Stage tab?" on the browser's own channel (BroadcastChannel,
 *   one per event day), says when its sign changed, and shows itself when asked.
 * - StageDoor: the control room's side. open() is called inside the click:
 *   1. the tab this page opened and still holds: asked to show itself, brought to the front;
 *   2. a Stage tab that answers though this page holds none (the control room was loaded again, or the Stage was opened
 *      from another page): found by its name, else 'elsewhere' - the page says so in words, no second Stage is opened;
 *   3. no tab: the Stage opens.
 *
 * No channel in the browser: 1 and 3 only. The window and the channel are injected (tests/online-live-sign-harness.mjs).
 */

export const channelName = (day) => `msp:stage-tab:${day}`;
export const windowName = (day) => `msp-stage-${String(day).replace(/[^A-Za-z0-9]/g, '-')}`;
// A tab says it is there this often; silent for longer, it is gone (closed without a word, crashed)
export const HERE_EVERY_MS = 4_000;
export const HERE_FOR_MS = 10_000;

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

        if (this.channel === null) {
            return;
        }

        this.channel.onmessage = (event) => {
            if (event.data?.type === 'who') {
                this.here();
            } else if (event.data?.type === 'show') {
                this.win.focus();
                onShow();
            }
        };
        this.timer = win.setInterval(() => this.here(), HERE_EVERY_MS);
        this.here();
    }

    here() {
        this.channel?.postMessage({ type: 'here' });
    }

    /** The sign changed and the server knows: the control room reads it now, not with its next poll */
    changed(sign) {
        if (sign !== this.said) {
            this.said = sign;
            this.channel?.postMessage({ type: 'changed' });
        }
    }

    /** The page goes (closed, another page in this tab): said at once, else the control room looks for it a while longer */
    gone() {
        this.channel?.postMessage({ type: 'gone' });
    }

    close() {
        this.win.clearInterval(this.timer);
        this.gone();
        this.channel?.close();
        this.channel = null;
    }
}

export class StageDoor {
    /**
     * @param {object} options
     * @param {function(): void} options.onChange   the Stage tab's sign changed, or the tab came or went
     */
    constructor({ win = window, day, onChange = () => {}, now = () => Date.now() }) {
        this.win = win;
        this.name = windowName(day);
        this.now = now;
        this.tab = null;
        this.hereAt = null;
        this.channel = channelOf(win, day);

        if (this.channel !== null) {
            this.channel.onmessage = (event) => {
                const type = event.data?.type;

                if (type === 'here') {
                    this.hereAt = this.now();
                } else if (type === 'gone') {
                    // Another Stage tab, if there is one, says so within its next answer
                    this.hereAt = null;
                    this.channel?.postMessage({ type: 'who' });
                    onChange();
                } else if (type === 'changed') {
                    this.hereAt = this.now();
                    onChange();
                }
            };
            this.channel.postMessage({ type: 'who' });
        }
    }

    /** A Stage tab of this browser is there now */
    isOpen() {
        return this.holds() || (this.hereAt !== null && this.now() - this.hereAt <= HERE_FOR_MS);
    }

    holds() {
        return this.tab !== null && this.tab.closed !== true;
    }

    /**
     * @param {string} url
     * @returns {'opened'|'shown'|'elsewhere'|'blocked'}
     */
    open(url) {
        // No tab, or the host went on to another page in it: nobody is live there
        if (!this.isOpen() || (this.holds() && !this.isStage(this.tab, url))) {
            this.tab = this.win.open(url, this.name);

            return this.tab === null ? 'blocked' : 'opened';
        }

        if (!this.holds()) {
            // An empty address never loads anything into a tab that is there
            const found = this.win.open('', this.name);

            if (found === null || !this.isStage(found, url)) {
                // The browser does not lead there and made an empty tab instead
                found?.close();
                this.show();

                return 'elsewhere';
            }

            this.tab = found;
        }

        this.show();
        this.tab.focus();

        return 'shown';
    }

    show() {
        this.channel?.postMessage({ type: 'show' });
    }

    isStage(tab, url) {
        try {
            return new URL(tab.location.href).pathname === new URL(url, this.win.location.href).pathname;
        } catch (e) {
            return false;
        }
    }

    close() {
        this.channel?.close();
        this.channel = null;
    }
}
