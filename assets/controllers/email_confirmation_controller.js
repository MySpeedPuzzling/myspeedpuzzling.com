/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';

/**
 * A page that waits for the account's address (docs/features/email-confirmation.md): asks how far it is and loads the page
 * again once that changed - the server knows what to show, or where to lead. A wrong address is refused a second or two
 * after the e-mail left; the link may be opened in the mail app or on another device.
 *
 * Asks often in the first half minute, then rarely, and stops after five minutes; coming back to the page asks at once.
 * Never while the page is hidden, and never over something that was typed.
 */
const DELAYS = [2, 2, 3, 3, 5, 5, 10, 10, 20, 30, 30, 60, 60, 60];

export default class extends Controller {
    static targets = ['typed'];

    static values = {
        url: String,
        step: String,
    };

    connect() {
        this.asked = 0;
        this.initial = this.typed();
        this.onVisible = () => {
            if (document.visibilityState === 'visible') {
                this.asked = 0;
                this.ask();
            }
        };
        document.addEventListener('visibilitychange', this.onVisible);
        this.askLater();
    }

    disconnect() {
        document.removeEventListener('visibilitychange', this.onVisible);
        window.clearTimeout(this.timer);
        this.request?.abort();
        this.request = null;
    }

    askLater() {
        window.clearTimeout(this.timer);

        if (this.asked < DELAYS.length) {
            this.timer = window.setTimeout(() => this.ask(), DELAYS[this.asked] * 1000);
            this.asked += 1;
        }
    }

    async ask() {
        window.clearTimeout(this.timer);

        if (document.visibilityState !== 'visible') {
            return;
        }

        this.request?.abort();
        const request = new AbortController();
        this.request = request;

        try {
            const response = await fetch(this.urlValue, {
                headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest' },
                signal: request.signal,
            });

            if (response.ok && (response.headers.get('Content-Type') || '').includes('json')) {
                const { step } = await response.json();

                if (this.request === request && step !== this.stepValue && this.typed() === this.initial) {
                    window.Turbo.visit(window.location.href, { action: 'replace' });

                    return;
                }
            }
        } catch {
            // Offline, or the page is gone: the next one asks again
        }

        if (this.request === request) {
            this.askLater();
        }
    }

    typed() {
        return this.hasTypedTarget ? this.typedTarget.value : '';
    }
}
