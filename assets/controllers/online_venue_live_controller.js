/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { FRESH_MS, FreshControls, HeldList, restoreState, ROW, stateOf, swallowFreshTap, VenueLive } from '../online_venue_live.js';

const POLL_MS = 20000;
const FETCH_TIMEOUT_MS = 10000;
const ANSWER_TIMEOUT_MS = 20000;
// How long "The list has just changed" stands over the page
const CHANGED_MS = 4000;
// The server's Date header has whole seconds: never a moment too early
const AFTER_THE_CHANGE_MS = 1000;
// What a hand in the list does - the list then stands still for a moment (HeldList)
const TOUCHES = ['pointerdown', 'keydown', 'input'];

/**
 * The hosts' attendance view follows its event (templates/online_venue/attendance.html.twig, docs/features/
 * online-competitions/venue.md §3): the list part (`?part=list`) is fetched on the venue's Mercure signal and every 20 s
 * behind it (and when a round somebody waits for begins or is over: data-venue-changes-at, nothing is pushed then), and
 * swapped in only when the server sent something else than last time - and then what the host is in the middle of stays (stateOf()). A host's answer is sent from here too: they stay at their place in the queue, and the
 * answered row says in its own place what was done ("Sophia Thomas is in", with Undo) at the height it had. Nothing moves under a
 * finger: the list is swapped once the host left it alone for 3 s (HeldList), and a tap on a button that appeared or moved
 * less than 700 ms ago does nothing (FreshControls) - it was the second half of a double tap. Answers to different people
 * never wait for each other. An answer that adds somebody to a pair that plays already is asked once more (askFirst()). Without this script the forms are plain ones.
 */
export default class extends Controller {
    static targets = ['list', 'said', 'changed'];

    static values = {
        url: String,
        topic: String,
        hub: String,
        failed: String,
        changed: String,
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

        // Opened during a countdown: the server's clock comes with an answer
        if (this.listTarget.querySelector('[data-venue-changes-at]')) {
            this.live.ask();
        }
    }

    disconnect() {
        document.removeEventListener('visibilitychange', this.onVisibility);
        TOUCHES.forEach((type) => this.listTarget.removeEventListener(type, this.onTouch, { capture: true }));
        this.listTarget.removeEventListener('click', this.onClick, true);
        this.held.drop();
        clearTimeout(this.changeTimer);
        clearTimeout(this.changedTimer);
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
            this.askAtTheChange(html, Date.parse(response.headers.get('Date') ?? ''));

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

    /** By the server's clock, whatever the host's computer says */
    askAtTheChange(html, serverNowMs) {
        clearTimeout(this.changeTimer);
        const inMs = Number(html.match(/data-venue-changes-at="(\d+)"/)?.[1] ?? NaN) - serverNowMs;

        // Further away the polling finds it; a moment that has passed is in the list already
        if (this.live && inMs >= 0 && inMs < 2 * POLL_MS) {
            this.changeTimer = setTimeout(() => this.live?.ask(), Math.max(0, inMs) + AFTER_THE_CHANGE_MS);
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
        // Never a tap that seems broken: the host reads that the list moved under it
        const ignored = swallowFreshTap(event, this.controls);

        if (ignored && this.hasSaidTarget) {
            this.saidTarget.textContent = this.changedValue;
        }

        if (this.hasChangedTarget && (ignored || event.target?.closest?.('button, summary, a[href]'))) {
            clearTimeout(this.changedTimer);
            this.changedTarget.hidden = !ignored;
            this.changedTimer = ignored ? setTimeout(() => { this.changedTarget.hidden = true; }, CHANGED_MS) : null;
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
        const submitter = event.submitter;
        const body = new FormData(form, submitter ?? undefined);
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

        if (said?.level === 'question' && this.askFirst(form, submitter, said)) {
            return;
        }

        this.answers += 1;
        this.held.drop();
        this.held.touch();
        this.say(row, said);

        // What the answer changed - also after a failure: it may have arrived
        await this.live?.ask();
    }

    /**
     * Somebody would join a pair that plays or has finished already: nothing changed yet. The page's question dialog
     * (organizer_confirm_controller.js) says what it means, and its yes sends the same answer again with what was read
     */
    askFirst(form, submitter, said) {
        const dialog = document.querySelector('dialog[data-organizer-confirm-target="dialog"]');

        if (typeof dialog?.showModal !== 'function' || !form.isConnected) {
            return false;
        }

        const source = submitter ?? form;
        const read = (said.together ?? []).map((key) => {
            const input = document.createElement('input');
            Object.assign(input, { type: 'hidden', name: 'together[]', value: key });

            return input;
        });
        form.append(...read);
        Object.assign(source.dataset, { mngConfirm: said.title, mngConfirmText: said.message, mngConfirmYes: said.yes });
        form.requestSubmit(submitter ?? undefined);

        // The second half of a double tap reads nothing
        const openedAt = performance.now();
        const ignoreFresh = (event) => {
            if (performance.now() - openedAt < FRESH_MS) {
                event.preventDefault();
                event.stopImmediatePropagation();
            }
        };
        dialog.addEventListener('click', ignoreFresh, true);
        // Yes has sent it by now; after a no the next tap asks the server again
        dialog.addEventListener('close', () => {
            dialog.removeEventListener('click', ignoreFresh, true);
            read.forEach((input) => input.remove());
            ['mngConfirm', 'mngConfirmText', 'mngConfirmYes'].forEach((key) => delete source.dataset[key]);
        }, { once: true });

        return true;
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
