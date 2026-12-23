/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';

/**
 * Clears a list's search (templates/filters/_search.html.twig): empties the field and tells the Live Component as typing
 * does. The × inside the field leaves the cursor there. A button elsewhere names the field by its id (`for`), under "nothing
 * found" for example - on a phone that one does not open the keyboard.
 */
export default class extends Controller {
    static targets = ['input'];
    static values = { for: String };

    clear() {
        const input = this.hasInputTarget ? this.inputTarget : document.getElementById(this.forValue);

        if (input === null) {
            return;
        }

        input.value = '';
        input.dispatchEvent(new Event('input', { bubbles: true }));

        if (this.hasInputTarget || window.matchMedia('(hover: hover)').matches) {
            input.focus();
        }
    }
}
