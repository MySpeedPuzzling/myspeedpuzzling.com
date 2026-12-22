/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { chooseTranslation } from '../translation_choice.js';

/**
 * "Choose your rounds" (templates/choose_registration_rounds.html.twig): the place chips, what the button will do in
 * words ("2 rounds added · 1 given back") and the question about a paid round, shown only when one is unticked.
 * Without JavaScript every round, the question and an enabled button are there and the server decides.
 */
export default class extends Controller {
    static targets = ['row', 'box', 'chips', 'month', 'summary', 'submit', 'paid', 'division'];
    static values = { add: Object, back: Object, save: String };

    connect() {
        this.hint = this.summaryTarget.textContent;

        if (this.hasChipsTarget) {
            this.chipsTarget.hidden = false;
        }

        this.update();
    }

    update() {
        const boxes = this.boxTargets.filter(box => !box.disabled);
        const added = boxes.filter(box => box.checked && box.dataset.had === 'false').length;
        const back = boxes.filter(box => !box.checked && box.dataset.had === 'true');
        const words = [
            added > 0 ? chooseTranslation(this.addValue.message, added, this.addValue.locale) : null,
            back.length > 0 ? chooseTranslation(this.backValue.message, back.length, this.backValue.locale) : null,
        ].filter(Boolean);

        this.summaryTarget.textContent = words.length > 0 ? words.join(' · ') : this.hint;

        // The form without an account has more to fill in, and its button waits for the bot check
        if (this.hasSubmitTarget) {
            this.submitTarget.disabled = words.length === 0;
        }

        if (this.hasDivisionTarget) {
            this.divisionTarget.required = this.divisionTarget.dataset.required === 'true' && added > 0;
        }

        if (this.hasPaidTarget) {
            const asks = back.some(box => box.dataset.paid === 'true');
            this.paidTarget.hidden = !asks;
            this.paidTarget.querySelector('input').required = asks;
        }
    }

    place(event) {
        const place = event.currentTarget.dataset.place;

        for (const chip of this.chipsTarget.querySelectorAll('button')) {
            const on = chip.dataset.place === place;
            chip.classList.toggle('is-on', on);
            chip.setAttribute('aria-pressed', on ? 'true' : 'false');
        }

        // A ticked round of another place stays ticked, and in sight: what is sent is never hidden
        for (const row of this.rowTargets) {
            row.hidden = place !== '' && row.dataset.place !== place && !row.querySelector('input[type="checkbox"]').checked;
        }

        for (const month of this.monthTargets) {
            month.hidden = !this.rowTargets.some(row => month.contains(row) && !row.hidden);

            if (place !== '') {
                month.open = true;
            }
        }
    }
}
