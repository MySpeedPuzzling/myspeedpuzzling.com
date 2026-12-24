/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { openFoldedPartsOfInvalidFields } from '../invalid_field_opener.js';

/**
 * The online timing settings of a round (templates/online_rounds/_settings_form.html.twig, docs/features/
 * online-competitions/join-link.md §3.1, D4), beside organizer-edit-form on the same form:
 * - choosing how people take part shows or hides the camera's own lines (finish detection, live video - the simple timer has
 *   none, the server forces them off anyway) and suggests the matching confirmation - automatic without the camera, the
 *   organiser's review with it. Only a suggestion: another one may be picked before saving, and going back to the saved
 *   way (Cancel, Undo, or by hand) takes it back
 * - the closed lines say what is chosen now, also when another line changed it
 * - "Allow late times" shows its days only while on (venue-parts.md §5 "As built: late times")
 * - a field the browser refuses (a wrong number) opens the closed part it stands in (invalid_field_opener.js)
 * Nothing is saved here - the form posts as before.
 */
export default class extends Controller {
    static targets = ['cameraMode', 'cameraOnly', 'confirmation', 'words', 'videoWords', 'lateTimes', 'lateTimesDays', 'extraTime', 'extraTimeMinutes'];

    connect() {
        this.before = null;
        this.stopOpening = openFoldedPartsOfInvalidFields(this.element);
    }

    disconnect() {
        this.stopOpening();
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

        // "Allow late times": the days only while Yes. Hidden, never disabled - the field is posted either way, so a
        // number the browser would refuse goes back to the last good one rather than block the save out of sight
        if (this.hasLateTimesTarget) {
            for (const row of this.lateTimesDaysTargets) {
                const days = row.querySelector('input');

                // validity, not checkValidity(): that one fires `invalid`, and the opener would scroll to the field
                if (!this.lateTimesTarget.checked && days !== null && !days.validity.valid) {
                    days.value = days.defaultValue;
                }

                row.hidden = !this.lateTimesTarget.checked;
            }
        }

        // "Extra time after the limit" (extra-time.md): its minutes only while on - the same rule as the late times' days
        if (this.hasExtraTimeTarget) {
            for (const row of this.extraTimeMinutesTargets) {
                const minutes = row.querySelector('input');

                if (!this.extraTimeTarget.checked && minutes !== null && !minutes.validity.valid) {
                    minutes.value = minutes.defaultValue;
                }

                row.hidden = !this.extraTimeTarget.checked;
            }
        }

        for (const words of this.videoWordsTargets) {
            const [video, each] = words.closest('li').querySelectorAll('input[type="checkbox"]');
            words.textContent = video.checked ? (each.checked ? words.dataset.each : words.dataset.on) : words.dataset.off;
        }
    }
}
