/**
 * What a solve recorded in advance keeps on the device (docs/features/online-competitions/venue-parts.md §7): its events and
 * its pictures under a scope of its own, and the taps the page remembers. They stay until the server has them all - or
 * until the server says that the run no longer counts (AdvanceRunState::goneRuns). Pure but for what it is given:
 * tests/online-advance-harness.mjs.
 */
import { eraseProgress } from './advance_flow.js';

export function scopeOf(runId) {
    return `advance:${runId}`;
}

/**
 * The run no longer counts: whatever is left of it on this device goes, sent or not
 *
 * @param {object} input
 * @param {string} input.runId
 * @param {Storage|null} input.storage
 * @param {(function(string): Promise<{forget: function}>)[]} input.open   the stores it may be in, opened for a scope
 * @returns {Promise<void>} never rejects - what a broken store keeps goes by its age
 */
export async function forgetRun({ runId, storage, open }) {
    for (const opened of open) {
        try {
            await (await opened(scopeOf(runId))).forget({ evenUnsent: true });
        } catch (e) {
            // The next opening of the page tries again
        }
    }

    eraseProgress(storage, runId);
}

/**
 * Everything is with the server: nothing of the run has a reason to stay. The pictures first - the last word about one of
 * them is an event.
 *
 * @returns {Promise<boolean>} false: something still waits, nothing more was touched
 */
export async function forgetSentRun({ runId, storage, media, events }) {
    if (!(await media.forget()) || !(await events.forget())) {
        return false;
    }

    eraseProgress(storage, runId);

    return true;
}
