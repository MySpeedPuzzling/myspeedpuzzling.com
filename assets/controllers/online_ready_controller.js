/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { countsOf, participantView } from '../online/review_control.js';

const POLL_MS = 10000;

/**
 * "146 of 150 ready" on the Round Stopwatch of a round with online timing (templates/manage_round_stopwatch.html.twig):
 * the control room's own count (online_live, review_control.js), asked for slowly and only before the start - while the
 * page is shown and the line's place is (round_stopwatch_controller.js hides `data-stopwatch-when="idle scheduled"` at GO).
 * The line stays away until there is a number, and goes again when there is none (a refusal ends the asking).
 */
export default class extends Controller {
    static targets = ['count', 'missing'];

    static values = { url: String, text: String };

    connect() {
        this.ask = () => this.refresh();
        document.addEventListener('visibilitychange', this.ask);
        this.timer = setInterval(this.ask, POLL_MS);
        this.refresh();
    }

    disconnect() {
        this.stop();
    }

    stop() {
        clearInterval(this.timer);
        document.removeEventListener('visibilitychange', this.ask);
        this.request?.abort();
        this.request = null;
    }

    async refresh() {
        if (document.visibilityState !== 'visible' || this.request || this.element.parentElement?.closest('[hidden]')) {
            return;
        }

        const request = new AbortController();
        this.request = request;

        try {
            const response = await fetch(this.urlValue, { cache: 'no-store', headers: { Accept: 'application/json' }, signal: request.signal });

            if (response.status === 401 || response.status === 403 || response.status === 404) {
                this.element.hidden = true;
                this.stop();

                return;
            }

            const live = response.ok ? await response.json() : null;

            if (this.request === request) {
                this.show(live);
            }
        } catch {
            // No connection: no number rather than an old one - the next time asks again
            if (this.request === request) {
                this.show(null);
            }
        } finally {
            if (this.request === request) {
                this.request = null;
            }
        }
    }

    show(live) {
        const { entered, ready } = countsOf((live?.participants ?? []).map((participant) => participantView(participant, { serverNowMs: live.serverNowMs })));

        this.element.hidden = entered === 0;
        this.countTarget.textContent = this.textValue.replace('%ready%', String(ready)).replace('%entered%', String(entered));
        this.missingTarget.hidden = ready >= entered;
    }
}
