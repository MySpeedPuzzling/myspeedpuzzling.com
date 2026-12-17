/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { FreshControls, HeldList, restoreState, stateOf, VenueLive } from '../online_venue_live.js';

const POLL_MS = 20000;
const FETCH_TIMEOUT_MS = 10000;
const ANSWER_TIMEOUT_MS = 20000;
const ROW = '[data-venue-waiting], [data-venue-person]';
// What a hand in the list does - the list then stands still for a moment (HeldList)
const TOUCHES = ['pointerdown', 'keydown', 'input'];

/**
 * The hosts' attendance view follows its event (templates/online_venue/attendance.html.twig, docs/features/
 * online-competitions/venue.md §3): the list part (`?part=list`) is fetched on the venue's Mercure signal and every 20 s
 * behind it, and swapped in only when the server sent something else than last time - and then what the host is in the
 * middle of stays (stateOf()). A host's answer is sent from here too: they stay at their place in the queue, and the
 * answered row says in its own place what was done ("Sophia Thomas is in", with Undo) at the height it had. Nothing moves under a
 * finger: the list is swapped once the host left it alone for 3 s (HeldList), and a tap on a button that appeared or moved
 * less than 700 ms ago does nothing (FreshControls) - it was the second half of a double tap. Answers to different people
 * never wait for each other. Without this script the forms are plain ones.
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
        this.loaded = this.listTarget.innerHTML;
        // Rows whose answer is on its way; the answers so far; whether the list shows answered rows
        this.sending = new Set();
        this.answers = 0;
        this.answered = false;
        this.controls = new FreshControls({ root: this.listTarget });
        this.held = new HeldList({
            apply: (html) => this.show(html),
            // A question about one of the rows is open ("Take back?"): its form must stay in the page
            isBlocked: () => this.sending.size > 0 || document.querySelector('dialog[open]') !== null,
        });

        this.onTouch = () => this.held.touch();
        TOUCHES.forEach((type) => this.listTarget.addEventListener(type, this.onTouch, { capture: true, passive: true }));
        this.onClick = (event) => this.ignoreFresh(event);
        this.listTarget.addEventListener('click', this.onClick, true);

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
        TOUCHES.forEach((type) => this.listTarget.removeEventListener(type, this.onTouch, { capture: true }));
        this.listTarget.removeEventListener('click', this.onClick, true);
        this.held.drop();
        this.live?.stop();
        this.live = null;
    }

    async refresh() {
        const controller = typeof AbortController === 'undefined' ? null : new AbortController();
        const timer = setTimeout(() => controller?.abort(), FETCH_TIMEOUT_MS);
        const answers = this.answers;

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

            // Read while an answer got through: it may still list who was answered - the answer asks again
            if (answers === this.answers) {
                this.held.offer(html);
            }

            return false;
        } catch (e) {
            return false;
        } finally {
            clearTimeout(timer);
        }
    }

    show(html) {
        if (html === this.lastText && !this.answered) {
            return;
        }

        const first = this.lastText === null && !this.answered;
        this.lastText = html;

        if (first && sameMarkup(html, this.loaded)) {
            return;
        }

        this.answered = false;
        this.controls.around(() => {
            const state = stateOf(this.listTarget, document.activeElement);
            this.listTarget.innerHTML = html;

            if (!restoreState(this.listTarget, state, (by) => window.scrollBy({ top: by, behavior: 'instant' }))) {
                // The row that had the focus is answered: the keyboard goes on from the queue
                this.listTarget.querySelector('#venue-waiting')?.focus({ preventScroll: true });
            }
        });
    }

    /** Before any other listener: the question dialog (organizer_confirm_controller.js) must not open either */
    ignoreFresh(event) {
        const control = event.target instanceof Element ? event.target.closest('button, summary, a[href]') : null;

        // `detail` 0 = the keyboard or a script: nothing moved under a finger
        if (control !== null && event.detail !== 0 && this.controls.isFresh(control)) {
            event.preventDefault();
            event.stopImmediatePropagation();
        }
    }

    async answer(event) {
        const form = event.target;

        if (event.defaultPrevented || !(form instanceof HTMLFormElement) || typeof window.fetch !== 'function') {
            return;
        }

        event.preventDefault();
        const row = form.closest(ROW) ?? form;

        if (this.sending.has(row)) {
            return;
        }

        this.sending.add(row);
        const body = new FormData(form, event.submitter ?? undefined);
        const buttons = [...row.querySelectorAll('button')].filter((button) => !button.disabled);
        // Not `disabled`: that would take the focus from the button pressed, and the keyboard would lose its place
        buttons.forEach((button) => {
            button.setAttribute('aria-disabled', 'true');
            button.classList.add('disabled');
        });
        const controller = typeof AbortController === 'undefined' ? null : new AbortController();
        const timer = setTimeout(() => controller?.abort(), ANSWER_TIMEOUT_MS);
        let said = null;

        try {
            const response = await fetch(form.action, {
                method: 'POST',
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
                body,
                signal: controller?.signal,
            });
            said = response.ok && !response.redirected ? await response.json() : null;
        } catch (e) {
            said = null;
        } finally {
            clearTimeout(timer);
        }

        this.sending.delete(row);
        buttons.forEach((button) => {
            button.removeAttribute('aria-disabled');
            button.classList.remove('disabled');
        });

        this.answers += 1;
        this.held.drop();
        this.held.touch();
        this.say(row, said);

        // What the answer changed - also after a failure: it may have arrived
        await this.live?.ask();
    }

    /** What the answer did, in the row's own place: the row as it is now, or why nothing happened under its buttons */
    say(row, said) {
        const message = said?.message ?? this.failedValue;

        if (this.hasSaidTarget) {
            this.saidTarget.textContent = message;
        }

        this.controls.around(() => {
            if (!said?.card) {
                const refused = row.querySelector('[data-venue-refused]') ?? document.createElement('p');
                refused.className = 'online-venue-refused';
                refused.dataset.venueRefused = '';
                refused.textContent = message;
                row.append(refused);

                return;
            }

            const focused = row.contains(document.activeElement);
            // The rows below stay where they are
            row.style.minHeight = `${row.getBoundingClientRect().height}px`;
            row.innerHTML = said.card;
            this.answered = true;

            if (focused) {
                row.querySelector('[data-venue-answered]')?.focus({ preventScroll: true });
            }
        });
    }
}

/** The first answer against the page as it was loaded: both as the browser writes them */
function sameMarkup(html, loaded) {
    const template = document.createElement('template');
    template.innerHTML = html;

    return template.innerHTML.trim() === loaded.trim();
}
