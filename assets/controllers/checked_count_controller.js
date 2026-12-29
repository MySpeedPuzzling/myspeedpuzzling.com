/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { chooseTranslation } from '../translation_choice.js';

/**
 * Keeps a button's text in step with the ticked boxes of its form - "Create 3 editions" on the wizard's dates
 * (templates/event_wizard/series_dates.html.twig). The server renders the text for the boxes ticked then; this re-chooses it from the
 * same translation (browser_translation() + chooseTranslation(), so the plural reads as PHP's) whenever a box changes,
 * and disables the button while nothing is ticked (without JavaScript the server answers that with a 422).
 * A form with other checkboxes too says which ones count (`boxes`). An `all` button ticks every one of them, or unticks
 * them while all are ticked - its words: data-tick / data-untick; `allBoxes` when it may only touch some of them.
 * A `note` counts boxes of its own (data-boxes, data-message) and is shown only while one of them is ticked - "2 nights
 * have puzzles already" (templates/event_manage/copy_round_puzzles.html.twig).
 */
export default class extends Controller {
    static targets = ['label', 'all', 'note'];
    static values = { message: Object, boxes: { type: String, default: 'input[type="checkbox"]' }, allBoxes: String };

    connect() {
        this.update();
    }

    toggleAll() {
        const boxes = this.#boxesOfAll();
        const tick = boxes.some(box => !box.checked);

        for (const box of boxes) {
            box.checked = tick;
        }

        this.update();
    }

    #boxes(selector = this.boxesValue) {
        return [...this.element.querySelectorAll(selector)];
    }

    #boxesOfAll() {
        return this.#boxes(this.allBoxesValue || this.boxesValue);
    }

    update() {
        const count = this.#boxes().filter(box => box.checked).length;

        if (this.hasAllTarget) {
            this.allTarget.hidden = false;
            this.allTarget.textContent = this.#boxesOfAll().every(box => box.checked) ? this.allTarget.dataset.untick : this.allTarget.dataset.tick;
        }

        for (const note of this.noteTargets) {
            const noted = this.#boxes(note.dataset.boxes).filter(box => box.checked).length;
            note.hidden = noted === 0;
            this.#say(note, JSON.parse(note.dataset.message), noted);
        }

        if (!this.hasLabelTarget) {
            return;
        }

        this.labelTarget.disabled = count === 0;
        this.#say(this.labelTarget, this.messageValue, count);
    }

    #say(element, { message, locale }, count) {
        const text = chooseTranslation(message, count, locale);

        if (text !== null) {
            element.textContent = text;
        }
    }
}
