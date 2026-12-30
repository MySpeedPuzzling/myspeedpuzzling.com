import { Controller } from '@hotwired/stimulus';
import { buildMessage } from '../floating_message.js';

// How long a message stays: long enough to read two lines, longer when there is something to tap
const STAYS_MS = 6000;
const STAYS_LONGER_MS = 10000;
// More words than this take longer to read (Latin letters - a Japanese character counts as two)
const SHORT_TEXT = 60;
// A message the page itself brought is put on the screen this much later: a screen reader says what changes, not what is there
const COMES_AFTER_PAGE_MS = 100;
// Two messages this close belong to one answer of the server: the second waits for its turn. Later ones are news
const SAME_ANSWER_MS = 500;
const LEAVES_MS = 200;
const LOOKS_AGAIN_MS = 250;
const SWIPED_PX = 40;
const GAP_PX = 8;
// Words beside an action keep this much room on a phone, else the action stands under them
const WORDS_KEEP_REM = 9.5;
const ACTION = '[data-floating-message-action]';
const CAN_HAVE_FOCUS = ':is(main, dialog[open]) :is(a[href], button, input, select, textarea)';
// Back from under a menu or a window: long enough to see it again and to tap Undo
const STAYS_AFTER_MS = 4000;
// What opens over the page: menus, pickers' lists, windows, sheets, the picture viewer
const LAYERS = [
    '.dropdown-menu.show', '.desk-panel.is-open', '.ts-wrapper.dropdown-active .ts-dropdown', '.flatpickr-calendar.open',
    '.modal.show', '.modal-backdrop', 'dialog[open]', '.offcanvas.show', '.filter-sheet.show', '.filter-sheet.is-panel-open',
    '.players-card-layer:not([hidden])', '.ev-menu-layer:not([hidden])', '.ss-overlay:not([hidden])', '.rx-popover:not([hidden])',
    '.multiscan-sheet:not(.d-none)', '.lg-container.lg-show',
].join(', ');
const BOOTSTRAP_OPENS_OR_CLOSES = ['shown.bs.dropdown', 'hidden.bs.dropdown', 'show.bs.modal', 'hidden.bs.modal'];
// A bar at the bottom is lower than this share of the screen; what is taller is a window, a sheet or a backdrop
const BAR_MAX_SHARE = .4;
// Where a window's buttons are: in its foot, at the end of its form, in the sheet of filters
const FEET = '.modal-footer, .form-end, .filter-sheet-foot';

const widthOf = (message) => [...message.querySelector('[data-floating-message-text]').textContent.trim()]
    .reduce((width, letter) => width + (letter >= '\u3000' ? 2 : 1), 0);

// What is not drawn (a list in a part that is closed) lies over nothing
const openLayers = () => [...document.querySelectorAll(LAYERS)].filter((layer) => layer.checkVisibility?.() ?? true);

// An Undo in a list. The one of the puzzle page's switches is theirs (puzzle_toggles_controller.js)
const isUndo = (form) => form instanceof HTMLFormElement && form.matches('form[data-undo]:not([data-puzzle-toggle])');

const drawn = (html) => {
    const template = document.createElement('template');
    template.innerHTML = html;

    return template.content;
};

/**
 * The one floating message of the page (DESIGN.md "The Message Rule", templates/_floating_message.html.twig): on <body>,
 * the messages arrive in #toast-container from a Turbo Stream (_toast_stream.html.twig), from say() (floating_message.js),
 * as a `toast:show` event ({message, type}, or {html}: drawn by the server, with Undo) or with the page (a flash message, base.html.twig).
 *
 * - One at a time: a newer message takes the place of the older one. One that offers Undo never waits for its turn: by then
 *   the Undo on the screen would be of the change before.
 * - It goes with its ×, with a swipe, and one without an action also with a tap. One with an action does not: a tap that misses
 *   Undo would throw the Undo away.
 * - It waits while it is touched, hovered or focused, and while the page is in the background. Nothing here waits for an
 *   animation, so it also leaves with reduced motion.
 * - It stands above whatever bar lies at the bottom (comparison launcher, live event pill, selection and save bars, the
 *   keyboard) and never moves back down under a finger.
 * - What opens after the message lies over it (LAYERS): the message waits underneath, its time stands still, and it stays at
 *   least STAYS_AFTER_MS once nothing lies over it any more. It never steps aside: an Undo that moves is missed by the
 *   finger. It looks for itself what is open, so a menu that went with its row or its page never holds it. A message that
 *   comes while something is open is the answer to what was done there: it lies over it, but above its buttons (FEET).
 * - The bar of ticked puzzles takes its place (`msp:bar-comes`): the message has been read when the next tick is set. One with
 *   Undo stays, above the bar.
 * - An Undo that is refused or gets no answer says so; the page stays as it is.
 * - An open <dialog> makes everything outside it untouchable, so the message moves into it for that time - and out again as
 *   soon as it closes, or it would be gone with the dialog until the next look.
 */
