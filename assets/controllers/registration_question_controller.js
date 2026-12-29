/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';

/**
 * One of the organiser's own questions in a registration (templates/_registration_question.html.twig): takes an answer of
 * circles back, and goes on into the field a tap on "+ ..." opened. Everything else works without it.
 */
export default class extends Controller {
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
