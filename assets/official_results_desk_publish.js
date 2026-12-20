/**
 * Who the question before publishing names as missing (results_desk_controller.js openPublish()): the entries without a
 * result - but whoever solved the round in advance and was accepted is nobody to wait for, their result comes in by
 * itself once the round has ended (docs/features/online-competitions/venue-parts.md §7), and whose recording nobody has
 * checked yet lacks no time but a decision. Pure - tests/official-results-desk-harness.mjs.
 *
 * @param {{ref: string, result: object|null}[]} ranked
 * @param {string[]} heldRefs  the accepted ones the page was told of (`data-advance-held-entries`, hosts only)
 * @param {string[]} uncheckedRefs  those waiting for a host's decision (`data-advance-unchecked-entries`, hosts only)
 * @returns {{missing: object[], held: number, unchecked: object[]}}
 */
export function missingAtPublish(ranked, heldRefs, uncheckedRefs) {
    const among = (refs) => {
        const known = new Set((Array.isArray(refs) ? refs : []).map((ref) => String(ref).toLowerCase()));

        return (entry) => known.has(entry.ref.toLowerCase());
    };
    const isHeld = among(heldRefs);
    const isUnchecked = among(uncheckedRefs);
    const without = ranked.filter((entry) => entry.result === null);
    const held = without.filter(isHeld);
    const unchecked = without.filter((entry) => !isHeld(entry) && isUnchecked(entry));

    return { missing: without.filter((entry) => !isHeld(entry) && !isUnchecked(entry)), held: held.length, unchecked };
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