export default class extends Controller {
    static targets = ['container', 'message'];

    initialize() {
        this.current = null;
        this.cameFrom = null;
        this.waiting = [];
        this.broughtByPage = [];
        this.onShow = ({ detail }) => this.containerTarget.append(detail.html ? drawn(detail.html) : buildMessage(detail.message, detail.type));
        // A page kept by the browser or by the apps' page cache must not say it again on Back
        this.onLeave = () => this.clear();
        // On the window: a mouse pressed on the message can be let go beside it
        this.onSwipeEnd = (event) => this.swipeEnd(event);
        this.onDialogClosed = () => this.current !== null && this.place();
        // At once, not at the next look
        this.onLayer = () => window.queueMicrotask(() => this.current !== null && this.look());
        this.onBar = () => this.current !== null && this.current.querySelector('form') === null && this.current.remove();
        this.openThen = new Set();
        // An error page as the answer to an Undo: Turbo would put it in place of the whole page
        this.onAnswer = (event) => isUndo(event.target) && event.detail.fetchResponse.succeeded === false && event.preventDefault();
    }

    connect() {
        // One bound function for both calls: a listener left behind held the <body> of every page ever shown
        // (left_page_release.js) and showed each message once per page
        document.addEventListener('toast:show', this.onShow);
        document.addEventListener('msp:bar-comes', this.onBar);
        window.addEventListener('pagehide', this.onLeave);
        document.addEventListener('turbo:before-fetch-response', this.onAnswer);
        // `close` does not bubble: caught on its way down
        document.addEventListener('close', this.onDialogClosed, true);
        BOOTSTRAP_OPENS_OR_CLOSES.forEach((name) => document.addEventListener(name, this.onLayer));
    }

    disconnect() {
        document.removeEventListener('toast:show', this.onShow);
        document.removeEventListener('msp:bar-comes', this.onBar);
        window.removeEventListener('pagehide', this.onLeave);
        document.removeEventListener('turbo:before-fetch-response', this.onAnswer);
        document.removeEventListener('close', this.onDialogClosed, true);
        BOOTSTRAP_OPENS_OR_CLOSES.forEach((name) => document.removeEventListener(name, this.onLayer));
        this.stopSwipe();
        this.clear();
    }

    messageTargetConnected(message) {
        if (message === this.current) {
            // It only moved into a dialog or back
            return;
        }

        if (message.hasAttribute('data-came-with-page')) {
            message.removeAttribute('data-came-with-page');
            message.remove();
            this.broughtByPage.push(message);
            window.clearTimeout(this.pageTimer);
            this.pageTimer = window.setTimeout(() => this.showBroughtByPage(), COMES_AFTER_PAGE_MS);

            return;
        }

        if (this.current !== null && performance.now() - this.shownAt < SAME_ANSWER_MS && message.querySelector('form') === null) {
            this.waiting.push(message);
            message.remove();

            return;
        }

        this.show(message);
    }

    showBroughtByPage() {
        this.waiting.push(...this.broughtByPage.splice(0));

        if (this.current === null) {
            this.next();
        }
    }

    messageTargetDisconnected(message) {
        if (message === this.current && !message.isConnected) {
            this.next();
        }
    }

    /** The action was tapped: the message has done its work. A form (Undo) is answered by the page that owns it */
    used({ target, detail: { success } = {} }) {
        this.leave();

        if (success === false && isUndo(target)) {
            this.containerTarget.append(buildMessage(this.containerTarget.dataset.undoFailed, 'error'));
        }
    }

    /** The × */
    close({ detail }) {
        this.leave();

        // Pressed with the keys: the focus would be lost with the button, and Tab start at the top of the page
        if (detail === 0) {
            this.placeBefore()?.focus({ preventScroll: true });
        }
    }

