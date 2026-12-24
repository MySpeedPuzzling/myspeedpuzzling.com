/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';

/**
 * A second way to a button that stands elsewhere on the page, named by its selector: "Scan the barcode" under a search
 * without a result (templates/components/PuzzleSearch.html.twig) starts the scanner of the search field.
 */
export default class extends Controller {
    static values = { for: String };

    press() {
        const button = document.querySelector(this.forValue);

        if (button === null) {
            return;
        }

        button.scrollIntoView({ block: 'center' });
        button.click();
    }
}
