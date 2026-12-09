import { Controller } from '@hotwired/stimulus';
import { hookRefresh } from './reactions_controller.js';

/**
 * A reactions row the viewer cannot toggle (their own result, or a guest's): it only takes part in the page's fresh
 * counts on "shown again", a restoration visit and bfcache (reactions_controller.js hookRefresh) - a page with only
 * such rows refreshes too.
 */
export default class extends Controller {
    static values = {
        countsUrl: String,
    };

    connect() {
        hookRefresh(this.countsUrlValue);
    }
}
