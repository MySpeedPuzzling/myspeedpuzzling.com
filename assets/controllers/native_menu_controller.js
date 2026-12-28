import { Controller } from '@hotwired/stimulus';

// A tile of today's menu, icon beside the word; a shortcut of the menu under the page, icon above it (native/side_menu.html.twig)
const TILES = '.native-menu-tile, .side-menu-shortcut';
const CJK = /[\u3000-\u9fff\uff00-\uffef]/;
// Frames to wait for a laid-out sheet before the word check gives up (the text-scale rule applies meanwhile)
const MAX_LAYOUT_TRIES = 10;

/**
 * The apps' menu (native/more.html.twig, docs/features/mobile-apps/native-chrome.md "Menu sheet") and the Profile tab's
 * "You" page (native/you.html.twig): one column of tiles when two columns would cut a word.
 *
 * A tile's label wraps at spaces and hyphens; a word longer than the tile's line would break mid-word ("Aktivitäts-
 * kalender" on a 360 dp phone, every long German word at a slightly larger text size). The CSS minimum of 9.5em per
 * column covers iOS only: its text size (PageTextSize, `-webkit-text-size-adjust`) scales `em`, while Android's WebView
 * `textZoom` does not (Blink resolves `em` from the specified size) - but there the computed font size shows it (the
 * root's 16 px reads 32 px at a font scale of 2.0). So the menu gets `is-large-text` when
 * - the text is scaled to 1.25 or more (Android's 1.3 step and up), or
 * - any word of a tile's label (Japanese breaks anywhere and is left out) is wider than the tile's line.
 * Measured with the label's computed font, which includes both text sizes.
 * The menu under the page has lines beside its shortcuts: their letters say it on both phones, and with large ones it gets
 * `has-large-letters` as well (no arrows, their room is the words').
 * A sheet that is not laid out yet (width 0 - every word would count as too wide) is measured again on the next
 * animation frame, at most MAX_LAYOUT_TRIES times. And again whenever the menu's width changes: on iOS a tab's first
 * page is laid out narrower before the tab takes its full width - measured only then, the "You" page kept one column
 * for good (simulator walk 2026-12-05, 3 of 3 cold launches; fine after a pull-to-refresh).
 *
 * Android's navigation drawer (`.native-menu-drawer`, native-chrome.md "Navigation drawer", Jan 2026-12-11) keeps two
 * columns whatever the words: a word too long for its compact tile is hyphenated (CSS `hyphens`, the page's `lang`) -
 * only the text scale gives one column there. It also marks the page under the drawer (`current` value: its path, from the Referer) and
 * draws Material's ripple from the touch point.
 */
export default class extends Controller {
    static LARGE_TEXT_SCALE = 1.25;

    static values = { current: String };

    connect() {
        this.layoutTries = 0;
        this.drawer = this.element.classList.contains('native-menu-drawer');

        if (this.drawer) {
            this.markCurrent();
            this.ripple = (event) => this.startRipple(event);
            this.element.addEventListener('pointerdown', this.ripple, { passive: true });
        }

        this.update();
        // A web font that arrives after the first layout changes the widths
        document.fonts?.ready.then(() => this.element.isConnected && this.update());

        // The width of the first layout is not always the final one (a tab's first page on iOS). Only a change of the
        // width measures again: the class this sets changes the grid, never the menu's own width - no loop
        this.width = this.element.clientWidth;
        this.resizeObserver = typeof ResizeObserver === 'undefined' ? null : new ResizeObserver(() => {
            if (this.element.clientWidth === this.width) {
                return;
            }

            this.width = this.element.clientWidth;
            this.layoutTries = 0;
            this.update();
        });
        this.resizeObserver?.observe(this.element);
    }

    disconnect() {
        cancelAnimationFrame(this.retry);
        this.resizeObserver?.disconnect();

        if (this.ripple) {
            this.element.removeEventListener('pointerdown', this.ripple);
        }
    }

