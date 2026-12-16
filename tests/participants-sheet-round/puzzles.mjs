// sheet_puzzles.js (competition toolkit A4) - on a `pick` round a result edit takes the per-puzzle record along in one
// group (never a `puzzles_mismatch` dead end), the "Puzzles" column, live updates carrying `puzzles`; total rounds
// unchanged. The Puzzles cell's read-only popover and its link to the results desk (v2 C5).

import assert from 'node:assert/strict';
import { officialEdit, officialEdits } from '../../assets/participants_sheet/sheet_results.js';
import { replacedEntries } from '../../assets/official_results_replace.js';
import { plannedPuzzle, recordOrPlanned } from '../../assets/planned_puzzles.js';
import { plannedLabel, recordCellText, serverRecord, sheetPuzzlesPopover, sheetPuzzlesPopoverHtml, withPickRecords } from '../../assets/participants_sheet/sheet_puzzles.js';
import { SheetModel } from '../../assets/participants_sheet/sheet_model.js';
import { PendingChanges } from '../../assets/official_results_pending_changes.js';
import { ROUND_PAIRS, ROUND_SOLO, ROUND_TEAMS, smallState, team } from '../participants-sheet-core/fixture.mjs';

// Round puzzle ids are UUIDs, as on the server (official_results_puzzles.js refuses any other shape like the server)
const A = '018d0020-0000-0000-0000-00000000a00a';
const B = '018d0020-0000-0000-0000-00000000a00b';
const C = '018d0020-0000-0000-0000-00000000a00c';
const FORMAT = {
    mode: 'pick',
    toSolve: 2,
    puzzles: [
        { roundPuzzleId: A, position: 1, label: 'A', hidden: false, name: 'Lighthouse', piecesCount: 500 },
        { roundPuzzleId: B, position: 2, label: 'B', hidden: true, name: null, piecesCount: 500 },
        { roundPuzzleId: C, position: 3, label: 'C', hidden: true, name: null, piecesCount: 500 },
    ],
};
const RECORD = [{ roundPuzzleId: B, done: true, atSeconds: 2470 }, { roundPuzzleId: A, done: false, piecesPlaced: 312 }];

/** The small event with its Teams round as pick 2 of 3; Flat holds an unfinished result with its record. */
function pickState() {
    const state = smallState();
    state.rounds = state.rounds.map((round) => (round.id === ROUND_TEAMS ? { ...round, piecesCount: null, puzzleFormat: FORMAT } : round));
    state.teams = state.teams.map((team) => {
        if (team.roundId !== ROUND_TEAMS) {
            return team;
        }

        return team.id === 't-flat' ? { ...team, result: { piecesPlaced: 812 }, puzzles: RECORD } : { ...team, puzzles: null };
    });

    return state;
}

function pendingOf() {
    const queues = new Map();

    return (roundId) => {
        if (!queues.has(roundId)) {
            queues.set(roundId, new PendingChanges());
        }

        return queues.get(roundId);
    };
}

