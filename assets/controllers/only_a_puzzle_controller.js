import { Controller } from '@hotwired/stimulus';

/*
 * "Who can see it?" of "Only a puzzle" (docs/features/data-import/unlisted-puzzles.md "Added by hand"): each answer has its own
 * form with its own fields, only the chosen one is shown. What was typed so far goes along to the other one.
 *
 * A chosen photo does not: it was picked for the player alone, and the other form shows it to everybody.
 */
export default class extends Controller {
    static targets = ['form'];

    choose(event) {
        const shown = this.formTargets.find((form) => !form.hidden);
        const chosen = this.formTargets.find((form) => form.dataset.who === event.target.value);

        if (!chosen || chosen === shown) {
            return;
        }

        shown?.querySelectorAll('[data-carry]').forEach((field) => {
            const other = chosen.querySelector(`[data-carry="${field.dataset.carry}"]`);

            if (other && field.value !== '') {
                other.value = field.value;
            }
        });

        this.formTargets.forEach((form) => {
            form.hidden = form !== chosen;
        });
    }
}
