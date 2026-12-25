/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';

/**
 * Clears a list's search (templates/filters/_search.html.twig): empties the field and tells the Live Component as typing
 * does. The × inside the field leaves the cursor there. A button elsewhere names the field by its id (`for`), under "nothing
 * found" for example - on a phone that one does not open the keyboard. A field with `autofocus` that a Live Component adds to
 * the page takes the cursor: the browser does that only while a page loads.
 */
export default class extends Controller {
    static targets = ['input'];
    static values = { for: String };

    connect() {
        if (this.hasInputTarget && this.inputTarget.autofocus) {
            this.inputTarget.focus();
        }
    }

    clear() {
        const input = this.hasInputTarget ? this.inputTarget : document.getElementById(this.forValue);

        if (input === null) {
            return;
        }

        // Where the search is the page's address (a GET form): the list without it comes from the server. A Live field also
        // stands in such a form, for a page without JavaScript - the component hears the event below
        const searched = input.name !== '' && input.defaultValue !== '' && !input.hasAttribute('data-model');
        input.value = '';
        input.dispatchEvent(new Event('input', { bubbles: true }));

        if (searched) {
            input.form?.requestSubmit();
        }

        // A list that changes in place (a frame, a script) keeps the cursor; a new page takes it anyway
        if ((this.hasInputTarget && !searched) || window.matchMedia('(hover: hover)').matches) {
            input.focus();
        }
    }
}
