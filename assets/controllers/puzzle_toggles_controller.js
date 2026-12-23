import { Controller } from '@hotwired/stimulus';

/* stimulusFetch: 'lazy' */

/**
 * The puzzle page's round switches (components/PuzzleStatusToggles.html.twig; docs/features/puzzle-page.md "The four switches").
 * A tap sends its form as it is and shows the new state at once; the stream that answers draws what is really stored. Did it
 * not work out, the switch goes back and says so - the page is never swapped for an error page. The Undo in the message
 * (_toast_stream.html.twig, outside this element) is such a form too.
 */
export default class extends Controller {
    static targets = ['switch'];

    static values = { failed: String };

    connect() {
        this.busy = false;
        this.tapped = null;
        this.onStart = (event) => this.started(event);
        this.onAnswer = (event) => this.answered(event);
        this.onEnd = (event) => this.ended(event);
        document.addEventListener('turbo:submit-start', this.onStart);
        document.addEventListener('turbo:before-fetch-response', this.onAnswer);
        document.addEventListener('turbo:submit-end', this.onEnd);
    }

    disconnect() {
        document.removeEventListener('turbo:submit-start', this.onStart);
        document.removeEventListener('turbo:before-fetch-response', this.onAnswer);
        document.removeEventListener('turbo:submit-end', this.onEnd);
    }

    /** The answer may bring another kind of switch (a menu where a form was): the focus goes on to it */
    switchTargetConnected(element) {
        if (this.tapped === element.dataset.toggle) {
            this.focusIfLost(element);
        }
    }

    /** A second tap while the first one is on its way is not a wish to change it back */
    oneAtATime(event) {
        if (this.busy) {
            event.preventDefault();
            event.stopPropagation();
        }
    }

    /** A switch with nothing to change says why */
    say({ params: { text } }) {
        this.toast(text, 'success');
    }

    started({ target: form }) {
        if (this.isOurs(form) === false) {
            return;
        }

        const element = this.switchOf(form.dataset.puzzleToggle);
        this.busy = true;
        this.tapped = form.dataset.puzzleToggle;
        this.before = element?.hasAttribute('aria-pressed') ? element.getAttribute('aria-pressed') === 'true' : null;

        if (element && this.before !== null) {
            this.draw(element, this.before === false);
        }
    }

    // An error page as the answer: Turbo would put it in place of the whole page
    answered(event) {
        if (this.isOurs(event.target) && event.detail.fetchResponse.succeeded === false) {
            event.preventDefault();
        }
    }

    ended({ target: form, detail: { success } }) {
        if (this.isOurs(form) === false) {
            return;
        }

        const element = this.switchOf(this.tapped);
        this.busy = false;

        if (success === false) {
            if (element && this.before !== null) {
                this.draw(element, this.before);
            }

            this.toast(this.failedValue, 'error');
        }

        // Turbo turned the button off while the form was on its way, and the Undo goes with its message
        if (element && (element.closest('form') === form || form.contains(document.activeElement))) {
            element.focus({ preventScroll: true });
        } else if (element) {
            this.focusIfLost(element);
        }
    }

    draw(element, on) {
        element.setAttribute('aria-pressed', on ? 'true' : 'false');
        element.classList.toggle('is-on', on);
        element.querySelector('.own-icon')?.classList.toggle('own-icon--on', on);
        const word = on ? element.dataset.wordOn : element.dataset.wordOff;

        if (word) {
            element.querySelector('.puzzle-status-toggle-word').textContent = word;
        }
    }

    isOurs(form) {
        return form instanceof HTMLFormElement && form.matches('form[data-puzzle-toggle]');
    }

    switchOf(name) {
        return this.switchTargets.find((element) => element.dataset.toggle === name) ?? null;
    }

    focusIfLost(element) {
        if (document.activeElement === null || document.activeElement === document.body) {
            element.focus({ preventScroll: true });
        }
    }

    toast(message, type) {
        document.dispatchEvent(new CustomEvent('toast:show', { detail: { message, type } }));
    }
}