export default function (test) {
    test('a total round: the action comes back as it was (same object), nothing grouped', () => {
        const model = new SheetModel(smallState(), { now: () => 0 });
        const action = officialEdit(ROUND_PAIRS, 'team:t-corners', 'result', null, { seconds: 4000 });
        const outcome = withPickRecords(action, model, pendingOf());

        assert.equal(outcome.action, action);
        assert.deepEqual(outcome.cleared, []);
        assert.equal(serverRecord(model, 'team:t-corners'), null);
        assert.equal(recordCellText(model, ROUND_PAIRS, 'team:t-corners', null, { pieces: '%placed% pcs' }), '');
    });

    test('a pick round entry without a record: the result goes alone, as today', () => {
        const model = new SheetModel(pickState(), { now: () => 0 });
        const action = officialEdit(ROUND_TEAMS, 'team:t-edge', 'result', null, { seconds: 4000 });

        assert.equal(withPickRecords(action, model, pendingOf()).action, action);
    });

    test('a time typed over an unfinished record: the chosen puzzles kept, all finished, one group, one undo', () => {
        const model = new SheetModel(pickState(), { now: () => 0 });
        const action = officialEdit(ROUND_TEAMS, 'team:t-flat', 'result', { piecesPlaced: 812 }, { seconds: 4000 });
        const { action: grouped, cleared } = withPickRecords(action, model, pendingOf());

        assert.deepEqual(cleared, []);
        assert.deepEqual(grouped.results, [
            { roundId: ROUND_TEAMS, ref: 'team:t-flat', field: 'result', from: { piecesPlaced: 812 }, to: { seconds: 4000 }, group: 'puzzles:team:t-flat' },
            { roundId: ROUND_TEAMS, ref: 'team:t-flat', field: 'puzzles', from: RECORD, to: [{ roundPuzzleId: B, done: true, atSeconds: 2470 }, { roundPuzzleId: A, done: true }], group: 'puzzles:team:t-flat' },
        ]);
        // The undo brings both back together
        assert.deepEqual(grouped.inverseResults, [
            { roundId: ROUND_TEAMS, ref: 'team:t-flat', field: 'result', from: { seconds: 4000 }, to: { piecesPlaced: 812 }, group: 'puzzles:team:t-flat' },
            { roundId: ROUND_TEAMS, ref: 'team:t-flat', field: 'puzzles', from: [{ roundPuzzleId: B, done: true, atSeconds: 2470 }, { roundPuzzleId: A, done: true }], to: RECORD, group: 'puzzles:team:t-flat' },
        ]);
        // An undo of it is not expanded again
        const undo = { ...grouped, results: grouped.inverseResults, inverseResults: grouped.results };
        assert.equal(withPickRecords(undo, model, pendingOf()).action, undo);
    });

    test('a split later than the typed time is dropped - the record still fits (no puzzles_mismatch)', () => {
        const model = new SheetModel(pickState(), { now: () => 0 });
        const { action } = withPickRecords(officialEdit(ROUND_TEAMS, 'team:t-flat', 'result', { piecesPlaced: 812 }, { seconds: 2000 }), model, pendingOf());

        assert.deepEqual(action.results[1].to, [{ roundPuzzleId: B, done: true }, { roundPuzzleId: A, done: true }]);
    });

    test('other pieces: the last chosen puzzle gets the rest, the first counts in full', () => {
        const model = new SheetModel(pickState(), { now: () => 0 });
        const { action } = withPickRecords(officialEdit(ROUND_TEAMS, 'team:t-flat', 'result', { piecesPlaced: 812 }, { piecesPlaced: 900 }), model, pendingOf());

        assert.deepEqual(action.results[1].to, [{ roundPuzzleId: B, done: true, atSeconds: 2470 }, { roundPuzzleId: A, done: false, piecesPlaced: 400 }]);
    });

    test('did not start, or pieces that cannot fit: the record is cleared and the organiser told', () => {
        const model = new SheetModel(pickState(), { now: () => 0 });
        const dns = withPickRecords(officialEdit(ROUND_TEAMS, 'team:t-flat', 'result', { piecesPlaced: 812 }, { didNotStart: true }), model, pendingOf());

        assert.deepEqual(dns.action.results[1].to, null);
        assert.deepEqual(dns.cleared, ['team:t-flat']);

        // 1,200 pieces: 500 for B, then 700 on a 500-piece puzzle - no record fits
        const tooMany = withPickRecords(officialEdit(ROUND_TEAMS, 'team:t-flat', 'result', { piecesPlaced: 812 }, { piecesPlaced: 1200 }), model, pendingOf());
        assert.equal(tooMany.action.results[1].to, null);
        assert.deepEqual(tooMany.cleared, ['team:t-flat']);
    });

    test('a result cleared keeps the record (no result yet = anything fits)', () => {
        const model = new SheetModel(pickState(), { now: () => 0 });
        const action = officialEdit(ROUND_TEAMS, 'team:t-flat', 'result', { piecesPlaced: 812 }, null);

        assert.equal(withPickRecords(action, model, pendingOf()).action, action);
    });

    test('the queue gets one group: never split, both sent in one request', () => {
        const model = new SheetModel(pickState(), { now: () => 0 });
        const pending = pendingOf();
        const { action } = withPickRecords(officialEdits([
            { roundId: ROUND_TEAMS, ref: 'team:t-edge', field: 'qualified', from: false, to: true },
            { roundId: ROUND_TEAMS, ref: 'team:t-flat', field: 'result', from: { piecesPlaced: 812 }, to: { seconds: 4000 } },
        ]), model, pending);

        for (const change of action.results) {
            pending(change.roundId).set(change.ref, change.field, change.to, change.from, change.group ?? null);
        }

        let counter = 0;
        const first = pending(ROUND_TEAMS).take(() => `c${++counter}`, 2);
        // The qualified mark fills the request partly - the group waits for the next one, whole
        assert.deepEqual(first.map((change) => change.field), ['qualified']);
        pending(ROUND_TEAMS).settle({ clientChangeId: first[0].clientChangeId, status: 'applied' });
        const second = pending(ROUND_TEAMS).take(() => `c${++counter}`, 2);
        assert.deepEqual(second.map((change) => change.field), ['result', 'puzzles']);
    });

    test('the Puzzles cell: labels in solving order, unsaved values shown', () => {
        const model = new SheetModel(pickState(), { now: () => 0 });
        const pending = new PendingChanges();

        assert.equal(recordCellText(model, ROUND_TEAMS, 'team:t-flat', pending, { pieces: '%placed% pcs' }), 'B ✓ 0:41:10 · A 312 pcs');
        assert.equal(recordCellText(model, ROUND_TEAMS, 'team:t-edge', pending, { pieces: '%placed% pcs' }), '');
        pending.set('team:t-flat', 'puzzles', [{ roundPuzzleId: C, done: false }], RECORD);
        assert.equal(recordCellText(model, ROUND_TEAMS, 'team:t-flat', pending, { pieces: '%placed% pcs' }), 'C');
    });

    test('one puzzle each: the cell and its popover show the puzzle alone - its time is the result next to it', () => {
        const state = pickState();
        state.rounds = state.rounds.map((round) => (round.id === ROUND_TEAMS ? { ...round, puzzleFormat: { ...FORMAT, toSolve: 1 } } : round));
        state.teams = state.teams.map((team) => (team.id === 't-flat' ? { ...team, result: { seconds: 3734 }, puzzles: [{ roundPuzzleId: A, done: true, atSeconds: 3734 }] } : team));
        state.teams = state.teams.map((team) => (team.id === 't-edge' ? { ...team, result: { piecesPlaced: 312 }, puzzles: [{ roundPuzzleId: B, done: false, piecesPlaced: 312 }] } : team));
        const model = new SheetModel(state, { now: () => 0 });

        assert.equal(recordCellText(model, ROUND_TEAMS, 'team:t-flat', new PendingChanges(), { pieces: '%placed% pcs' }), 'A Lighthouse');
        assert.equal(recordCellText(model, ROUND_TEAMS, 'team:t-edge', new PendingChanges(), { pieces: '%placed% pcs' }), 'B');
        const html = sheetPuzzlesPopoverHtml(sheetPuzzlesPopover(model, ROUND_TEAMS, 'team:t-flat', new PendingChanges()), { none: 'None', done: 'Finished', pieces: '', piecesOnly: '', ownTime: 'own %time%', editOnDesk: 'Edit', newTab: '' });
        assert.match(html, /Lighthouse/);
        assert.doesNotMatch(html, /1:02:14|Finished/);
    });

    test('live updates carry `puzzles` on pick rounds only; a solo pick round entry by its place id', () => {
        const state = pickState();
        state.rounds = state.rounds.map((round) => (round.id === ROUND_SOLO ? { ...round, puzzleFormat: FORMAT } : round));
        state.places = state.places.map((entry) => (entry.roundId === ROUND_SOLO ? { ...entry, puzzles: null } : entry));
        const model = new SheetModel(state, { now: () => 0 });

        model.mergeEntries([{ ref: 'team:t-edge', tableNumber: null, result: null, qualified: false, enteredAt: null, enteredBy: null, puzzles: [{ roundPuzzleId: A, done: false }] }]);
        assert.deepEqual(serverRecord(model, 'team:t-edge'), [{ roundPuzzleId: A, done: false }]);

        model.mergeEntries([{ ref: 'participant_round:e-pat-solo', tableNumber: null, result: null, qualified: false, enteredAt: null, enteredBy: null, puzzles: [{ roundPuzzleId: C, done: false }] }]);
        assert.deepEqual(serverRecord(model, 'participant_round:e-pat-solo'), [{ roundPuzzleId: C, done: false }]);

        // A total round's entry never gets the key
        model.mergeEntries([{ ref: 'team:t-corners', tableNumber: 2, result: { seconds: 3000 }, qualified: false, enteredAt: '2026-10-08T08:30:00+00:00', enteredBy: null }]);
        assert.equal('puzzles' in model.team('t-corners'), false);
    });

    test('the popover (v2 C5): solving order, a secret puzzle by its label only, split + own time, pieces of the count', () => {
        const uuid = '0195f3a2-7c1d-7e4a-9b2c-1d2e3f4a5b6c';
        const state = pickState();
        state.rounds = state.rounds.map((round) => (round.id === ROUND_TEAMS ? { ...round, urls: { ...(round.urls ?? {}), resultsDesk: '/en/manage-round-results/r-teams' } } : round));
        // A name sent for a hidden puzzle anyway is never shown; splits as the judge page records them (W5)
        state.rounds = state.rounds.map((round) => (round.id === ROUND_TEAMS ? { ...round, puzzleFormat: { ...FORMAT, toSolve: 3, puzzles: FORMAT.puzzles.map((puzzle) => (puzzle.roundPuzzleId === C ? { ...puzzle, name: 'Secret' } : puzzle)) } } : round));
        state.teams.push(team(uuid, ROUND_TEAMS, 'Split', { result: { seconds: 5000 }, puzzles: [{ roundPuzzleId: C, done: true, atSeconds: 1500 }, { roundPuzzleId: A, done: true, atSeconds: 3100 }, { roundPuzzleId: B, done: true, atSeconds: 5000 }] }));
        const model = new SheetModel(state, { now: () => 0 });
        const popover = sheetPuzzlesPopover(model, ROUND_TEAMS, `team:${uuid}`, new PendingChanges());

        assert.deepEqual(popover.items.map((item) => [item.label, item.name, item.done, item.atSeconds, item.duration]), [
            ['C', null, true, 1500, 1500],
            ['A', 'Lighthouse', true, 3100, 1600],
            ['B', null, true, 5000, 1900],
        ]);
        assert.equal(popover.deskUrl, `/en/manage-round-results/r-teams?entry=team%3A${uuid}`);

        const texts = { none: 'None', done: 'Finished', pieces: '%placed% / %pieces% pcs', piecesOnly: '%placed% pcs', ownTime: 'own %time%', editOnDesk: 'Edit on desk', newTab: '(new tab)' };
        const html = sheetPuzzlesPopoverHtml(popover, texts);
        assert.match(html, /<strong>C<\/strong><\/span><span class="sheet-puzzles-popover-state"><i class="bi bi-check-lg text-success" aria-hidden="true"><\/i><span class="visually-hidden">Finished<\/span> 0:25:00 <span class="text-body-secondary">own 0:25:00<\/span>/);
        assert.match(html, /<strong>A<\/strong> <span class="text-body-secondary">Lighthouse<\/span>.* 0:51:40 <span class="text-body-secondary">own 0:26:40/);
        assert.doesNotMatch(html, /Secret/);
        assert.match(html, /href="\/en\/manage-round-results\/r-teams\?entry=team%3A0195f3a2-7c1d-7e4a-9b2c-1d2e3f4a5b6c" target="_blank" rel="noopener" data-puzzles-desk/);

        // Unfinished: "312 / 500 pcs"; unsaved values shown; a puzzle without a split has no own time
        const flat = sheetPuzzlesPopover(model, ROUND_TEAMS, 'team:t-flat', new PendingChanges());
        assert.deepEqual(flat.items.map((item) => [item.label, item.piecesPlaced, item.piecesCount]), [['B', null, 500], ['A', 312, 500]]);
        assert.equal(flat.deskUrl, null, 'a ref the desk would ignore gets no link');
        assert.match(sheetPuzzlesPopoverHtml(flat, texts), /<strong>A<\/strong> <span class="text-body-secondary">Lighthouse<\/span><\/span><span class="sheet-puzzles-popover-state">312 \/ 500 pcs<\/span>/);
        const pending = new PendingChanges();
        pending.set('team:t-flat', 'puzzles', [{ roundPuzzleId: A, done: true }], RECORD);
        const unsaved = sheetPuzzlesPopoverHtml(sheetPuzzlesPopover(model, ROUND_TEAMS, 'team:t-flat', pending), texts);
        assert.match(unsaved, /Finished<\/span><\/span><\/li>/);
        assert.doesNotMatch(unsaved, /own/);
    });

    test('the popover: no record = "None" + the desk link; a total round or no entry = nothing', () => {
        const uuid = '0195f3a2-7c1d-7e4a-9b2c-1d2e3f4a5b6d';
        const state = pickState();
        state.rounds = state.rounds.map((round) => (round.id === ROUND_TEAMS ? { ...round, urls: { resultsDesk: '/desk' } } : round));
        state.teams.push(team(uuid, ROUND_TEAMS, 'Empty', { puzzles: null }));
        const model = new SheetModel(state, { now: () => 0 });
        const texts = { none: 'None', done: 'Finished', pieces: '%placed% / %pieces% pcs', piecesOnly: '%placed% pcs', ownTime: 'own %time%', editOnDesk: 'Edit on desk', newTab: '(new tab)' };
        const popover = sheetPuzzlesPopover(model, ROUND_TEAMS, `team:${uuid}`, null);

        assert.deepEqual(popover.items, []);
        assert.match(sheetPuzzlesPopoverHtml(popover, texts), /^<p class="sheet-puzzles-popover-none[^"]*">None<\/p><a [^>]*href="\/desk\?entry=team%3A/);
        assert.equal(sheetPuzzlesPopover(model, ROUND_PAIRS, 'team:t-corners', null), null);
        assert.equal(sheetPuzzlesPopover(model, ROUND_TEAMS, null, null), null);
        assert.equal(sheetPuzzlesPopoverHtml(null, texts), '');
    });

    test('a planned puzzle (planned_puzzles.js): only for "pick 1", only one of the round, and a record wins', () => {
        const one = { ...FORMAT, toSolve: 1 };
        const planned = { 'team:t-delta': B.toUpperCase(), 'team:t-flat': '018d0020-0000-0000-0000-0000000000ff' };

        assert.equal(plannedPuzzle(one, planned, 'team:t-delta'), B);
        assert.equal(plannedPuzzle(one, planned, 'team:t-flat'), null, 'not a puzzle of the round (any more)');
        assert.equal(plannedPuzzle(one, planned, 'team:t-other'), null);
        assert.equal(plannedPuzzle(one, undefined, 'team:t-delta'), null);
        assert.equal(plannedPuzzle(FORMAT, planned, 'team:t-delta'), null);
        assert.equal(plannedPuzzle(null, planned, 'team:t-delta'), null);
        assert.deepEqual(recordOrPlanned(one, planned, 'team:t-delta', null), [{ roundPuzzleId: B, done: false }]);
        assert.deepEqual(recordOrPlanned(one, planned, 'team:t-delta', [{ roundPuzzleId: A, done: true }]), [{ roundPuzzleId: A, done: true }]);
        assert.equal(recordOrPlanned(one, planned, 'team:t-flat', null), null);
    });

    test('a league night: the first result takes the planned puzzle along, nothing else does', () => {
        const state = pickState();
        const free = state.teams.find((one) => one.roundId === ROUND_TEAMS && one.id !== 't-flat');
        const ref = `team:${free.id}`;
        free.result = null;
        state.rounds = state.rounds.map((round) => (round.id === ROUND_TEAMS ? { ...round, puzzleFormat: { ...FORMAT, toSolve: 1 }, plannedPuzzles: { [ref]: B, 'team:t-flat': C } } : round));
        const model = new SheetModel(state, { now: () => 0 });
        const puzzlesOf = (from, to) => withPickRecords(officialEdit(ROUND_TEAMS, ref, 'result', from, to), model, pendingOf());

        const typed = puzzlesOf(null, { seconds: 3600 });
        assert.deepEqual(typed.action.results.map((change) => [change.field, change.from, change.to]), [
            ['result', null, { seconds: 3600 }],
            ['puzzles', null, [{ roundPuzzleId: B, done: true }]],
        ]);
        assert.equal(typed.action.results[0].group, typed.action.results[1].group);
        assert.deepEqual(typed.action.inverseResults.map((change) => [change.field, change.to]), [['result', null], ['puzzles', null]]);
        assert.deepEqual(replacedEntries(typed.action.results), [], 'a planned puzzle was never saved, so nothing is replaced');
        assert.deepEqual(puzzlesOf(null, { piecesPlaced: 120 }).action.results[1].to, [{ roundPuzzleId: B, done: false, piecesPlaced: 120 }]);

        // Did not start, a correction of a result saved without a puzzle, pieces the puzzle does not have: the result alone
        for (const [from, to] of [[null, { didNotStart: true }], [{ seconds: 3000 }, { seconds: 3600 }], [null, { piecesPlaced: 800 }]]) {
            const outcome = puzzlesOf(from, to);
            assert.deepEqual(outcome.action.results.map((change) => change.field), ['result'], JSON.stringify(to));
            assert.deepEqual(outcome.cleared, []);
        }

        // The cell says what is planned until something is recorded (Flat has a record)
        assert.equal(plannedLabel(model, ROUND_TEAMS, ref, null), 'B');
        assert.equal(plannedLabel(model, ROUND_TEAMS, 'team:t-flat', null), null);
        assert.equal(plannedLabel(model, ROUND_PAIRS, 'team:t-corners', null), null);
        const pending = new PendingChanges();
        pending.set(ref, 'result', { seconds: 3600 }, null);
        assert.equal(plannedLabel(model, ROUND_TEAMS, ref, pending), null);
    });
}
