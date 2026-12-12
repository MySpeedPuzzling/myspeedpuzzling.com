/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';

/**
 * "Don't show this result yet" in the add form (docs/features/hidden-results.md §4). The server renders the state
 * (HiddenUntilFormState) and checks everything again on submit (it fails closed); this only:
 *  - shows the choices while the switch is on - the fieldset is disabled while off, so nothing of it is posted;
 *  - fills the time zone with the browser's when the player has none, and the full list when the select is opened;
 *  - loads the rounds (hidden_until_rounds) the first time "When an event starts" is chosen, grouped by event - never
 *    choosing a mode or a round for the player ("At a set time" is the default, Jan 2026-12-12);
 *  - stops a submit while the chosen mode's field is empty (the date, or the round) and says so under it - not
 *    `required`: flatpickr's shown input is read-only, which the browser's check skips; the server refuses it too
 *    (nothing_chosen);
 *  - keeps the picked round's label in a hidden input, so a refused submit shows it before the list has come.
 */
export default class extends Controller {
    static targets = ['switch', 'panel', 'mode', 'timeFields', 'roundFields', 'at', 'zone', 'round', 'roundLabel', 'roundStatus', 'missing'];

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

        // Capture: before the form's own submit handlers (submit-prevention, Turbo) see the submit
        this.form = this.element.closest('form');
        this.checkChosen = this.checkChosen.bind(this);
        this.form?.addEventListener('submit', this.checkChosen, true);
    }

    disconnect() {
        this.form?.removeEventListener('submit', this.checkChosen, true);
    }

    checkChosen(event) {
        if (!this.isOn() || this.panelTarget.disabled) {
            return;
        }

        const round = this.currentMode() === 'round';
        const empty = round ? this.roundTarget.value === '' : this.atTarget.value.trim() === '';

        if (!empty) {
            return;
        }

        event.preventDefault();
        event.stopImmediatePropagation();

        const field = round ? this.roundTarget : (this.atTarget._flatpickr?.altInput ?? this.atTarget);
        this.missingTarget.textContent = this.textsValue.missing || '';
        this.missingTarget.classList.remove('d-none');
        field.classList.add('border-danger');
        field.scrollIntoView({ block: 'center' });

        if (round) {
            field.focus();
        } else {
            this.atTarget._flatpickr?.open();
        }
    }

    clearMissing() {
        this.missingTarget.classList.add('d-none');
        this.missingTarget.textContent = '';
        this.roundTarget.classList.remove('border-danger');
        (this.atTarget._flatpickr?.altInput ?? this.atTarget).classList.remove('border-danger');
    }

    isOn() {
        // "Change time" has no switch - always on
        return this.hasSwitchTarget ? this.switchTarget.checked : true;
    }

    toggle() {
        const on = this.isOn();

        this.panelTarget.classList.toggle('d-none', !on);
        this.panelTarget.disabled = !on;

        if (on && this.currentMode() === 'round') {
            this.loadRounds();
        }
    }

    changeMode() {
        const round = this.currentMode() === 'round';

        this.timeFieldsTarget.classList.toggle('d-none', round);
        this.roundFieldsTarget.classList.toggle('d-none', !round);
        this.clearMissing();

        if (round) {
            this.loadRounds();
        }
    }

    pickRound() {
        const option = this.roundTarget.selectedOptions[0];

        this.roundLabelTarget.value = option && option.value !== '' ? option.textContent : '';
        this.clearMissing();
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

        events.forEach((event) => {
            const group = document.createElement('optgroup');
            group.label = event.name;

            (event.rounds || []).forEach((round) => {
                const option = document.createElement('option');
                option.value = round.id;
                option.textContent = `${event.name} – ${round.label}`;
                option.selected = round.id === chosen;
                found = found || option.selected;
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
    }
}
