import { Controller } from '@hotwired/stimulus';
import { takeMistakeOff } from '../first_wrong_field.js';

/* stimulusFetch: 'lazy' */

/**
 * A refused form in a window: the marks of a mistake (red frame, sentence, the line at the end of the form) go when that field
 * is changed, not when another one is. On the <form>; the line may stand in the window's foot outside it. With the first
 * letter, not on leaving the field: a button would move away under the finger that leaves the field for it.
 */
export default class extends Controller {
    changed(event) {
        const field = event.target.closest('.field');

        if (field) {
            takeMistakeOff(field, this.element.closest('.modal, dialog') ?? this.element);
        }
    }
}
