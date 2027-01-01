import { Controller } from '@hotwired/stimulus';
import { say } from '../floating_message.js';

/*
 * The settings pages (docs/features/settings.md): a switch saves as it is flipped, like the phones' own settings - no
 * Save button. Posts the whole form (its CSRF token included) with the header `X-Settings-Autosave: 1`; the server answers
 * `{"saved": true}` instead of a redirect with a flash (Services/SettingsAutosave.php).
 *
 * - **One request at a time on the whole page** (a module-level chain, not one per form): the sections share stored
 *   rows, so two saves never overlap. A change made while a save of the same form waits in the chain rides with it (the
 *   form is read when its turn comes).
 * - **Only what was flipped is meant**: `changed[]` names the controls, so a form that knows it (Settings → Features)
 *   leaves the others as they are stored - this page may be older than a change made on the phone.
 * - **Saved means the server said so**: a 2xx that was not redirected (a signed-out player is sent to /login, which
 *   answers 200) and whose body is `{"saved": true}`. Anything else - offline, 422, 500, a redirect - is a failure.
 * - **A failure puts the form back** to what was last stored (switches, selects, radios), so the page never shows a value
 *   that was not saved, and it keeps saying it could not save until the next save succeeds.
 * - **Said where the player looks**: "✓ Saved" next to the changed row's label for a moment, a failure under it. The words
 *   come from the page's invisible status line (settings/_saved_line.html.twig), which screen readers read out. Without a row
 *   "Saved" is the floating message, and a failure stands at the end of the form: that message leaves by itself.
 * - A row's help may depend on its switch: `data-ns-when="on|off"`.
 * - `reload` (value): show the page again once saved - the change takes the switch itself away.
 */
const SAVED_FOR_MS = 1800;
/** On the `change` events of a control put back: nobody changed it (settings_ask_controller.js) */
export const RESTORED = 'mspRestored';

let chain = Promise.resolve();

export function controlsOf(form) {
    return [...form.querySelectorAll('input[type="checkbox"], input[type="radio"], select')]
        .filter((control) => control.name !== '');
}

function stateOf(form) {
    return controlsOf(form).map((control) => (control.tagName === 'SELECT' ? control.value : control.checked));
}

function showHelpOf(control) {
    if (control?.type === 'checkbox') {
        control.closest('.ns-row')?.querySelectorAll('[data-ns-when]').forEach((help) => {
            help.hidden = (help.dataset.nsWhen === 'on') !== control.checked;
        });
    }
}

export default class extends Controller {
    static values = { reload: { type: Boolean, default: false } };

    connect() {
        this.queued = false;
        this.changed = new Set();
        this.reverting = false;
        this.stored = stateOf(this.element);
        this.onChange = (event) => {
            showHelpOf(event.target);

            if (!this.reverting) {
                this.changed.add(event.target);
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
        const body = new FormData(this.element);
        this.changed.forEach((control) => body.append('changed[]', control.name));
        const rows = this.changedRows();
        let saved = false;

        try {
            // Not `form.action`: a field named "action" takes the place of that property. No attribute: the page itself
            const response = await fetch(this.element.getAttribute('action') || window.location.href, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'X-Settings-Autosave': '1', Accept: 'application/json' },
                body,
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

            // Not when the player moved on meanwhile - another page would be loaded again
            if (this.reloadValue && this.element.isConnected) {
                window.Turbo.visit(window.location.href, { action: 'replace' });

                return;
            }
        } else {
            this.restore();
        }

        this.announce(saved, rows);
    }

    // The rows of the controls changed since the last request, each with what it says when it could not be saved
    changedRows() {
        const rows = new Map();

        this.changed.forEach((control) => {
            const row = control.closest?.('.ns-row');

            if (row) {
                rows.set(row, control.type === 'checkbox' && control.checked ? row.dataset.nsFailedOn : undefined);
            }
        });
        this.changed.clear();

        return rows;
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

                const event = new Event('change', { bubbles: true });
                event[RESTORED] = true;
                control.dispatchEvent(event);
            });
        } finally {
            this.reverting = false;
        }
    }

    announce(saved, rows) {
        const line = document.querySelector('.settings-said');

        if (line === null) {
            return;
        }

        const savedWords = line.querySelector('[data-said="saved"]');
        const failedWords = line.querySelector('[data-said="failed"]');
        const floats = saved && rows.size === 0;

        // A new answer replaces what was said before
        document.querySelectorAll('.ns-row-saved, .ns-row-failed').forEach((note) => note.remove());
        rows.forEach((failedOn, row) => this.noteIn(row, saved, saved ? savedWords : failedWords, failedOn));

        // The floating message is read out by itself
        savedWords.hidden = !saved || floats;
        failedWords.hidden = saved;
        clearTimeout(this.constructor.savedTimer);

        if (floats) {
            say(savedWords.textContent.trim());
        } else if (saved) {
            // For a moment; "Could not save" stays until a save succeeds
            this.constructor.savedTimer = setTimeout(() => {
                savedWords.hidden = true;
                document.querySelectorAll('.ns-row-saved').forEach((note) => note.remove());
            }, SAVED_FOR_MS);
        } else if (rows.size === 0) {
            const note = this.note(false, failedWords);
            note.classList.add('ns-row');
            this.element.append(note);
        }
    }

    // Read out by the status line - here only for the eyes
    note(saved, words, failedOn) {
        const note = document.createElement('span');
        note.className = saved ? 'ns-row-saved' : 'ns-row-failed';
        note.setAttribute('aria-hidden', 'true');
        note.append(...[...words.childNodes].map((node) => node.cloneNode(true)));

        if (!saved && failedOn) {
            note.lastChild.textContent = failedOn;
        }

        return note;
    }

    noteIn(row, saved, words, failedOn) {
        const note = this.note(saved, words, failedOn);
        const label = row.querySelector('.ns-row-label');
        const head = row.querySelector('.ns-row-head');
        const height = row.offsetHeight;

        if (saved && head !== null) {
            // After the ⓘ, so nothing moves under the finger
            head.append(note);
        } else if (saved && label !== null) {
            label.append(note);
        } else {
            (row.querySelector('.ns-row-main') ?? row).append(note);
        }

        // No room behind the name: only the tick, in the place that is kept free before every switch, else the rows below move
        // down and up again under the next tap. The word is still read out from the status line
        if (saved && row.offsetHeight > height) {
            note.lastChild.remove();
            note.classList.add('is-tick');
            row.querySelector('.ns-switch')?.append(note);
        }
    }
}
