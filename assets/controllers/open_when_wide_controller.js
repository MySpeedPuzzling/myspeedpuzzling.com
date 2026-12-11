import { Controller } from '@hotwired/stimulus';

/**
 * A <details> that folds on phones and is always open from md up (the Records filters' "Filters" line): the CSS shows
 * its content through ::details-content where the browser has it; a browser without it (Chrome < 131, Safari < 18.4,
 * Firefox < 143) gets the disclosure opened here once, on a wide screen. Phones keep it folded.
 */
export default class extends Controller {
    static values = { query: { type: String, default: '(min-width: 768px)' } };

    connect() {
        const supportsDetailsContent = typeof CSS !== 'undefined' && CSS.supports?.('selector(::details-content)');

        if (!supportsDetailsContent && window.matchMedia(this.queryValue).matches) {
            this.element.open = true;
        }
    }
}
