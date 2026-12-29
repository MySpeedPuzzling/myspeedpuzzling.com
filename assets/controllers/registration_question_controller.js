/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';

/**
 * One of the organiser's own questions in a registration (templates/_registration_question.html.twig): takes an answer of
 * circles back, goes on into the field a tap on "+ ..." opened, and keeps "I don't know yet" and an answer apart. Everything
 * else works without it (the server takes the answer when both were sent).
 */
export default class extends Controller {
    static targets = ['unknown'];

    // Ticked by mistake: what stood there comes back with the tick taken off
    notKnownYet() {
        if (this.unknownTarget.checked) {
            this.before = this.fields().map(field => (this.isMark(field) ? field.checked : field.value));
            this.fields().forEach(field => this.write(field, this.isMark(field) ? false : ''));
        } else if (this.before) {
            this.fields().forEach((field, index) => this.write(field, this.before[index]));
            this.before = null;
        }
    }

    known(event) {
        const field = event.target;

        if (field !== this.unknownTarget && (this.isMark(field) ? field.checked : field.value.trim() !== '')) {
            this.unknownTarget.checked = false;
            this.before = null;
        }
    }

    fields() {
        return [...this.element.querySelectorAll('input:not([type="hidden"]), select, textarea')].filter(field => field !== this.unknownTarget);
    }

    isMark(field) {
        return field.type === 'radio' || field.type === 'checkbox';
    }

    write(field, value) {
        if (this.isMark(field)) {
            field.checked = value;
        } else {
            field.value = value;
        }
    }

    takeBack() {
        const marks = [...this.element.querySelectorAll('input[type="radio"]')];

        marks.forEach(mark => {
            mark.checked = false;
        });

        // Heard by whoever asks before leaving a page with something not saved
        marks[0].dispatchEvent(new Event('change', { bubbles: true }));
        // The button is gone with the answer
        marks[0].focus();
    }

    // The browser opens the part after this tap
    reveal(event) {
        const part = event.currentTarget.parentElement;

        setTimeout(() => {
            if (part.open) {
                part.querySelector('input')?.focus();
            }
        });
    }
}
