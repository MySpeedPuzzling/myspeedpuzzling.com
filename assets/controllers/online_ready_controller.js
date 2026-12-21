/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { countsOf, participantView } from '../online/review_control.js';
import { paintPairsToConfirm } from '../online/pairs_to_confirm.js';
import { paintStayingPeople } from '../online/staying_people.js';

const POLL_MS = 10000;

/**
 * "146 of 150 ready" on the Round Stopwatch of a round with online timing (templates/manage_round_stopwatch.html.twig):
 * the control room's own count (online_live, review_control.js), asked for slowly and only before the start - while the
 * page is shown and the line's place is (round_stopwatch_controller.js hides `data-stopwatch-when="idle scheduled"` at GO).
 * The line always says something, so that "Start in 10 s" below it never moves: what is going on until there is a number,
 * that nobody knows when there is none (a refusal ends the asking), and nobody in the round with the way to the people.
 */
export default class extends Controller {
    static targets = ['count', 'missing', 'nobody'];

    // `count`: `ready` - who tapped "I'm ready" (or was made ready at the start); `present` - a round without that step
    // (ready-step.md), where "ready" means nothing: whose page is open now (the control room's "online")
    static values = { url: String, text: String, lost: String, count: { type: String, default: 'ready' } };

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
                this.show(null);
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
        const counts = countsOf((live?.participants ?? []).map((participant) => participantView(participant, { serverNowMs: live.serverNowMs })));
        const { entered, staying } = counts;
        const ready = this.countValue === 'present' ? counts.online : counts.ready;
        const nobody = live !== null && entered === 0;

        if (!this.nobodyTarget.hidden) {
            // Two lines on a phone: the first person entered must not pull the start button up
            this.element.style.minHeight = `${this.element.offsetHeight}px`;
        }

        this.nobodyTarget.hidden = !nobody;
        this.countTarget.hidden = nobody;
        this.countTarget.textContent = live === null ? this.lostValue : this.textValue.replace('%ready%', String(ready)).replace('%entered%', String(entered));
        // Who still looks at the result of an earlier round is not missing - a line of their own says so
        this.missingTarget.hidden = ready + staying >= entered;
        // These lines stand below the start buttons, outside this element
        paintPairsToConfirm(document, live);
        paintStayingPeople(document, live);
    }
}
