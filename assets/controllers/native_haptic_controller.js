import { Controller } from '@hotwired/stimulus';
import { haptic } from '../haptics.js';

/* stimulusFetch: 'lazy' */
/**
 * A haptic tap when the element appears - the recap after saving a time (rendered only for a shell with the `haptic`
 * component, docs/features/mobile-apps/native-chrome.md WP17).
 */
export default class extends Controller {
    static values = { kind: { type: String, default: 'success' } };

    connect() {
        haptic(this.kindValue);
    }
}
