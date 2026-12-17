/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { browserStorage, deviceIdFrom, memoryStorage } from '../online/compete_flow.js';
import { uuidv7 } from '../online/event_outbox.js';

/**
 * The pairing page (templates/compete/pair.html.twig, docs/features/online-competitions/venue.md §4): the QR code of
 * the first device opens `/pair#CODE` - the code after `#` never reaches a server. It goes into the field, leaves the
 * address bar (so it is not kept in the history) and the button gets the focus: one tap pairs. The form also says which
 * device this is - the id the compete page uses - so the server knows which two devices the code paired.
 */
export default class extends Controller {
    static targets = ['code', 'device', 'submit'];

    connect() {
        this.deviceTarget.value = deviceIdFrom(browserStorage() ?? memoryStorage(), () => uuidv7());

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
