import { Controller } from '@hotwired/stimulus';
import { fromKeyboard, welcomeRow } from '../new_rows.js';

/**
 * "Show 7 more" as the first line of a <details> (_show_rest.html.twig with `summary: true`): the browser opens it by
 * itself, also without this script, and the line goes away. Here the focus only moves on to the first new row.
 *
 * Rows that cannot stand in a <details> (a table's): the element takes the class `is-expanded` and the list's own styles show
 * them. A class on an element that stays: a Live Component keeps it over its re-renders.
 */
export default class extends Controller {
    static targets = ['rows'];

    open(event) {
        event.preventDefault();

        if (this.element.tagName === 'DETAILS') {
            this.element.open = true;
        } else {
            this.element.classList.add('is-expanded');
        }

        if (this.rowsTarget.firstElementChild) {
            welcomeRow(this.rowsTarget.firstElementChild, fromKeyboard(event));
        }
    }
}
