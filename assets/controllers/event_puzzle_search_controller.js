import { Controller } from '@hotwired/stimulus';

/* stimulusFetch: 'lazy' */

/**
 * The search of the page that adds puzzles to an event's collection (templates/event_collection/add.html.twig): the list
 * below follows what is typed, and a scanned barcode is searched at once. It only submits the GET form into its Turbo
 * frame - without JavaScript the form's own button does the same.
 */
export default class extends Controller {
    static targets = ['form', 'input'];

    disconnect() {
        clearTimeout(this.timer);
    }

    typed() {
        clearTimeout(this.timer);
        this.timer = setTimeout(() => this.formTarget.requestSubmit(), 300);
    }

    scanned(event) {
        clearTimeout(this.timer);
        this.inputTarget.value = event.detail.code;
        this.formTarget.requestSubmit();
    }
}
