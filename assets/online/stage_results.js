/**
 * The stage's scene "Results" (docs/features/online-competitions/venue-parts.md §3 "Scenes"): the first places of the live
 * board, the same on every compete page (stage_panel.js) and on the hosts' own preview (online_stage_controller.js).
 * The board's own rules hold: official and just finished results only - what waits for a host is not on the stage -, at most
 * RESULTS_ROWS, and a row with somebody the page cannot name (blocked, not known yet) is left out, the places around it keep
 * their numbers. No DOM at import (tests/online-stage-harness.mjs).
 *
 * Extra time (docs/features/online-competitions/extra-time.md): a row the board marks `inExtraTime` carries the
 * "Extra time" tag, and the rows stand in the four groups of the official ranking (official_results_ranking.js
 * compareResults(): finished, finished in the extra time, not finished, not finished after keeping going) - the board
 * ranks them so already; the stage keeps that order whatever it is handed. The places stay the board's.
 */

import { formatClock } from './round_state.js';
import { compareResults } from '../official_results_ranking.js';

export const RESULTS_ROWS = 10;
const SHOWN = ['official', 'just_now'];

/**
 * @param {object|null} board   OnlineBoard::forPages()
 * @param {function(string): ({name: string}|null)} person
 * @returns {{place: string, who: string, time: string, extraTime?: true}[]}
 */
export function stageResults(board, person) {
    const shown = [];
    // The official ranking's order (the board's own order inside a group): a result in the extra time never above one
    // within the limit
    const result = (row) => (Number.isFinite(row?.seconds) ? { seconds: row.seconds } : (Number.isFinite(row?.pieces) ? { piecesPlaced: row.pieces } : null));
    const rows = (Array.isArray(board?.rows) ? board.rows : [])
        .map((row, index) => ({ row, index }))
        .sort((a, b) => compareResults(result(a.row), result(b.row), a.row?.inExtraTime === true, b.row?.inExtraTime === true) || a.index - b.index)
        .map(({ row }) => row);

    for (const row of rows) {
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
            ...(row.inExtraTime === true ? { extraTime: true } : {}),
        });
    }

    return shown;
}

/**
 * The Live scene's newest finish: of the rows shown, the one the page met last - by `seen` (who → the number of the board
 * that first had them, 0 = the first board the page read: nobody's news). Null: none new since the page came
 *
 * @param {{who: string}[]} rows
 * @param {Map<string, number>|null} seen
 * @returns {string|null} the row's `who`
 */
export function newestRow(rows, seen) {
    let newest = null;
    let at = 0;

    for (const row of rows) {
        const met = seen?.get(row.who) ?? 0;

        if (met > at) {
            newest = row.who;
            at = met;
        }
    }

    return newest;
}

/**
 * `<ol>` of the rows, or the line that says there are none yet. Names as text only. `block`: the BEM block of the page;
 * `newest`: the `who` of the row to mark (the Live scene) - a class and `aria-current`, nothing else changes; `extraTime`:
 * the tag's word for a row in the extra time (none = no tag)
 */
export function drawStageResults(doc, rows, { block, empty, newest = null, extraTime = null }) {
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
    rows.forEach(({ place, who, time, extraTime: inExtraTime }) => {
        const item = make('li', 'result');

        if (newest !== null && who === newest) {
            item.className += ` ${block}__result--newest`;
            item.setAttribute('aria-current', 'true');
        }

        const name = make('span', 'who', who);

        if (inExtraTime === true && typeof extraTime === 'string' && extraTime !== '') {
            name.append(make('span', 'tag', extraTime));
        }

        item.append(make('span', 'place', place), name, make('span', 'time', time));
        list.append(item);
    });

    return list;
}
