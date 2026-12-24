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
// A bar at the bottom is lower than this share of the screen; what is taller is a window, a sheet or a backdrop
const BAR_MAX_SHARE = .4;

const widthOf = (message) => [...message.querySelector('[data-floating-message-text]').textContent.trim()]
    .reduce((width, letter) => width + (letter >= '\u3000' ? 2 : 1), 0);

/**
 * The one floating message of the page (DESIGN.md "The Message Rule", templates/_floating_message.html.twig): on <body>,
 * the messages arrive in #toast-container from a Turbo Stream (_toast_stream.html.twig), from say() (floating_message.js),
 * as a `toast:show` event ({message, type}) or with the page (a flash message, base.html.twig).
 *
 * - One at a time: a newer message takes the place of the older one. One that offers Undo never waits for its turn: by then
 *   the Undo on the screen would be of the change before.
 * - It waits while it is touched, hovered or focused, and while the page is in the background. Nothing here waits for an
 *   animation, so it also leaves with reduced motion.
 * - It stands above whatever bar lies at the bottom (comparison launcher, live event pill, selection and save bars, the
 *   keyboard) and never moves back down under a finger.
 * - An open <dialog> makes everything outside it untouchable, so the message moves into it for that time - and out again as
 *   soon as it closes, or it would be gone with the dialog until the next look.
 */
export default class extends Controller {
    static targets = ['container', 'message'];

    initialize() {
        this.current = null;
        this.waiting = [];
        this.broughtByPage = [];
        this.onShow = (event) => this.containerTarget.append(buildMessage(event.detail.message, event.detail.type));
        // A page kept by the browser or by the apps' page cache must not say it again on Back
        this.onLeave = () => this.clear();
        // On the window: a mouse pressed on the message can be let go beside it
        this.onSwipeEnd = (event) => this.swipeEnd(event);
        this.onDialogClosed = () => this.current !== null && this.place();
    }

    connect() {
        // One bound function for both calls: a listener left behind held the <body> of every page ever shown
        // (left_page_release.js) and showed each message once per page
        document.addEventListener('toast:show', this.onShow);
        window.addEventListener('pagehide', this.onLeave);
        // `close` does not bubble: caught on its way down
        document.addEventListener('close', this.onDialogClosed, true);
    }

    disconnect() {
        document.removeEventListener('toast:show', this.onShow);
        window.removeEventListener('pagehide', this.onLeave);
        document.removeEventListener('close', this.onDialogClosed, true);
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
    used() {
        this.leave();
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
        this.stays = message.querySelector('[data-floating-message-action]') || widthOf(message) > SHORT_TEXT ? STAYS_LONGER_MS : STAYS_MS;
        this.until = this.shownAt + this.stays;
        this.touched = false;
        this.lifted = 0;
        this.arrived = false;
        before?.remove();
        this.place();
        this.lift();
        this.arrived = true;
        window.clearInterval(this.timer);
        this.timer = window.setInterval(() => this.look(), LOOKS_AGAIN_MS);
    }

    look() {
        this.place();
        this.lift();

        if (this.isHeld()) {
            this.until = performance.now() + this.stays;
        } else if (performance.now() >= this.until) {
            this.leave();
        }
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
        message?.remove();
    }

    place() {
        const dialog = [...document.querySelectorAll('dialog[open]')].filter((open) => open.matches(':modal')).pop();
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
        const lifted = Math.max(this.lifted, keyboard, top === null ? 0 : bottom - top + GAP_PX);

        if (lifted !== this.lifted) {
            this.lifted = lifted;
            this.current.style.setProperty('--floating-message-lift', `${Math.round(lifted)}px`);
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
