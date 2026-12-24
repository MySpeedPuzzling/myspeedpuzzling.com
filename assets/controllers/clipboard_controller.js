import { Controller } from '@hotwired/stimulus';

export default class extends Controller {
    static targets = ["input"];

    selectInputContent(event) {
        event.preventDefault(); // Prevent default behavior
        this.inputTarget.select(); // Select the content of the input
    }
}
