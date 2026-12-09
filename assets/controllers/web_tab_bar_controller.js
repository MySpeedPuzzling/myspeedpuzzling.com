import { Controller } from '@hotwired/stimulus';

// Remembered across Turbo visits (module state): the viewport heights seen with Safari's toolbar expanded (the smaller
// one) and folded (the larger one)
let expandedHeight = 0;
let foldedHeight = 0;
// …measured at this width (a rotation starts the measuring again), and the bar's last state (a new page keeps it while
// the viewport says nothing)
let measuredWidth = 0;
let lastHidden = false;

const SIGNAL = 20; // px: a height change smaller than this is not Safari's toolbar
const DOWN_HYSTERESIS = 12; // the fallback: px of scroll down that hide the bar
const UP_TO_SHOW = 48; // …and of scroll up that bring it back
const SHOW_DELAY = 250; // ms - Safari's toolbar animation

/**
 * The web tab bar (_web_tab_bar.html.twig, docs/features/home-feed/phase-1b-navigation.md "Behaviour per browser").
 * It never writes a style: it toggles classes on <html> and _web-tab-bar.scss derives everything (--tab-bar-height,
 * the bar's transform and visibility, the lifted bottom bars) from them:
 * - `has-web-tab-bar` - the page has the bar. The server sets it on the first load; a Turbo visit keeps <html>, so the
 *   bar keeps it in step (connect / disconnect).
 * - `tab-bar-hidden` - only on an iPhone-class WebKit (Safari and every iOS browser, < 744 px; feature detection, never
 *   the user agent): the bar is on screen only while Safari's toolbar is expanded - a tap in the bottom strip while it
 *   is folded only unfolds the toolbar (the "first tap swallowed"). Measured by the viewport: the toolbar folded = a
 *   taller viewport. When the height never changes on scroll (iOS 26 Compact runs the page under the floating
 *   toolbar), the scroll direction decides: hidden after a scroll down, back after a scroll up of 48 px + 250 ms.
 *   Always shown near the top and at the end of the page. A standalone PWA, iPads, Android and pointer devices keep a
 *   permanent bar.
 * - `keyboard-closed` - a focused field with no keyboard on screen (an autofocus, Android's Back closing the keyboard
 *   but leaving the field focused): the CSS rule that hides the bar while a text field has focus is switched off until
 *   a keyboard shows up (the visual viewport shrinks).
 * Passive listeners, one rAF per frame, reading only scrollY / innerHeight / visualViewport / the page's height.
 * The state of a new page (a Turbo visit, the back/forward cache) is taken from the viewport, never "shown" by default.
 */
export default class extends Controller {
    connect() {
        this.root = document.documentElement;
        this.root.classList.add('has-web-tab-bar');
        this.followsToolbar = this.isIphoneSafari();
        this.lastY = window.scrollY;
        this.anchorY = this.lastY;
        this.frame = 0;

        this.onScroll = () => this.schedule();
        this.onResize = () => {
            this.noteKeyboard();
            this.schedule();
        };
        // A focus first says "no keyboard yet" from the viewport: an autofocused field (the search page, Turbo's
        // [autofocus]) or a field that never opens one keeps the bar; the keyboard's own resize hides it right after
        this.onFocusIn = () => {
            this.root.classList.remove('keyboard-closed');
            this.noteKeyboard();
        };
        this.onPageShow = () => this.update(true);

        if (this.followsToolbar) {
            window.addEventListener('scroll', this.onScroll, { passive: true });
            window.addEventListener('resize', this.onResize, { passive: true });
            window.addEventListener('pageshow', this.onPageShow);
        }

        window.visualViewport?.addEventListener('resize', this.onResize, { passive: true });
        document.addEventListener('focusin', this.onFocusIn);
        this.noteKeyboard();
        this.update(true);
    }

    disconnect() {
        window.removeEventListener('scroll', this.onScroll);
        window.removeEventListener('resize', this.onResize);
        window.removeEventListener('pageshow', this.onPageShow);
        window.visualViewport?.removeEventListener('resize', this.onResize);
        document.removeEventListener('focusin', this.onFocusIn);
        cancelAnimationFrame(this.frame);
        clearTimeout(this.showTimer);
        this.root.classList.remove('has-web-tab-bar', 'tab-bar-hidden', 'keyboard-closed');
    }

    isIphoneSafari() {
        const media = (query) => window.matchMedia?.(query).matches ?? false;

        if (media('(display-mode: standalone)') || media('(display-mode: fullscreen)') || window.navigator.standalone === true) {
            return false;
        }

        if (!media('(hover: none) and (pointer: coarse)')) {
            return false;
        }

        return typeof CSS !== 'undefined' && CSS.supports('-webkit-touch-callout', 'none') && window.innerWidth < 744;
    }

    schedule() {
        if (!this.frame) {
            this.frame = requestAnimationFrame(() => {
                this.frame = 0;
                this.update(false);
            });
        }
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

    update(fromViewportOnly) {
        if (!this.followsToolbar || this.root.classList.contains('site-menu-open')) {
            return;
        }

        const y = window.scrollY;
        const height = window.innerHeight;
        const keyboardOpen = window.visualViewport && window.visualViewport.height < height - 120;

        // A rotation (or a resized window) changes both heights: measure again from here
        if (window.innerWidth !== measuredWidth) {
            measuredWidth = window.innerWidth;
            expandedHeight = 0;
            foldedHeight = 0;
        }

        if (!keyboardOpen) {
            if (expandedHeight === 0 || height < expandedHeight) {
                expandedHeight = height;
            }

            if (height > foldedHeight) {
                foldedHeight = height;
            }
        }

        const barHeight = this.element.offsetHeight || 56;
        const nearTop = y < barHeight;
        const atEnd = y + height >= document.documentElement.scrollHeight - 2;
        let hidden;

        if (foldedHeight - expandedHeight > SIGNAL) {
            // The measured signal wins everywhere (also at the top of a new page whose toolbar is still folded - a tap
            // there would only unfold it): the toolbar is folded while the viewport is at its taller height
            hidden = height > expandedHeight + SIGNAL;
        } else if (nearTop || atEnd) {
            hidden = false;
        } else if (fromViewportOnly) {
            // A new page with no signal yet: keep what the previous page had (the class went with the old page)
            hidden = lastHidden;
        } else {
            hidden = this.byDirection(y);
        }

        this.lastY = y;
        this.setHidden(hidden);
    }

    // The fallback when the viewport height says nothing: hidden after a scroll down, back after a scroll up
    byDirection(y) {
        const hiddenNow = this.root.classList.contains('tab-bar-hidden');

        if (y > this.lastY) {
            clearTimeout(this.showTimer);
            this.showTimer = null;

            if (!hiddenNow && y - this.anchorY > DOWN_HYSTERESIS) {
                this.anchorY = y;

                return true;
            }

            if (hiddenNow) {
                this.anchorY = y;
            }

            return hiddenNow;
        }

        if (y < this.lastY && hiddenNow && this.anchorY - y >= UP_TO_SHOW && !this.showTimer) {
            this.showTimer = setTimeout(() => {
                this.showTimer = null;
                this.anchorY = window.scrollY;
                this.setHidden(false);
            }, SHOW_DELAY);
        }

        if (!hiddenNow) {
            this.anchorY = y;
        }

        return hiddenNow;
    }

    setHidden(hidden) {
        lastHidden = hidden;
        this.root.classList.toggle('tab-bar-hidden', hidden);
    }
}
