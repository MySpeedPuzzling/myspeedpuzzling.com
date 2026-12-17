/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';

/**
 * "This day has passed. Did the event already happen?" under a new event's date (templates/event_wizard/basics.html.twig):
 * shown while its last day (`last`, when the event lasts more days, else `first`) is before today. Says it only - the day
 * can be saved. The fields hold "17.12.2026" whatever the calendar shows.
 */
export default class extends Controller {
    static targets = ['first', 'last', 'several', 'note'];

    connect() {
        this.check();
    }

    check() {
        const first = this.day(this.firstTarget);
        const last = this.severalTarget.checked ? this.day(this.lastTarget) ?? first : first;
        const now = new Date();

        this.noteTarget.hidden = last === null || last >= new Date(now.getFullYear(), now.getMonth(), now.getDate());
    }

    day(field) {
        const parts = /^\s*(\d{1,2})\.\s*(\d{1,2})\.\s*(\d{4})\s*$/.exec(field.value);

        return parts ? new Date(Number(parts[3]), Number(parts[2]) - 1, Number(parts[1])) : null;
    }
}
