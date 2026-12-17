// The online venue's live pages (docs/features/online-competitions/venue.md §3): the waiting page of a check-in and the
// hosts' attendance view. DOM-free: the Stimulus controllers (online_venue_wait_controller.js,
// online_venue_live_controller.js) inject the fetch, the action, visibility and the timers.
//
// - One anonymous stream through official_results_events.js (a public subscription) on the page's data-free topic: every
//   `venue.signal` means "ask again" - the answer is fetched after a random 0-SIGNAL_JITTER_MS (many open pages never ask
//   in the same millisecond).
// - Behind it a poll every `pollMs` (±20 %) while the page is visible - the stream may be refused or down. A hidden page
//   asks once it is shown again.
// - One ask at a time; an ask during one asks once more after it. `stop()` ends everything (an answer that moved on).

import { OfficialResultsEvents } from './official_results_events.js';

export const SIGNAL_TYPE = 'venue.signal';
export const SIGNAL_JITTER_MS = 1500;
export const POLL_SPREAD = 0.2;

export class VenueLive {
    /**
     * @param {object} options
     * @param {string} options.hubUrl                    '' = no stream, polling only
     * @param {string} options.topic
     * @param {number} options.pollMs
     * @param {function(): Promise<boolean>} options.ask  asks once; true = the page moved on (stop)
     * @param {function(): boolean} [options.isVisible]
     * @param {function(function(), number): *} [options.schedule]
     * @param {function(*): void} [options.cancel]
     * @param {function(): number} [options.random]
     * @param {function(object): object} [options.createEvents]
     */
    constructor({
        hubUrl = '',
        topic = '',
        pollMs,
        ask,
        isVisible = () => true,
        schedule = (task, ms) => setTimeout(task, ms),
        cancel = (timer) => clearTimeout(timer),
        random = () => Math.random(),
        createEvents = (options) => new OfficialResultsEvents(options),
    }) {
        this.hubUrl = typeof hubUrl === 'string' ? hubUrl : '';
        this.topic = typeof topic === 'string' ? topic : '';
        this.pollMs = pollMs;
        this.askFn = ask;
        this.isVisible = isVisible;
        this.scheduleFn = schedule;
        this.cancelFn = cancel;
        this.random = random;
        this.createEvents = createEvents;
        this.events = null;
        this.pollTimer = null;
        this.waitTimer = null;
        this.inFlight = false;
        this.again = false;
        this.dirty = false;
        this.stopped = false;
        this.asks = 0;
    }

    start() {
        if (this.hubUrl !== '' && this.topic !== '') {
            this.events = this.createEvents({
                subscription: { url: this.hubUrl, topics: [this.topic], public: true },
                refresh: () => {
                    this.request(SIGNAL_JITTER_MS);

                    return Promise.resolve('ok');
                },
                onMessage: (message) => {
                    if (message !== null && typeof message === 'object' && message.type === SIGNAL_TYPE) {
                        this.request(SIGNAL_JITTER_MS);
                    }
                },
                schedule: this.scheduleFn,
                cancel: this.cancelFn,
            });
            this.events.start();
        }

        this.schedulePoll();
    }

    stop() {
        this.stopped = true;
        this.cancelFn(this.pollTimer);
        this.cancelFn(this.waitTimer);
        this.pollTimer = null;
        this.waitTimer = null;
        this.events?.close();
        this.events = null;
    }

    onVisible() {
        if (this.dirty) {
            this.request(0);
        }
    }

    request(maxJitterMs) {
        if (this.stopped) {
            return;
        }

        if (!this.isVisible()) {
            this.dirty = true;

            return;
        }

        if (this.waitTimer !== null) {
            return;
        }

        this.waitTimer = this.scheduleFn(() => {
            this.waitTimer = null;
            this.ask();
        }, Math.round(this.random() * maxJitterMs));
    }

    async ask() {
        if (this.stopped) {
            return;
        }

        if (this.inFlight) {
            this.again = true;

            return;
        }

        this.inFlight = true;
        this.dirty = false;
        this.asks += 1;
        let movedOn = false;

        try {
            movedOn = (await this.askFn()) === true;
        } catch (e) {
            movedOn = false;
        }

        this.inFlight = false;

        if (movedOn) {
            this.stop();

            return;
        }

        if (this.again) {
            this.again = false;
            await this.ask();
        }
    }

