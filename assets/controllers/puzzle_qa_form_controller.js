import { Controller } from '@hotwired/stimulus';

/**
 * The ask / tip / edit form and the answer composer (docs/features/home-feed/phase-5-puzzle-qa.md "Asking and tipping"):
 * the character counter near the limit (aria-live, said once) and Ctrl/Cmd+Enter posts on desktop. The words not sent yet
 * are kept by kept_words_controller.js on the same field, so a new text asks nothing when it is closed. An edit keeps none
 * and asks "Leave without saving?" (templates/_leave_question.html.twig).
 */
const SHOW_COUNTER_FROM = 0.8;

export default class extends Controller {
    static targets = ['field', 'counter'];
    static values = { max: Number };

    connect() {
        this.update();
    }

    keydown(event) {
        if (event.key === 'Enter' && (event.metaKey || event.ctrlKey)) {
            event.preventDefault();
            this.element.requestSubmit();
        }
    }

    update() {
        if (!this.hasCounterTarget || !this.hasFieldTarget || !this.maxValue) {
            return;
        }

        const length = [...this.fieldTarget.value].length;
        this.counterTarget.textContent = length >= this.maxValue * SHOW_COUNTER_FROM ? `${length} / ${this.maxValue}` : '';
    }
}
