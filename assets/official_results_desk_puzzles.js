/**
 * The per-puzzle record of a `pick` round on the organiser's desk-side tools (competition toolkit A4 -
 * A-round-formats.md §2.6, R-review-and-plan.md §1.1): the results desk's per-puzzle editor, the record's chips on a
 * desk row and in the participants sheet's "Puzzles" column, and the record a participants sheet result edit sends with
 * the result so it never comes back `puzzles_mismatch`.
 *
 * The record's rules are official_results_puzzles.js (the twin of RoundEntryPuzzles) and the judge page's choice helpers
 * live_entry_puzzles.js - imported, never re-implemented. A hidden puzzle is shown by its label only: the round state
 * already sends no name for it (the public rule, organisers too), and a name that came anyway is still not shown.
 *
 * Pure - tests/official-results-desk-harness.mjs runs it under node.
 */

import { formatResultTime } from './official_results_time.js';
import { sameValue } from './official_results_pending_changes.js';
import { total, validate } from './official_results_puzzles.js';
import { choiceOf, pickFormat, puzzleChips, recordFor } from './live_entry_puzzles.js';

export { pickFormat };

function key(id) {
    return String(id ?? '').toLowerCase();
}

// An entry of the desk: `team:<uuid>` / `participant_round:<uuid>` (the participants sheet's per-puzzle link, v2 C5)
const ENTRY_REF = /^(team|participant_round):[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/;

function record(value) {
    return Array.isArray(value) && value.length > 0 ? value : null;
}

/**
 * The round's puzzles as the editor offers them: id, label (always), name (only of a puzzle that is out).
 *
 * @returns {{id: string, label: string, name: string|null}[]}
 */
export function puzzleOptions(format) {
    return puzzleChips(format, []).map((chip) => ({ id: chip.id, label: chip.label, name: chip.name }));
}

/**
 * A record's items as chips, in solving order: label, name (only when out), finished + its cumulative split and own
 * time, or the pieces of a puzzle not finished. A round of one puzzle each (K = 1): the puzzle alone - its time and its
 * pieces are the entry's result, shown right next to it (`single`).
 *
 * @returns {{id: string, label: string, name: string|null, done: boolean, atSeconds: number|null, duration: number|null, piecesPlaced: number|null}[]}
 */
export function recordChips(format, value) {
    const items = record(value) ?? [];
    const options = new Map(puzzleOptions(format).map((option) => [option.id, option]));
    const single = format?.toSolve === 1 && items.length === 1;

    return items.map((item, index) => {
        const option = options.get(key(item.roundPuzzleId));
        const previous = index > 0 ? items[index - 1].atSeconds : 0;
        const at = Number.isInteger(item.atSeconds) ? item.atSeconds : null;

        return {
            id: key(item.roundPuzzleId),
            label: option?.label ?? '?',
            name: option?.name ?? null,
            ...(single ? { single } : {}),
            done: item.done === true,
            atSeconds: at,
            duration: at !== null && Number.isInteger(previous) ? at - previous : null,
            piecesPlaced: item.done !== true && Number.isInteger(item.piecesPlaced) ? item.piecesPlaced : null,
        };
    });
}

/**
 * A desk row's chips (real events L1): recordChips() + `own` - the own time shown next to the split (a round of K ≥ 2,
 * not the first chip: its own time is its split; real events W4) - and `title`, the chip's whole text in one line for
 * its tooltip, as a phone-width chip cuts a long label short ("Challenge 1 Puzzle 18 ✓ 0:10:14 (own 0:00:12)").
 *
 * @param {{pieces: string, own: string, done: string}} texts `pieces` with %placed%, `own` with %time%, `done` the ✓'s word
 * @returns {{id: string, label: string, name: string|null, done: boolean, atSeconds: number|null, duration: number|null, piecesPlaced: number|null, own: number|null, title: string}[]}
 */
export function deskRecordChips(format, value, texts) {
    const toSolve = Number.isInteger(format?.toSolve) ? format.toSolve : 1;

    return recordChips(format, value).map((chip, index) => {
        const own = chip.done && toSolve >= 2 && index > 0 && chip.duration !== null ? chip.duration : null;
        const parts = [chip.name !== null ? `${chip.label} ${chip.name}` : chip.label];

        if (chip.single) {
            return { ...chip, own, title: parts[0] };
        }

        if (chip.done) {
            parts.push(chip.atSeconds !== null ? `✓ ${formatResultTime(chip.atSeconds)}` : '✓');
        } else if (chip.piecesPlaced !== null) {
            parts.push(String(texts?.pieces ?? '%placed%').replace('%placed%', String(chip.piecesPlaced)));
        }

        if (own !== null) {
            parts.push(`(${String(texts?.own ?? '%time%').replace('%time%', formatResultTime(own))})`);
        }

        return { ...chip, own, title: parts.join(' ') };
    });
}

/**
 * The record in one line - "B ✓ 0:41:10 · A 312 pcs" (labels only - a sheet cell and a conflict line), "B Lighthouse" in
 * a round of one puzzle each. Empty = none.
 *
 * @param {{pieces: string}} texts `pieces` with %placed%
 */
export function recordText(format, value, texts) {
    return recordChips(format, value).map((chip) => {
        if (chip.single) {
            return chip.name !== null ? `${chip.label} ${chip.name}` : chip.label;
        }

        if (chip.done) {
            return chip.atSeconds !== null ? `${chip.label} ✓ ${formatResultTime(chip.atSeconds)}` : `${chip.label} ✓`;
        }

        return chip.piecesPlaced !== null ? `${chip.label} ${String(texts?.pieces ?? '%placed%').replace('%placed%', String(chip.piecesPlaced))}` : chip.label;
    }).join(' · ');
}

/**
 * The own time of each of the editor's rows as typed - its "finished at" minus the previous row's (the first row: its
 * "finished at"), null when one of them is missing or the row is not finished. RoundEntryPuzzles::duration()'s rule
 * (real events W4: a challenge's time of a solve-all block). Rows without a puzzle are the caller's to leave out.
 *
 * @param {{done: boolean, at: number|null}[]} rows
 * @returns {(number|null)[]}
 */
export function rowOwnTimes(rows) {
    return rows.map((row, index) => {
        if (row.done !== true || !Number.isInteger(row.at)) {
            return null;
        }

        if (index === 0) {
            return row.at;
        }

        const previous = rows[index - 1].at;

        return Number.isInteger(previous) ? row.at - previous : null;
    });
}

/**
 * The editor preview's own times of a round of K ≥ 2 - "A 0:25:00, B 0:40:00" by label, only the rows whose own time is
 * known. Empty for K = 1 (the result's time is the puzzle's) and when none is known.
 *
 * @param {{id: string, done: boolean, at: number|null}[]} rows as typed (rows without a puzzle are left out here)
 */
export function ownTimesLine(format, rows) {
    if (!format || !Number.isInteger(format.toSolve) || format.toSolve < 2) {
        return '';
    }

    const chosen = rows.filter((row) => key(row.id) !== '');
    const own = rowOwnTimes(chosen);
    const labels = new Map(puzzleOptions(format).map((option) => [option.id, option.label]));

    return chosen
        .map((row, index) => (own[index] !== null ? `${labels.get(key(row.id)) ?? '?'} ${formatResultTime(own[index])}` : null))
        .filter((part) => part !== null)
        .join(', ');
}

/**
 * The editor's rows when it opens: K rows (more when a record holds more), filled from the record shown.
 *
 * @returns {{id: string, done: boolean, at: number|null, pieces: number|null}[]}
 */
export function editorRows(format, value) {
    const items = record(value) ?? [];
    const rows = items.map((item) => ({
        id: key(item.roundPuzzleId),
        done: item.done === true,
        at: Number.isInteger(item.atSeconds) ? item.atSeconds : null,
        pieces: Number.isInteger(item.piecesPlaced) ? item.piecesPlaced : null,
    }));

    while (rows.length < (format?.toSolve ?? 1)) {
        rows.push({ id: '', done: false, at: null, pieces: null });
    }

    return rows;
}

/**
 * What the per-puzzle editor would save: the result and the record, as one group.
 *
 * - `time` (finished): all K puzzles chosen, all finished; the last one's "finished at" is the time (required), the
 *   others' splits are optional.
 * - `pieces` (didn't finish): the chosen puzzles, each finished (optional split) or not (optional pieces); the result's
 *   pieces = total() of the record (a finished puzzle counts all its pieces).
 * - `none` (no result yet): the choice alone - puzzles finished so far may carry their split.
 * - `dns`: no record.
 *
 * Rows without a puzzle are left out. `error` = the editor's own message key (nothing chosen, time missing…),
 * `refusal` = the server's reason (validate()) - neither is ever sent.
 *
 * @param {{id: string, done: boolean, at: number|null, pieces: number|null}[]} rows
 * @returns {{result: object|null, record: object[]|null, error: string|null, refusal: string|null}}
 */
export function editorOutcome(format, mode, rows) {
    if (mode === 'dns') {
        return { result: { didNotStart: true }, record: null, error: null, refusal: null };
    }

    const chosen = (rows ?? []).filter((row) => row.id !== '');
    const items = chosen.map((row) => {
        const done = mode === 'time' ? true : row.done === true;

        if (done) {
            return Number.isInteger(row.at) ? { roundPuzzleId: row.id, done: true, atSeconds: row.at } : { roundPuzzleId: row.id, done: true };
        }

        return mode === 'pieces' && Number.isInteger(row.pieces) ? { roundPuzzleId: row.id, done: false, piecesPlaced: row.pieces } : { roundPuzzleId: row.id, done: false };
    });
    const value = items.length > 0 ? items : null;
    let result = null;

    if (mode === 'time') {
        if (items.length !== format.toSolve) {
            return { result: null, record: value, error: 'choose_all', refusal: null };
        }

        const last = items[items.length - 1];

        if (!Number.isInteger(last.atSeconds)) {
            return { result: null, record: value, error: 'time_missing', refusal: null };
        }

        result = { seconds: last.atSeconds };
    } else if (mode === 'pieces') {
        if (items.length === 0) {
            return { result: null, record: null, error: 'choose_one', refusal: null };
        }

        const pieces = total(items, format);

        if (pieces < 1) {
            return { result: null, record: value, error: 'pieces_missing', refusal: null };
        }

        result = { piecesPlaced: pieces };
    }

    return { result, record: value, error: null, refusal: validate(value, format, result) };
}

/**
 * The record a participants sheet result edit sends with the result on a `pick` round (the brief's "never a
 * `puzzles_mismatch` dead end"): the chosen puzzles are kept and the record recomputed for the new result by the
 * judge page's own rule (recordFor: finished = all done, the last split dropped or = the time; unfinished = the puzzles
 * before the last count in full, the last gets the rest of the pieces; did not start = none; no result = kept). When
 * no record fits the result (fewer than K chosen for a time, pieces that cannot be split that way) the record is
 * cleared - the result wins, the undo brings both back.
 *
 * @returns {{changed: boolean, record: object[]|null, cleared: boolean}} `changed` = a `puzzles` change must go along
 */
export function consistentRecord(format, result, shown) {
    const before = record(shown);

    if (format === null || before === null) {
        return { changed: false, record: before, cleared: false };
    }

    const { record: recomputed, refusal } = recordFor(format, choiceOf(format, before), result ?? null, before);
    const next = refusal === null ? record(recomputed) : null;

    return { changed: !sameValue(next, before), record: next, cleared: next === null };
}

/**
 * An entry ref as the results desk knows it - `team:<uuid>` or `participant_round:<uuid>` (lower case) - else null.
 */
export function deskEntryRef(value) {
    const ref = typeof value === 'string' ? value.toLowerCase() : '';

    return ENTRY_REF.test(ref) ? ref : null;
}

/**
 * The entry the results desk opens the editor of (`?entry=<ref>` - the participants sheet's "Edit on the results desk",
 * competition toolkit v2 C5): a valid ref, else null (anything else is ignored).
 *
 * @param {string} search `location.search`
 */
export function deskEntryFromQuery(search) {
    if (typeof search !== 'string' || search === '') {
        return null;
    }

    return deskEntryRef(new URLSearchParams(search).get('entry'));
}

/**
 * The time a link fills into the editor it opens (`?entry=<ref>&time=H:MM:SS` - "Use this time" on a puzzler's message to
 * the hosts, venue-parts.md §2): whole seconds, or null for anything else. Typed in only - the organiser saves.
 *
 * @param {string} search `location.search`
 */
export function deskTimeFromQuery(search) {
    if (typeof search !== 'string' || search === '') {
        return null;
    }

    const match = /^(\d{1,2}):([0-5]\d):([0-5]\d)$/.exec(new URLSearchParams(search).get('time') ?? '');

    return match === null ? null : Number(match[1]) * 3600 + Number(match[2]) * 60 + Number(match[3]);
}

/**
 * The results desk's URL with one entry's editor open - null without a desk URL or for a ref the desk would ignore.
 */
export function deskEntryUrl(deskUrl, ref) {
    const entry = deskEntryRef(ref);

    if (typeof deskUrl !== 'string' || deskUrl === '' || entry === null) {
        return null;
    }

    return `${deskUrl}${deskUrl.includes('?') ? '&' : '?'}entry=${encodeURIComponent(entry)}`;
}
