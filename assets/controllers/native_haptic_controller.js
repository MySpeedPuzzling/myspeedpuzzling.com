import { Controller } from '@hotwired/stimulus';
import { haptic } from '../haptics.js';

/* stimulusFetch: 'lazy' */
/**
 * A haptic tap when the element appears - the recap after saving a time (rendered only for a shell with the `haptic`
 * component, docs/features/mobile-apps/native-chrome.md WP17).
 */
export default class extends Controller {
    static values = { kind: { type: String, default: 'success' } };

    // Once per page address: not again on Back to it, a reload or a tab re-tap
    connect() {
        const key = 'msp-haptic:' + window.location.pathname;

        try {
            if (window.sessionStorage.getItem(key) !== null) {
                return;
            }
            window.sessionStorage.setItem(key, '1');
        } catch {
            // No storage: tap anyway
        }

        haptic(this.kindValue);
    }
}