    schedulePoll() {
        if (this.stopped) {
            return;
        }

        this.cancelFn(this.pollTimer);
        this.pollTimer = this.scheduleFn(() => {
            this.pollTimer = null;
            this.request(0);
            this.schedulePoll();
        }, Math.round(this.pollMs * (1 - POLL_SPREAD + this.random() * 2 * POLL_SPREAD)));
    }
}

/**
 * What a host is in the middle of in the attendance view survives the live swap of the list: the rounds ticked for a
 * substitute, a name being typed, an opened question, the focus and the place on the screen. Take it before the swap
 * (stateOf), give it back after it (restoreState). Anything without an id, or gone since, stays as the server sent it.
 */
export function ticksOf(root) {
    const ticks = new Map();

    for (const box of root.querySelectorAll('input[type="checkbox"][id]')) {
        ticks.set(box.id, box.checked);
    }

    return ticks;
}

export function restoreTicks(root, ticks) {
    for (const box of root.querySelectorAll('input[type="checkbox"][id]')) {
        if (ticks.has(box.id)) {
            box.checked = ticks.get(box.id);
        }
    }
}

/**
 * @param {Element} root
 * @param {Element|null} focused  the document's active element
 */
export function stateOf(root, focused = null) {
    const texts = new Map();
    const opened = new Set();

    for (const field of root.querySelectorAll('input[type="text"][id]')) {
        // Only what was typed - an untouched field shows what the server sends
        if (field.value !== field.defaultValue) {
            texts.set(field.id, field.value);
        }
    }

    for (const details of root.querySelectorAll('details[id]')) {
        if (details.open) {
            opened.add(details.id);
        }
    }

    const inside = focused !== null && root.contains(focused);

    return {
        ticks: ticksOf(root),
        texts,
        opened,
        focus: inside ? focusKeyOf(focused) : null,
        selection: inside && typeof focused.selectionStart === 'number' ? [focused.selectionStart, focused.selectionEnd] : null,
        anchor: anchorOf(root),
    };
}

/**
 * @returns {boolean} whether the focus is where it was - false: what had it is gone
 */
export function restoreState(root, state, scrollBy = () => {}) {
    restoreTicks(root, state.ticks);

    for (const field of root.querySelectorAll('input[type="text"][id]')) {
        if (state.texts.has(field.id)) {
            field.value = state.texts.get(field.id);
        }
    }

    for (const details of root.querySelectorAll('details[id]')) {
        if (state.opened.has(details.id)) {
            details.open = true;
        }
    }

    const anchor = state.anchor === null ? null : root.querySelector(state.anchor.key);

    if (anchor) {
        const moved = anchor.getBoundingClientRect().top - state.anchor.top;

        if (Math.abs(moved) >= 1) {
            scrollBy(moved);
        }
    }

    if (state.focus === null) {
        return true;
    }

    const target = root.querySelector(state.focus);

    if (!target) {
        return false;
    }

    target.focus({ preventScroll: true });

    if (state.selection !== null && typeof target.setSelectionRange === 'function') {
        target.setSelectionRange(...state.selection);
    }

    return true;
}

/** The person or check-in the first row on the screen is about: after the swap it stands where it stood */
function anchorOf(root) {
    for (const row of root.querySelectorAll('[data-venue-waiting], [data-venue-person]')) {
        const { top, bottom } = row.getBoundingClientRect();

        if (bottom > 0) {
            return {
                key: row.dataset.venueWaiting
                    ? `[data-venue-waiting="${row.dataset.venueWaiting}"]`
                    : `[data-venue-person="${row.dataset.venuePerson}"]`,
                top,
            };
        }
    }

    return null;
}

/** A selector that finds the focused control again: its id, or its place among the buttons of its row */
function focusKeyOf(element) {
    if (element.id) {
        return `#${element.id}`;
    }

    const row = element.closest('[data-venue-waiting], [data-venue-person]');
    const mark = [...element.attributes].find((attribute) => attribute.name.startsWith('data-venue-'));

    if (!row || !mark) {
        return null;
    }

    const rowKey = row.dataset.venueWaiting
        ? `[data-venue-waiting="${row.dataset.venueWaiting}"]`
        : `[data-venue-person="${row.dataset.venuePerson}"]`;

    return `${rowKey} [${mark.name}="${mark.value}"]`;
}
