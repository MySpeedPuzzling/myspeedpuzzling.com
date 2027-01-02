import { Controller } from '@hotwired/stimulus';

// An iPad's app goes on in the bar's colour above it (native_window_strips.js)
const CHANGED_EVENT = 'msp:page-bar-changed';

/**
 * A page header's compact bar - the puzzle page (thumbnail, name, pieces · brand, ⋯) and the player pages (avatar,
 * name, page tabs, ⋯): it slides in under the site header once the header's `head` target has scrolled away above
 * it, and out again when it comes back - a leaderboard or a results list below can be hundreds of rows long. While
 * hidden it is `inert`, so neither Tab nor a screen reader lands in it.
 */
export default class extends Controller {
    static targets = ['head', 'bar'];

    connect() {
        this.publishHeight();

        if (typeof ResizeObserver !== 'undefined') {
            // Its height follows the name (one or two lines), the root font size and the viewport
            this.resizeObserver = new ResizeObserver(() => this.publishHeight());
            this.resizeObserver.observe(this.barTarget);
        }

        if (typeof IntersectionObserver === 'undefined') {
            return;
        }

        this.observe();

        // The site header changes height (menu, fonts, rotation) - the line the buttons leave behind moves with it
        this.onResize = () => this.observe();
        window.addEventListener('resize', this.onResize, { passive: true });
    }

    disconnect() {
        this.observer?.disconnect();
        this.resizeObserver?.disconnect();
        window.removeEventListener('resize', this.onResize);

        // Turbo keeps <html> between pages - the next one may have no bar
        document.documentElement.style.removeProperty('--compact-bar-height');
        // On the document: the bar itself has left the page already
        document.dispatchEvent(new CustomEvent(CHANGED_EVENT));
    }

    /**
     * `--compact-bar-height` on <html>: anchors on the page ("Jump to me" in the leaderboard) land below the bar,
     * which is always shown by the time they are reached. Measured while hidden too - only translated, never collapsed.
     *
     * `--bar-in-page` on the page's own part is the same height for what sticks under the bar while it is shown (the names of the
     * leaderboard's columns, _times.scss). A page kept for Back brings it along, so they stand in their place at once: <html>
     * has none by then, and they would slide there. Written only when it changes - a write restyles everything below it.
     */
    publishHeight() {
        const height = Math.round(this.barTarget.getBoundingClientRect().height);

        if (height > 0) {
            [[document.documentElement, '--compact-bar-height'], [this.element, '--bar-in-page']].forEach(([{ style }, name]) => {
                if (style.getPropertyValue(name) !== `${height}px`) {
                    style.setProperty(name, `${height}px`);
                }
            });
        }
    }

    observe() {
        this.observer?.disconnect();

        const headerHeight = parseInt(getComputedStyle(document.documentElement).getPropertyValue('--header-height'), 10) || 0;

        this.observer = new IntersectionObserver(([entry]) => {
            // Only once the buttons are above the fold line, not while the page loads with them below it
            this.toggle(entry.isIntersecting === false && entry.boundingClientRect.top < headerHeight);
        }, { rootMargin: `-${headerHeight}px 0px 0px 0px` });

        this.observer.observe(this.headTarget);
    }

    toggle(visible) {
        this.barTarget.classList.toggle('is-visible', visible);
        this.barTarget.inert = !visible;
        document.dispatchEvent(new CustomEvent(CHANGED_EVENT));

        // A menu left open in the bar closes with it
        if (!visible) {
            this.barTarget.querySelectorAll('[data-bs-toggle="dropdown"]').forEach((toggle) => {
                window.bootstrap?.Dropdown.getInstance(toggle)?.hide();
            });
        }
    }
}
