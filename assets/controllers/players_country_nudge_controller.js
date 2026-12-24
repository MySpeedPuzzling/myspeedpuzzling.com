import { Controller } from '@hotwired/stimulus';
import { guessCountry } from '../country_guess.js';

/**
 * "Add your country" (docs/features/players-page/README.md, templates/components/Players/CountryNudge.html.twig):
 * preselects the country the browser suggests (assets/country_guess.js) - the player still has to press Save.
 */
export default class extends Controller {
    static targets = ['select'];

    connect() {
        // A value already there (restored by the browser) is the player's own choice
        if (this.selectTarget.value !== '') {
            return;
        }

        const offered = new Set(Array.from(this.selectTarget.options, (option) => option.value));
        offered.delete('');

        const guess = guessCountry((code) => offered.has(code));

        if (guess !== null) {
            this.selectTarget.value = guess;
        }
    }
}
