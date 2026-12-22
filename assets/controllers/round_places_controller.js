/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';

/**
 * "Same number for every round" on the registration settings (templates/event_manage/_registration_rounds.html.twig):
 * writes one number into every round's field - an empty one takes the limits away. Nothing is saved until Save.
 */
export default class extends Controller {
    static targets = ['same', 'number', 'place'];

    connect() {
        if (this.hasSameTarget) {
            this.sameTarget.hidden = false;
        }
    }

    fill() {
        for (const place of this.placeTargets) {
            place.value = this.numberTarget.value;
        }

        // organizer-edit-form counts what is not saved by the form's events
        this.placeTargets[0]?.dispatchEvent(new Event('input', { bubbles: true }));
        this.placeTargets[0]?.dispatchEvent(new Event('change', { bubbles: true }));
    }
}
