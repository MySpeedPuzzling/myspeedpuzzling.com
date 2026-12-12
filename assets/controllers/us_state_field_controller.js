import { Controller } from '@hotwired/stimulus';

// The "State" select next to a country select (docs/features/us-states.md): shown while the country is the United
// States, hidden otherwise. The server renders it visible or hidden for the saved country and ignores a state sent
// with another country, so this only follows what the person picks. The country select may be a TomSelect (it fires
// `change` on the original select), so the controller listens on its wrapper.
export default class extends Controller {
    static targets = ['country', 'state'];

    connect() {
        this.toggle();
    }

    toggle() {
        if (!this.hasCountryTarget || !this.hasStateTarget) {
            return;
        }

        // The event forms' option values are indexes - every country option carries its code (`data-country-code`)
        const option = this.countryTarget.selectedOptions?.[0];
        const code = option?.dataset.countryCode ?? this.countryTarget.value ?? '';
        const isUs = String(code).toLowerCase() === 'us';

        if (this.stateTarget.hidden === isUs) {
            this.stateTarget.hidden = !isUs;
        }
    }
}
