/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { formControlKeyOf, FreshControls, HeldList, restoreState, stateOf, swallowFreshTap, VenueLive } from '../online_venue_live.js';
import { uuidv7 } from '../uuid_v7.js';

const POLL_MS = 20000;
const FETCH_TIMEOUT_MS = 10000;
const ANSWER_TIMEOUT_MS = 20000;
// What a hand in the list does - the list then stands still for a moment (HeldList)
const TOUCHES = ['pointerdown', 'keydown', 'input'];

/**
 * A round's messages for its hosts (templates/online_rounds/_messages.html.twig, docs/features/online-competitions/
 * venue-parts.md §2): the list part (online_round_messages) is fetched on the hosts' data-free Mercure signal and every
 * 20 s behind it, and swapped in only when it changed - never under a finger (HeldList, FreshControls, as the venue's
 * attendance list). "Handled" and the message to everybody are sent from here (`Accept: application/json` → `{level,
 * message}`): the host stays on the control room with its video. "Use this time" is a plain form into a tab of its own.
 * A quick text only fills the box - the host sends. Without this script every form is a plain one.
 */
export default class extends Controller {
    static targets = ['list', 'said', 'text', 'messageId'];

    static values = {
        url: String,
        topic: String,
        hub: String,
        failed: String,
    };

    connect() {
        this.lastText = null;
        this.sending = new Set();
        this.newMessageId();
        // Rows without `data-venue-*` marks: the same button is the same form (act + person)
        this.controls = new FreshControls({ root: this.listTarget, keyOf: formControlKeyOf });
        this.held = new HeldList({
            apply: (html) => this.show(html),
            isBlocked: () => this.sending.size > 0,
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

    // A double submit of the same text is one message (the server keeps the id)
    newMessageId() {
        if (this.hasMessageIdTarget) {
            this.messageIdTarget.value = uuidv7();
        }
    }

    preset(event) {
        const text = event.currentTarget?.dataset?.text ?? '';

        if (this.hasTextTarget && text !== '') {
            this.textTarget.value = text;
            this.textTarget.focus();
        }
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

            if (!response.ok) {
                return false;
            }

            this.held.offer((await response.text()).trim());

            return false;
        } catch (e) {
            return false;
        } finally {
            clearTimeout(timer);
        }
    }

    show(html) {
        if (html === this.lastText) {
            return;
        }

        const first = this.lastText === null;
        this.lastText = html;

        if (first && sameMarkup(html, this.listTarget.innerHTML)) {
            return;
        }

        this.controls.around(() => {
            const state = stateOf(this.listTarget, document.activeElement);
            this.listTarget.innerHTML = html;
            restoreState(this.listTarget, state, (by) => window.scrollBy({ top: by, behavior: 'instant' }));
        });
    }

    // A button that appeared or moved a moment ago takes no tap - and the old answer above the list goes, so nothing
    // stale says the tap did something
    ignoreFresh(event) {
        if (swallowFreshTap(event, this.controls) && this.hasSaidTarget) {
            this.saidTarget.textContent = '';
        }
    }

    async answer(event) {
        const form = event.target;

        // "Use this time" goes into a tab of its own as a plain form
        if (event.defaultPrevented || !(form instanceof HTMLFormElement) || typeof window.fetch !== 'function'
            || !(form.hasAttribute('data-online-messages-answer') || form.hasAttribute('data-online-messages-send'))) {
            return;
        }

        event.preventDefault();

        if (this.sending.has(form)) {
            return;
        }

        this.sending.add(form);
        const body = new FormData(form, event.submitter ?? undefined);
        const buttons = [...form.querySelectorAll('button')].filter((button) => !button.disabled);
        buttons.forEach((button) => {
            button.setAttribute('aria-disabled', 'true');
            button.classList.add('disabled');
        });
        const controller = typeof AbortController === 'undefined' ? null : new AbortController();
        const timer = setTimeout(() => controller?.abort(), ANSWER_TIMEOUT_MS);
        let said = null;

        try {
            // The attribute, never `form.action`: a field named `action` would stand in for it
            const response = await fetch(form.getAttribute('action') ?? '', {
                method: 'POST',
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
                body,
                signal: controller?.signal,
            });
            said = response.redirected ? null : await response.json();
        } catch (e) {
            said = null;
        } finally {
            clearTimeout(timer);
        }

        this.sending.delete(form);
        buttons.forEach((button) => {
            button.removeAttribute('aria-disabled');
            button.classList.remove('disabled');
        });

        if (this.hasSaidTarget) {
            this.saidTarget.textContent = said?.message ?? this.failedValue;
            this.saidTarget.className = `small mt-2 mb-0 ${said?.level === 'success' ? 'text-success' : 'text-danger'}`;
        }

        if (said?.level === 'success' && form.hasAttribute('data-online-messages-send')) {
            if (this.hasTextTarget) {
                this.textTarget.value = '';
            }

            this.newMessageId();
        }

        this.held.drop();
        await this.live?.ask();
    }
}

/** The first answer against the page as it was loaded: both as the browser writes them */
function sameMarkup(html, loaded) {
    const template = document.createElement('template');
    template.innerHTML = html;

    return template.innerHTML.trim() === loaded.trim();
}
