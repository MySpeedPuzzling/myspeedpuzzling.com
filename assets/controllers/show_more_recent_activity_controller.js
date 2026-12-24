import { Controller } from '@hotwired/stimulus';
import { fromKeyboard, welcomeRow } from '../new_rows.js';

export default class extends Controller {
    static targets = ['list', 'button'];

    revealRows(event) {
        if (this.hasListTarget) {
            // A class on an element that stays, not removed nodes: Live Component lays a class changed by JavaScript back
            // over every re-render, so an automatic refresh keeps the rows shown and the button hidden
            this.listTarget.classList.add('is-expanded');

            const first = this.listTarget.querySelector('tr.ra-extra');

            if (first !== null) {
                welcomeRow(first, fromKeyboard(event));
            }

            return;
        }

        // Static lists (Hub most active / most solved): rows rendered hidden with d-none, the button goes away. The class on
        // the element says it too (live_refresh.scss shows the rows and hides the button), so a re-render that brings the
        // d-none and the button back keeps the list open - also on a copy of the page restored by the apps' page cache
        this.element.classList.add('is-expanded');
        this.element.querySelectorAll('tr.d-none').forEach(row => row.classList.remove('d-none'));

        if (this.hasButtonTarget) {
            this.buttonTarget.remove();
        }
    }
}
