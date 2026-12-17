/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { restoreState, stateOf, VenueLive } from '../online_venue_live.js';

const POLL_MS = 20000;
const FETCH_TIMEOUT_MS = 10000;
const ANSWER_TIMEOUT_MS = 20000;
const SAID_MS = 10000;

/**
 * The hosts' attendance view follows its event (templates/online_venue/attendance.html.twig, docs/features/
 * online-competitions/venue.md §3): the list part (`?part=list`) is fetched on the venue's Mercure signal and every 20 s
 * behind it, and swapped in only when the server sent something else than last time - and then what the host is in the
 * middle of stays (stateOf()). A host's answer is sent from here too: they stay at their place in the queue, hear what it
 * did (the message stands at the bottom of the screen) and the list follows. Without this script the forms are plain ones.
 */
export default class extends Controller {
    static targets = ['list', 'said'];

    static values = {
        url: String,
        topic: String,
        hub: String,
        failed: String,
    };

    connect() {
        // As the server sent it - the browser writes the page's own HTML a little differently
        this.lastText = null;
        this.sending = false;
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
        clearTimeout(this.saidTimer);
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

            this.show(html);

            return false;
        } catch (e) {
            return false;
        } finally {
            clearTimeout(timer);
        }
    }

    show(html) {
        // A question about one of the rows is open ("Take back?"): its form must stay in the page
        if (html === this.lastText || document.querySelector('dialog[open]') !== null) {
            return;
        }

        const first = this.lastText === null;
        this.lastText = html;

        if (first && sameMarkup(html, this.listTarget)) {
            return;
        }

        const state = stateOf(this.listTarget, document.activeElement);
        this.listTarget.innerHTML = html;

        if (!restoreState(this.listTarget, state, (by) => window.scrollBy({ top: by, behavior: 'instant' }))) {
            // The row that had the focus is answered: the keyboard goes on from the queue
            this.listTarget.querySelector('#venue-waiting')?.focus({ preventScroll: true });
        }
    }

    async answer(event) {
        const form = event.target;

        if (event.defaultPrevented || !(form instanceof HTMLFormElement) || typeof window.fetch !== 'function') {
            return;
        }

        event.preventDefault();

        if (this.sending) {
            return;
        }

        this.sending = true;
        const body = new FormData(form, event.submitter ?? undefined);
        const buttons = [...(form.closest('[data-venue-waiting], [data-venue-person]') ?? form).querySelectorAll('button')].filter((button) => !button.disabled);
        // Not `disabled`: that would take the focus from the button pressed, and the keyboard would lose its place
        buttons.forEach((button) => {
            button.setAttribute('aria-disabled', 'true');
            button.classList.add('disabled');
        });
        const controller = typeof AbortController === 'undefined' ? null : new AbortController();
        const timer = setTimeout(() => controller?.abort(), ANSWER_TIMEOUT_MS);

        try {
            const response = await fetch(form.action, {
                method: 'POST',
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
                body,
                signal: controller?.signal,
            });
            const said = response.ok && !response.redirected ? await response.json() : null;

            this.say(said?.message ?? this.failedValue, said?.level ?? 'warning');
        } catch (e) {
            this.say(this.failedValue, 'warning');
        } finally {
            clearTimeout(timer);
            this.sending = false;
            buttons.forEach((button) => {
                button.removeAttribute('aria-disabled');
                button.classList.remove('disabled');
            });
        }

        // What the answer changed - also after a failure: it may have arrived
        await this.live?.ask();
    }

    say(message, level) {
        if (!this.hasSaidTarget) {
            return;
        }

        clearTimeout(this.saidTimer);
        this.saidTarget.textContent = message;
        this.saidTarget.dataset.level = level;
        this.saidTarget.hidden = false;
        this.saidTimer = setTimeout(() => {
            this.saidTarget.hidden = true;
        }, SAID_MS);
    }
}

/** The first answer against the page as it was loaded: both as the browser writes them */
function sameMarkup(html, element) {
    const template = document.createElement('template');
    template.innerHTML = html;

    return template.innerHTML.trim() === element.innerHTML.trim();
}
