/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';

/*
 * A night's date on the league's weeks page (templates/league_manage/_week_night.html.twig): a date picked outside the
 * night's week (its 7 days) or outside its event's days is said under the field before saving - the night stays in its
 * week and the event's days do not follow, which a click too many in the calendar would otherwise do without a word.
 * The server renders both lines for the date in the field, so connecting changes nothing; only a picked date does.
 * Dates are "Y-m-d" strings, compared as text.
 */
export default class extends Controller {
    static targets = ['field', 'outsideWeek', 'outsideEvent'];

    static values = {
        weekFrom: String,
        weekTo: String,
        eventFrom: String,
        eventTo: String,
    };

    connect() {
        this.onChange = (event) => {
            if (this.hasFieldTarget && event.target === this.fieldTarget) {
                this.check();
            }
        };
        this.element.addEventListener('change', this.onChange);
    }

    disconnect() {
        this.element.removeEventListener('change', this.onChange);
    }

    check() {
        const day = this.fieldTarget.value;
        const outside = (from, to) => day !== '' && from !== '' && to !== '' && (day < from || day > to);

        if (this.hasOutsideWeekTarget) {
            this.outsideWeekTarget.hidden = !outside(this.weekFromValue, this.weekToValue);
        }

        if (this.hasOutsideEventTarget) {
            this.outsideEventTarget.hidden = !outside(this.eventFromValue, this.eventToValue);
        }
    }
}
