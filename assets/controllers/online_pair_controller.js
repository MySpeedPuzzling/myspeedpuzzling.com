/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';

/**
 * The pairing page (templates/compete/pair.html.twig, docs/features/online-competitions/venue.md §4): the QR code of
 * the first device opens `/pair#CODE` - the code after `#` never reaches a server. It goes into the field, leaves the
 * address bar (so it is not kept in the history) and the button gets the focus: one tap pairs.
 */
export default class extends Controller {
    static targets = ['code', 'submit'];

    connect() {
        const fromQr = (window.location.hash || '').replace(/^#/, '').trim();

        if (!/^[A-Za-z0-9]{6}$/.test(fromQr)) {
            return;
        }

        this.codeTarget.value = fromQr.toUpperCase();

        try {
            window.history.replaceState(window.history.state, '', window.location.pathname + window.location.search);
        } catch (e) {
            // The code stays in the address bar - harmless, it works once
        }

        this.submitTarget.focus({ preventScroll: true });
    }
}
