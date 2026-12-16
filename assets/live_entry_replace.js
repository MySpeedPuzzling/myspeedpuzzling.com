/**
 * What the live entry keeps in this tab about replacing results (official_results_replace.js decides and words the
 * question; docs/features/competitions-management/live-results.md "Replacing a saved result"):
 * - the results this device saved moments ago - correcting one of them needs no round-level question. The time and the
 *   value decide, never who entered it: a whole night typed into the wrong round was entered by the same person;
 * - a typed result carried over by "Enter into <round> instead": the other round's page fills it in for the same
 *   people, never saves it.
 *
 * sessionStorage, pure functions over an injected Storage - tests/results-replace-harness.mjs runs them under node.
 */

import { foldText, valueKey } from './official_results_live.js';

export const OWN_SAVES_KEY = 'msp.liveResults.ownSaves';
export const CARRY_KEY = 'msp.liveResults.carry';
export const OWN_SAVE_MS = 10 * 60 * 1000;
const CARRY_MS = 2 * 60 * 1000;
const MAX_OWN = 50;

function read(storage, key) {
    try {
        const value = JSON.parse(storage?.getItem(key) ?? 'null');

        return value !== null && typeof value === 'object' ? value : null;
    } catch (e) {
        return null;
    }
}

function write(storage, key, value) {
    try {
        if (value === null) {
            storage?.removeItem(key);
        } else {
            storage?.setItem(key, JSON.stringify(value));
        }
    } catch (e) {
        // A private window - the question is asked once more, nothing is carried over
    }
}

function savedKey({ result = null, puzzles = null }) {
    return `${valueKey(result)}|${(Array.isArray(puzzles) ? puzzles : []).map((item) => String(item.roundPuzzleId).toLowerCase()).join(',')}`;
}

/**
 * This device saved `values` ({result, puzzles}) for the entry just now.
 */
export function rememberOwnSave(storage, ref, values, now) {
    const kept = (Array.isArray(read(storage, OWN_SAVES_KEY)) ? read(storage, OWN_SAVES_KEY) : [])
        .filter((item) => item?.ref !== ref && now - item?.at < OWN_SAVE_MS);

    write(storage, OWN_SAVES_KEY, [...kept, { ref, key: savedKey(values), at: now }].slice(-MAX_OWN));
}

/**
 * Whether the value the entry shows is the one this device saved within the last ten minutes.
 */
export function isOwnRecentSave(storage, ref, values, now) {
    const saved = read(storage, OWN_SAVES_KEY);

    return Array.isArray(saved) && saved.some((item) => item?.ref === ref && item.key === savedKey(values) && now - item.at >= 0 && now - item.at < OWN_SAVE_MS);
}

function peopleOf(entry) {
    const members = Array.isArray(entry?.members) ? entry.members : [];

    return [entry?.participantId, ...members.map((member) => member.participantId)].filter((id) => typeof id === 'string' && id !== '').map((id) => id.toLowerCase()).sort();
}

/**
 * "Enter into <round> instead": what was typed goes along for the round's page to fill in - `value` null when it cannot
 * (a "Finished now" of this round's stopwatch, a puzzle choice, did not start).
 */
export function writeCarry(storage, roundId, entry, value, now) {
    write(storage, CARRY_KEY, { roundId, people: peopleOf(entry), name: foldText(entry?.name ?? ''), value, at: now });
}

/**
 * The carry written for this round moments ago - read once.
 */
export function takeCarry(storage, roundId, now) {
    const carry = read(storage, CARRY_KEY);
    write(storage, CARRY_KEY, null);

    return carry !== null && carry.roundId === roundId && now - carry.at >= 0 && now - carry.at < CARRY_MS ? carry : null;
}

/**
 * The entry a carried result is for: exactly the same people - or, where neither side names any, the one entry of the
 * same name. Null when there is none or nothing to fill in.
 */
export function entryOfCarry(entries, carry) {
    if (carry?.value === null || carry?.value === undefined || !Array.isArray(carry.people)) {
        return null;
    }

    const key = carry.people.join(',');
    const found = entries.filter((entry) => {
        const people = peopleOf(entry).join(',');

        return key !== '' ? people === key : people === '' && carry.name !== '' && foldText(entry.name ?? '') === carry.name;
    });

    return found.length === 1 ? found[0] : null;
}
