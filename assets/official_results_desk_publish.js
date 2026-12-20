/**
 * Who the question before publishing names as missing (results_desk_controller.js openPublish()): the entries without a
 * result - but whoever solved the round in advance and was accepted is nobody to wait for, their result comes in by
 * itself once the round has ended (docs/features/online-competitions/venue-parts.md §7). Pure -
 * tests/official-results-desk-harness.mjs.
 *
 * @param {{ref: string, result: object|null}[]} ranked
 * @param {string[]} heldRefs  the accepted ones the page was told of (`data-advance-held-entries`, hosts only)
 * @returns {{missing: object[], held: number}}
 */
export function missingAtPublish(ranked, heldRefs) {
    const waits = new Set((Array.isArray(heldRefs) ? heldRefs : []).map((ref) => String(ref).toLowerCase()));
    const without = ranked.filter((entry) => entry.result === null);
    const missing = without.filter((entry) => !waits.has(entry.ref.toLowerCase()));

    return { missing, held: without.length - missing.length };
}

/** The refs as the page carries them - anything else is no refs */
export function heldRefs(json) {
    try {
        const refs = JSON.parse(json ?? '[]');

        return Array.isArray(refs) ? refs.filter((ref) => typeof ref === 'string') : [];
    } catch (e) {
        return [];
    }
}
