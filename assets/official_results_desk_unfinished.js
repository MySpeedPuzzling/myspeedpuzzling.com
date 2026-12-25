/**
 * The results desk's "Didn't finish" (results-desk.md "Didn't finish"): ONE option with a Missing / Placed switch, like
 * the live entry's (official_results_missing.js - the same per-device preference), and what the result counts as in
 * the league of a league night. Pure - tests/live-results-harness.mjs runs it under node.
 *
 * The value saved is always `piecesPlaced`; a count typed as missing is read with typedPieces().
 */

import { MISSING } from './official_results_missing.js';

function key(id) {
    return String(id).toLowerCase();
}

function known(pieces) {
    return Number.isInteger(pieces) && pieces > 1;
}

/**
 * What a field shows for a saved count of pieces placed in `mode` - missing = pieces − placed while the puzzle's piece
 * count is known, else the placed count as stored ('' for none).
 */
export function shownCount(placed, mode, pieces) {
    if (!Number.isInteger(placed)) {
        return '';
    }

    return mode === MISSING && known(pieces) && placed <= pieces ? String(pieces - placed) : String(placed);
}

/**
 * The pieces an entry's unfinished result is counted against - as the league counts them (LeaguePieces::ofEntry): the
 * round's one puzzle, or a `pick` round entry's chosen puzzles once all K are chosen. Null = not known exactly (a pick
 * entry without its full choice, a round of several puzzles) - then the desk says nothing it cannot be sure of.
 *
 * @param {object|null} format pickFormat() of the round
 * @param {number|null} roundPieces the round's piece count (one puzzle)
 * @param {Array|null} record the entry's per-puzzle record
 */
export function entryPieces(format, roundPieces, record) {
    if (format === null) {
        return known(roundPieces) ? roundPieces : null;
    }

    const items = Array.isArray(record) ? record : [];

    if (items.length !== format.toSolve) {
        return null;
    }

    const piecesOf = new Map((format.puzzles ?? []).map((puzzle) => [key(puzzle.roundPuzzleId), puzzle.piecesCount ?? null]));
    let pieces = 0;

    for (const item of items) {
        const count = piecesOf.get(key(item?.roundPuzzleId));

        // One chosen puzzle of 0 pieces (nobody knows its count) = the entry's pieces are not known either
        if (!Number.isInteger(count) || count < 1) {
            return null;
        }

        pieces += count;
    }

    return pieces;
}

/**
 * What a result with `missing` pieces missing counts as in each league of the night: the server's line per league
 * (LeagueUnfinishedTimes: the league's own week value for one and two pieces missing) extended to the count.
 *
 * @param {{name: string, baseSeconds: number, secondsPerPiece: number}[]} leagues
 * @returns {{name: string, seconds: number}[]}
 */
export function leagueTimes(leagues, missing) {
    if (!Array.isArray(leagues) || !Number.isInteger(missing) || missing < 1) {
        return [];
    }

    return leagues
        .filter((league) => Number.isInteger(league?.baseSeconds) && Number.isInteger(league?.secondsPerPiece))
        .map((league) => ({ name: String(league.name ?? ''), seconds: league.baseSeconds + league.secondsPerPiece * missing }));
}

/**
 * A count typed on Placed that reads like a count of the missing pieces - under half of them placed (an organiser typed
 * 43 meaning missing on a remembered Placed, review 2026-12-18): {placed, missing} for the "Did you mean 43 missing?"
 * line, null otherwise (pieces not known, nothing placed, half or more placed)
 *
 * @returns {{placed: number, missing: number}|null}
 */
export function looksMissing(placed, pieces) {
    if (!known(pieces) || pieces < 2 || !Number.isInteger(placed) || placed < 1 || placed * 2 >= pieces) {
        return null;
    }

    return { placed, missing: pieces - placed };
}
