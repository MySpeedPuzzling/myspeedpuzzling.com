/**
 * Who played a pair's/team's result (official-results.md "Who played"): everyone (null - the default, nothing to tap),
 * somebody missing (`one_missing`) or a substitute in a missing person's place (`substitute`). It is the entry's own
 * field `line_up` next to the result, never a part of it - a device that does not know it never touches it, and a
 * cleared or did-not-start result drops it on the server. Shared by the live entry, the results desk and the
 * participants sheet; pure - tests/live-results-harness.mjs runs it under node.
 */

export const FIELD = 'line_up';
export const ONE_MISSING = 'one_missing';
export const SUBSTITUTE = 'substitute';
// In the order the choice lists them - everyone first
export const LINE_UPS = [null, ONE_MISSING, SUBSTITUTE];

/**
 * A stored or chosen value: one of the two marks, else null (everyone played).
 */
export function lineUpOf(value) {
    return value === ONE_MISSING || value === SUBSTITUTE ? value : null;
}

/**
 * A result somebody played - finished, or not finished in time. Only such a result says who played.
 */
export function playedResult(result) {
    return result !== null && result !== undefined && typeof result === 'object'
        && (Number.isInteger(result.seconds) || Number.isInteger(result.piecesPlaced));
}

/**
 * Who played is asked of a pair/team entry only (a round of pairs or teams).
 */
export function asksLineUp(entry, category = null) {
    return entry !== null && entry !== undefined && (entry.kind === 'team' || String(entry.ref ?? '').startsWith('team:'))
        && category !== 'solo';
}

/**
 * The `line_up` change a Save adds after the result (same group, the server applies them together):
 * - only with a result somebody played - another result drops it on the server, nothing to send;
 * - `chosen` undefined = untouched: it stays as it is;
 * - otherwise the chosen value when it differs from what is shown.
 *
 * @returns {{field: string, to: string|null}|null}
 */
export function lineUpChange(result, chosen, shown) {
    if (!playedResult(result) || chosen === undefined) {
        return null;
    }

    const to = lineUpOf(chosen);

    return to === lineUpOf(shown) ? null : { field: FIELD, to };
}

/**
 * The translation key's last part of a value for a pair or a team: `pair.everyone`, `team.one_missing`, …
 */
export function lineUpKey(value, category) {
    return `${category === 'duo' ? 'pair' : 'team'}.${lineUpOf(value) ?? 'everyone'}`;
}

/**
 * "1:23:45" → "1:23:45 · One was missing" for a played result with a mark; any other text stays.
 *
 * @param {(value: string) => string} label the translated mark
 */
export function withLineUp(text, result, lineUp, label) {
    const value = lineUpOf(lineUp);

    return playedResult(result) && value !== null ? `${text} · ${label(value)}` : text;
}

/**
 * The words of a mark - on a league night whose league does not count a night played with a substitute (league rule
 * `best_n.substituteNights`), "With a substitute" goes on with what it means there: "With a substitute - not counted in
 * Brookfield League (as a missed week)", the leagues named in one line when the night is in several.
 *
 * @param {string[]} notCountedIn the names of the night's leagues that do not count a substitute night
 * @param {(value: string) => string} label the translated mark
 * @param {(leagues: string) => string} notCounted the translated "not counted in %league% (as a missed week)"
 */
export function lineUpWords(value, notCountedIn, label, notCounted) {
    const words = label(value);
    const names = Array.isArray(notCountedIn) ? notCountedIn.filter((name) => typeof name === 'string' && name !== '') : [];

    return lineUpOf(value) === SUBSTITUTE && names.length > 0 ? `${words} - ${notCounted(names.join(', '))}` : words;
}
