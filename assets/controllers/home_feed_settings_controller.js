/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';

/**
 * Customize feed saves every switch on change (D-design 3): ✕, a swipe down, Back and Done never lose anything. One POST
 * per change to hub_feed_settings_change; a failed save puts the control back as it was.
 */
export default class extends Controller {
    static values = { url: String, token: String };

    async save(event) {
        const input = event.currentTarget;
        const setting = input.dataset.setting;
        const data = new FormData();
        data.append('_token', this.tokenValue);
        data.append('setting', setting);
        data.append('script', '1');

        if (setting === 'pieces') {
            const checked = [...this.element.querySelectorAll('input[data-setting="pieces"]:checked')];

            // No bucket at all would empty the feed: the last one stays on
            if (checked.length === 0) {
                input.checked = true;

                return;
            }

            checked.forEach((box) => data.append('value[]', box.value));
        } else if (input.type === 'checkbox') {
            data.append('value', input.checked ? 'on' : 'off');
        } else {
            data.append('value', input.value);
        }

        try {
            const response = await fetch(this.urlValue, { method: 'POST', body: data, credentials: 'same-origin' });

            if (!response.ok) {
                throw new Error(String(response.status));
            }
        } catch {
            if (input.type === 'checkbox') {
                input.checked = !input.checked;
            }
        }
    }
}
