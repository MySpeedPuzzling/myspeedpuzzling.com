import { Controller } from '@hotwired/stimulus';

/**
 * The creation wizard's Puzzles grid (EventWizardPuzzlesController): one brand + puzzle picker per round
 * (time_form_autocomplete, W1's picker) - without each of them carrying every brand.
 *
 * - The brands come once, as this controller's value, and are handed to every brand picker when it connects
 *   (`autocomplete:pre-connect` bubbles up here). Not lazy on purpose: it must listen before the pickers' lazy chunks
 *   connect.
 * - "+ another puzzle" shows the row's next picker (a `<template>` - not even connected before it is wanted) and the
 *   row's "each competitor solves K"; once no picker is left it submits as it does without JavaScript (the grid is
 *   saved, then shown again at the row).
 * - "The automatic reveal of this round: 22:40" stands under a round only while its puzzles are revealed automatically -
 *   the round's own choice, else the one chosen above (the server renders the same rule, puzzles.html.twig).
 */
export default class extends Controller {
    static values = { brands: Array, secretField: String, revealField: String };

    initialize() {
        this.onPreConnect = this.onPreConnect.bind(this);
        this.onChange = this.onChange.bind(this);
    }

    connect() {
        this.element.addEventListener('autocomplete:pre-connect', this.onPreConnect);
        this.element.addEventListener('change', this.onChange);
        this.showAutomaticTimes();
    }

    disconnect() {
        this.element.removeEventListener('autocomplete:pre-connect', this.onPreConnect);
        this.element.removeEventListener('change', this.onChange);
    }

    onChange() {
        this.showAutomaticTimes();
    }

    showAutomaticTimes() {
        if (this.secretFieldValue === '') {
            return;
        }

        const fields = [...this.element.querySelectorAll('input')];
        const secret = fields.find((field) => field.name === this.secretFieldValue);
        const chosen = fields.find((field) => field.name === this.revealFieldValue && field.checked);
        const above = secret?.checked ? (chosen?.value ?? '') : 'public';

        for (const row of this.element.querySelectorAll('[data-event-wizard-puzzles-row]')) {
            const line = row.querySelector('[data-event-wizard-puzzles-automatic-at]');
            const own = row.querySelector('[data-event-wizard-puzzles-override-choice]')?.value ?? '';

            if (line) {
                line.hidden = (own !== '' ? own : above) !== 'automatic';
            }
        }
    }

    onPreConnect(event) {
        if (event.target?.dataset?.timeFormAutocompleteTarget !== 'brand') {
            return;
        }

        // The brand picker's own stand-in for a typed brand a refused submit brought back stays - without an option
        // Tom Select drops the value, and with it the puzzle (time_form_autocomplete_controller.js _onBrandConnect())
        const standIns = (event.detail.options.options || []).filter((option) => option.standIn === true);
        event.detail.options.options = [...this.brandsValue, ...standIns];
    }

    another(event) {
        const row = event.currentTarget.closest('[data-event-wizard-puzzles-row]');
        const template = row?.querySelector('template[data-event-wizard-puzzles-slot]');

        if (!template) {
            return;
        }

        event.preventDefault();
        template.replaceWith(template.content.cloneNode(true));
        row.querySelectorAll('[data-event-wizard-puzzles-pick]').forEach((element) => { element.hidden = false; });
    }
}
