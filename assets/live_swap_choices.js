// What a visitor chose inside a live-swapped table area (the public league page's division tabs, its "How scoring
// works" and the grid's sideways scroll - templates/league/_tables.html.twig) survives the swap. Shared by the two DOM
// adapters of assets/standing_live.js: the standing/league page controller and the embed.
//
// A radio's checked state and a <details>' open state live partly in properties, partly in attributes: before the
// fresh HTML is compared with what the page shows, both sides get the visitor's choices as attributes - an unchanged
// table stays unchanged (no swap, no "Updated at"), a changed one comes in with the same tab and the same open parts.

import { EDGE_CLASSES, placeOf, putBack } from './league_grid.js';

/**
 * The <details> of a table part by what they are: the table they stand in, their kind (its data attribute) and, for an
 * unfolded team of the phone rows, its name - never their order: rows change places and a block that is not always there
 * ("Also listed") shifts the others. Two of the same (two teams of one name) are told apart by their number.
 */
function detailsByKey(container) {
    const known = new Map();

    container.querySelectorAll('details').forEach((details) => {
        const what = [
            details.closest('[data-league-table]')?.id ?? '',
            details.getAttributeNames().filter((name) => name.startsWith('data-')).sort().join(' '),
            details.hasAttribute('data-league-row-fold') ? details.querySelector('[data-league-team]')?.textContent.trim() ?? '' : '',
        ].join('|');
        let number = 1;

        while (known.has(`${what}|${number}`)) {
            number++;
        }

        known.set(`${what}|${number}`, details);
    });

    return known;
}

/** Sets or takes away a boolean attribute - always as the last one, so two equal parts serialise equally */
function markLast(element, name, on) {
    element.removeAttribute(name);

    if (on) {
        element.setAttribute(name, '');
    }
}

/**
 * Writes the current choices of `current` as attributes onto `current` itself and onto `next` (a parsed element of
 * the fresh answer). Radios are matched by id, <details> by what they are (detailsByKey()).
 */
export function carryChoices(current, next) {
    const radios = [...current.querySelectorAll('input[type="radio"]')];
    const chosen = new Set(radios.filter((radio) => radio.checked));
    const freshRadios = [...next.querySelectorAll('input[type="radio"]')];

    radios.forEach((radio) => {
        markLast(radio, 'checked', chosen.has(radio));
        // Taking the attribute away may have unchecked a radio nobody touched yet
        radio.checked = chosen.has(radio);
    });

    chosen.forEach((radio) => {
        const twin = radio.id === '' ? undefined : freshRadios.find((fresh) => fresh.id === radio.id);

        if (twin !== undefined) {
            freshRadios.filter((fresh) => fresh.name === twin.name).forEach((fresh) => markLast(fresh, 'checked', fresh === twin));
        }
    });
    freshRadios.filter((fresh) => fresh.hasAttribute('checked')).forEach((fresh) => markLast(fresh, 'checked', true));

    const details = detailsByKey(current);
    details.forEach((element) => markLast(element, 'open', element.open));
    detailsByKey(next).forEach((element, key) => markLast(element, 'open', details.get(key)?.open === true));

    // The grids' "there is more to this side" classes (league_grid.js) are the browser's, not a change of the table
    const grids = [...current.querySelectorAll('[data-league-grid]')];
    next.querySelectorAll('[data-league-grid]').forEach((grid, index) => {
        const marks = EDGE_CLASSES.filter((name) => grids[index]?.classList.contains(name));
        // Last and in one order on both sides, so equal tables serialise equally
        [grid, grids[index]].forEach((element) => {
            if (element) {
                element.className = [...[...element.classList].filter((name) => !EDGE_CLASSES.includes(name)), ...marks].join(' ');
            }
        });
    });
}

/**
 * Remembers the scroll of the scrolling parts (`selector`) of `container`, sideways and down (a long league table scrolls
 * in its own box); the returned function puts it back after the swap - for a grid whose tab is closed when it is opened
 * again. A grid that had its opening scroll does not get another one, one never opened still gets its first
 * (league_grid.js).
 */
export function keepScroll(container, selector = '[data-league-grid]') {
    const kept = [...container.querySelectorAll(selector)].map(placeOf);

    return () => {
        container.querySelectorAll(selector).forEach((element, index) => {
            if (kept[index] !== undefined) {
                putBack(element, kept[index]);
            }
        });
    };
}
