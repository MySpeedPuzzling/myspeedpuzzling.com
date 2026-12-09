import { Controller } from '@hotwired/stimulus';
import { scrollRoot } from '../page_scroller.js';

/**
 * The web tab bar (_web_tab_bar.html.twig, docs/features/home-feed/phase-1b-navigation.md "Behaviour per browser").
 * Always on screen (Jan 2026-12-09, after testing on real phones: hiding it together with Safari's folded toolbar
 * jumped and, after a few scrolls, lost the bar for good - never tie the bar to Safari's toolbar again; the phone web's
 * page scrolls in its own box now, page_scroller.js). It writes one style (below) and otherwise toggles classes on <html> and
 * _web-tab-bar.scss derives everything (--tab-bar-height, the lifted bottom bars) from them:
 * - `has-web-tab-bar` - the page has the bar. The server sets it on the first load; a Turbo visit keeps <html>, so the
 *   bar keeps it in step (connect / disconnect).
 * - `keyboard-closed` - a focused field with no keyboard on screen (an autofocus, Android's Back closing the keyboard
 *   but leaving the field focused): the CSS rule that hides the bar while a text field has focus is switched off until
 *   a keyboard shows up (the visual viewport shrinks).
 * - `--viewport-bottom-gap` (a style, the one exception): what covers the bottom of the layout viewport that no CSS
 *   unit tells - iOS 26 Safari's floating "Compact" tab pill, when the visual viewport ends above it. Measured on
 *   resize only (never on scroll), 0 elsewhere; a keyboard or a pinch zoom never counts (more than GAP_MAX_PX, scale).
 * A tap on the tab of the place you are in, with the page scrolled, glides it back to the top instead of loading the
 * tab again (the apps' "Tab re-tap", F11 - native-chrome.md; a jump under prefers-reduced-motion); at the top the tab's
 * link is followed as before. The phone web's page scrolls in its own box (page_scroller.js), so Safari's tap on the
 * status bar no longer does it - LinkedIn has neither (Jan 2026-12-09).
 */
// Larger than any browser's own bar at the bottom: a keyboard
const GAP_MAX_PX = 160;

export default class extends Controller {
    connect() {
        this.root = document.documentElement;
        this.root.classList.add('has-web-tab-bar');

        this.onResize = () => {
            this.noteKeyboard();
            this.measureBottomGap();
        };
        // A focus first says "no keyboard yet" from the viewport: an autofocused field (the search page, Turbo's
        // [autofocus]) or a field that never opens one keeps the bar; the keyboard's own resize hides it right after
        this.onFocusOut = () => setTimeout(() => this.measureBottomGap(), 400);
        this.onFocusIn = () => {
            this.root.classList.remove('keyboard-closed');
            this.noteKeyboard();
        };

        this.onClick = (event) => this.retap(event);

        window.visualViewport?.addEventListener('resize', this.onResize, { passive: true });
        window.addEventListener('resize', this.onResize, { passive: true });
        document.addEventListener('focusin', this.onFocusIn);
        document.addEventListener('focusout', this.onFocusOut);
        this.element.addEventListener('click', this.onClick);
        this.noteKeyboard();
        this.measureBottomGap();
    }

    disconnect() {
        window.visualViewport?.removeEventListener('resize', this.onResize);
        window.removeEventListener('resize', this.onResize);
        document.removeEventListener('focusin', this.onFocusIn);
        document.removeEventListener('focusout', this.onFocusOut);
        this.element.removeEventListener('click', this.onClick);
        this.root.classList.remove('has-web-tab-bar', 'keyboard-closed');
        this.root.style.removeProperty('--viewport-bottom-gap');
    }

    measureBottomGap() {
        const viewport = window.visualViewport;

        // A field that may have the keyboard: the visual viewport shrinks for it (also step by step while it opens)
        const typing = document.activeElement?.matches?.('input:not([type="checkbox"], [type="radio"], [type="button"], [type="submit"]), textarea, select, [contenteditable="true"]');

        if (!viewport || typing || !this.element.isConnected || Math.abs((viewport.scale || 1) - 1) > 0.01) {
            return;
        }

        // "page" mode (Jan's comparison): the document scrolls and Safari's toolbar folds - nothing to stand on
        const gap = this.root.classList.contains('navmode-page') ? 0 : Math.round(window.innerHeight - (viewport.offsetTop + viewport.height));

        if (gap > GAP_MAX_PX) {
            return;
        }

        const value = `${Math.max(0, gap)}px`;

        if (this.root.style.getPropertyValue('--viewport-bottom-gap') !== value) {
            this.root.style.setProperty('--viewport-bottom-gap', value);
        }
    }

    // Runs before Turbo's own click handling on the document, which leaves a prevented click alone
    retap(event) {
        const tab = event.target instanceof Element ? event.target.closest('a.web-tab[aria-current="page"]') : null;

        if (tab === null || event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
            return;
        }

        const root = scrollRoot();

        if (root.scrollTop <= 0) {
            return;
        }

        event.preventDefault();
        root.scrollTo({ top: 0, left: 0, behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'instant' : 'smooth' });
    }

    // A focused text field and the keyboard: none on screen (never opened - an autofocus, a hardware keyboard - or closed
    // by Android's Back while the field keeps the focus) = `keyboard-closed`, which switches the CSS focus rule off; a
    // keyboard that opens (a tap into the still-focused field) switches it on again. A pinch zoom also shrinks the visual
    // viewport: only an unzoomed one is read
    noteKeyboard() {
        const viewport = window.visualViewport;
        const field = document.activeElement;

        if (!viewport || !field || !field.matches('input, textarea, select, [contenteditable="true"]')) {
            return;
        }

        if (viewport.height >= window.innerHeight - 1) {
            this.root.classList.add('keyboard-closed');
        } else if (viewport.height < window.innerHeight - 120 && Math.abs((viewport.scale || 1) - 1) < 0.01) {
            this.root.classList.remove('keyboard-closed');
        }
    }
}
