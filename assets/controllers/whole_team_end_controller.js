/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';

/**
 * A captain gives their pair or team back (templates/whole_team/_form.html.twig): the button says what the chosen answer does. Without
 * JavaScript it says "Continue".
 */
export default class extends Controller {
    static targets = ['button'];
    static values = { leave: String, cancel: String };

    connect() {
        this.update();
    }

    update() {
        const chosen = this.element.querySelector('input[type="radio"]:checked');

        if (chosen) {
            this.buttonTarget.textContent = chosen.value === 'all' ? this.cancelValue : this.leaveValue;
        }
    }
}
