import { Controller } from '@hotwired/stimulus';

const TOUCH_EVENTS = ['touchstart', 'touchend', 'touchcancel'];

/**
 * A row of tabs that scrolls sideways when it does not fit (the player header's page tabs, the Records piece counts):
 * the current tab (`aria-current`, or `data-scroll-tabs-current` on what is no link) is scrolled into view on load
 * and again when the row got another width (a turned phone, a resized window) and hides it now - never for another height
 * alone (the keyboard, the browser's bar), nor under a finger that is moving the row -
 * and `can-scroll-start` / `can-scroll-end` on the element let the CSS fade the edge that hides more tabs (the mixin
 * `fades-where-it-goes-on`), also after one came or went (the people of a comparison).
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
        this.scrollerTarget.addEventListener('scroll', this.update, { passive: true });
        TOUCH_EVENTS.forEach((name) => this.scrollerTarget.addEventListener(name, this.touched, { passive: true }));

        if (typeof ResizeObserver !== 'undefined') {
            this.width = this.scrollerTarget.clientWidth;
            this.resizeObserver = new ResizeObserver(() => this.resized());
            this.resizeObserver.observe(this.scrollerTarget);
        }

        this.contentObserver = new MutationObserver(this.update);
        this.contentObserver.observe(this.scrollerTarget, { childList: true });

        this.revealCurrent();
        this.updateEdges();
    }

    disconnect() {
        this.scrollerTarget.removeEventListener('scroll', this.update);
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
        const current = scroller.querySelector('[aria-current], [data-scroll-tabs-current]');

        if (current === null || scroller.scrollWidth <= scroller.clientWidth) {
            return;
        }

        const offset = current.getBoundingClientRect().left - scroller.getBoundingClientRect().left;

        // Within a pixel: browsers round
        if (onlyIfCut && offset >= -1 && offset + current.offsetWidth <= scroller.clientWidth + 1) {
            return;
        }

        scroller.scrollLeft += offset - (scroller.clientWidth - current.offsetWidth) / 2;
    }

    updateEdges() {
        const scroller = this.scrollerTarget;
        const hidden = scroller.scrollWidth - scroller.clientWidth;

        this.element.classList.toggle('can-scroll-start', hidden > 1 && scroller.scrollLeft > 1);
        this.element.classList.toggle('can-scroll-end', hidden > 1 && scroller.scrollLeft < hidden - 1);
    }
}
