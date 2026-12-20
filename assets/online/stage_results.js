/**
 * The stage's scene "Results" (docs/features/online-competitions/venue-parts.md §3 "Scenes"): the first places of the live
 * board, the same on every compete page (stage_panel.js) and on the hosts' own preview (online_stage_controller.js).
 * The board's own rules hold: official and just finished results only - what waits for a host is not on the stage -, at most
 * RESULTS_ROWS, and a row with somebody the page cannot name (blocked, not known yet) is left out, the places around it keep
 * their numbers. No DOM at import (tests/online-stage-harness.mjs).
 */

import { formatClock } from './round_state.js';

export const RESULTS_ROWS = 10;
const SHOWN = ['official', 'just_now'];

/**
 * @param {object|null} board   OnlineBoard::forPages()
 * @param {function(string): ({name: string}|null)} person
 * @returns {{place: string, who: string, time: string}[]}
 */
export function stageResults(board, person) {
    const shown = [];

    for (const row of Array.isArray(board?.rows) ? board.rows : []) {
        if (shown.length >= RESULTS_ROWS) {
            break;
        }

        if (!Array.isArray(row?.ids) || !SHOWN.includes(row.state)) {
            continue;
        }

        const names = row.ids.map((id) => person(id)?.name ?? null);

        if (names.some((name) => typeof name !== 'string' || name === '')) {
            continue;
        }

        shown.push({
            place: Number.isFinite(row.place) ? String(row.place) : '',
            who: names.join(' + '),
            time: Number.isFinite(row.seconds) ? formatClock(row.seconds * 1000) : '',
        });
    }

    return shown;
}

/** `<ol>` of the rows, or the line that says there are none yet. Names as text only. `block`: the BEM block of the page */
export function drawStageResults(doc, rows, { block, empty }) {
    const make = (tag, element, text = null) => {
        const node = doc.createElement(tag);
        node.className = `${block}__${element}`;

        if (text !== null) {
            node.textContent = text;
        }

        return node;
    };

    if (rows.length === 0) {
        return make('p', 'empty', empty);
    }

    const list = make('ol', 'results');
    rows.forEach(({ place, who, time }) => {
        const item = make('li', 'result');
        item.append(make('span', 'place', place), make('span', 'who', who), make('span', 'time', time));
        list.append(item);
    });

    return list;
}
