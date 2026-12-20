/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';

/**
 * "Together" of a league's settings: what the rules chosen now mean, put in words by the server as they change - the form is
 * sent to its own address with a header that only asks (ManageLeagueSettingsController::RULES_IN_WORDS_HEADER), nothing is
 * saved. Without JavaScript the sentence says what is saved.
 */
export default class extends Controller {
    static targets = ['words'];

    connect() {
        this.saved = this.hasWordsTarget ? this.wordsTarget.innerHTML : '';
    }

    disconnect() {
        clearTimeout(this.timer);
        this.request?.abort();
    }

    ask() {
        clearTimeout(this.timer);
        this.timer = setTimeout(() => this.load(), 250);
    }

    // Cancel or Undo: other rules may still be changed
    check() {
        if (this.element.classList.contains('is-dirty')) {
            this.ask();

            return;
        }

        this.request?.abort();
        clearTimeout(this.timer);
        this.wordsTarget.innerHTML = this.saved;
    }

    async load() {
        this.request?.abort();
        this.request = new AbortController();

        // The rules in words need the fields, never a chosen logo file (the settings' logo row): it would go up on every ask
        const body = new FormData(this.element);
        [...body.entries()].filter(([, value]) => value instanceof File).forEach(([name]) => body.delete(name));

        try {
            const response = await fetch(this.element.action, {
                method: 'POST',
                body,
                headers: { 'X-League-Rules-In-Words': '1', Accept: 'application/json' },
                signal: this.request.signal,
            });

            // A value still being typed may be out of its bounds: the last sentence stays
            if (!response.ok) {
                return;
            }

            const { lines } = await response.json();
            this.wordsTarget.replaceChildren(...lines.map(line => {
                const item = document.createElement('li');
                item.textContent = line;

                return item;
            }));
        } catch (error) {
            if (error.name !== 'AbortError') {
                console.warn('The rules could not be put in words', error);
            }
        }
    }
}
