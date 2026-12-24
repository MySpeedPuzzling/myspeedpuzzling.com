import { Controller } from '@hotwired/stimulus';
import { fromKeyboard, welcomeRow } from '../new_rows.js';

/**
 * "Show 7 more" as the first line of a <details> (_show_rest.html.twig with `summary: true`): the browser opens it by
 * itself, also without this script, and the line goes away. Here the focus only moves on to the first new row.
 */
export default class extends Controller {
    static targets = ['rows'];

    open(event) {
        event.preventDefault();
        this.element.open = true;

        if (this.rowsTarget.firstElementChild) {
            welcomeRow(this.rowsTarget.firstElementChild, fromKeyboard(event));
        }
    }
}
