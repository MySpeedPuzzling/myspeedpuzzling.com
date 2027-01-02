import { Controller } from '@hotwired/stimulus';
import { takeMistakeOff } from '../first_wrong_field.js';

/* stimulusFetch: 'lazy' */

/**
 * A refused form in a window: the marks of a mistake (red frame, sentence, the line at the end of the form) go when that field
 * is changed, not when another one is. On the <form>; the line may stand in the window's foot outside it. With the first
 * letter, not on leaving the field: a button would move away under the finger that leaves the field for it.
 *
 * `compares`: for the form of a result, where scripts fill and report fields too (the picker says "change" when it is set up
 * with what was sent). There the marks go only once the field holds something else than what was sent, and only those the
 * answer came with: what a script marks later is taken off by that script.
 */
export default class extends Controller {
    static values = { compares: Boolean };

    connect() {
        this.sent = new Map();

        if (this.comparesValue) {
            this.element.querySelectorAll('.field').forEach((field) => {
                if (field.querySelector('.is-invalid, .invalid-feedback')) {
                    this.sent.set(field, whatItHolds(field));
                }
            });
        }
    }

    changed(event) {
        const field = event.target.closest('.field');

        if (!field || (this.comparesValue && (!this.sent.has(field) || this.sent.get(field) === whatItHolds(field)))) {
            return;
        }

        this.sent.delete(field);
        takeMistakeOff(field, this.element.closest('.modal, dialog') ?? this.element);
    }
}

/** What would be sent of it. What is typed into a list's search has no name and is no answer yet */
function whatItHolds(field) {
    return JSON.stringify([...field.querySelectorAll('input[name], select[name], textarea[name]')].map((input) => {
        switch (input.type) {
            case 'checkbox':
            case 'radio':
                return [input.name, input.checked];
            case 'file':
                return [input.name, ...[...input.files].map(({ name, size }) => [name, size])];
            case 'select-multiple':
                return [input.name, ...[...input.selectedOptions].map(({ value }) => value)];
            default:
                return [input.name, input.value];
        }
    }));
}
