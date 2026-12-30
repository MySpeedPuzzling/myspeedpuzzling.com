import { Controller } from '@hotwired/stimulus';
import { keepForBack, keptForBack } from '../kept_for_back.js';
import { fromKeyboard, welcomeRow } from '../new_rows.js';

/**
 * "Show 7 more" as the first line of a <details> (_show_rest.html.twig with `summary: true`): the browser opens it by
 * itself, also without this script, and the line goes away. Here the focus only moves on to the first new row.
 *
 * Rows that cannot stand in a <details> (a table's): the element takes the class `is-expanded` and the list's own styles show
 * them. A class on an element that stays: a Live Component keeps it over its re-renders. Waiting rows that stand between
 * the shown ones have no box of their own: each of them is a `row`.
 *
 * `keep` = a name for these rows: Back shows them opened when they were (a <details> whose rows are links).
 */
export default class extends Controller {
    static targets = ['rows', 'row'];
    static values = { keep: String };

    connect() {
        if (this.hasKeepValue && keptForBack(`rest:${this.keepValue}`) === true) {
            this.element.open = true;
        }
    }

    open(event) {
        event.preventDefault();

        // Of rows that show on a computer and wait on a phone the first one that waits now
        const waits = this.rowTargets.find((row) => row.getClientRects().length === 0);

        if (this.element.tagName === 'DETAILS') {
            this.element.open = true;

            if (this.hasKeepValue) {
                keepForBack(`rest:${this.keepValue}`, true);
            }
        } else {
            this.element.classList.add('is-expanded');
        }

        const first = waits ?? (this.hasRowTarget ? this.rowTarget : this.rowsTarget.firstElementChild);

        if (first) {
            welcomeRow(first, fromKeyboard(event));
        }
    }
}
