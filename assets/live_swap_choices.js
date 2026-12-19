// What a visitor chose inside a live-swapped table area (the public league page's division tabs, its "How scoring
// works" and the grid's sideways scroll - templates/league/_tables.html.twig) survives the swap. Shared by the two DOM
// adapters of assets/standing_live.js: the standing/league page controller and the embed.
//
// A radio's checked state and a <details>' open state live partly in properties, partly in attributes: before the
// fresh HTML is compared with what the page shows, both sides get the visitor's choices as attributes - an unchanged
// table stays unchanged (no swap, no "Updated at"), a changed one comes in with the same tab and the same open parts.

import { EDGE_CLASSES, isOpened, markOpened } from './league_grid.js';

/** An unfolded team of the phone rows is found by its name (rows change places); every other <details> by its order */
const foldName = (details) => details.querySelector('[data-league-team]')?.textContent.trim() ?? '';
const tableName = (details) => details.closest('[data-league-table]')?.id ?? '';

/**
 * Writes the current choices of `current` as attributes onto `current` itself and onto `next` (a parsed element of
 * the fresh answer). Radios are matched by id, <details> by their order (a team's row by its table and name).
 */
export function carryChoices(current, next) {
    current.querySelectorAll('input[type="radio"]').forEach((radio) => {
        radio.toggleAttribute('checked', radio.checked);

        if (radio.checked && radio.id !== '') {
            const twin = next.querySelector(`input[type="radio"][id="${CSS.escape(radio.id)}"]`);

            if (twin !== null) {
                // toggleAttribute keeps an attribute that is there in its place - the serialised HTML stays comparable
                next.querySelectorAll(`input[type="radio"][name="${CSS.escape(twin.name)}"]`).forEach((other) => other.toggleAttribute('checked', other === twin));
            }
        }
    });

    const ordered = 'details:not([data-league-row-fold])';
    const open = [...current.querySelectorAll(ordered)].map((details) => details.open);
    current.querySelectorAll('details').forEach((details) => details.toggleAttribute('open', details.open));
    next.querySelectorAll(ordered).forEach((details, index) => details.toggleAttribute('open', open[index] === true));

    const unfolded = new Set([...current.querySelectorAll('[data-league-row-fold][open]')].map((details) => `${tableName(details)}|${foldName(details)}`));
    next.querySelectorAll('[data-league-row-fold]').forEach((details) => details.toggleAttribute('open', unfolded.has(`${tableName(details)}|${foldName(details)}`)));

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
 * in its own box); the returned function puts it back after the swap. A grid that had its opening scroll does not get
 * another one (league_grid.js).
 */
export function keepScroll(container, selector = '[data-league-grid]') {
    const positions = [...container.querySelectorAll(selector)].map((element) => ({ left: element.scrollLeft, top: element.scrollTop, opened: isOpened(element) }));

    return () => {
        container.querySelectorAll(selector).forEach((element, index) => {
            const position = positions[index];

            if (position === undefined) {
                return;
            }

            if (position.opened) {
                markOpened(element);
            }

            if (position.left) {
                element.scrollLeft = position.left;
            }

            if (position.top) {
                element.scrollTop = position.top;
            }
        });
    };
}
