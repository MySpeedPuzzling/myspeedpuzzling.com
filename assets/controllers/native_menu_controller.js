import { Controller } from '@hotwired/stimulus';

/**
 * The apps' menu (native/more.html.twig, docs/features/mobile-apps/native-chrome.md "Menu sheet"): one column of tiles
 * at the large text sizes.
 *
 * iOS needs nothing: its text size (PageTextSize, `-webkit-text-size-adjust`) scales `em`, and the tile columns are at
 * least 9.5em wide. Android's WebView `textZoom` does not - Blink resolves `em` from the specified size, so the layout
 * stays two columns while the text doubles and labels break mid-word. Only the computed font size tells: the root's
 * 16 px reads 32 px at a font scale of 2.0. From 1.25 (Android's 1.3 step and up) the menu gets `is-large-text`.
 */
export default class extends Controller {
    static LARGE_TEXT_SCALE = 1.25;

    connect() {
        const rootSize = parseFloat(getComputedStyle(document.documentElement).fontSize);

        this.element.classList.toggle('is-large-text', rootSize / 16 >= this.constructor.LARGE_TEXT_SCALE);
    }
}
