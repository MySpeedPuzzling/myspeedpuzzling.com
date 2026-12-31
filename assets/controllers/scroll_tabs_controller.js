import { Controller } from '@hotwired/stimulus';

const TOUCH_EVENTS = ['touchstart', 'touchend', 'touchcancel'];

// A little more than the widest fade (`fades-where-it-goes-on`), and the ring round what has the focus
const CLEAR_OF_THE_FADE = 48;

/**
 * A row of tabs that scrolls sideways when it does not fit (the player header's page tabs, the Records piece counts):
 * the current tab (`aria-current`, or `data-scroll-tabs-current` on what is no link) is scrolled into view on load
 * and again when the row got another width (a turned phone, a resized window) and hides it now - never for another height
 * alone (the keyboard, the browser's bar), nor under a finger that is moving the row -
 * and `can-scroll-start` / `can-scroll-end` on the element let the CSS fade the edge that hides more tabs (the mixin
 * `fades-where-it-goes-on`), also after one came, went or got another width (the people of a comparison, a pill that is on).
 * The element may be the row itself (the filters above a list). What the keyboard reaches comes in past the fade, its ring whole.
 */
export default class extends Controller {
    static targets = ['scroller'];

    connect() {
        this.update = () => this.updateEdges();
        // Touch events, not pointer events: those end the moment the browser starts to scroll
        this.touched = (event) => {
            this.isTouched = event.touches.length > 0;
        };
        this.isTouched = false;
        this.focused = (event) => this.revealFocused(event.target);
        this.scrollerTarget.addEventListener('focusin', this.focused);
        this.scrollerTarget.addEventListener('scroll', this.update, { passive: true });
        TOUCH_EVENTS.forEach((name) => this.scrollerTarget.addEventListener(name, this.touched, { passive: true }));

        if (typeof ResizeObserver !== 'undefined') {
            this.width = this.scrollerTarget.clientWidth;
            this.resizeObserver = new ResizeObserver(() => this.resized());
            this.resizeObserver.observe(this.scrollerTarget);
        }

        this.contentObserver = new MutationObserver(this.update);
        this.contentObserver.observe(this.scrollerTarget, { childList: true, subtree: true, characterData: true, attributes: true, attributeFilter: ['hidden', 'aria-pressed', 'aria-current'] });

        this.revealCurrent();
        this.updateEdges();
    }

    disconnect() {
        this.scrollerTarget.removeEventListener('scroll', this.update);
        this.scrollerTarget.removeEventListener('focusin', this.focused);
        TOUCH_EVENTS.forEach((name) => this.scrollerTarget.removeEventListener(name, this.touched));
        this.resizeObserver?.disconnect();
        this.contentObserver.disconnect();
    }

    resized() {
        const width = this.scrollerTarget.clientWidth;

        if (width !== this.width) {
            this.width = width;

            if (!this.isTouched) {
                this.revealCurrent({ onlyIfCut: true });
            }
        }

        this.updateEdges();
    }

    // scrollLeft, not scrollIntoView(): that can scroll the page itself as well
    revealCurrent({ onlyIfCut = false } = {}) {
        const scroller = this.scrollerTarget;
        const current = scroller.querySelector('[aria-current]:not([aria-current="false"]), [data-scroll-tabs-current]');

        if (current === null || scroller.scrollWidth - scroller.clientWidth <= this.margins().end) {
            return;
        }

        const offset = current.getBoundingClientRect().left - scroller.getBoundingClientRect().left;

        // Within a pixel: browsers round
        if (onlyIfCut && offset >= -1 && offset + current.offsetWidth <= scroller.clientWidth + 1) {
            return;
        }

        scroller.scrollLeft += offset - (scroller.clientWidth - current.offsetWidth) / 2;
    }

    // The browser brings in the pill, not its ring, and knows nothing of the fade. Not after a tap or a click: that one was in sight
    revealFocused(pill) {
        if (!pill.matches('a:focus-visible, button:focus-visible') || document.body.classList.contains('links-as-before')) {
            return;
        }

        const scroller = this.scrollerTarget;
        const row = scroller.getBoundingClientRect();
        const { left, right } = pill.getBoundingClientRect();

        if (right + CLEAR_OF_THE_FADE > row.right) {
            scroller.scrollLeft += right + CLEAR_OF_THE_FADE - row.right;
        } else if (left - CLEAR_OF_THE_FADE < row.left) {
            scroller.scrollLeft -= row.left + CLEAR_OF_THE_FADE - left;
        }
    }

    updateEdges() {
        const scroller = this.scrollerTarget;
        const { start, end } = this.margins();

        this.element.classList.toggle('can-scroll-start', scroller.scrollLeft > start);
        this.element.classList.toggle('can-scroll-end', scroller.scrollWidth - scroller.clientWidth - scroller.scrollLeft > end);
    }

    // The row's own room at its ends (a row to the edges of a phone): while no more than that is out of sight, nothing is hidden.
    // A pixel at least: browsers round
    margins() {
        const { paddingLeft, paddingRight } = getComputedStyle(this.scrollerTarget);

        return { start: Math.max(1, parseFloat(paddingLeft) || 0), end: Math.max(1, parseFloat(paddingRight) || 0) };
    }
}
