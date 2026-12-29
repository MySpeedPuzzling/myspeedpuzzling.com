import { sayNothingFound } from './nothing_found.js';
import { chooseTranslation } from './translation_choice.js';

/**
 * The pills above a list filtered in the browser (templates/filters/_list.html.twig): they show what the fields in the sheet
 * hold, never the other way round. Every pill that is off is in the page; what a filter looks like once it is on waits in a
 * `<template>` per value, and is drawn from it - a page that comes back from a copy is drawn anew, not twice.
 *
 * on: [{ key, value, fill }, ...] in any order - `value` the template's, `fill` what stands in its words: { '%filter%': 'Trefl' }
 */
export class ListFilterPills {
    constructor(place) {
        this.place = place;
        this.bar = place.querySelector('.filter-bar');
        this.idle = [...this.bar.querySelectorAll('[data-filter-pill]')];
        this.kept = new Set(this.idle.filter((pill) => pill.dataset.offered === 'no').map((pill) => pill.dataset.filterPill));
        this.drawn = null;
    }

    get keys() {
        return this.idle.map((pill) => pill.dataset.filterPill);
    }

    /** Whether a filter can take something away: one that cannot has no pill, unless it is on */
    offer(key, offered) {
        if (offered === !this.kept.has(key)) {
            return;
        }

        if (offered) {
            this.kept.delete(key);
        } else {
            this.kept.add(key);
        }

        this.drawn = null;
    }

    // found: null = nobody knows the whole list (yet), so no number is said
    show(on, { found }) {
        const drawn = JSON.stringify(on);
        const changed = drawn !== this.drawn;

        if (changed) {
            this.drawn = drawn;
            this.draw(on);
        }

        this.place.classList.toggle('is-filtered', on.length > 0);
        this.place.classList.toggle('finds-nothing', found === 0);
        if (found !== null) this.place.querySelectorAll('.filter-sheet [data-filter-words]').forEach((element) => writeCount(element, found));
        this.place.querySelectorAll('.filter-sheet-foot .filter-clear').forEach((button) => { button.disabled = on.length === 0; });

        // Last: a pressed "Clear all" is out of sight by now, and the focus goes back into the row
        if (changed) {
            this.place.dispatchEvent(new CustomEvent('list-filter-pills:drawn'));
        }
    }

    draw(on) {
        const held = this.bar.contains(document.activeElement) ? document.activeElement.closest('[aria-pressed]')?.dataset.filterKeyOf : undefined;

        this.bar.querySelectorAll('[data-filter-drawn]').forEach((pill) => pill.remove());

        const keys = this.keys;
        const pills = [...on].sort((a, b) => keys.indexOf(a.key) - keys.indexOf(b.key)).map((chosen) => this.pill(chosen)).filter((pill) => pill !== null);
        this.bar.querySelector('#filter-all').after(...pills);

        const chosen = new Map(keys.map((key) => [key, pills.filter((pill) => pill.dataset.filterDrawn === key)]));

        this.idle.forEach((pill) => {
            const key = pill.dataset.filterPill;
            const offered = !this.kept.has(key) || chosen.get(key).length > 0;

            pill.hidden = !offered || chosen.get(key).length > 0;
            this.part(key, offered, chosen.get(key));
        });

        // Nothing to filter: no "Filters" either
        this.bar.hidden = this.idle.every((pill) => pill.hidden) && pills.length === 0;
        this.count(on.length);

        if (held !== undefined) {
            this.bar.querySelector(`[data-filter-key-of="${held}"]:not([hidden])`)?.focus({ preventScroll: true });
        }
    }

    pill({ key, value, fill }) {
        const template = [...this.bar.querySelectorAll('template[data-filter-state]')]
            .find((candidate) => candidate.dataset.filterState === key && candidate.dataset.value === value);

        if (template === undefined) {
            return null;
        }

        const pill = template.content.firstElementChild.cloneNode(true);
        pill.dataset.filterDrawn = key;

        Object.entries(fill ?? {}).forEach(([placeholder, words]) => {
            pill.querySelectorAll('.filter-pill-words').forEach((element) => { element.textContent = element.textContent.replace(placeholder, () => words); });
            pill.querySelectorAll('[aria-label]').forEach((element) => { element.setAttribute('aria-label', element.getAttribute('aria-label').replace(placeholder, () => words)); });
        });

        return pill;
    }

    // The filter in the sheet: its icon, and what is chosen at the end of a line
    part(key, offered, pills) {
        const part = this.place.querySelector(`[data-filter-part="${key}"]`);

        if (part === null) {
            return;
        }

        part.hidden = !offered;

        const line = part.querySelector(':scope > .filter-line');
        const value = line?.querySelector('.filter-line-value') ?? null;

        line?.querySelector('.own-icon')?.classList.toggle('own-icon--on', pills.length > 0);

        if (value !== null) {
            value.dataset.any ??= value.textContent;
            value.textContent = pills.length > 0 ? pills[0].querySelector('.filter-pill-words').textContent : value.dataset.any;
            value.classList.toggle('filter-line-value--on', pills.length > 0);
        }
    }

    count(on) {
        this.bar.querySelectorAll('[data-filters-on]').forEach((element) => { element.hidden = on === 0; });
        this.bar.querySelector('.filter-pill-count').textContent = String(on);
        writeCount(this.bar.querySelector('[data-filters-on][data-filter-words]'), on);
    }
}

/** The words of a number of puzzles, chosen like the server chooses them */
export function writeCount(element, count) {
    const words = element.dataset.filterWords;

    if (words === undefined) {
        element.textContent = String(count);

        return;
    }

    const { message, locale } = JSON.parse(words);
    element.textContent = (chooseTranslation(message, count, locale) ?? String(count)).replaceAll(/%(?:formatted_count|number)%/g, String(count));
}

/**
 * "12 of 214 puzzles" while filters are on (data-filter-words-of: "%found% of %count%[ puzzles]"). What stands in [ ] is only heard
 * on a computer: the title above says it already, and "Clear all" needs the room beside the pills
 */
export function writeCountOf(element, count, total) {
    const [before, unit, after] = element.dataset.filterWordsOf.replace('%found%', () => String(count)).replace('%count%', () => String(total)).split(/[[\]]/);
    const said = document.createElement('span');
    said.className = 'filter-count-unit';
    said.textContent = unit;
    element.replaceChildren(before, said, after);
}

/**
 * Nothing is left: because of the filters, of what was typed, or of both (_list_nothing_found.html.twig) - or a reason of the
 * list's own (`why`)
 */
export function sayWhyNothing(element, { filters, query, why = null }) {
    why ??= query === '' ? 'filters' : (filters === 0 ? 'search' : 'both');

    element.querySelectorAll('[data-nothing-because]').forEach((block) => {
        block.hidden = block.dataset.nothingBecause !== why;

        if (!block.hidden) {
            sayNothingFound(block, { filters, query });
        }
    });
}
