// The online venue's live pages (docs/features/online-competitions/venue.md §3): the waiting page of a check-in and the
// hosts' attendance view. DOM-free: the Stimulus controllers (online_venue_wait_controller.js,
// online_venue_live_controller.js) inject the fetch, the action, visibility and the timers.
//
// - One anonymous stream through official_results_events.js (a public subscription) on the page's data-free topic: every
//   `venue.signal` means "ask again" - the answer is fetched after a random 0-SIGNAL_JITTER_MS (many open pages never ask
//   in the same millisecond).
// - Behind it a poll every `pollMs` (±20 %) while the page is visible - the stream may be refused or down. A hidden page
//   asks once it is shown again.
// - Nothing moves under a host's finger: HeldList keeps a new list back while the host works in the old one, FreshControls
//   knows the buttons that appeared or moved a moment ago.
// - One ask at a time; an ask during one asks once more after it. `stop()` ends everything (an answer that moved on).

import { OfficialResultsEvents } from './official_results_events.js';

// A row of the hosts' list: somebody waiting, somebody whose partners wait for a word, a person of the event
export const ROW = '[data-venue-waiting], [data-venue-confirm], [data-venue-person]';
/** How many people a "1 person is waiting at check-in" counts (_waiting_now.html.twig) - null when the text has no number */
export function waitingCountOf(html) {
    return /data-venue-waiting-now="(\d+)"/.exec(html)?.[1] ?? null;
}

export const SIGNAL_TYPE = 'venue.signal';
export const SIGNAL_JITTER_MS = 1500;
export const POLL_SPREAD = 0.2;
// The host has left the list alone this long: what changed may move now
export const QUIET_MS = 3000;
// A tap this soon after its button appeared or moved was meant for what stood there before
export const FRESH_MS = 700;

export class VenueLive {
    /**
     * @param {object} options
     * @param {string} options.hubUrl                    '' = no stream, polling only
     * @param {string} options.topic
     * @param {string[]} [options.moreTopics]            other data-free topics that mean "ask again" too
     * @param {number|null} options.pollMs               null = the stream alone, with one ask once it is open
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
        moreTopics = [],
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
        this.moreTopics = moreTopics;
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
                subscription: { url: this.hubUrl, topics: [this.topic, ...this.moreTopics], public: true },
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
                // Nothing behind the stream would notice what was sent before it was open
                refreshOnFirstOpen: this.pollMs === null,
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
        if (this.stopped || this.pollMs === null) {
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
 * A list that changed waits until the host has not touched the one on the screen for `quietMs` and nothing is blocking (an
 * answer on its way, an open question): answered rows stay where they are, the next row's buttons too. Only the latest
 * list is kept. A list nobody touches changes at once.
 */
export class HeldList {
    /**
     * @param {object} options
     * @param {function(string): void} options.apply
     * @param {function(): boolean} [options.isBlocked]
     */
    constructor({
        apply,
        isBlocked = () => false,
        quietMs = QUIET_MS,
        now = () => performance.now(),
        schedule = (task, ms) => setTimeout(task, ms),
        cancel = (timer) => clearTimeout(timer),
    }) {
        this.applyFn = apply;
        this.isBlocked = isBlocked;
        this.quietMs = quietMs;
        this.now = now;
        this.scheduleFn = schedule;
        this.cancelFn = cancel;
        this.touchedAt = -Infinity;
        this.held = null;
        this.timer = null;
    }

    touch() {
        this.touchedAt = this.now();
    }

    offer(html) {
        this.held = html;
        this.settle();
    }

    /** A list read before an answer was through - the next one knows it */
    drop() {
        this.held = null;
        this.stop();
    }

    stop() {
        this.cancelFn(this.timer);
        this.timer = null;
    }

    settle() {
        this.stop();

        if (this.held === null) {
            return;
        }

        const left = this.touchedAt + this.quietMs - this.now();

        if (left > 0 || this.isBlocked()) {
            this.timer = this.scheduleFn(() => {
                this.timer = null;
                this.settle();
            }, Math.max(left, 250));

            return;
        }

        const html = this.held;
        this.held = null;
        this.applyFn(html);
    }
}

/**
 * Which controls of the list appeared or moved a moment ago: whoever taps there meant what stood there before (the second
 * half of a double tap). `around(change)` runs a change of the list and compares the places before and after it.
 */
export class FreshControls {
    /**
     * @param {object} options
     * @param {function(Element): (string|null)} [options.keyOf]  which control of the new list is the same one as before
     *        (default: the venue's `data-venue-*` marks; the hosts' messages and lounge lists: formControlKeyOf)
     */
    constructor({ root, freshMs = FRESH_MS, now = () => performance.now(), keyOf = focusKeyOf }) {
        this.root = root;
        this.freshMs = freshMs;
        this.now = now;
        this.keyOf = keyOf;
        this.since = new WeakMap();
    }

