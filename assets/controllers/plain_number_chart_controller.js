import { Controller } from '@hotwired/stimulus';
import { plainNumber } from '../plain_number.js';

/**
 * The numbers of the ux-chartjs charts inside, on the axis and in the tooltip, written as everywhere (Value\PlainNumber):
 * Chart.js itself puts a comma between the thousands.
 *
 * Eager on purpose: it hands Chart.js its callbacks in `chartjs:pre-connect` (tests/StimulusControllerLoadingTest.php).
 */
export default class extends Controller {
    connect() {
        this._onPreConnect = this._onPreConnect.bind(this);
        this.element.addEventListener('chartjs:pre-connect', this._onPreConnect);
    }

    disconnect() {
        this.element.removeEventListener('chartjs:pre-connect', this._onPreConnect);
    }

    _onPreConnect({ detail: { config } }) {
        const { scales, plugins } = config.options;

        scales.y.ticks.callback = (value) => plainNumber(value);
        plugins.tooltip = { callbacks: { label: ({ dataset, parsed }) => `${dataset.label}: ${plainNumber(parsed.y)}` } };
    }
}
