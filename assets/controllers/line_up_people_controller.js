import { Controller } from '@hotwired/stimulus';

/**
 * "Choose people…" (templates/insights/line_up/_chooser_people.html.twig): the button turns on with at least one person
 * ticked; past the most a line-up may have, the rest of the boxes turn off.
 */
export default class extends Controller {
    static targets = ['check', 'submit'];
    static values = { max: Number };

    changed() {
        const ticked = this.checkTargets.filter((check) => check.checked).length;
        this.submitTarget.disabled = ticked === 0;
        this.checkTargets.forEach((check) => {
            check.disabled = !check.checked && ticked >= this.maxValue;
        });
    }
}
