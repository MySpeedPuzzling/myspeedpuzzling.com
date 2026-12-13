/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { nightMessage, nightStart, zoneLabelOf } from '../start_time_hint.js';

/*
 * The hint under a field where an organiser types a round's start (templates/competition/_start_time_hint.html.twig):
 * "24-hour format, Eastern Time (Toronto)" always, and a small info alert while the typed start is between 0:00 and
 * 6:59 ("Starting at 2:00 in the early hours? … For 2 PM, enter 14:00.") - a nudge only, the form is never stopped.
 * Help and alert carry a phone wording too (the device's own time input shows its own 12/24-hour clock), shown by CSS
 * on a touch-first device (assets/styles/_start-time-hint.scss) - both are filled, nothing is decided here.
 *
 * The server renders both as they are (an already saved or re-shown night start has its alert in the HTML), so
 * connect() changes nothing on the page: no blip on load, on the apps' restored Back copy or after a morph. Only what
 * the organiser does changes it:
 * - the start field (target `field`, the form's own input - flatpickr fires `input` + `change` on it on the desktop and
 *   from the phone's own picker alike; the value is read from it, never from the event's target) shows or hides the
 *   alert;
 * - the zone question (value `zoneSelect`, a selector) or the event's country (value `countrySelect` + `countryZones`
 *   = country field value → the zone its starts are typed in, `fallbackZone` without a country) renames the zone in
 *   the help (targets `zone`) and in the alert. A zone question hidden (Basics: a country with one clock) does not count.
 * One help line may serve several rows: then every row has its own controller (field + alert) and the line its own.
 */
export default class extends Controller {
    static targets = ['field', 'zone', 'alert', 'alertText', 'alertTouchText'];

    static values = {
        message: String,
        // The phone's wording (its own time input shows its own 12/24-hour clock) - CSS shows the one that fits
        touchMessage: String,
        label: String,
        locale: String,
        zoneSelect: String,
        countrySelect: String,
        countryZones: Object,
        fallbackZone: String,
    };

    connect() {
        this.onFieldChange = (event) => {
            if (this.hasFieldTarget && (event.target === this.fieldTarget || this.element.contains(event.target))) {
                this.check();
            }
        };
        this.onZoneChange = (event) => {
            const target = event.target;

            if (!(target instanceof Element)) {
                return;
            }

            if ((this.zoneSelectValue && target.matches(this.zoneSelectValue))
                || (this.countrySelectValue && target.matches(this.countrySelectValue))) {
                this.zoneChanged();
            }
        };

        this.element.addEventListener('input', this.onFieldChange);
        this.element.addEventListener('change', this.onFieldChange);

        if (this.zoneSelectValue || this.countrySelectValue) {
            document.addEventListener('change', this.onZoneChange);
        }
    }

    disconnect() {
        this.element.removeEventListener('input', this.onFieldChange);
        this.element.removeEventListener('change', this.onFieldChange);
        document.removeEventListener('change', this.onZoneChange);
    }

    check() {
        if (!this.hasFieldTarget || !this.hasAlertTarget) {
            return;
        }

        const night = nightStart(this.fieldTarget.value);

        if (night === null) {
            this.alertTarget.hidden = true;

            return;
        }

        const fill = (element, template) => {
            const text = nightMessage(template, night, this.labelValue);

            if (element.textContent !== text) {
                element.textContent = text;
            }
        };

        if (this.hasAlertTextTarget) {
            fill(this.alertTextTarget, this.messageValue);
        }

        if (this.hasAlertTouchTextTarget) {
            fill(this.alertTouchTextTarget, this.touchMessageValue);
        }

        this.alertTarget.hidden = false;
    }

    zoneChanged() {
        const resolved = this.resolveZone();

        if (resolved === null) {
            return;
        }

        const label = zoneLabelOf(resolved.zone, this.localeValue, resolved.assumed);

        if (label === '' || label === this.labelValue) {
            return;
        }

        this.labelValue = label;
        this.zoneTargets.forEach((element) => {
            element.textContent = label;
        });

        if (this.hasAlertTarget && !this.alertTarget.hidden) {
            this.check();
        }
    }

    // The zone the server will save the start in, as the page now says it
    resolveZone() {
        const select = this.zoneSelectValue ? document.querySelector(this.zoneSelectValue) : null;

        if (select && !select.closest('[hidden]') && select.value) {
            return { zone: select.value, assumed: false };
        }

        if (this.countrySelectValue) {
            const country = document.querySelector(this.countrySelectValue);
            const zone = country ? this.countryZonesValue[country.value] : undefined;

            if (zone) {
                return { zone, assumed: false };
            }

            return this.fallbackZoneValue ? { zone: this.fallbackZoneValue, assumed: true } : null;
        }

        return null;
    }
}
