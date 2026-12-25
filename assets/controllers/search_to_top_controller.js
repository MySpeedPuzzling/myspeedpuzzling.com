/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { bringSearchUp, holdPage } from '../search_to_top.js';

/**
 * On a phone a tap into a list's search (templates/filters/_search.html.twig, on its frame) brings it to the top of the page:
 * search_to_top.js. Only on an admin's page until it was tried on real phones (docs/features/feature_flags.md).
 */
export default class extends Controller {
    connect() {
        this.onTap = (event) => {
            if (event.target.matches('input') && bringSearchUp(event.target)) {
                event.preventDefault();
            }
        };
        this.onFocus = (event) => {
            if (event.target.matches('input')) {
                holdPage(event.target);
            }
        };
        this.element.addEventListener('mousedown', this.onTap);
        this.element.addEventListener('focusin', this.onFocus);
    }

    disconnect() {
        this.element.removeEventListener('mousedown', this.onTap);
        this.element.removeEventListener('focusin', this.onFocus);
    }
}
