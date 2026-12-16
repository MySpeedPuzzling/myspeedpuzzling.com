/**
 * "Nobody replaces saved results by accident" (docs/features/competitions-management/live-results.md "Replacing a saved
 * result"): what counts as replacing, when to ask, and the words of the question - one place for the live entry, the
 * results desk and the participants sheet. The dialog that asks is replace_results_dialog.js.
 *
 * - A change replaces when the field had a saved value and gets another one, or none (a cleared result counts). A puzzle
 *   record only completed (one more puzzle, finished now) is no replacement - a puzzle taken out, swapped or re-timed is.
 * - Nothing here asks the server: the round state the pages hold already says what is published and how many results
 *   there are, so it works offline.
 *
 * Pure functions - tests/results-replace-harness.mjs runs them under node.
 */

import { sameValue } from './official_results_live.js';
import { chooseTranslation } from './translation_choice.js';

// The fields that make up a saved result - a table number or a qualified mark is none
export const RESULT_FIELDS = ['result', 'puzzles', 'missing_pieces'];

// How many old → new lines a question shows
export const SHOWN_LINES = 3;

function isNothing(value) {
    return value === null || value === undefined || (Array.isArray(value) && value.length === 0);
}

function recordReplaces(from, to) {
    const next = new Map((Array.isArray(to) ? to : []).map((item, index) => [String(item.roundPuzzleId).toLowerCase(), { item, index }]));
    let last = -1;

    for (const before of from) {
        const after = next.get(String(before.roundPuzzleId).toLowerCase());

        if (after === undefined || after.index < last) {
            return true;
        }

        last = after.index;

        if ((Number.isInteger(before.atSeconds) && before.atSeconds !== after.item.atSeconds) || (before.done === true && after.item.done !== true)
            || (Number.isInteger(before.piecesPlaced) && after.item.done !== true && before.piecesPlaced !== after.item.piecesPlaced)) {
            return true;
        }
    }

    return false;
}

/**
 * Whether a change of one field takes a saved value away.
 */
export function replacesValue(field, from, to) {
    if (!RESULT_FIELDS.includes(field) || isNothing(from) || sameValue(from, to)) {
        return false;
    }

    return field === 'puzzles' ? recordReplaces(from, to) : true;
}

/**
 * The entries whose saved result the changes replace or clear - one item per entry, in the order given. A change that
 * changes nothing may be handed in too: it tells what stays (`from.result` of an entry whose puzzle alone changes).
 *
 * @param {{roundId?: string, ref: string, field: string, from: *, to: *}[]} changes
 * @returns {{roundId: string|null, ref: string, from: object, to: object, cleared: boolean, hadResult: boolean}[]}
 */
export function replacedEntries(changes) {
    const entries = new Map();

    for (const change of changes ?? []) {
        if (!RESULT_FIELDS.includes(change.field)) {
            continue;
        }

        const key = `${change.roundId ?? ''}|${change.ref}`;

        if (!entries.has(key)) {
            entries.set(key, { roundId: change.roundId ?? null, ref: change.ref, from: {}, to: {}, replaced: false });
        }

        const entry = entries.get(key);

        if (!(change.field in entry.from)) {
            entry.from[change.field] = change.from ?? null;
        }

        entry.to[change.field] = change.to ?? null;
        entry.replaced = entry.replaced || replacesValue(change.field, change.from, change.to);
    }

    return [...entries.values()].filter((entry) => entry.replaced).map(({ replaced, ...entry }) => ({
        ...entry,
        cleared: !isNothing(entry.from.result) && isNothing(entry.to.result),
        hadResult: !isNothing(entry.from.result),
    }));
}

/**
 * A round that was complete, or had results for most of its entries.
 */
export function mostlyFilled({ total = 0, withResult = 0 } = {}) {
    return withResult > 0 && withResult * 2 > total;
}

/**
 * How loudly the live entry asks before a save:
 * - 'none'   - nothing saved goes;
 * - 'button' - the confirm step shows old → new and its button says Replace;
 * - 'round'  - the round-level question first: the round's results are published, or most were there when the page was
 *   opened. Asked once per page session (`confirmed`: null | 'saved' | 'published') - and once more when the round was
 *   published since. Never for a result this device entered moments ago (`own`).
 */
