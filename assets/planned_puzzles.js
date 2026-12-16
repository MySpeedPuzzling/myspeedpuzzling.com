/**
 * A league's puzzle plan where results are entered (docs/features/leagues/puzzle-plan.md "On the night"): the live
 * entry, the results desk and the participants sheet start an entry without a recorded puzzle from the one planned for
 * it. Only a start - it is shown as planned, one tap changes it, and only what the person saves is recorded.
 *
 * `planned` = the state's `plannedPuzzles` (entry ref => round puzzle id), sent for "pick 1" rounds only.
 *
 * Pure functions - tests/participants-sheet-round/puzzles.mjs.
 */

/**
 * The round puzzle planned for an entry (lower case) - null without one, or when the round does not hold it (any more).
 */
export function plannedPuzzle(format, planned, ref) {
    const id = format?.toSolve === 1 ? planned?.[ref] : undefined;

    if (typeof id !== 'string') {
        return null;
    }

    return format.puzzles.some((puzzle) => String(puzzle.roundPuzzleId).toLowerCase() === id.toLowerCase()) ? id.toLowerCase() : null;
}

/**
 * The record to start from: the one known, else the planned puzzle not solved yet, else null.
 */
export function recordOrPlanned(format, planned, ref, record) {
    if (Array.isArray(record) && record.length > 0) {
        return record;
    }

    const id = plannedPuzzle(format, planned, ref);

    return id === null ? null : [{ roundPuzzleId: id, done: false }];
}
