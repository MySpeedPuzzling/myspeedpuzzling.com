/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { scrollBehavior } from '../reduced_motion.js';

/**
 * A closed fold of a wizard says what is chosen in it (`now`); after a change the words follow the chosen option cards of
 * its first `groups` questions. With 0 groups (text fields) nothing is said any more rather than something old.
 *
 *   <details data-controller="wizard-fold" data-wizard-fold-groups-value="2" data-action="change->wizard-fold#changed">
 *     <summary>… <span data-wizard-fold-target="now">…</span></summary>
 *
 * A question with its first choices as cards and the rest in a fold (`list`): `picked` says the one chosen in the fold
 * (its label's data-wizard-fold-text), and shows the card when it was found by the search of the fold.
 */
export default class extends Controller {
    static targets = ['now', 'list'];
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

        if (this.hasNowTarget) {
            this.nowTarget.textContent = words.join(' · ');
        }
    }

    picked({ target }) {
        const search = this.listTarget.querySelector('input[type="search"]');

        if (target.type !== 'radio') {
            return;
        }

        this.nowTarget.textContent = this.listTarget.querySelector('input[type="radio"]:checked')?.closest('label').dataset.wizardFoldText ?? '';

        if (this.listTarget.contains(target) === false && search.value !== '') {
            search.value = '';
            search.dispatchEvent(new Event('input', { bubbles: true }));
            target.closest('label').scrollIntoView({ block: 'center', behavior: scrollBehavior() });
        }
    }
}
