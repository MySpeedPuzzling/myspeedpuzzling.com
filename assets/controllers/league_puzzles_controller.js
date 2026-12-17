/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';

/**
 * The puzzles of a league: a switch per division over its select (Automatic / Shown / Not shown), which stays the field that
 * is saved and the one to use without JavaScript. Switching back to what "Automatic" says returns to it; a puzzle no
 * division has yet is kept out only on purpose. `all` sets a division for every puzzle in the list as it is filtered.
 */
export default class extends Controller {
    static targets = ['choice'];

    connect() {
        this.element.classList.add('has-switches');
        this.refresh();
    }

    toggle({ currentTarget }) {
        const select = currentTarget.parentElement.querySelector('select');
        const wanted = this.shows(select) ? 'not_shown' : 'shown';

        this.set(select, wanted === select.dataset.leaguePuzzleAutomatic ? 'auto' : wanted);
    }

    keepOut({ currentTarget }) {
        currentTarget.closest('[data-league-puzzle-row]').querySelectorAll('select').forEach(select => this.set(select, 'not_shown'));
    }

    all({ params }) {
        this.element.querySelectorAll(`[data-league-puzzle-row]:not([hidden]) select[data-league-puzzle-choice="${params.division}"]`).forEach(select => {
            this.set(select, params.value === select.dataset.leaguePuzzleAutomatic ? 'auto' : params.value);
        });
    }

    set(select, value) {
        if (select.value !== value) {
            select.value = value;
            select.dispatchEvent(new Event('change', { bubbles: true }));
        }
    }

    shows(select) {
        return (select.value === 'auto' ? select.dataset.leaguePuzzleAutomatic : select.value) === 'shown';
    }

    refresh() {
        this.choiceTargets.forEach(choice => {
            const select = choice.querySelector('select');

            choice.querySelector('[role=switch]').setAttribute('aria-checked', String(this.shows(select)));
            choice.classList.toggle('is-by-hand', select.value !== 'auto');
        });
    }
}
