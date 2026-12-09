import { Controller } from '@hotwired/stimulus';

const CJK = /[\u3000-\u9fff\uff00-\uffef]/;
// Frames to wait for a laid-out sheet before the word check gives up (the text-scale rule applies meanwhile)
const MAX_LAYOUT_TRIES = 10;

/**
 * The apps' menu (native/more.html.twig, docs/features/mobile-apps/native-chrome.md "Menu sheet") and the Profile tab's
 * "You" page (you.html.twig), and the web's ☰ dialog and You page: one column of tiles when two columns would cut a word.
 *
 * A tile's label wraps at spaces and hyphens; a word longer than the tile's line would break mid-word ("Aktivitäts-
 * kalender" on a 360 dp phone, every long German word at a slightly larger text size). The CSS minimum of 9.5em per
 * column covers iOS only: its text size (PageTextSize, `-webkit-text-size-adjust`) scales `em`, while Android's WebView
 * `textZoom` does not (Blink resolves `em` from the specified size) - but there the computed font size shows it (the
 * root's 16 px reads 32 px at a font scale of 2.0). So the menu gets `is-large-text` when
 * - the text is scaled to 1.25 or more (Android's 1.3 step and up), or
 * - any word of a tile's label (Japanese breaks anywhere and is left out) is wider than the tile's line (less the icon
 *   and a queue count), or a label is longer than its line clamp - then only that grid of tiles gets one column
 *   (`is-one-column`, phase 1b).
 * Measured with the label's computed font, which includes both text sizes.
 * A sheet that is not laid out yet (width 0 - every word would count as too wide) is measured again on the next
 * animation frame, at most MAX_LAYOUT_TRIES times. And again whenever the menu's width changes: on iOS a tab's first
 * page is laid out narrower before the tab takes its full width - measured only then, the "You" page kept one column
 * for good (simulator walk 2026-12-05, 3 of 3 cold launches; fine after a pull-to-refresh).
 */
export default class extends Controller {
    static LARGE_TEXT_SCALE = 1.25;

    connect() {
        this.layoutTries = 0;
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
    }

    update() {
        cancelAnimationFrame(this.retry);
        const scale = parseFloat(getComputedStyle(document.documentElement).fontSize) / 16;
        const largeText = scale >= this.constructor.LARGE_TEXT_SCALE;

        if (!largeText && !this.isLaidOut()) {
            if (this.layoutTries < MAX_LAYOUT_TRIES) {
                this.layoutTries += 1;
                this.retry = requestAnimationFrame(() => this.element.isConnected && this.update());
            }

            return;
        }

        this.element.classList.remove('is-large-text');
        this.element.classList.toggle('is-large-text', largeText);

        // One column only for the grid whose word does not fit (phase 1b: the You page's four groups and the ☰ parts are
        // grids of their own - German "Push-Benachrichtigungen" in Account no longer folds the whole page)
        // …or whose label is cut by its line clamp at two columns (French "Mon historique d'XP" at 320 px)
        for (const grid of this.element.querySelectorAll('.native-menu-tiles')) {
            grid.classList.remove('is-one-column');
            grid.classList.toggle('is-one-column', !largeText && (this.aWordDoesNotFit(grid) || this.aLabelIsCut(grid)));
        }
    }

    isLaidOut() {
        const tiles = this.element.querySelectorAll('.native-menu-tile');

        return tiles.length > 0 && [...tiles].every((tile) => tile.clientWidth > 0);
    }

    aWordDoesNotFit(grid) {
        const context = document.createElement('canvas').getContext('2d');

        return [...grid.querySelectorAll('.native-menu-tile')].some((tile) => {
            const label = tile.querySelector('span:not(.native-menu-tile-badge)');
            const icon = tile.querySelector('.bi');
            // A queue count at the tile's end (Moderation, Admin) takes the label's room too
            const badge = tile.querySelector('.native-menu-tile-badge');

            if (!label || CJK.test(label.textContent)) {
                return false;
            }

            const tileStyle = getComputedStyle(tile);
            const gap = parseFloat(tileStyle.columnGap || '0') || 0;
            const line = tile.clientWidth
                - parseFloat(tileStyle.paddingLeft) - parseFloat(tileStyle.paddingRight)
                - (icon ? icon.offsetWidth + gap : 0)
                - (badge ? badge.offsetWidth + gap : 0);
            const labelStyle = getComputedStyle(label);
            context.font = `${labelStyle.fontWeight} ${labelStyle.fontSize} ${labelStyle.fontFamily}`;

            return label.textContent.trim().split(/[\s-]+/).some((word) => context.measureText(word).width > line + 0.5);
        });
    }

    // A label longer than its line clamp (two lines, three next to a count): its end would be an ellipsis
    aLabelIsCut(grid) {
        return [...grid.querySelectorAll('.native-menu-tile > span:not(.native-menu-tile-badge)')].some((label) => label.scrollHeight > label.clientHeight + 1);
    }
}
