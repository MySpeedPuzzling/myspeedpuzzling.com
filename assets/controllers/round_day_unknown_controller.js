/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { displayLocale } from '../datepicker_locale.js';

/*
 * A league night whose day is not known yet, on the round form (templates/event_manage/_round_form.html.twig): while
 * "The day is not known yet" is ticked the start field is the week's - labelled "Week starts on" and showing "Week of
 * 7 Oct, 14:00" - never a date that reads as the night's day (RoundDay). Unticked, it is the start again. The server
 * renders the label for the saved state; flatpickr writes its own text on every change, so the week's is written after.
 */
export default class extends Controller {
    static targets = ['checkbox', 'label', 'field'];

    static values = {
        dayLabel: String,
        weekLabel: String,
        weekOf: String,
    };

    connect() {
        this.onChange = () => this.update();
        this.fieldTarget.addEventListener('change', this.onChange);
        this.checkboxTarget.addEventListener('change', this.onChange);
        // flatpickr is set up by the datepicker controller, which loads it on its own time
        this.tries = 0;
        this.waitForPicker();
    }

    disconnect() {
        this.fieldTarget.removeEventListener('change', this.onChange);
        this.checkboxTarget.removeEventListener('change', this.onChange);
        clearTimeout(this.timer);
    }

    waitForPicker() {
        if (this.fieldTarget._flatpickr || this.tries++ > 40) {
            this.update();

            return;
        }

        this.timer = setTimeout(() => this.waitForPicker(), 50);
    }

    update() {
        const week = this.checkboxTarget.checked;
        this.labelTarget.textContent = week ? this.weekLabelValue : this.dayLabelValue;

        const picker = this.fieldTarget._flatpickr;
        const shown = picker?.altInput;
        const date = picker?.selectedDates?.[0];

        if (!shown || !date) {
            return;
        }

        shown.value = week
            ? this.weekOfValue.replace('%date%', new Intl.DateTimeFormat(displayLocale(document.documentElement.lang), {
                day: 'numeric', month: 'short', hour: '2-digit', minute: '2-digit', hourCycle: 'h23',
            }).format(date))
            : picker.formatDate(date, picker.config.altFormat);
    }
}
