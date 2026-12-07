import { Controller } from '@hotwired/stimulus';

/*
 * The copies of the "Your copy" sheet (templates/my_data/_copy_extras.html.twig): − / + step the number input within
 * its min / max, "−" is disabled at the minimum and "+" at the maximum. The input works without this controller -
 * it is a plain number input the form posts; the server checks 1 to 99 again.
 */
export default class extends Controller {
    static targets = ['input', 'less', 'more'];

    connect() {
        this.sync();
    }

    less() {
        this.step(-1);
    }

    more() {
        this.step(1);
    }

    step(by) {
        const input = this.inputTarget;
        const current = this.number();
        const next = current === null ? this.min() : Math.min(this.max(), Math.max(this.min(), current + by));

        if (next !== current) {
            input.value = String(next);
            // Whatever listens to the input (a dirty-form guard, a later script) hears the change like a typed one
            input.dispatchEvent(new Event('input', { bubbles: true }));
            input.dispatchEvent(new Event('change', { bubbles: true }));
        }

        this.sync();
    }

    sync() {
        const current = this.number();

        this.lessTarget.disabled = current !== null && current <= this.min();
        this.moreTarget.disabled = current !== null && current >= this.max();

        // A button that just got disabled under the finger would drop the focus to the page
        if (document.activeElement === this.lessTarget && this.lessTarget.disabled) {
            this.moreTarget.focus();
        } else if (document.activeElement === this.moreTarget && this.moreTarget.disabled) {
            this.lessTarget.focus();
        }
    }

    number() {
        const value = this.inputTarget.value.trim();

        return /^\d+$/.test(value) ? parseInt(value, 10) : null;
    }

    min() {
        return parseInt(this.inputTarget.min || '1', 10);
    }

    max() {
        return parseInt(this.inputTarget.max || '99', 10);
    }
}
