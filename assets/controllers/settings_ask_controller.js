import { Controller } from '@hotwired/stimulus';
import { Modal } from 'bootstrap';
import { disposeBootstrapInstance } from '../left_page_release.js';
import { RESTORED } from './settings_autosave_controller.js';

/*
 * A switch that asks before it is turned (Settings → Privacy, docs/features/settings.md): making the profile private
 * changes a lot at once, making it public without a membership cannot be taken back. The switch goes back to where it was
 * and the question opens (settings/_ask.html.twig); "yes" turns it and lets it save (settings_autosave_controller.js),
 * anything else - Cancel, Escape, the Android Back - leaves it as it is.
 *
 * Sits around the switch's form and listens in the capture phase, so the form never sees a change nobody confirmed.
 */
export default class extends Controller {
    static targets = ['dialog'];
    // Which way asks: 'on' or 'off'
    static values = { when: { type: String, default: 'on' } };

    connect() {
        this.sure = false;
        this.control = null;
        this.onChange = (event) => this.ask(event);
        this.element.addEventListener('change', this.onChange, true);
    }

    disconnect() {
        this.element.removeEventListener('change', this.onChange, true);

        if (this.hasDialogTarget) {
            disposeBootstrapInstance(Modal.getInstance(this.dialogTarget));
        }
    }

    ask(event) {
        const control = event.target;

        if (this.sure || event[RESTORED] === true || control.type !== 'checkbox' || control.checked !== (this.whenValue === 'on')) {
            return;
        }

        event.stopPropagation();
        control.checked = !control.checked;
        this.control = control;
        Modal.getOrCreateInstance(this.dialogTarget).show();
    }

    no() {
        Modal.getInstance(this.dialogTarget)?.hide();
    }

    yes() {
        this.no();

        if (this.control === null) {
            return;
        }

        this.control.checked = this.whenValue === 'on';
        this.sure = true;
        this.control.dispatchEvent(new Event('change', { bubbles: true }));
        this.sure = false;
        this.control = null;
    }
}
