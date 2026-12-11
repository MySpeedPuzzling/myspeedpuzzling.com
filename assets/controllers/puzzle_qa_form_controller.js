import { Controller } from '@hotwired/stimulus';

/**
 * The ask / tip / edit form and the answer composer (docs/features/home-feed/phase-5-puzzle-qa.md "Asking and tipping"):
 * the character counter near the limit (aria-live, said once), Ctrl/Cmd+Enter posts on desktop, and an unsent draft kept
 * per puzzle and kind in sessionStorage (restored when the form opens again, cleared after a successful post) - it stands
 * in for a "discard changes?" prompt when the apps' modal is swiped away.
 */
const SHOW_COUNTER_FROM = 0.8;

export default class extends Controller {
    static targets = ['field', 'counter'];
    static values = { max: Number, draftKey: String };

    connect() {
        if (this.draftKeyValue && this.hasFieldTarget && this.fieldTarget.value.trim() === '') {
            const draft = this.read();

            if (draft) {
                this.fieldTarget.value = draft;
            }
        }

        this.update();
    }

    input() {
        this.update();
        this.write(this.fieldTarget.value);
    }

    keydown(event) {
        if (event.key === 'Enter' && (event.metaKey || event.ctrlKey)) {
            event.preventDefault();
            this.element.requestSubmit();
        }
    }

    submitted(event) {
        if (event.detail?.success) {
            this.write('');
        }
    }

    update() {
        if (!this.hasCounterTarget || !this.hasFieldTarget || !this.maxValue) {
            return;
        }

        const length = [...this.fieldTarget.value].length;
        this.counterTarget.textContent = length >= this.maxValue * SHOW_COUNTER_FROM ? `${length} / ${this.maxValue}` : '';
    }

    read() {
        try {
            return window.sessionStorage.getItem(this.draftKeyValue) ?? '';
        } catch (error) {
            return '';
        }
    }

    write(value) {
        if (!this.draftKeyValue) {
            return;
        }

        try {
            if (value.trim() === '') {
                window.sessionStorage.removeItem(this.draftKeyValue);
            } else {
                window.sessionStorage.setItem(this.draftKeyValue, value);
            }
        } catch (error) {
            // No storage (a private window): the draft just is not kept
        }
    }
}
