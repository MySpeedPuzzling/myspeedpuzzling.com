import { Controller } from '@hotwired/stimulus';
import { fromKeyboard, welcomeRow } from '../new_rows.js';
import { chooseTranslation } from '../translation_choice.js';

const STORAGE_KEY = 'insights-pairs-compare';
const FOUND_LIMIT = 8;

/**
 * Insights "Pairs and teams" (templates/insights/frames/pairs.html.twig):
 * - the lists show the latest line-ups, "Show 10 more" the next ones (all of them are in the page);
 * - the search field finds any pair or team by its name or by anybody in it, and narrows the people to set up a team from;
 * - "Compare with your solo paces" shows the percentages and expected times - off until switched on, remembered on this
 *   device.
 */
export default class extends Controller {
    static targets = ['row', 'more', 'compare', 'search', 'person', 'peopleTitle', 'found', 'noMatch'];
    static values = { step: { type: Number, default: 10 }, first: { type: Number, default: 5 }, moreLabel: Object, fewerLabel: String };

    connect() {
        // No switch while there is no list to compare - the server shows the rest
        if (this.hasCompareTarget) {
            this.showComparison(read() === '1');
        }
    }

    compare() {
        const on = this.compareTarget.checked;

        this.showComparison(on);
        write(on ? '1' : '0');
    }

    showComparison(on) {
        this.element.classList.toggle('is-comparing', on);
        this.compareTarget.checked = on;
    }

    more(event) {
        const { currentTarget, params } = event;
        const rows = this.rowTargets.filter((row) => row.dataset.list === params.list);
        const shown = rows.filter((row) => !row.hidden).length;
        const next = shown >= rows.length ? this.firstValue : Math.min(rows.length, shown + this.stepValue);

        rows.forEach((row, index) => {
            row.hidden = index >= next;
        });

        const left = rows.length - next;
        currentTarget.querySelector('[data-show-rest-label]').textContent = left > 0
            ? chooseTranslation(this.moreLabelValue.message, Math.min(left, this.stepValue), this.moreLabelValue.locale)
            : this.fewerLabelValue;
        currentTarget.classList.toggle('is-open', left === 0);

        if (next > shown) {
            welcomeRow(rows[shown], fromKeyboard(event));
        }
    }

    search() {
        const words = normalise(this.searchTarget.value).split(/\s+/).filter((word) => word !== '');
        const matches = (element) => {
            const name = normalise(element.dataset.name ?? '');

            return words.every((word) => name.includes(word));
        };
        const lineUps = words.length > 0 ? this.rowTargets.filter(matches) : [];
        let people = 0;

        this.foundTarget.replaceChildren(...lineUps.slice(0, FOUND_LIMIT).map((row) => {
            const copy = row.cloneNode(true);
            copy.hidden = false;
            copy.removeAttribute('data-insights-pairs-target');

            return copy;
        }));
        this.foundTarget.hidden = lineUps.length === 0;

        this.personTargets.forEach((person) => {
            // Somebody ticked stays in sight whatever is typed next
            person.hidden = !matches(person) && !person.querySelector('input').checked;
            people += person.hidden ? 0 : 1;
        });

        this.peopleTitleTargets.forEach((title) => {
            title.hidden = people === 0;
        });

        this.noMatchTarget.hidden = words.length === 0 || lineUps.length > 0 || people > 0;
    }

    /** The people arrive after the field was already filled in */
    personTargetConnected() {
        if (this.hasSearchTarget && this.searchTarget.value !== '') {
            this.search();
        }
    }

    picked({ currentTarget, params }) {
        const boxes = [...currentTarget.querySelectorAll('input[type="checkbox"]')];
        const full = boxes.filter((box) => box.checked).length >= params.max;

        boxes.forEach((box) => {
            box.disabled = full && !box.checked;
        });

        currentTarget.requestSubmit();
    }
}

function normalise(text) {
    return text.normalize('NFD').replace(/[\u0300-\u036f]/g, '').toLowerCase().trim();
}

function read() {
    try {
        return window.localStorage.getItem(STORAGE_KEY);
    } catch {
        return null;
    }
}

function write(value) {
    try {
        window.localStorage.setItem(STORAGE_KEY, value);
    } catch {
        // Private mode or storage switched off: the switch works for this page only
    }
}
