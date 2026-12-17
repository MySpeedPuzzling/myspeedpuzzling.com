/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { restoreTicks, ticksOf, VenueLive } from '../online_venue_live.js';

const POLL_MS = 20000;
const FETCH_TIMEOUT_MS = 10000;

/**
 * The hosts' attendance view follows its event (templates/online_venue/attendance.html.twig, docs/features/
 * online-competitions/venue.md §3): the list part (`?part=list`) is fetched on the venue's Mercure signal and every 20 s
 * behind it, and swapped in only when it differs - a host in the middle of reading keeps their scroll, and
 * the rounds they ticked for a substitute stay ticked.
 */
export default class extends Controller {
    static targets = ['list'];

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
            pollMs: POLL_MS,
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
        const controller = typeof AbortController === 'undefined' ? null : new AbortController();
        const timer = setTimeout(() => controller?.abort(), FETCH_TIMEOUT_MS);

        try {
            const response = await fetch(this.urlValue, {
                headers: { Accept: 'text/html' },
                credentials: 'same-origin',
                cache: 'no-store',
                signal: controller?.signal,
            });

            if (response.status === 403 || response.status === 404) {
                return true;
            }

            if (!response.ok || !this.hasListTarget) {
                return false;
            }

            const html = (await response.text()).trim();

            if (html !== this.listTarget.innerHTML.trim()) {
                const ticks = ticksOf(this.listTarget);
                this.listTarget.innerHTML = html;
                restoreTicks(this.listTarget, ticks);
            }

            return false;
        } catch (e) {
            return false;
        } finally {
            clearTimeout(timer);
        }
    }
}
