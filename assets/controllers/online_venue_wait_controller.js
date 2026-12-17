/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { VenueLive } from '../online_venue_live.js';

const POLL_MS = 5000;
const FETCH_TIMEOUT_MS = 8000;
// One question lost on the way is nothing to worry about
const FAILURES_TO_SAY = 2;

/**
 * The online venue's waiting page (templates/online_venue/waiting.html.twig, docs/features/online-competitions/venue.md
 * §3): asks "answered yet?" (online_venue_status - the browser's secret cookie names the check-in) on the check-in's
 * Mercure signal and every 5 s behind it; an answer reloads the page, which sends a yes to the personal link. Without a
 * connection the page says so and goes on asking - nobody has to reload it.
 */
export default class extends Controller {
    static targets = ['offline'];

    static values = {
        statusUrl: String,
        topic: String,
        hub: String,
    };

    connect() {
        this.failures = 0;
        this.onVisibility = () => {
            if (document.visibilityState === 'visible') {
                this.live?.onVisible();
            }
        };
        document.addEventListener('visibilitychange', this.onVisibility);
        this.onOffline = () => this.sayOffline(true);
        this.onOnline = () => this.live?.request(0);
        window.addEventListener('offline', this.onOffline);
        window.addEventListener('online', this.onOnline);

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
        window.removeEventListener('offline', this.onOffline);
        window.removeEventListener('online', this.onOnline);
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
                this.failed();

                return false;
            }

            const answer = await response.json();
            this.failures = 0;
            this.sayOffline(false);

            if (answer?.status === 'pending') {
                return false;
            }

            window.location.reload();

            return true;
        } catch (e) {
            this.failed();

            return false;
        } finally {
            clearTimeout(timer);
        }
    }

    failed() {
        this.failures += 1;

        if (this.failures >= FAILURES_TO_SAY) {
            this.sayOffline(true);
        }
    }

    sayOffline(isOffline) {
        if (this.hasOfflineTarget) {
            this.offlineTarget.hidden = !isOffline;
        }
    }
}