export function saveQuestion({ replaced, published = false, filledAtOpen = false, confirmed = null, own = false }) {
    if (replaced.length === 0) {
        return 'none';
    }

    if (own || !replaced.some((entry) => entry.hadResult) || (!published && !filledAtOpen) || confirmed === 'published' || (confirmed === 'saved' && !published)) {
        return 'button';
    }

    return 'round';
}

// A round "of tonight" may start this much later than now
const SOON_MS = 12 * 3600 * 1000;

/**
 * The round the results probably belong to: of the same event and kind, not published, with no or few results, already
 * under way (or starting within 12 hours) - the one whose stopwatch runs, else the latest. The nights still to come are
 * empty too and never offered; two that fit equally (two divisions at the same hour) = null, never a guess.
 *
 * @param {object[]} rounds  the round state's `rounds`
 */
export function otherRound(rounds, currentId, nowMs) {
    const list = Array.isArray(rounds) ? rounds : [];
    const current = list.find((round) => round.id === currentId);
    const open = list
        .filter((round) => round.id !== currentId
            && (current === undefined || round.category === current.category)
            && round.resultsPublished !== true
            && (round.entries?.withResult ?? 0) * 4 <= (round.entries?.total ?? 0))
        .map((round) => ({ round, at: Date.parse(round.startsAt ?? '') }))
        .filter(({ at }) => at <= nowMs + SOON_MS);
    const running = open.filter(({ round }) => round.stopwatch?.status === 'running');
    const candidates = (running.length > 0 ? running : open).sort((a, b) => b.at - a.at);

    return candidates.length > 0 && candidates[0].at !== candidates[1]?.at ? candidates[0].round : null;
}

/**
 * The question's texts (templates/official_results/_replace_texts.html.twig: browser_translation() each).
 */
export class ReplaceTexts {
    constructor(texts) {
        this.texts = texts ?? {};
    }

    t(key, parameters = {}, count = null) {
        const message = this.texts[key];
        let text = message === undefined ? key : (count === null ? message.message : chooseTranslation(message.message, count, message.locale) ?? message.message);

        for (const [name, value] of Object.entries(count === null ? parameters : { count, ...parameters })) {
            text = text.split(`%${name}%`).join(String(value));
        }

        return text;
    }
}

/**
 * The words of the question: which round, how many results it has and that they are public, what goes (the first three
 * old → new, then "and 9 more").
 *
 * @param {ReplaceTexts} texts
 * @param {{replaced: object[], roundName: string, published: boolean, existing?: number|null, describe: function(object, object): string, nameOf: function(object): string, other?: {id: string, name: string}|null}} facts
 *        `existing` = the results the round has now (null = not said); `describe(values, entry)` = a saved value as text
 *        ('' = none)
 */
export function replaceQuestion(texts, { replaced, roundName, published, existing = null, describe, nameOf, other = null }) {
    const count = replaced.length;
    const cleared = replaced.filter((entry) => entry.cleared).length;
    const kind = cleared === 0 ? 'replace' : (cleared === count ? 'clear' : 'change');

    return {
        title: texts.t(`${kind === 'clear' ? 'clear' : 'title'}_${published ? 'published' : 'saved'}`, {}, count),
        round: roundName,
        note: existing !== null && existing > 0
            ? texts.t(published ? 'round_published' : 'round_saved', {}, existing)
            : (published ? texts.t('public') : ''),
        what: texts.t(`will_${kind}`, { round: roundName }, count),
        lines: replaced.slice(0, SHOWN_LINES).map((entry) => ({
            name: nameOf(entry),
            from: describe(entry.from, entry) || texts.t('no_result'),
            // (A cleared result may leave its puzzle choice: still "no result")
            to: (entry.cleared ? '' : describe(entry.to, entry)) || texts.t('no_result'),
        })),
        more: count > SHOWN_LINES ? texts.t('more', {}, count - SHOWN_LINES) : '',
        back: texts.t('back'),
        confirm: texts.t(kind === 'clear' ? 'confirm_clear' : 'confirm', {}, count),
        other: other === null ? null : texts.t('other_round', { round: other.name }),
    };
}
