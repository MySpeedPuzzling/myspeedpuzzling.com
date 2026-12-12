import { Controller } from '@hotwired/stimulus';
import { keepDelta, keptFieldOf, keyboardOverlap } from '../native_keyboard_keep.js';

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
 *
 * The iOS app only (`keep`, base.html.twig): a focused composer field - comments and their edit, the answer composer, the
 * ask / tip form (native_keyboard_keep.js) - is kept above the keyboard together with its button. WebKit brings up only
 * the caret's line; on a short pushed page Post sat under the floating accessory bar and the page could not be
 * scrolled there (keyboard.md "Composers under the accessory bar"). When the page is too short for that scroll, a
 * spacer of the keyboard's height goes after the page while the keyboard is up. Android's shell already moves a
 * hidden field (KeyboardFocus), and the device walk found its composers fine.
 */
export default class extends Controller {
    static values = { keep: Boolean };

    connect() {
        this.viewport = window.visualViewport ?? null;
        this.timers = [];
        this.keepTimers = [];
        this.room = null;
        this.tallest = Math.max(window.innerHeight || 0, this.viewport ? this.viewport.height : 0);

        this.onFocusIn = (event) => {
            if (this.pickerOf(event.target)) this.schedule();
            if (this.keeps(event.target)) this.scheduleKeep();
        };
        this.onInput = (event) => {
            if (this.pickerOf(event.target)) this.schedule();
            if (this.keeps(event.target)) this.scheduleKeep();
        };
        this.onResize = () => {
            this.publishViewport();
            if (this.pickerOf(document.activeElement)) this.schedule();
            if (this.keepValue) this.onKeyboardChange();
        };
        this.onScroll = () => this.publishViewport();
        // Never in a copy kept for Back: the spacer belongs to a keyboard that is gone by then
        this.onBeforeCache = () => this.releaseRoom();
        // A posted comment: the field keeps the focus (result_comments_controller.js) and the stream puts the comment
        // above it - no focus, input or resize tells about the composer moving down, so look again
        this.onSubmitEnd = () => {
            if (this.keeps(document.activeElement)) this.scheduleKeep();
        };
        // The stream's comment lands after submit-end (Turbo renders it on a later frame, a slow answer later still):
        // look again once each stream action is in (device re-walk 2026-12-12 - the composer stayed 25 pt under the bar)
        this.onBeforeStreamRender = (event) => {
            if (!this.keepValue || !event.detail || typeof event.detail.render !== 'function') return;

            const render = event.detail.render;
            event.detail.render = async (streamElement) => {
                await render(streamElement);
                if (this.keeps(document.activeElement)) this.scheduleKeep();
            };
        };

        document.addEventListener('focusin', this.onFocusIn);
        document.addEventListener('input', this.onInput);
        document.addEventListener('turbo:before-cache', this.onBeforeCache);
        document.addEventListener('turbo:submit-end', this.onSubmitEnd);
        document.addEventListener('turbo:before-stream-render', this.onBeforeStreamRender);
        this.viewport?.addEventListener('resize', this.onResize);
        this.viewport?.addEventListener('scroll', this.onScroll);
        this.publishViewport();
    }

    disconnect() {
        document.removeEventListener('focusin', this.onFocusIn);
        document.removeEventListener('input', this.onInput);
        document.removeEventListener('turbo:before-cache', this.onBeforeCache);
        document.removeEventListener('turbo:submit-end', this.onSubmitEnd);
        document.removeEventListener('turbo:before-stream-render', this.onBeforeStreamRender);
        this.viewport?.removeEventListener('resize', this.onResize);
        this.viewport?.removeEventListener('scroll', this.onScroll);
        document.documentElement.style.removeProperty('--native-viewport-height');
        document.documentElement.style.removeProperty('--native-viewport-top');
        this.timers.forEach((timer) => clearTimeout(timer));
        this.timers = [];
        this.keepTimers.forEach((timer) => clearTimeout(timer));
        this.keepTimers = [];
        this.releaseRoom();
    }

    keeps(element) {
        return this.keepValue && keptFieldOf(element) !== null;
    }

    // The keyboard came, went or changed its height (the predictive bar): the spacer goes with the keyboard, a kept
    // field is looked at again
    onKeyboardChange() {
        if (!this.viewport) return;

        if (this.viewport.height > this.tallest) this.tallest = this.viewport.height;

        if (this.overlap() === 0) {
            this.releaseRoom();

            return;
        }

        if (keptFieldOf(document.activeElement)) this.scheduleKeep();
    }

    overlap() {
        if (!this.viewport) return 0;

        return keyboardOverlap(Math.max(window.innerHeight || 0, this.tallest), this.viewport.height);
    }

    // The keyboard animates in and WebKit scrolls the caret's line up after the focus: look now and twice more
    scheduleKeep() {
        this.keepTimers.forEach((timer) => clearTimeout(timer));
        this.keepTimers = [0, 150, 450].map((delay) => setTimeout(() => this.keep(), delay));
    }

    keep() {
        try {
            const kept = keptFieldOf(document.activeElement);
            if (!kept || !this.viewport || Math.abs(this.viewport.scale - 1) > 0.01) return;

            const overlap = this.overlap();
            if (overlap === 0) return;

            const visibleTop = this.viewport.offsetTop;
            const delta = keepDelta(
                kept.field.getBoundingClientRect(),
                kept.submit ? kept.submit.getBoundingClientRect() : null,
                visibleTop,
                visibleTop + this.viewport.height,
            );
            if (delta === 0) return;

            this.ensureRoom(overlap);
            window.scrollBy({ top: delta, left: 0, behavior: 'instant' });
        } catch {
            // Only comfort: a field that cannot be measured stays where WebKit put it
        }
    }

    // Room to scroll into: the page ends with a block of the keyboard's height while the keyboard is up (under the
    // keyboard - nobody sees it)
    ensureRoom(height) {
        if (this.room && this.room.isConnected) {
            if (parseInt(this.room.style.height, 10) < height) this.room.style.height = `${height}px`;

            return;
        }

        const room = document.createElement('div');
        room.setAttribute('aria-hidden', 'true');
        room.setAttribute('data-native-keyboard-room', '');
        room.style.height = `${height}px`;
        room.style.pointerEvents = 'none';
        document.body.append(room);
        this.room = room;
    }

    releaseRoom() {
        this.room?.remove();
        this.room = null;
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
