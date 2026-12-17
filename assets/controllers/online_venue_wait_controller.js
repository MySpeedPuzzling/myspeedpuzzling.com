/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { VenueLive } from '../online_venue_live.js';

const POLL_MS = 5000;
const FETCH_TIMEOUT_MS = 8000;

/**
 * The online venue's waiting page (templates/online_venue/waiting.html.twig, docs/features/online-competitions/venue.md
 * §3): asks "answered yet?" (online_venue_status - the browser's secret cookie names the check-in) on the check-in's
 * Mercure signal and every 5 s behind it; an answer reloads the page, which sends a yes to the personal link.
 */
export default class extends Controller {
    static values = {
        statusUrl: String,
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
            pollMs: POLL_MS,
            ask: () => this.ask(),
            isVisible: () => document.visibilityState !== 'hidden',
        });
        this.live.start();
    }

    disconnect() {
        document.removeEventListener('visibilitychange', this.onVisibility);
        this.live?.stop();
        this.live = null;
    }

    async ask() {
        const controller = typeof AbortController === 'undefined' ? null : new AbortController();
        const timer = setTimeout(() => controller?.abort(), FETCH_TIMEOUT_MS);

        try {
            const response = await fetch(this.statusUrlValue, {
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
                cache: 'no-store',
                signal: controller?.signal,
            });

            if (!response.ok) {
                return false;
            }

            const answer = await response.json();

            if (answer?.status === 'pending') {
                return false;
            }

            window.location.reload();

            return true;
        } catch (e) {
            return false;
        } finally {
            clearTimeout(timer);
        }
    }
}
