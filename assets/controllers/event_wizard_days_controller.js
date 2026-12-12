/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { carryDay } from '../event_wizard_days.js';

/**
 * The wizard's round starts (templates/event_wizard/structure.html.twig, spws-demo-ux-leftovers.md §7): a day picked in
 * one row fills the day fields below it that are empty or were filled this way (event_wizard_days.js) - never a day the
 * organiser picked. Without JavaScript every day is typed as before.
 *
 *   <form data-controller="event-wizard-days">
 *     <input class="date-picker" data-event-wizard-days-target="day" data-action="change->event-wizard-days#picked">
 *
 * The day fields are date pickers (datepicker_controller.js, Y-m-d): a carried day goes in through flatpickr, so the
 * day shown (our calendar's input, or the device's own on a phone) follows - without a change event (no loop).
 */
export default class extends Controller {
    static targets = ['day'];

    picked(event) {
        const inputs = this.dayTargets;
        const changed = inputs.indexOf(event.currentTarget);
        const { days, carried } = carryDay(inputs.map((input) => input.value), changed, inputs.map((input) => input.dataset.carried === '1'));

        inputs.forEach((input, index) => {
            if (input.value !== days[index]) {
                const picker = input._flatpickr;

                if (picker && days[index]) {
                    picker.setDate(days[index], false, 'Y-m-d');
                } else if (picker) {
                    picker.clear(false);
                } else {
                    input.value = days[index];
                }
            }

            if (carried[index]) {
                input.dataset.carried = '1';
            } else {
                delete input.dataset.carried;
            }
        });
    }
}
