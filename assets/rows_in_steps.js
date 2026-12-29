import { session } from '@hotwired/turbo';
import { announce } from './live_region.js';
import { fromKeyboard, welcomeRow } from './new_rows.js';
import { chooseTranslation } from './translation_choice.js';

/**
 * A long list whose rows are all in the page already (the library's lists, templates/_rows_in_steps.html.twig): 50 are
 * shown, "Show 50 more" and "Show all" bring the rest without asking the server, so the search, the filters and the sorts
 * of collection_filter_controller.js still know every row.
 *
 * A row that waits has the class `row-waits`, never an inline `display`: that one says "the filters hide it", and "Total
 * found", "Select all" and the loans read it. The server's first answer marks no row - `.rows-in-steps` (_show-more.scss)
 * keeps what comes after the first 50 out of sight until lay() has run, and only where scripts run.
 *
 * A step is counted in rows (a closed box is one), the words count puzzles, like "Total found".
 *
 * Back loads the page again and Turbo puts it back where it was scrolled: how many rows were shown is kept per history
 * entry (Turbo's restoration identifier), else the place would not be there.
 */
export const ROWS_IN_A_STEP = 50;

const WAITS = 'row-waits';

export class RowsInSteps {
    constructor(end) {
        this.end = end;
        this.limit = this.kept() ?? ROWS_IN_A_STEP;
        this.rows = [];
    }

    // By the address of the moment: the filters are in it (collection_filter_controller.js)
    get key() {
        return `msp-rows-in-steps:${session.restorationIdentifier}:${location.pathname}${location.search}`;
    }

    /** The rows that match, in the order a person sees them: [{ cards: [element, …], puzzles: 1 }, …] */
    lay(rows, others) {
        this.rows = rows;
        others.forEach((card) => card.classList.remove(WAITS));
        rows.forEach(({ cards }, index) => {
            cards.forEach((card) => card.classList.toggle(WAITS, index >= this.limit));
        });
        this.write();
    }

    /** The same words for a list whose rows are not all in the page (far_rows.js): [{ puzzles }, …] */
    count(rows) {
        this.rows = rows;
        this.write();
    }

    raise(limit) {
        this.limit = limit;
        this.keep();
    }

    /** What a screen reader hears after a step */
    get words() {
        return this.end.hidden ? this.end.dataset.allCame : this.part('count').textContent;
    }

    /** Another filter or sort is another list: from its start */
    startAgain() {
        this.limit = ROWS_IN_A_STEP;
        this.keep();
    }

    more(event) {
        this.grow(this.limit + ROWS_IN_A_STEP, event);
    }

    all(event) {
        this.grow(Infinity, event);
    }

    grow(limit, event) {
        const first = this.rows[this.limit];

        this.raise(limit);
        this.lay(this.rows, []);

        if (first?.cards[0] !== undefined) {
            welcomeRow(first.cards[0], fromKeyboard(event));
        }

        announce(this.words);
    }

    write() {
        const waiting = this.rows.slice(this.limit);
        const total = puzzlesOf(this.rows);
        const step = JSON.parse(this.end.dataset.step);
        const all = this.part('all');

        this.end.hidden = waiting.length === 0;
        this.part('label').textContent = chooseTranslation(step.message, puzzlesOf(waiting.slice(0, ROWS_IN_A_STEP)), step.locale);
        this.part('count').textContent = this.end.dataset.count.replace('%shown%', String(total - puzzlesOf(waiting))).replace('%total%', String(total));

        if (all !== null) {
            all.hidden = waiting.length <= ROWS_IN_A_STEP;
        }
    }

    part(name) {
        return this.end.querySelector(`[data-show-more-${name}]`);
    }

    kept() {
        try {
            const kept = sessionStorage.getItem(this.key);

            return kept === null ? null : (kept === 'all' ? Infinity : Number(kept) || null);
        } catch {
            return null;
        }
    }

    keep() {
        try {
            if (this.limit === ROWS_IN_A_STEP) {
                sessionStorage.removeItem(this.key);
            } else {
                sessionStorage.setItem(this.key, this.limit === Infinity ? 'all' : String(this.limit));
            }
        } catch {
            // Blocked storage: Back shows the first rows
        }
    }
}

const puzzlesOf = (rows) => rows.reduce((sum, row) => sum + row.puzzles, 0);
