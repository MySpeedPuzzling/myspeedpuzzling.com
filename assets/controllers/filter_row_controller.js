import { Controller } from '@hotwired/stimulus';

/* stimulusFetch: 'lazy' */
/*
 * A row of filters without a sheet (templates/filters/_bar.html.twig): what was just chosen stands first, so a row slid to the
 * side goes back to its start and shows it. A row with a sheet does the same in filter_sheet_controller.js.
 */
export default class extends Controller {
    connect() {
        this.chosen = this.chosenPills();
        this.observer = new MutationObserver(() => {
            const chosen = this.chosenPills();

            if (chosen !== this.chosen) {
                this.chosen = chosen;
                this.element.scrollLeft = 0;
            }
        });
        this.observer.observe(this.element, { childList: true, subtree: true, attributes: true, attributeFilter: ['aria-pressed'] });
    }

    disconnect() {
        this.observer.disconnect();
    }

    chosenPills() {
        return [...this.element.querySelectorAll('.filter-pill[aria-pressed="true"]')].map((pill) => pill.id).join(' ');
    }
}
