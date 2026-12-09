import { Controller } from '@hotwired/stimulus';
import { visit } from '@hotwired/turbo';

/**
 * Referral link clicks chart on /referral-program (docs/features/referral-program.md, "Link clicks"): a bar of the
 * per-day chart opens that day by the hour. The server sends one URL per bar (`urls`, empty for the hourly chart).
 *
 * Eager on purpose: it hands Chart.js its onClick in `chartjs:pre-connect` (tests/StimulusControllerLoadingTest.php).
 */
export default class extends Controller {
    static values = { urls: Array };

    connect() {
        this._onPreConnect = this._onPreConnect.bind(this);
        this.element.addEventListener('chartjs:pre-connect', this._onPreConnect);
    }

    disconnect() {
        this.element.removeEventListener('chartjs:pre-connect', this._onPreConnect);
    }

    _onPreConnect(event) {
        const urls = this.urlsValue;

        if (urls.length === 0) {
            return;
        }

        const options = event.detail.config.options || (event.detail.config.options = {});

        options.onClick = (clickEvent, elements, chart) => {
            const points = chart.getElementsAtEventForMode(clickEvent, 'index', { intersect: false }, false);

            if (points.length > 0 && urls[points[0].index]) {
                visit(urls[points[0].index]);
            }
        };
        options.onHover = (hoverEvent, elements, chart) => {
            chart.canvas.style.cursor = elements.length > 0 ? 'pointer' : 'default';
        };
    }
}
