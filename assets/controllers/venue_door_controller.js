/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';

/**
 * The online venue's door switches (templates/online_venue/_door_fields.html.twig, venue.md §3 "As built: the door"):
 * picking a preset sets the switches under "More options", changing a switch picks the preset it now equals - or
 * Custom. The server reads the preset alone unless it is Custom (VenueDoorPolicy::fromForm()), so without this script
 * the form still saves what the radio says. "Same as the venue" (an event's door) leaves the switches as they are.
 */
export default class extends Controller {
    static targets = ['preset'];

    static values = { presets: Array };

    choose(event) {
        const preset = this.presetsValue.find((candidate) => candidate.key === event.target.value);

        if (preset) {
            this.paint(preset.door);
        }
    }

    changed() {
        const now = this.read();
        const preset = this.presetsValue.find((candidate) => this.same(candidate.door, now));
        const key = preset ? preset.key : 'custom';

        this.presetTargets.forEach((radio) => {
            radio.checked = radio.value === key;
        });
    }

    read() {
        const checked = (name) => this.element.querySelector(`[data-venue-door-field="${name}"]:checked`);

        return {
            who: checked('who')?.value ?? '',
            passcode: checked('passcode')?.value ?? '',
            qr: checked('qr') !== null,
            remember: checked('remember') !== null,
            account: checked('account') !== null,
            signed_in: checked('signed_in')?.value ?? '',
        };
    }

    same(door, now) {
        return door.who === now.who
            && door.passcode === now.passcode
            && door.qr === now.qr
            && (door.remember_days > 0) === now.remember
            && door.account === now.account
            && door.signed_in === now.signed_in;
    }

    paint(door) {
        this.element.querySelectorAll('[data-venue-door-field="who"]').forEach((radio) => {
            radio.checked = radio.value === door.who;
        });
        this.element.querySelectorAll('[data-venue-door-field="passcode"]').forEach((radio) => {
            radio.checked = radio.value === door.passcode;
        });
        this.element.querySelector('[data-venue-door-field="qr"]').checked = door.qr;
        this.element.querySelector('[data-venue-door-field="remember"]').checked = door.remember_days > 0;
        this.element.querySelector('[data-venue-door-field="account"]').checked = door.account;
        this.element.querySelectorAll('[data-venue-door-field="signed_in"]').forEach((radio) => {
            radio.checked = radio.value === door.signed_in;
        });
    }
}
