/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import TomSelect from 'tom-select';

/**
 * "Don't show this result yet" in the add form (docs/features/hidden-results.md §4). The server renders the state
 * (HiddenUntilFormState) and checks everything again on submit (it fails closed); this only:
 *  - shows the choices while the switch is on - the fieldset is disabled while off, so nothing of it is posted;
 *  - fills the time zone with the browser's when the player has none, and the full list when the select is opened;
 *  - loads the rounds (hidden_until_rounds) the first time "When an event starts" is chosen, grouped by event - never
 *    choosing a mode or a round for the player ("At a set time" is the default, Jan 2026-12-12). They come as the
 *    "Competition / event" picker's cards (logo, round + start, event, series, place - built by the server, escaped
 *    there) in a searchable TomSelect, so a round reads the same as its event does there (Allison, 2026-12-12). When
 *    TomSelect can not be had, the plain select gets the words as before;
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

        // A cached page (Turbo, the apps): the plain select goes back - holding the round picked meanwhile, which
        // destroy() alone would drop (it restores the select as it was built) - and connect() builds the picker again
        if (this.tomSelect) {
            const value = this.tomSelect.getValue();
            this.tomSelect.destroy();
            this.tomSelect = null;

            if (typeof value === 'string' && value !== '') {
                let option = Array.from(this.roundTarget.options).find((candidate) => candidate.value === value);

                if (!option) {
                    option = document.createElement('option');
                    option.value = value;
                    option.textContent = this.roundLabelTarget.value || value;
                    this.roundTarget.appendChild(option);
                }

                this.roundTarget.value = value;
            }
        }
    }

    // What shows the round field (TomSelect's control, else the select) - the red border and focus go there
    roundField() {
        return this.tomSelect ? this.tomSelect.control : this.roundTarget;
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

        const field = round ? this.roundField() : (this.shownAtField());
        this.missingTarget.textContent = this.textsValue.missing || '';
        this.missingTarget.classList.remove('d-none');
        field.classList.add('border-danger');
        field.scrollIntoView({ block: 'center' });

        if (round) {
            if (this.tomSelect) {
                this.tomSelect.focus();
            } else {
                field.focus();
            }
        } else {
            this.atTarget._flatpickr?.open();
        }
    }

    clearMissing() {
        this.missingTarget.classList.add('d-none');
        this.missingTarget.textContent = '';
        this.roundField().classList.remove('border-danger');
        (this.shownAtField()).classList.remove('border-danger');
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
        if (this.tomSelect) {
            const value = this.tomSelect.getValue();
            const data = value !== '' ? this.tomSelect.options[value] : null;

            this.roundLabelTarget.value = data ? (data.label || '') : '';
        } else {
            const option = this.roundTarget.selectedOptions[0];

            this.roundLabelTarget.value = option && option.value !== '' ? option.textContent : '';
        }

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
        const events = Array.isArray(answer.events) ? answer.events : [];

        if (Array.isArray(answer.options) && answer.options.length > 0 && this.buildPicker(answer, texts)) {
            this.roundStatusTarget.textContent = '';

            return;
        }

        this.renderPlainRounds(events, texts);
    }

    /**
     * The searchable picker with the event picker's cards; false when it could not be built (the plain select stays)
     */
    buildPicker(answer, texts) {
        if (this.tomSelect) {
            return true;
        }

        const chosen = this.roundTarget.value;
        const options = answer.options
            .filter((option) => option && typeof option.value === 'string' && option.value !== '')
            .map((option) => ({
                value: option.value,
                // Server-built HTML (every organiser-typed word escaped there) - never words from the page
                card: typeof option.text === 'string' ? option.text : '',
                label: typeof option.label === 'string' ? option.label : '',
                keywords: typeof option.keywords === 'string' ? option.keywords : '',
                optgroup: option.optgroup,
            }));
        const listed = new Set(options.map((option) => option.value));
        const optgroups = (Array.isArray(answer.optgroups) ? answer.optgroups : [])
            .filter((optgroup) => optgroup && typeof optgroup.value === 'string');

        // The list's own card stands for a round the page already has (a refused submit's words); a round no longer
        // listed stays as words, so the server's message is about it. TomSelect reads no <option> of its own once it is
        // handed a list, so the kept one joins the list - the page's <option>s stay as they are: destroy() puts the
        // select back as it was built, with the chosen round (a cached page restored in the apps keeps it)
        Array.from(this.roundTarget.options).forEach((option) => {
            if (option.value !== '' && !listed.has(option.value)) {
                options.push({ value: option.value, card: '', label: option.textContent, keywords: '' });
            }
        });

        const plain = (data, escape) => escape(data.label || data.text || '');

        try {
            this.tomSelect = new TomSelect(this.roundTarget, {
                options,
                optgroups,
                valueField: 'value',
                labelField: 'label',
                searchField: ['label', 'keywords'],
                optgroupField: 'optgroup',
                optgroupValueField: 'value',
                optgroupLabelField: 'label',
                lockOptgroupOrder: true,
                maxOptions: null,
                allowEmptyOption: false,
                placeholder: texts.choose || '',
                render: {
                    option: (data, escape) => (data.card ? `<div>${data.card}</div>` : `<div>${plain(data, escape)}</div>`),
                    item: (data, escape) => (data.card ? `<div>${data.card}</div>` : `<div>${plain(data, escape)}</div>`),
                    optgroup_header: (data, escape) => '<div class="optgroup-header d-flex align-items-center fw-semibold">'
                        + (data.logo
                            ? `<img alt="" class="rounded-1 me-2 competition-optgroup-logo" src="${escape(data.logo)}" loading="lazy" width="24" height="24">`
                            : '')
                        // One span, as in competition_picker_controller.js: a search highlight would split the name into columns
                        + `<span>${escape(data.label || '')}</span>`
                        + '</div>',
                    no_results: () => `<div class="no-results">${(texts.noMatch || '').replace(/[&<>"']/g, (c) => `&#${c.charCodeAt(0)};`)}</div>`,
                },
                onChange: () => {
                    this.pickRound();
                    // The dropdown closes and the keyboard goes away on mobile, as in the event picker
                    this.tomSelect?.blur();
                },
            });
        } catch {
            // Half built: the plain select back as it was (the chosen round is still its value)
            try {
                this.roundTarget.tomselect?.destroy();
            } catch {
                // nothing more to undo
            }
            this.tomSelect = null;

            return false;
        }

        if (chosen !== '') {
            this.tomSelect.setValue(chosen, true);
        }

        return true;
    }

    renderPlainRounds(events, texts) {
        const chosen = this.roundTarget.value;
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

    // What the player sees of the "until" field: the device's own picker on a phone, the weekday text with a mouse
    shownAtField() {
        const picker = this.atTarget._flatpickr;

        return picker?.mobileInput ?? picker?.altInput ?? this.atTarget;
    }
}
