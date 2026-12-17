/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';

/*
 * A round's start on a day outside its event (templates/event_manage/_round_form.html.twig): said under the field while the
 * organiser chooses it - the save is never stopped, and the event's days never move by themselves. The field is "d.m.Y H:i"
 * (flatpickr writes it and fires input + change); `from` and `to` are the event's days, "Y-m-d".
 */
export default class extends Controller {
    static targets = ['field', 'said'];

    static values = { from: String, to: String };

    connect() {
        this.update();
    }

    update() {
        const match = /^(\d{1,2})\.(\d{1,2})\.(\d{4})/.exec(this.fieldTarget.value.trim());
        const day = match ? `${match[3]}-${match[2].padStart(2, '0')}-${match[1].padStart(2, '0')}` : null;

        this.saidTarget.hidden = day === null || (day >= this.fromValue && day <= this.toValue);
    }
}