    tapped({ target }) {
        const isTap = this.current !== null && this.current.contains(target) && target.closest('button') === null;

        // The pages of online events stay as they are until March 2027 (docs/TODO.md)
        if (!isTap || this.current.querySelector(ACTION) !== null || this.containerTarget.classList.contains('is-as-before')) {
            return;
        }

        const marked = window.getSelection();

        // Marking its words with a mouse ends with a click too
        if (marked === null || marked.isCollapsed || !this.current.contains(marked.anchorNode)) {
            this.leave();
        }
    }

    focused({ relatedTarget }) {
        if (relatedTarget !== null && relatedTarget.closest('.floating-message') === null) {
            this.cameFrom = relatedTarget;
        }
    }

    /** Where the focus was before the message, or the first thing on the screen when that is gone */
    placeBefore() {
        const isDrawn = (element) => element.isConnected && (element.checkVisibility?.() ?? true);

        return this.cameFrom !== null && isDrawn(this.cameFrom)
            ? this.cameFrom
            : [...document.querySelectorAll(CAN_HAVE_FOCUS)].find((element) => {
                const { top, bottom } = element.getBoundingClientRect();

                return top >= 0 && bottom <= window.innerHeight && element.disabled !== true && element.closest('.floating-message') === null && isDrawn(element);
            });
    }

    swipeStart(event) {
        this.touched = true;
        this.swipeFrom = { x: event.clientX, y: event.clientY };
        window.addEventListener('pointerup', this.onSwipeEnd);
        window.addEventListener('pointercancel', this.onSwipeEnd);
    }

    stopSwipe() {
        this.touched = false;
        window.removeEventListener('pointerup', this.onSwipeEnd);
        window.removeEventListener('pointercancel', this.onSwipeEnd);
    }

    swipeEnd(event) {
        this.stopSwipe();

        if (event.type === 'pointerup' && event.pointerType !== 'mouse' && this.swipeFrom
            && Math.hypot(event.clientX - this.swipeFrom.x, event.clientY - this.swipeFrom.y) > SWIPED_PX) {
            this.leave();
        }

        this.swipeFrom = null;
    }

    show(message) {
        const before = this.current;

        this.current = message;
        this.shownAt = performance.now();
        this.stays = message.querySelector(ACTION) || widthOf(message) > SHORT_TEXT ? STAYS_LONGER_MS : STAYS_MS;
        this.until = this.shownAt + this.stays;
        this.touched = false;
        this.lifted = 0;
        this.arrived = false;
        this.openThen = new Set(openLayers());
        before?.remove();
        this.cameFrom = null;
        this.place();
        this.stack();
        this.goUnder(false);
        this.lift();
        this.arrived = true;
        window.clearInterval(this.timer);
        this.timer = window.setInterval(() => this.look(), LOOKS_AGAIN_MS);
    }

    look() {
        const under = openLayers().some((layer) => this.openThen.has(layer) === false);

        if (under !== this.under) {
            // Its time stands still while it is under something
            this.left = under ? this.until - performance.now() : this.left;
            this.until = under ? Infinity : performance.now() + Math.max(this.left, STAYS_AFTER_MS);
            this.goUnder(under);
        }

        if (under) {
            return;
        }

        this.place();
        this.lift();

        if (this.isHeld()) {
            this.until = performance.now() + this.stays;
        } else if (performance.now() >= this.until) {
            this.leave();
        }
    }

    goUnder(under) {
        this.under = under;
        [this.containerTarget, this.current.parentElement].forEach((place) => place.classList.toggle('is-under', under));
    }

    isHeld() {
        return this.touched
            || document.hidden
            || this.current.contains(document.activeElement)
            // Its Undo is on the way: a form taken off the page never says that it is done
            || this.current.querySelector('form[aria-busy="true"]') !== null
            // A finger leaves :hover behind until the next tap somewhere else
            || (window.matchMedia('(hover: hover)').matches && this.current.matches(':hover'));
    }

    leave() {
        const message = this.current;

        window.clearInterval(this.timer);
        message?.classList.add('is-leaving');
        window.setTimeout(() => message?.remove(), LEAVES_MS);
    }

    next() {
        window.clearInterval(this.timer);
        this.current = null;
        this.cameFrom = null;
        this.openThen = new Set();
        const message = this.waiting.shift();

        if (message !== undefined) {
            this.show(message);
        }
    }

    clear() {
        const message = this.current;

        window.clearInterval(this.timer);
        window.clearTimeout(this.pageTimer);
        this.waiting = [];
        this.broughtByPage = [];
        this.current = null;
        this.cameFrom = null;
        this.openThen = new Set();
        message?.remove();
    }

