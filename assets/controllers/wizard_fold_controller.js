/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';

/**
 * A closed fold of a wizard says what is chosen in it (`now`); after a change the words follow the chosen option cards of
 * its first `groups` questions. With 0 groups (text fields) nothing is said any more rather than something old.
 *
 *   <details data-controller="wizard-fold" data-wizard-fold-groups-value="2" data-action="change->wizard-fold#changed">
 *     <summary>… <span data-wizard-fold-target="now">…</span></summary>
 */
export default class extends Controller {
    static targets = ['now'];
    static values = { groups: Number };

    changed() {
        const names = new Set();
        const words = [];

        this.element.querySelectorAll('input[type="radio"]').forEach((input) => {
            names.add(input.name);

            if (input.checked && [...names].indexOf(input.name) < this.groupsValue) {
                words.push(input.closest('label')?.querySelector('.mng-option-title')?.textContent.trim() ?? '');
            }
        });

        this.nowTarget.textContent = words.join(' · ');
    }
}
