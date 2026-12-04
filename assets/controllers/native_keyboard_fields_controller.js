import { Controller } from '@hotwired/stimulus';

/**
 * The apps only (base.html.twig renders it for an app's user agent): a Tom Select picker - the add form's brand and
 * puzzle, the filters - opens its suggestions BELOW the field. With the on-screen keyboard up the field often sat right
 * above the keyboard and the list under it; on Android only the top of "Add as a new puzzle" peeked out, so the easy tap
 * was the one that creates a duplicate (R4-3, docs/features/mobile-apps/keyboard.md "Night 2026-12-04"). The Android
 * shell moves a focused field only when the field itself is hidden (KeyboardFocus) - it knows nothing of the list.
 *
 * While a picker has the focus and its list does not fit above the keyboard, the picker is scrolled to the top of what
 * is left, and the list is given the room down to the keyboard. It only scrolls and sizes; it never opens, closes,
 * selects or types - the pickers' own controllers keep all of that.
 *
 * It also publishes what is left above the keyboard as `--native-viewport-height` / `--native-viewport-top` on <html>:
 * the global search sizes its results by it and stays at the top of what is visible (_native-flows.scss, R4-8).
 */
export default class extends Controller {
    connect() {
        this.viewport = window.visualViewport ?? null;
        this.timers = [];

        this.onFocusIn = (event) => {
            if (this.pickerOf(event.target)) this.schedule();
        };
        this.onInput = (event) => {
            if (this.pickerOf(event.target)) this.schedule();
        };
        this.onResize = () => {
            this.publishViewport();
            if (this.pickerOf(document.activeElement)) this.schedule();
        };
        this.onScroll = () => this.publishViewport();

        document.addEventListener('focusin', this.onFocusIn);
        document.addEventListener('input', this.onInput);
        this.viewport?.addEventListener('resize', this.onResize);
        this.viewport?.addEventListener('scroll', this.onScroll);
        this.publishViewport();
    }

    disconnect() {
        document.removeEventListener('focusin', this.onFocusIn);
        document.removeEventListener('input', this.onInput);
        this.viewport?.removeEventListener('resize', this.onResize);
        this.viewport?.removeEventListener('scroll', this.onScroll);
        document.documentElement.style.removeProperty('--native-viewport-height');
        document.documentElement.style.removeProperty('--native-viewport-top');
        this.timers.forEach((timer) => clearTimeout(timer));
        this.timers = [];
    }

    publishViewport() {
        if (!this.viewport || Math.abs(this.viewport.scale - 1) > 0.01) return;

        const style = document.documentElement.style;
        style.setProperty('--native-viewport-height', `${Math.round(this.viewport.height)}px`);
        style.setProperty('--native-viewport-top', `${Math.max(0, Math.round(this.viewport.offsetTop))}px`);
    }

    pickerOf(element) {
        if (!(element instanceof Element)) return null;

        return element.closest('.ts-wrapper');
    }

    // The keyboard animates in and the list fills after a fetch: look now, once the page has its new size and once more
    // after a slow answer
    schedule() {
        this.timers.forEach((timer) => clearTimeout(timer));
        this.timers = [0, 150, 450].map((delay) => setTimeout(() => this.fit(), delay));
    }

    fit() {
        try {
            const wrapper = this.pickerOf(document.activeElement);
            if (!wrapper || !wrapper.classList.contains('dropdown-active')) return;

            const dropdown = wrapper.querySelector('.ts-dropdown');
            const content = wrapper.querySelector('.ts-dropdown-content');
            if (!dropdown || !content) return;

            // What is left above the keyboard, in the page's coordinates
            const visibleTop = this.viewport ? this.viewport.offsetTop : 0;
            const visibleBottom = visibleTop + (this.viewport ? this.viewport.height : window.innerHeight);
            const margin = 8;

            const wrapperRect = wrapper.getBoundingClientRect();
            const wanted = Math.min(content.scrollHeight, 320);

            if (wrapperRect.bottom + wanted + margin > visibleBottom && wrapperRect.top > visibleTop + margin) {
                // The field to the top of what is left: room for the list below it. The page's own scroller (or a
                // modal's) moves, never the page behind a modal. Older shells still show the sticky web header
                // (--header-height, 0 with native bar buttons): the field stops below it
                wrapper.style.scrollMarginTop = `calc(var(--header-height, 0px) + ${margin}px)`;
                wrapper.scrollIntoView({ block: 'start', behavior: 'instant' });
                wrapper.style.scrollMarginTop = '';
            }

            // The list down to the keyboard: more than Tom Select's two or three rows, never under the keyboard
            const room = Math.floor(visibleBottom - dropdown.getBoundingClientRect().top - margin);
            content.style.maxHeight = room >= 120 ? `${Math.min(room, 480)}px` : '';
        } catch {
            // Only comfort: a picker that cannot be measured keeps working as before
        }
    }
}
