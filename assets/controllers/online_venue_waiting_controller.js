/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { VenueLive, waitingCountOf } from '../online_venue_live.js';

const FETCH_TIMEOUT_MS = 10000;

/**
 * "1 person is waiting at check-in" on the control room and the event's Overview (templates/online_venue/_waiting_live.html.twig,
 * docs/features/online-competitions/venue.md §3): asked again on the Check-ins page's data-free signal, once the stream is
 * open (or open again) and when the page is shown after a signal it slept through. It never polls - the page it stands on is
 * open for hours. The words change in their place, nothing around them moves.
 */
export default class extends Controller {
    static targets = ['text'];

    static values = {
        url: String,
        topic: String,
        hub: String,
    };

    connect() {
        this.onVisibility = () => {
            if (document.visibilityState === 'visible') {
                this.live?.onVisible();
            }
        };
        document.addEventListener('visibilitychange', this.onVisibility);

        this.live = new VenueLive({
            hubUrl: this.hubValue,
            topic: this.topicValue,
            pollMs: null,
            ask: () => this.refresh(),
            isVisible: () => document.visibilityState !== 'hidden',
        });
        this.live.start();
    }

    disconnect() {
        document.removeEventListener('visibilitychange', this.onVisibility);
        this.live?.stop();
        this.live = null;
    }

    async refresh() {
        const controller = new AbortController();
        const timer = setTimeout(() => controller.abort(), FETCH_TIMEOUT_MS);

        try {
            const response = await fetch(this.urlValue, {
                headers: { Accept: 'text/html' },
                credentials: 'same-origin',
                cache: 'no-store',
                signal: controller.signal,
            });

            // No right to the event any more, or no venue: what stands there stays
            if (response.status === 403 || response.status === 404) {
                return true;
            }

            if (response.ok && response.redirected === false && this.hasTextTarget) {
                this.show((await response.text()).trim());
            }
        } catch (e) {
            // The next signal asks again
        } finally {
            clearTimeout(timer);
        }

        return false;
    }

    show(html) {
        const count = waitingCountOf(html);

        // The same number says nothing new to a screen reader. Never by the whole text: the browser writes an escaped
        // apostrophe back as a plain one, so a French line would always differ
        if (count !== null && count !== waitingCountOf(this.textTarget.innerHTML)) {
            this.textTarget.innerHTML = html;
        }
    }
}
