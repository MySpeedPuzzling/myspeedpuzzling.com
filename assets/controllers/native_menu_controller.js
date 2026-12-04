import { Controller } from '@hotwired/stimulus';

const CJK = /[　-鿿＀-￯]/;

/**
 * The apps' menu (native/more.html.twig, docs/features/mobile-apps/native-chrome.md "Menu sheet"): one column of tiles
 * when two columns would cut a word.
 *
 * A tile's label wraps at spaces and hyphens; a word longer than the tile's line would break mid-word ("Aktivitäts-
 * kalender" on a 360 dp phone, every long German word at a slightly larger text size). The CSS minimum of 9.5em per
 * column covers iOS only: its text size (PageTextSize, `-webkit-text-size-adjust`) scales `em`, while Android's WebView
 * `textZoom` does not (Blink resolves `em` from the specified size) - but there the computed font size shows it (the
 * root's 16 px reads 32 px at a font scale of 2.0). So the menu gets `is-large-text` when
 * - the text is scaled to 1.25 or more (Android's 1.3 step and up), or
 * - any word of a tile's label (Japanese breaks anywhere and is left out) is wider than the tile's line.
 * Measured with the label's computed font, which includes both text sizes. Portrait only, so no resize handling.
 */
export default class extends Controller {
    static LARGE_TEXT_SCALE = 1.25;

    connect() {
        this.update();
        // A web font that arrives after the first layout changes the widths
        document.fonts?.ready.then(() => this.element.isConnected && this.update());
    }

    update() {
        this.element.classList.remove('is-large-text');
        const scale = parseFloat(getComputedStyle(document.documentElement).fontSize) / 16;

        this.element.classList.toggle('is-large-text', scale >= this.constructor.LARGE_TEXT_SCALE || this.aWordDoesNotFit());
    }

    aWordDoesNotFit() {
        const context = document.createElement('canvas').getContext('2d');

        return [...this.element.querySelectorAll('.native-menu-tile')].some((tile) => {
            const label = tile.querySelector('span');
            const icon = tile.querySelector('.bi');

            if (!label || CJK.test(label.textContent)) {
                return false;
            }

            const tileStyle = getComputedStyle(tile);
            const line = tile.clientWidth
                - parseFloat(tileStyle.paddingLeft) - parseFloat(tileStyle.paddingRight)
                - (icon ? icon.offsetWidth + parseFloat(tileStyle.columnGap || '0') : 0);
            const labelStyle = getComputedStyle(label);
            context.font = `${labelStyle.fontWeight} ${labelStyle.fontSize} ${labelStyle.fontFamily}`;

            return label.textContent.trim().split(/[\s-]+/).some((word) => context.measureText(word).width > line + 0.5);
        });
    }
}
