import { Controller } from '@hotwired/stimulus';

/*
 * Notification settings (push/settings.html.twig): a switch saves as it is flipped, like the phones' own settings - no
 * Save button. Posts the whole form (its CSRF token included) with the header `X-Settings-Autosave: 1`; the server answers
 * `{"saved": true}` instead of a redirect with a flash (PushNotificationSettingsController).
 *
 * - **One request at a time on the whole page** (a module-level chain, not one per form): the sections share stored
 *   rows, so two saves never overlap. A change made while a save of the same form waits in the chain rides with it (the
 *   form is read when its turn comes).
 * - **Saved means the server said so**: a 2xx that was not redirected (a signed-out player is sent to /login, which
 *   answers 200) and whose body is `{"saved": true}`. Anything else - offline, 422, 500, a redirect - is a failure.
 * - **A failure puts the form back** to what was last stored (switches, selects, radios), so the page never shows a value
 *   that was not saved, and the status line keeps saying it could not save until the next save succeeds.
 */
let chain = Promise.resolve();

export function controlsOf(form) {
    return [...form.querySelectorAll('input[type="checkbox"], input[type="radio"], select')]
        .filter((control) => control.name !== '');
}

function stateOf(form) {
    return controlsOf(form).map((control) => (control.tagName === 'SELECT' ? control.value : control.checked));
}

export default class extends Controller {
    connect() {
        this.queued = false;
        this.reverting = false;
        this.stored = stateOf(this.element);
        this.onChange = () => {
            if (!this.reverting) {
                this.enqueue();
            }
        };
        this.onSubmit = (event) => {
            event.preventDefault();
            this.enqueue();
        };
        this.element.addEventListener('change', this.onChange);
        this.element.addEventListener('submit', this.onSubmit);
    }

    disconnect() {
        this.element.removeEventListener('change', this.onChange);
        this.element.removeEventListener('submit', this.onSubmit);
    }

    enqueue() {
        if (this.queued) {
            return chain;
        }

        this.queued = true;
        chain = chain.then(() => this.send());

        return chain;
    }

    async send() {
        this.queued = false;
        const sent = stateOf(this.element);
        let saved = false;

        try {
            const response = await fetch(this.element.action, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'X-Settings-Autosave': '1', Accept: 'application/json' },
                body: new FormData(this.element),
            });

            if (response.ok && !response.redirected) {
                const answer = await response.json();
                saved = answer !== null && answer.saved === true;
            }
        } catch (error) {
            saved = false;
        }

        if (saved) {
            this.stored = sent;
            // Nothing here waits to be saved any more (native_unsaved_work.js)
            this.element.dispatchEvent(new CustomEvent('msp:settled', { bubbles: true }));
        } else {
            this.restore();
        }

        this.announce(saved);
    }

    // Back to what the server last stored; a `change` per moved control keeps dependent parts (the digest's frequency)
    // in step, and is not saved again
    restore() {
        const controls = controlsOf(this.element);

        this.reverting = true;

        try {
            controls.forEach((control, index) => {
                const value = this.stored[index];

                if (value === undefined) {
                    return;
                }

                if (control.tagName === 'SELECT') {
                    if (control.value === value) {
                        return;
                    }

                    control.value = value;
                } else {
                    if (control.checked === value) {
                        return;
                    }

                    control.checked = value;
                }

                control.dispatchEvent(new Event('change', { bubbles: true }));
            });
        } finally {
            this.reverting = false;
        }
    }

    announce(saved) {
        const toast = document.querySelector('.ns-toast');

        if (toast === null) {
            return;
        }

        toast.querySelector('.ns-toast-saved').hidden = !saved;
        toast.querySelector('.ns-toast-failed').hidden = saved;
        toast.classList.add('is-shown');
        toast.classList.toggle('is-failed', !saved);
        clearTimeout(this.constructor.toastTimer);

        // "Saved" for a moment; "Could not save" stays until a save succeeds
        if (saved) {
            this.constructor.toastTimer = setTimeout(() => toast.classList.remove('is-shown'), 1600);
        }
    }
}
