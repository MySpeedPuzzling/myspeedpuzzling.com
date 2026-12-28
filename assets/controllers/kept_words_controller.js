import { Controller } from '@hotwired/stimulus';
import { clearOldWords, forgetWords, keepWords, keptWords } from '../kept_words.js';

/**
 * On the field of a short text (a comment, a chat message, a report, a new feature request, a claim of an artist's page, a
 * note to a seller, a rating's text, "The time is correct"): what is typed is kept on this device (kept_words.js), per
 * thing it is about, and put back when the same place is opened again. Only into an empty field - what the server sent
 * (a refused comment, a message begun for the player) always wins. Then `kept-words:back` tells the field's own controller
 * to size and count it.
 *
 * Sending takes the words away at once; only a clear no brings them back. A page left before the answer came may have sent
 * them, and the same message twice is worse than one typed again.
 */
export default class extends Controller {
    static values = {
        player: String,
        place: String,
        // Names of the form's fields that belong to the words
        also: Array,
    };

    connect() {
        clearOldWords(this.playerValue);
        this.form = this.element.form;

        this.boundKeep = () => this.keep();
        this.boundForget = (event) => event.defaultPrevented || forgetWords(this.playerValue, this.placeValue);
        this.boundAnswer = (event) => event.detail?.success === false && this.keep();
        this.element.addEventListener('input', this.boundKeep);
        // The field's own controller changed what belongs to the words
        this.element.addEventListener('kept-words:changed', this.boundKeep);
        this.form?.addEventListener('submit', this.boundForget);
        this.form?.addEventListener('turbo:submit-end', this.boundAnswer);

        this.putBack();
    }

    disconnect() {
        this.element.removeEventListener('input', this.boundKeep);
        this.element.removeEventListener('kept-words:changed', this.boundKeep);
        this.form?.removeEventListener('submit', this.boundForget);
        this.form?.removeEventListener('turbo:submit-end', this.boundAnswer);
    }

    keep() {
        const also = Object.fromEntries(this.alsoFields().map((field) => [field.name, field.value]));

        keepWords(this.playerValue, this.placeValue, this.element.value, also);
    }

    putBack() {
        const words = this.element.value === '' ? keptWords(this.playerValue, this.placeValue) : null;

        if (words === null) {
            return;
        }

        this.element.value = words.text;
        this.alsoFields().forEach((field) => {
            field.value = words.also?.[field.name] ?? '';
        });
        this.dispatch('back');
    }

    alsoFields() {
        return this.alsoValue.map((name) => this.form?.elements.namedItem(name)).filter((field) => field instanceof HTMLInputElement);
    }
}