    around(change) {
        const before = this.places();
        change();
        const now = this.now();

        for (const place of this.places()) {
            const was = before.find((other) => other.element === place.element)
                ?? before.find((other) => place.key !== null && other.key === place.key);

            if (!was || Math.abs(was.left - place.left) > 2 || Math.abs(was.top - place.top) > 2) {
                this.since.set(place.element, now);
            } else if (was.element !== place.element && this.since.has(was.element)) {
                // The same button of a swapped list: as fresh as it was
                this.since.set(place.element, this.since.get(was.element));
            }
        }
    }

    isFresh(element) {
        return this.now() - (this.since.get(element) ?? -Infinity) < this.freshMs;
    }

    places() {
        return [...this.root.querySelectorAll('button, summary, a[href]')].map((element) => {
            const { left, top } = element.getBoundingClientRect();

            return { element, key: this.keyOf(element), left, top };
        });
    }
}

/**
 * A tap on a control that appeared or moved a moment ago does nothing (the second half of a double tap). `detail` 0 = the
 * keyboard or a script: nothing moved under a finger.
 *
 * @returns {boolean} whether the tap was swallowed - the page then shows nothing stale (an old "Done." would say the tap did something)
 */
export function swallowFreshTap(event, controls) {
    const control = event.target !== null && typeof event.target?.closest === 'function' ? event.target.closest('button, summary, a[href]') : null;

    if (control === null || event.detail === 0 || !controls.isFresh(control)) {
        return false;
    }

    event.preventDefault();
    event.stopImmediatePropagation();

    return true;
}

/**
 * The same control of a list whose rows carry no `data-venue-*` marks (the hosts' messages and the lounge's moderation
 * lists, venue-parts.md §4): a submit button is its form's address + the form's own fields (the act and the person, the
 * report or the message it answers - never the CSRF token) + its own name/value, a `summary` is the first such button
 * inside its `details`, a link its address. Two renders of the same row give the same key, so a redraw marks only the
 * buttons that appeared or moved as fresh - a click on one that stood still goes through (re-walk of #1043: every button
 * of the redrawn moderation list refused clicks for 0.7 s).
 */
export function formControlKeyOf(element) {
    const tag = String(element.tagName ?? '').toLowerCase();

    if (tag === 'a') {
        return `a ${element.getAttribute('href')}`;
    }

    if (tag === 'summary') {
        const button = element.closest('details')?.querySelector('form button');

        return button ? `summary ${formControlKeyOf(button)}` : null;
    }

    const form = element.closest('form');

    if (!form) {
        return null;
    }

    const fields = [...form.querySelectorAll('input[type="hidden"]')]
        .filter((field) => field.name !== '_token')
        .map((field) => `${field.name}=${field.value}`);

    return `${form.getAttribute('action') ?? ''} ${fields.join('&')} ${element.name ?? ''}=${element.value ?? ''}`;
}

/**
 * What a host is in the middle of in the attendance view survives the live swap of the list: the rounds ticked for a
 * substitute, who the partners are, a name being typed, an opened question, the focus and the place on the screen. Take it before the swap
 * (stateOf), give it back after it (restoreState). Anything without an id, or gone since, stays as the server sent it.
 */
export function ticksOf(root) {
    const ticks = new Map();

    for (const box of root.querySelectorAll('input[type="checkbox"][id], input[type="radio"][id]')) {
        // Only what the host changed: a suggestion nobody touched goes with the list that made it
        if (box.checked !== box.defaultChecked) {
            ticks.set(box.id, box.checked);
        }
    }

    return ticks;
}

export function restoreTicks(root, ticks) {
    for (const box of root.querySelectorAll('input[type="checkbox"][id], input[type="radio"][id]')) {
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
        anchors: anchorsOf(root),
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

    for (const anchor of state.anchors) {
        const row = root.querySelector(anchor.key);

        if (!row) {
            continue;
        }

        const moved = row.getBoundingClientRect().top - anchor.top;

        if (Math.abs(moved) >= 1) {
            scrollBy(moved);
        }

        break;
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

/**
 * The rows on the screen, the first one first: after the swap the first of them that is still there stands where it stood -
 * an answered row is gone, the one below it stays under the finger
 */
function anchorsOf(root) {
    const anchors = [];

    for (const row of root.querySelectorAll(ROW)) {
        const { top, bottom } = row.getBoundingClientRect();

        if (bottom > 0 && row.querySelector('[data-venue-answered]') === null) {
            anchors.push({ key: rowKeyOf(row), top });
        }
    }

    return anchors;
}

function rowKeyOf(row) {
    const { venueWaiting, venueConfirm, venuePerson } = row.dataset;

    if (venueWaiting) {
        return `[data-venue-waiting="${venueWaiting}"]`;
    }

    return venueConfirm ? `[data-venue-confirm="${venueConfirm}"]` : `[data-venue-person="${venuePerson}"]`;
}

/** A selector that finds the focused control again: its id, or its place among the buttons of its row */
function focusKeyOf(element) {
    if (element.id) {
        return `#${element.id}`;
    }

    const row = element.closest(ROW);
    const mark = [...element.attributes].find((attribute) => attribute.name.startsWith('data-venue-'));

    if (!row || !mark) {
        return null;
    }

    return `${rowKeyOf(row)} [${mark.name}="${mark.value}"]`;
}
