import { Controller } from '@hotwired/stimulus';
import { ListFilterPills, writeCount } from '../list_filter_pills.js';
import { chosenSort, markSort } from '../list_sort.js';
import { sayNothingFound } from '../nothing_found.js';

/*
 * The partner finder page (docs/features/partner-finder.md, "Part A as built"): filters and sorts the rows the server
 * rendered - no request of its own. Each row carries
 *   data-kinds      "pair" / "team" (somebody on their own) or "group", space separated
 *   data-country    lower-case country code
 *   data-strengths  preset values and "c:<hash>" of folded custom chips, space separated
 *   data-order      the server's order (newest first)
 *   data-median500 / data-median1000   median seconds, empty when unknown (or a private player)
 *   data-distance   members only: distance from the viewer's speed, empty when unknown
 * The own listing stands above the list and is never filtered.
 *
 * The switch and the fields in the sheet hold what is chosen, the pills show it (list_filter_pills.js). The kind is no pill, it
 * stands in sight. With few listings there is nothing above the rows: every target but `row` and `list` can be missing.
 */
export default class extends Controller {
    static targets = ['row', 'list', 'noMatch', 'place', 'count', 'kind', 'country', 'strength', 'sortChoice'];

    static values = { member: Boolean };

    connect() {
        this.pills = this.hasPlaceTarget ? new ListFilterPills(this.placeTarget) : null;
        this.filter();
    }

    get kind() {
        return this.kindTargets.find((button) => button.getAttribute('aria-pressed') === 'true')?.dataset.kind ?? 'all';
    }

    get country() {
        return this.hasCountryTarget ? this.countryTarget.value : '';
    }

    get strength() {
        return this.strengthTargets.find((choice) => choice.checked)?.value ?? '';
    }

    pickKind(event) {
        this.pressKind(event.currentTarget.dataset.kind);
        this.filter();
    }

    // The × of a pill
    removeFilter(event) {
        this.empty(event.params.filter);
        this.filter();
    }

    // Every filter and the switch, never the order
    clearFilters() {
        this.pressKind('all');
        this.empty('country');
        this.empty('strength');
        this.filter();
    }

    sort(event) {
        markSort(this.sortChoiceTargets, event.currentTarget.dataset.sort);
        this.reorder();
    }

    pressKind(kind) {
        this.kindTargets.forEach((button) => button.setAttribute('aria-pressed', button.dataset.kind === kind ? 'true' : 'false'));
    }

    empty(key) {
        if (key === 'strength') {
            this.strengthTargets.forEach((choice) => { choice.checked = choice.value === ''; });
        } else if (this.hasCountryTarget) {
            this.countryTarget.tomselect?.setValue('', true);
            this.countryTarget.value = '';
        }
    }

    filter() {
        const { kind, country, strength } = this;
        let shown = 0;

        this.rowTargets.forEach((row) => {
            const kinds = (row.dataset.kinds || '').split(' ');
            const strengths = (row.dataset.strengths || '').split(' ');
            const visible = (kind === 'all' || kinds.includes(kind))
                && (country === '' || row.dataset.country === country)
                && (strength === '' || strengths.includes(strength));

            row.hidden = !visible;

            if (visible) {
                shown++;
            }
        });

        const on = [];

        if (country !== '') on.push({ key: 'country', value: country });
        if (strength !== '') on.push({ key: 'strength', value: strength });

        this.pills?.show(on, { found: shown });

        // A screen reader hears a new number only
        if (this.hasCountTarget && this.shown !== shown) {
            writeCount(this.countTarget, shown);
        }

        this.shown = shown;

        if (this.hasNoMatchTarget) {
            sayNothingFound(this.noMatchTarget, { filters: on.length + (kind === 'all' ? 0 : 1) });
            this.noMatchTarget.hidden = shown > 0 || this.rowTargets.length === 0;
        }
    }

    reorder() {
        if (!this.hasListTarget) {
            return;
        }

        const mode = chosenSort(this.sortChoiceTargets);
        const rows = [...this.rowTargets];

        rows.sort((a, b) => {
            let difference = 0;

            if (mode === 'fastest') {
                // Median 500 first; somebody with 1000 times only after everybody with 500 times; nothing known last
                difference = compareNumbers(number(a.dataset.median500), number(b.dataset.median500))
                    || compareNumbers(number(a.dataset.median1000), number(b.dataset.median1000));
            } else if (mode === 'closest' && this.memberValue) {
                difference = compareNumbers(number(a.dataset.distance), number(b.dataset.distance));
            }

            return difference || compareNumbers(number(a.dataset.order), number(b.dataset.order));
        });

        rows.forEach((row) => this.listTarget.appendChild(row));
    }
}

function number(value) {
    return value === undefined || value === '' ? null : Number(value);
}

// Unknown values last
function compareNumbers(a, b) {
    if (a === b) {
        return 0;
    }

    if (a === null) {
        return 1;
    }

    if (b === null) {
        return -1;
    }

    return a - b;
}