    place() {
        // Only one it came into: a dialog opened later lies over it
        const dialog = [...document.querySelectorAll('dialog[open]')].filter((open) => this.openThen.has(open) && open.matches(':modal')).pop();
        let host = this.containerTarget;

        if (dialog) {
            host = dialog.querySelector(':scope > [data-floating-message-host]');

            if (host === null) {
                host = this.containerTarget.cloneNode(false);
                host.removeAttribute('id');
                host.removeAttribute('data-toast-target');
                host.setAttribute('data-floating-message-host', '');
                dialog.append(host);
            }
        }

        if (this.current.parentElement !== host) {
            if (this.arrived) {
                // Moved, not new: it would fade in once more
                this.current.style.animation = 'none';
            }

            host.append(this.current);
        }
    }

    /** On a phone the action goes under the words where they would wrap in too little room (_floating-message.scss) */
    stack() {
        const text = this.current.querySelector('[data-floating-message-text]');
        const { fontSize } = getComputedStyle(document.documentElement);
        const { lineHeight } = getComputedStyle(text);

        this.current.classList.toggle('is-stacked', this.current.querySelector(ACTION) !== null
            && text.offsetWidth < WORDS_KEEP_REM * parseFloat(fontSize) && text.offsetHeight > parseFloat(lineHeight) * 1.5);
    }

    lift() {
        // Where it would rest without a bar, whatever its animation is doing right now
        const { bottom, left, width } = this.current.parentElement.getBoundingClientRect();

        if (bottom < window.innerHeight / 2) {
            // The picture editors keep it at the top (_result-picture.scss)
            return;
        }

        const wide = this.current.offsetWidth;
        const top = this.barTop(left + (width - wide) / 2, wide, bottom - this.current.offsetHeight, bottom);
        const viewport = window.visualViewport;
        const keyboard = viewport && viewport.scale === 1 ? window.innerHeight - viewport.height - viewport.offsetTop : 0;
        const lifted = this.liftOverFeet(
            { left: left + (width - wide) / 2, right: left + (width + wide) / 2, bottom, height: this.current.offsetHeight },
            Math.max(this.lifted, keyboard, top === null ? 0 : bottom - top + GAP_PX),
        );

        if (lifted !== this.lifted) {
            this.lifted = lifted;
            this.current.style.setProperty('--floating-message-lift', `${Math.round(lifted)}px`);
        }
    }

    /**
     * Over the buttons of an open window: "Send" is what somebody taps next when nothing was sent. Asked from where the keyboard and
     * the bars leave the message, because the buttons stand above the keyboard too
     */
    liftOverFeet(message, lifted) {
        // The pages of online events stay as they are until March 2027 (docs/TODO.md)
        if (this.containerTarget.classList.contains('is-as-before')) {
            return lifted;
        }

        const feet = [...document.querySelectorAll(FEET)]
            .filter((foot) => foot.closest(LAYERS) !== null && (foot.checkVisibility?.() ?? true))
            .map((foot) => foot.getBoundingClientRect());

        for (;;) {
            const bottom = message.bottom - lifted;
            const covered = feet.filter((foot) => foot.left < message.right && foot.right > message.left
                && foot.top < bottom + GAP_PX && foot.bottom > bottom - message.height);
            const higher = message.bottom - Math.min(...covered.map((foot) => foot.top)) + GAP_PX;

            // Nothing in the way, or no room above it (a phone on its side with the keyboard)
            if (covered.length === 0 || higher <= lifted || message.bottom - higher - message.height < 0) {
                return lifted;
            }

            lifted = higher;
        }
    }

    /** The upper edge of the highest bar that lies where the message wants to stand */
    barTop(left, width, top, bottom) {
        let highest = null;

        for (const share of [.02, .25, .5, .75, .98]) {
            for (let y = top; y <= Math.min(bottom + GAP_PX, window.innerHeight - 1); y += 12) {
                for (const element of document.elementsFromPoint(left + width * share, y)) {
                    if (this.current.contains(element) || !['fixed', 'sticky'].includes(getComputedStyle(element).position)) {
                        continue;
                    }

                    const bar = element.getBoundingClientRect();

                    if (bar.height > window.innerHeight * BAR_MAX_SHARE || y < bar.top || y > bar.bottom) {
                        // A window, a sheet or a dialog's backdrop: what lies under it is not in the way
                        break;
                    }

                    highest = Math.min(highest ?? bar.top, bar.top);
                }
            }
        }

        return highest;
    }
}