    /** The tile or chip of the page under the drawer: the same path, else the longest one the page sits under */
    markCurrent() {
        if (!this.currentValue) {
            return;
        }

        const current = this.currentValue.replace(/\/+$/, '');
        let best = null;
        let bestLength = 0;

        this.element.querySelectorAll('a.native-menu-tile, a.native-menu-chip').forEach((link) => {
            const path = new URL(link.href, window.location.href).pathname.replace(/\/+$/, '');

            if (path !== '' && (current === path || current.startsWith(`${path}/`)) && path.length > bestLength) {
                best = link;
                bestLength = path.length;
            }
        });

        best?.setAttribute('aria-current', 'page');
    }

    /** Material's ripple: a circle growing from the touch point (CSS `.is-rippling`, none with reduced motion) */
    startRipple(event) {
        const target = event.target.closest('.native-menu-tile, .native-menu-language');

        if (!target || !this.element.contains(target)) {
            return;
        }

        const box = target.getBoundingClientRect();
        target.style.setProperty('--msp-ripple-x', `${event.clientX - box.left}px`);
        target.style.setProperty('--msp-ripple-y', `${event.clientY - box.top}px`);
        target.style.setProperty('--msp-ripple-size', `${2 * Math.hypot(box.width, box.height)}px`);
        target.classList.remove('is-rippling');
        // Restarts the animation on a second tap
        void target.offsetWidth;
        target.classList.add('is-rippling');
        target.addEventListener('animationend', () => target.classList.remove('is-rippling'), { once: true });
    }

    update() {
        cancelAnimationFrame(this.retry);
        const scale = parseFloat(getComputedStyle(document.documentElement).fontSize) / 16;
        // Always asked, it marks the lines: on Android the root's letters grow as well
        const linesAreLarge = this.linesAreLarge();
        const largeText = scale >= this.constructor.LARGE_TEXT_SCALE || linesAreLarge;

        if (!largeText && !this.isLaidOut()) {
            if (this.layoutTries < MAX_LAYOUT_TRIES) {
                this.layoutTries += 1;
                this.retry = requestAnimationFrame(() => this.element.isConnected && this.update());
            }

            return;
        }

        this.element.classList.remove('is-large-text', 'has-icons-above');
        // The drawer hyphenates a long word: only the text scale decides there
        this.element.classList.toggle('is-large-text', largeText || (!this.drawer && this.aWordDoesNotFit()));

        // The menu under the page: one word too long beside its icon, and the icons go above the words on all of them
        if (this.element.querySelector('.is-large-text .side-menu-shortcut') && this.aWordDoesNotFit()) {
            this.element.classList.add('has-icons-above');
        }
    }

    /** Only the menu under the page has these lines (.menu-line-words, 15 px in _side-menu.scss) */
    linesAreLarge() {
        const words = this.element.querySelector('.menu-line-words');

        if (!words) {
            return false;
        }

        const large = parseFloat(getComputedStyle(words).fontSize) >= 15 * this.constructor.LARGE_TEXT_SCALE - 0.1;
        this.element.classList.toggle('has-large-letters', large);

        return large;
    }

    isLaidOut() {
        const tiles = this.element.querySelectorAll(TILES);

        return tiles.length > 0 && [...tiles].every((tile) => tile.clientWidth > 0);
    }

    aWordDoesNotFit() {
        const context = document.createElement('canvas').getContext('2d');

        return [...this.element.querySelectorAll(TILES)].some((tile) => {
            const label = tile.querySelector('span');
            const icon = tile.querySelector('.bi, .own-icon');

            if (!label || CJK.test(label.textContent)) {
                return false;
            }

            const tileStyle = getComputedStyle(tile);
            const line = tile.clientWidth
                - parseFloat(tileStyle.paddingLeft) - parseFloat(tileStyle.paddingRight)
                - (icon && tileStyle.flexDirection !== 'column' ? icon.offsetWidth + parseFloat(tileStyle.columnGap || '0') : 0);
            const labelStyle = getComputedStyle(label);
            context.font = `${labelStyle.fontWeight} ${labelStyle.fontSize} ${labelStyle.fontFamily}`;

            return label.textContent.trim().split(/[\s-]+/).some((word) => context.measureText(word).width > line + 0.5);
        });
    }
}
