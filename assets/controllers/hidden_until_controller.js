/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';

/**
 * "Don't show this result yet" in the add form (docs/features/hidden-results.md §4). The server renders the state
 * (HiddenUntilFormState) and checks everything again on submit (it fails closed); this only:
 *  - shows the choices while the switch is on - the fieldset is disabled while off, so nothing of it is posted;
 *  - fills the time zone with the browser's when the player has none, and the full list when the select is opened;
 *  - loads the rounds (hidden_until_rounds) the first time "When an event starts" is shown, grouped by event, and
 *    preselects that choice for a player who organises an upcoming round;
 *  - keeps the picked round's label in a hidden input, so a refused submit shows it before the list has come.
 */
export default class extends Controller {
    static targets = ['switch', 'panel', 'mode', 'timeFields', 'roundFields', 'at', 'zone', 'round', 'roundLabel', 'roundStatus'];

    static values = {
        roundsUrl: String,
        texts: Object,
    };

    connect() {
        this.roundsLoaded = false;
        this.zonesFilled = false;
        this.fillBrowserZone();

        if (this.isOn() && this.currentMode() === 'round') {
            this.loadRounds();
        }
    }

    isOn() {
        // "Change time" has no switch - always on
        return this.hasSwitchTarget ? this.switchTarget.checked : true;
    }

    toggle() {
        const on = this.isOn();

        this.panelTarget.classList.toggle('d-none', !on);
        this.panelTarget.disabled = !on;

        if (on) {
            this.loadRounds();
        }
    }

    changeMode() {
        const round = this.currentMode() === 'round';

        this.timeFieldsTarget.classList.toggle('d-none', round);
        this.roundFieldsTarget.classList.toggle('d-none', !round);

        if (round) {
            this.loadRounds();
        }
    }

    pickRound() {
        const option = this.roundTarget.selectedOptions[0];

        this.roundLabelTarget.value = option && option.value !== '' ? option.textContent : '';
    }

    fillZones() {
        if (this.zonesFilled || typeof Intl.supportedValuesOf !== 'function') {
            return;
        }

        this.zonesFilled = true;
        const current = this.zoneTarget.value;
        const zones = Intl.supportedValuesOf('timeZone');

        if (!zones.includes('UTC')) {
            zones.push('UTC');
        }

        const fragment = document.createDocumentFragment();

        zones.forEach((zone) => {
            const option = document.createElement('option');
            option.value = zone;
            option.textContent = zone.replaceAll('_', ' ');
            option.selected = zone === current;
            fragment.appendChild(option);
        });

        this.zoneTarget.replaceChildren(fragment);

        if (!zones.includes(current)) {
            this.zoneTarget.value = 'UTC';
        }
    }

    fillBrowserZone() {
        // The server renders UTC only when it knows no zone of the player - the browser's is the better guess
        if (this.zoneTarget.value !== 'UTC' || this.zoneTarget.options.length !== 1) {
            return;
        }

        let zone = null;

        try {
            zone = Intl.DateTimeFormat().resolvedOptions().timeZone;
        } catch {
            zone = null;
        }

        if (zone && zone !== 'UTC') {
            const option = document.createElement('option');
            option.value = zone;
            option.textContent = zone.replaceAll('_', ' ');
            option.selected = true;
            this.zoneTarget.replaceChildren(option);
        }
    }

    currentMode() {
        const checked = this.modeTargets.find((input) => input.checked);

        return checked ? checked.value : 'time';
    }

    async loadRounds() {
        if (this.roundsLoaded) {
            return;
        }

        this.roundsLoaded = true;
        const texts = this.textsValue;
        this.roundStatusTarget.textContent = texts.loading || '';

        try {
            const response = await fetch(this.roundsUrlValue, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });

            if (!response.ok) {
                throw new Error(`HTTP ${response.status}`);
            }

            const answer = await response.json();
            this.renderRounds(answer, texts);
        } catch {
            this.roundsLoaded = false;
            this.roundStatusTarget.textContent = texts.failed || '';
        }
    }

    renderRounds(answer, texts) {
        const chosen = this.roundTarget.value;
        const events = Array.isArray(answer.events) ? answer.events : [];
        const fragment = document.createDocumentFragment();
        const placeholder = document.createElement('option');
        placeholder.value = '';
        placeholder.textContent = texts.choose || '';
        fragment.appendChild(placeholder);

        let found = false;
        let firstOrganised = null;

        events.forEach((event) => {
            const group = document.createElement('optgroup');
            group.label = event.name;

            (event.rounds || []).forEach((round) => {
                const option = document.createElement('option');
                option.value = round.id;
                option.textContent = `${event.name} – ${round.label}`;
                option.selected = round.id === chosen;
                found = found || option.selected;

                if (round.organised && firstOrganised === null) {
                    firstOrganised = round.id;
                }

                group.appendChild(option);
            });

            fragment.appendChild(group);
        });

        // A refused submit's round that is no longer in the list stays, so the server's message is about it
        if (chosen !== '' && !found) {
            const kept = this.roundTarget.querySelector(`option[value="${CSS.escape(chosen)}"]`);

            if (kept) {
                fragment.appendChild(kept.cloneNode(true));
            }
        }

        this.roundTarget.replaceChildren(fragment);
        this.roundStatusTarget.textContent = events.length === 0 ? (texts.none || '') : '';

        // An organiser hides their test solve until their own event starts - offered first when nothing is chosen yet
        if (answer.organises && chosen === '' && this.atTarget.value === '' && this.currentMode() === 'time' && firstOrganised !== null) {
            const roundRadio = this.modeTargets.find((input) => input.value === 'round');

            if (roundRadio) {
                roundRadio.checked = true;
                this.roundTarget.value = firstOrganised;
                this.pickRound();
                this.changeMode();
            }
        }
    }
}
