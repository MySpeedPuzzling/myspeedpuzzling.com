/**
 * Something was changed from a row of a library's list (lent, returned, added, taken off and brought back): the row stays at its
 * height on the screen, whatever grew or went above it. The filters above a list get a choice more with the first puzzle that is
 * lent, a message comes, a box becomes one card. Used where the page loads itself again (stay_in_place.js), by a big list
 * (far_rows.js), and where one card is drawn anew (collection_filter_controller.js).
 *
 * The row is the one that was tapped last, as long as it is on the screen, else the first one below the head of the page.
 */
import { keyOfRow } from './row_data.js';
import { keepsPlaceOnce } from './scroll_anchoring.js';

const ROW = '[data-collection-filter-target~="item"], [data-collection-filter-target~="box"]';

let tapped = null;

const isThere = (row) => row.getClientRects().length > 0;
// A box has no id of its own on the page. The same puzzle can stand in a list twice, borrowed and owned
const nameOf = (row) => row.id || `box ${row.dataset.boxId}`;
const holds = (box, puzzle) => {
    try {
        return JSON.parse(box.dataset.boxPuzzles ?? '[]').includes(puzzle);
    } catch {
        return false;
    }
};

export function installHeldRow(doc = document) {
    // Before anything that ends the tap. Its window stands outside the list: what is tapped there is not another row
    doc.addEventListener('click', ({ target }) => {
        const row = target.closest?.(ROW);

        if (row) tapped = nameOf(row);
    }, true);
}

/** Everything above this is behind the head of the page */
export const headOf = (doc) => Math.max(0, doc.querySelector('header.sticky-top')?.getBoundingClientRect().bottom ?? 0);

/**
 * What stands on the screen of a list, the row to hold first, then those after it, then those before it
 *
 * @returns {{ name: string, key: string|undefined, puzzle: string|undefined, box: string|undefined, top: number }[]}
 */
export function seenRows(list, win = window) {
    const head = headOf(list.ownerDocument);
    const seen = [...list.querySelectorAll(ROW)].filter(isThere)
        .map((row) => ({ name: nameOf(row), key: keyOfRow(row.dataset), puzzle: row.dataset.puzzleId, box: row.dataset.boxId, ...measured(row) }))
        .filter(({ top, bottom }) => bottom > head && top < win.innerHeight)
        // A sort is painted first, the page's own order follows
        .sort((a, b) => a.top - b.top);
    const first = Math.max(0, seen.findIndex(({ name }) => name === tapped));

    return [...seen.slice(first), ...seen.slice(0, first).reverse()].map(({ bottom, ...row }) => row);
}

const measured = (row) => {
    const { top, bottom } = row.getBoundingClientRect();

    return { top, bottom };
};

/** How far the page has to go so that the row stands where it stood; 0 = it does, or nothing of what was seen is there any more */
export function offRow(seen, list) {
    const rows = [...list.querySelectorAll(ROW)].filter(isThere);
    const [first] = seen;

    for (const { name, top } of seen) {
        const row = rows.find((one) => nameOf(one) === name);

        if (row !== undefined) return row.getBoundingClientRect().top - top;

        // It is in its box now: the card of the box takes its place, but not behind the head
        const box = name === first.name && first.puzzle !== undefined ? rows.find((one) => holds(one, first.puzzle)) : undefined;

        if (box !== undefined) return box.getBoundingClientRect().top - Math.max(top, headOf(list.ownerDocument));
    }

    return 0;
}

/** For a change on the page that is done at once. Of a big list that begins above the screen its window keeps the row (rows_window.js) */
export function holdRow(list, change) {
    const keepsItself = [...list.querySelectorAll('[data-keeps-place]')].some((rows) => rows.getBoundingClientRect().top < 0);
    const seen = keepsItself ? [] : seenRows(list);

    change();

    const off = offRow(seen, list);

    if (Math.abs(off) >= 1) {
        keepsPlaceOnce();
        window.scrollBy({ top: off, behavior: 'instant' });
    }
}
