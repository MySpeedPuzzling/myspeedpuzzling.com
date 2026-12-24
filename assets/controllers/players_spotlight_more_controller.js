import { Controller } from '@hotwired/stimulus';
import { fromKeyboard, welcomeRow } from '../new_rows.js';

/**
 * "Show more" under a list of the Players page spotlight (docs/features/players-page/README.md): the other rows are
 * already in the page, so it only reveals them - no request. The button goes away, so the focus moves to the first
 * revealed person.
 */
export default class extends Controller {
    static targets = ['extra'];

    reveal(event) {
        this.element.classList.add('is-expanded');

        if (this.hasExtraTarget) {
            welcomeRow(this.extraTarget, fromKeyboard(event));
        }
    }
}
