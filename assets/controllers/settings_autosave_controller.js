import { Controller } from '@hotwired/stimulus';

/*
 * Notification settings (push/settings.html.twig): a switch saves as it is flipped, like the phones' own settings - no
 * Save button. Posts the whole form (its CSRF token included) with the header `X-Settings-Autosave: 1`; the server answers
 * JSON instead of a redirect with a flash (PushNotificationSettingsController). One request at a time per form: a change
 * made while one is on its way is sent right after it, with the form as it is then.
 *
 * The page's status line (`.ns-toast`) says "Saved" for a moment, or that it could not save (the switch keeps its new
 * position - the next change sends the whole form again).
 */
export default class extends Controller {
    connect() {
        this.inFlight = false;
        this.pending = false;
        this.save = this.save.bind(this);
        this.element.addEventListener('change', this.save);
        this.element.addEventListener('submit', this.onSubmit = (event) => {
            event.preventDefault();
            this.save();
        });
    }

    disconnect() {
        this.element.removeEventListener('change', this.save);
        this.element.removeEventListener('submit', this.onSubmit);
    }

    async save() {
        if (this.inFlight) {
            this.pending = true;

            return;
        }

        this.inFlight = true;
        let saved = false;

        try {
            const response = await fetch(this.element.action, {
                method: 'POST',
                credentials: 'same-origin',
                headers: { 'X-Settings-Autosave': '1', Accept: 'application/json' },
                body: new FormData(this.element),
            });
            saved = response.ok;
        } catch (error) {
            saved = false;
        }

        this.inFlight = false;

        if (this.pending) {
            this.pending = false;
            this.save();

            return;
        }

        this.announce(saved);
    }

    announce(saved) {
        const toast = document.querySelector('.ns-toast');

        if (toast === null) {
            return;
        }

        toast.querySelector('.ns-toast-saved').hidden = !saved;
        toast.querySelector('.ns-toast-failed').hidden = saved;
        toast.classList.add('is-shown');
        clearTimeout(this.constructor.toastTimer);
        this.constructor.toastTimer = setTimeout(() => toast.classList.remove('is-shown'), saved ? 1600 : 4000);
    }
}
