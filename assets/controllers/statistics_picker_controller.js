import { Controller } from '@hotwired/stimulus';
import { Dropdown } from 'bootstrap';

/*
 * The statistics page's period picker (docs/features/player-statistics.md "Period"): choosing a month, a whole year or
 * "Your own dates" closes it. Bootstrap keeps it open on clicks inside (auto-close "outside", so the year pills can
 * switch the month grid), and a Live re-render would otherwise leave it open over the page.
 */
export default class extends Controller {
    static targets = ['toggle'];

    close() {
        if (this.hasToggleTarget) {
            Dropdown.getInstance(this.toggleTarget)?.hide();
        }
    }
}
