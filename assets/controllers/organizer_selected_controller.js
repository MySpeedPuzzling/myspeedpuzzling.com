/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';

/**
 * A list whose rows are ticked for one button at its end (`.mng-bulk`, templates/league_roster/preview.html.twig): how many
 * are ticked (target `count`), beside that button, which stays in sight while there are any.
 */
export default class extends Controller {
    static targets = ['count'];

    connect() {
        this.count();
    }

    count() {
        const ticked = this.element.querySelectorAll('.mng-row-tick > :checked').length;

        this.countTarget.textContent = ticked > 0 ? ticked : '';
    }
}
