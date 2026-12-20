/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';

/**
 * The online timing settings of a round (templates/online_rounds/_settings_form.html.twig, docs/features/
 * online-competitions/join-link.md §3.1, D4), beside organizer-edit-form on the same form:
 * - choosing how people take part shows or hides the camera's own lines (finish detection, live video - the simple timer has
 *   none, the server forces them off anyway) and suggests the matching confirmation - automatic without the camera, the
 *   organiser's review with it. Only a suggestion: another one may be picked before saving, and going back to the saved
 *   way (Cancel, Undo, or by hand) takes it back
 * - the closed lines say what is chosen now, also when another line changed it
 * - a field the browser refuses (a wrong number) opens the closed part it stands in: the message is shown only beside a
 *   field that is seen, the button would do nothing without a word
 * Nothing is saved here - the form posts as before.
 */
export default class extends Controller {
    static targets = ['cameraMode', 'cameraOnly', 'confirmation', 'words', 'videoWords'];

    connect() {
        this.before = null;
        // `invalid` does not bubble
        this.openAround = ({ target }) => {
            for (let part = target.closest('details'); part !== null; part = part.parentElement.closest('details')) {
                part.open = true;
            }

            // At once: the page scrolls smoothly, and the browser closes its message while it scrolls
            if (target === [...this.element.elements].find(field => field.willValidate && !field.validity.valid)) {
                target.scrollIntoView({ block: 'center', behavior: 'instant' });
            }
        };
        this.element.addEventListener('invalid', this.openAround, true);
    }

    disconnect() {
        this.element.removeEventListener('invalid', this.openAround, true);
    }

    cameraModeChanged() {
        const chosen = this.cameraModeTargets.find(radio => radio.checked);

        if (chosen === undefined || !this.hasConfirmationTarget) {
            return;
        }

        const now = this.confirmationTarget.querySelector('input:checked');
        const suggested = this.confirmationTarget.querySelector(`input[value="${chosen.value === 'none' ? 'automatic' : 'review'}"]`);

        if (chosen.defaultChecked) {
            // Back to what is saved: what was only suggested goes back with it
            if (this.before !== null && now === this.before.suggested) {
                this.before.chosen.checked = true;
            }

            this.before = null;
        } else if (suggested !== null && !suggested.disabled && now !== suggested) {
            this.before = { chosen: now, suggested };
            suggested.checked = true;
        }
    }

    // Cancel and Undo put fields back without a `change`
    restored() {
        this.cameraModeChanged();
        this.draw();
        // The save bar counts what is left changed
        this.element.dispatchEvent(new Event('input'));
    }

    draw() {
        const camera = this.cameraModeTargets.find(radio => radio.checked);

        for (const element of this.cameraOnlyTargets) {
            element.hidden = camera?.value === 'none';
        }

        for (const words of this.wordsTargets) {
            const chosen = [...this.element.querySelectorAll('input[type="radio"]:checked')].find(radio => radio.name === words.dataset.wordsOf);

            if (chosen) {
                words.textContent = chosen.dataset.words;
            }
        }

        for (const words of this.videoWordsTargets) {
            const [video, each] = words.closest('li').querySelectorAll('input[type="checkbox"]');
            words.textContent = video.checked ? (each.checked ? words.dataset.each : words.dataset.on) : words.dataset.off;
        }
    }
}
