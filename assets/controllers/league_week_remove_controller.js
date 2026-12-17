/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';

/**
 * "Remove the week" (templates/league_manage/weeks.html.twig): its question counts the nights that leave the league with
 * the week - one just moved to another week, not saved yet, stays. `texts`: what the question says for 0, 1, 2 … nights.
 */
export default class extends Controller {
    static values = { texts: Array };

    count() {
        const weeks = [...this.element.closest('[data-league-week]').querySelectorAll('[data-league-week-round] select[name$="[week]"]')];
        const moved = weeks.filter(week => !week.selectedOptions[0]?.defaultSelected).length;

        this.element.dataset.mngConfirmText = this.textsValue[this.textsValue.length - 1 - moved];
    }
}
