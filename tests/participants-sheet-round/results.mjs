// sheet_results.js - the grammar of a result cell, table numbers, what a cell shows, ranks and the RecordRoundResults
// changes (with their exact inverse) an edit sends.

import assert from 'node:assert/strict';
import {
    enteredLabel,
    officialEdit,
    officialEdits,
    parseResultAs,
    parseResultInput,
    parseTableInput,
    parseTableNumber,
    parsedValue,
    resultEditText,
    resultKind,
    resultPreview,
    resultText,
    roundRankCells,
    roundRanks,
    swapAsResults,
    swapAssignments,
    tableHolder,
    wordList,
} from '../../assets/participants_sheet/sheet_results.js';
import { rankParts } from '../../assets/official_results_ranking.js';
import { tableLabels } from '../../assets/table_labels.js';
import { SheetModel } from '../../assets/participants_sheet/sheet_model.js';
import { SheetSaveQueue, DEBOUNCE_MS } from '../../assets/participants_sheet/sheet_save_queue.js';
import { ROUND_TEAMS, clock, fakeServer, ids, smallState } from '../participants-sheet-core/fixture.mjs';
import { RoundResultsCells } from '../../assets/participants_sheet/round/round_common.js';
import { openEditor } from '../../assets/official_results_pending_changes.js';
import { resultsAction } from '../../assets/participants_sheet/sheet_changes.js';

const PREVIEW = {
    finished: 'Finished in %time%',
    didNotFinish: (placed) => `Didn't finish: ${placed} ${placed === 1 ? 'piece' : 'pieces'} placed`,
    didNotStart: 'Did not start',
    noResult: 'No result',
    invalid: 'invalid',
    outOfRange: 'out of range',
    piecesRange: 'pieces 1 to %max%',
};
const SHOWN = { piecesPlaced: '%placed% pcs', piecesPlacedOf: '%placed% / %pieces% pcs', didNotStart: 'Did not start' };

const result = (input, options = {}) => parsedValue(parseResultInput(input, options));

export default function (test) {
    test('times: h:mm:ss, mm:ss and digits right-aligned (parseResultTime)', () => {
        assert.deepEqual(result('1:23:45'), { seconds: 5025 });
        assert.deepEqual(result('58:12'), { seconds: 3492 });
        assert.deepEqual(result('83:45'), { seconds: 5025 });
        assert.deepEqual(result('12345'), { seconds: 5025 });
        assert.deepEqual(result('5812'), { seconds: 3492 });
        assert.deepEqual(result('45'), { seconds: 45 });
        assert.deepEqual(result(' 1.23.45 '), { seconds: 5025 });
    });

    test('pieces placed: 479p, 479 p, 479 pcs, 479 pieces, 479/500, case and a trailing dot do not matter', () => {
        for (const input of ['479p', '479 p', '479 pcs', '479 PCS', '479pcs.', '479 pieces', '479 piece', '479/500', '479 / 500', '479/500 pcs']) {
            assert.deepEqual(result(input, { piecesCount: 500 }), { piecesPlaced: 479 }, input);
        }
    });

    test('pieces placed are 1 .. pieces - 1 (a finished puzzle gets a time)', () => {
        assert.deepEqual(parseResultInput('500p', { piecesCount: 500 }), { kind: 'error', reason: 'pieces_range', max: 499 });
        assert.deepEqual(parseResultInput('0p', { piecesCount: 500 }), { kind: 'error', reason: 'pieces_range', max: 499 });
        assert.deepEqual(result('499p', { piecesCount: 500 }), { piecesPlaced: 499 });
        // No single puzzle: the typed total, else the server's own upper bound
        assert.deepEqual(parseResultInput('300/300'), { kind: 'error', reason: 'pieces_range', max: 299 });
        assert.deepEqual(result('299/300'), { piecesPlaced: 299 });
        assert.deepEqual(result('99999p'), { piecesPlaced: 99999 });
    });

    test('did not start: DNS, any dash, the words of the page language', () => {
        for (const input of ['DNS', 'dns', '-', '–', '—', 'did not start', 'Did not start.']) {
            assert.deepEqual(result(input), { didNotStart: true }, input);
        }

        assert.deepEqual(result('Nenastoupil', { didNotStartWords: wordList('nenastoupil, nestartoval') }), { didNotStart: true });
        assert.deepEqual(result('479 dílků', { piecesCount: 1000, piecesWords: wordList('dílků, dílky') }), { piecesPlaced: 479 });
    });

    test('empty = no result; anything else is an error with the reason', () => {
        assert.deepEqual(parseResultInput('  '), { kind: 'empty' });
        assert.equal(result(''), null);
        assert.deepEqual(parseResultInput('abc'), { kind: 'error', reason: 'invalid' });
        assert.deepEqual(parseResultInput('1:60:00'), { kind: 'error', reason: 'invalid' });
        assert.deepEqual(parseResultInput('479'), { kind: 'error', reason: 'invalid' });
        assert.deepEqual(parseResultInput('24:00:00'), { kind: 'error', reason: 'out_of_range' });
        assert.equal(parsedValue(parseResultInput('abc')), undefined);
    });

    test('the editor starts with text that means the same value again', () => {
        for (const value of [{ seconds: 5025 }, { seconds: 59 }, { piecesPlaced: 479 }, { didNotStart: true }, null]) {
            assert.deepEqual(result(resultEditText(value), { piecesCount: 500 }), value);
        }

        assert.equal(resultEditText({ seconds: 5025 }), '1:23:45');
        assert.equal(resultEditText({ piecesPlaced: 479 }), '479p');
    });

    test('what a cell shows and the line under the editor', () => {
        assert.equal(resultText({ seconds: 3492 }, 500, SHOWN), '0:58:12');
        assert.equal(resultText({ piecesPlaced: 479 }, 500, SHOWN), '479 / 500 pcs');
        assert.equal(resultText({ piecesPlaced: 479 }, null, SHOWN), '479 pcs');
        assert.equal(resultText({ didNotStart: true }, null, SHOWN), 'Did not start');
        assert.equal(resultText(null, 500, SHOWN), '');
        assert.equal(resultPreview(parseResultInput('1:23:45'), PREVIEW), 'Finished in 1:23:45');
        assert.equal(resultPreview(parseResultInput('479p', { piecesCount: 500 }), PREVIEW), "Didn't finish: 479 pieces placed");
        assert.equal(resultPreview(parseResultInput('1p', { piecesCount: 500 }), PREVIEW), "Didn't finish: 1 piece placed");
        assert.equal(resultPreview(parseResultInput('DNS'), PREVIEW), 'Did not start');
        assert.equal(resultPreview(parseResultInput(''), PREVIEW), 'No result');
        assert.equal(resultPreview(parseResultInput('600p', { piecesCount: 500 }), PREVIEW), 'pieces 1 to 499');
        assert.equal(resultPreview(parseResultInput('x'), PREVIEW), 'invalid');
        assert.deepEqual(['finished', 'unfinished', 'dns', 'none'], [{ seconds: 1 }, { piecesPlaced: 1 }, { didNotStart: true }, null].map(resultKind));
    });

    test('table numbers: 1 .. 9999, empty = none', () => {
        assert.deepEqual(parseTableNumber('6'), { kind: 'number', value: 6 });
        assert.deepEqual(parseTableNumber(' #12 '), { kind: 'number', value: 12 });
        assert.deepEqual(parseTableNumber('9999'), { kind: 'number', value: 9999 });
        assert.deepEqual(parseTableNumber(''), { kind: 'empty' });

        for (const input of ['0', '10000', 'x', '1.5', '-3']) {
            assert.deepEqual(parseTableNumber(input), { kind: 'error', reason: 'invalid_table_number' }, input);
        }
    });

    test('"Table 6 is Ben\'s · Swap them": the holder, and one write with both entries\' from', () => {
        const entries = [{ ref: 'team:a', table: 3, displayName: 'Ann' }, { ref: 'team:b', table: 6, displayName: 'Ben' }, { ref: 'team:c', table: null, displayName: 'Cy' }];
        assert.equal(tableHolder(entries, 6, 'team:a').displayName, 'Ben');
        assert.equal(tableHolder(entries, 6, 'team:b'), null);
        assert.equal(tableHolder(entries, null, 'team:a'), null);

        const swap = swapAssignments(entries[0], 6, entries[1]);
        assert.deepEqual(swap, [{ entry: 'team:a', from: 3, number: 6 }, { entry: 'team:b', from: 6, number: 3 }]);
        // An entry without a table hands the holder none
        assert.deepEqual(swapAssignments(entries[2], 6, entries[1]), [{ entry: 'team:c', from: null, number: 6 }, { entry: 'team:b', from: 6, number: null }]);
        // Its undo as RecordRoundResults changes: the same two numbers back, three-way checked
        assert.deepEqual(swapAsResults('r1', swap), [
            { roundId: 'r1', ref: 'team:a', field: 'table_number', from: 3, to: 6 },
            { roundId: 'r1', ref: 'team:b', field: 'table_number', from: 6, to: 3 },
        ]);
    });

    test('an edit sends from = what the organiser saw, its undo the swapped change', () => {
        const action = officialEdit('r1', 'team:a', 'result', { seconds: 3600 }, { seconds: 3492 });
        assert.deepEqual(action.results, [{ roundId: 'r1', ref: 'team:a', field: 'result', from: { seconds: 3600 }, to: { seconds: 3492 } }]);
        assert.deepEqual(action.inverseResults, [{ roundId: 'r1', ref: 'team:a', field: 'result', from: { seconds: 3492 }, to: { seconds: 3600 } }]);
        assert.deepEqual(action.groups, []);
        assert.deepEqual(officialEdit('r1', 'team:a', 'qualified', false, true).inverseResults[0], { roundId: 'r1', ref: 'team:a', field: 'qualified', from: true, to: false });
        // Nothing changed - nothing sent
        assert.deepEqual(officialEdit('r1', 'team:a', 'result', { seconds: 1 }, { seconds: 1 }).results, []);

        const several = officialEdits([
            { roundId: 'r1', ref: 'team:a', field: 'result', from: null, to: { seconds: 1 } },
            { roundId: 'r1', ref: 'team:b', field: 'result', from: { seconds: 2 }, to: { seconds: 3 } },
        ], { key: 'paste' });
        assert.equal(several.label.key, 'paste');
        assert.deepEqual(several.inverseResults.map((change) => change.ref), ['team:b', 'team:a']);
    });

    test('ranks as the page shows them: ties share a rank, did not start and no result are unranked', () => {
        const ranks = roundRanks([
            { id: 'a', displayName: 'A', tableNumber: 1, result: { seconds: 100 } },
            { id: 'b', displayName: 'B', tableNumber: 2, result: { seconds: 90 } },
            { id: 'c', displayName: 'C', tableNumber: 3, result: { seconds: 100 } },
            { id: 'd', displayName: 'D', tableNumber: 4, result: { piecesPlaced: 400 } },
            { id: 'e', displayName: 'E', tableNumber: 5, result: { didNotStart: true } },
            { id: 'f', displayName: 'F', tableNumber: 6, result: null },
        ]);
        assert.deepEqual(Object.fromEntries(ranks), { b: 1, a: 2, c: 2, d: 4, e: null, f: null });
    });

    test('ranks of a round with divisions: the one within the division and the overall one, a name without a short label', () => {
        const one = { id: 'd1', name: 'Division 1', shortName: 'Dev 1' };
        const two = { id: 'd2', name: 'Open', shortName: null };
        const cells = roundRankCells([
            { id: 'a', displayName: 'A', tableNumber: 1, result: { seconds: 100 }, division: two },
            { id: 'b', displayName: 'B', tableNumber: 2, result: { seconds: 110 }, division: one },
            { id: 'c', displayName: 'C', tableNumber: 3, result: { seconds: 120 }, division: null },
            { id: 'd', displayName: 'D', tableNumber: 4, result: null, division: one },
        ]);
        assert.deepEqual(['a', 'b', 'c', 'd'].map((id) => rankParts(cells.get(id))), [
            { main: 'Open 1', overall: 1 },
            { main: 'Dev 1: 1', overall: 2 },
            { main: null, overall: 3 },
            null,
        ]);
        assert.deepEqual(rankParts(roundRankCells([{ id: 'a', displayName: 'A', tableNumber: 1, result: { seconds: 1 } }]).get('a')), { main: '1', overall: null });
    });

    test('a qualified mark ticked and unticked before it was sent sends nothing and leaves no "saving" marker', async () => {
        const time = clock();
        const server = fakeServer();
        const model = new SheetModel(smallState(), { now: time.now });
        const queue = new SheetSaveQueue({
            model,
            urls: { changes: '/c', state: '/s', record: '/r/__ROUND__', tables: '/t/__ROUND__' },
            csrfToken: 'csrf',
            request: server.request,
            newId: ids('cs'),
            schedule: time.schedule,
            cancel: time.cancel,
            now: time.now,
        });
        // What the controller's act() does with an action's results
        const act = (action) => {
            for (const change of action.results) {
                queue.results(change.roundId).set(change.ref, change.field, change.to, change.from);
            }

            queue.enqueueResults(ROUND_TEAMS);
        };

        act(officialEdit(ROUND_TEAMS, 'team:t-edge', 'qualified', false, true));
        assert.equal(model.marks.get('result:team:t-edge:qualified')?.state, 'saving');
        act(officialEdit(ROUND_TEAMS, 'team:t-edge', 'qualified', true, false));
        assert.equal(model.marks.get('result:team:t-edge:qualified'), null);

        await time.advance(DEBOUNCE_MS + 10);
        assert.equal(server.open().length, 0);
        assert.equal(queue.status().state, 'saved');
    });

    test('a result online timing recorded by itself, typed again: sent as the organiser\'s, its undo sends nothing (venue.md §4)', async () => {
        const seven = { seconds: 7 };
        const time = clock();
        const server = fakeServer();
        const state = smallState();
        state.teams = state.teams.map((team) => (team.id === 't-edge' ? { ...team, result: seven, enteredAutomatically: true } : team));
        const model = new SheetModel(state, { now: time.now });
        const queue = new SheetSaveQueue({
            model,
            urls: { changes: '/c', state: '/s', record: '/r/__ROUND__', tables: '/t/__ROUND__' },
            csrfToken: 'csrf',
            request: server.request,
            newId: ids('cs'),
            schedule: time.schedule,
            cancel: time.cancel,
            now: time.now,
        });
        const act = (action) => {
            for (const change of action.results) {
                queue.results(change.roundId).set(change.ref, change.field, change.to, change.from, change.group ?? null, change.adopt === true);
            }

            queue.enqueueResults(ROUND_TEAMS);
        };
        const cells = new RoundResultsCells({ model, round: { id: ROUND_TEAMS }, texts: { round: { t: (key) => key } }, queue });
        const team = model.team('t-edge');
        assert.equal(team.enteredAutomatically, true, 'the state says it');
        const editor = openEditor(queue.results(ROUND_TEAMS), 'team:t-edge', 'result', team.result);

        // A person's result: the same value is nothing to send
        assert.equal(cells.resultCommit(editor, seven, 'Eva', { text: '0:07' }), null);

        const answer = cells.resultCommit(editor, seven, null, { text: '0:07' }, true);
        assert.deepEqual(answer.action.results, [{ roundId: ROUND_TEAMS, ref: 'team:t-edge', field: 'result', from: seven, to: seven, adopt: true }]);
        // Only online timing writes an automatic result: the undo is a person's edit, the same value - nothing to send
        assert.deepEqual(answer.action.inverseResults, [{ roundId: ROUND_TEAMS, ref: 'team:t-edge', field: 'result', from: seven, to: seven }]);

        act(answer.action);
        await time.advance(DEBOUNCE_MS + 10);
        const sent = server.open();
        assert.equal(sent.length, 1);
        assert.deepEqual(sent[0].body.changes.map(({ entry, field, from, to }) => ({ entry, field, from, to })), [{ entry: 'team:t-edge', field: 'result', from: seven, to: seven }]);

        const undo = resultsAction(answer.action.inverseResults);
        assert.deepEqual(undo.results, [], 'nothing to send back');
        act({ results: answer.action.inverseResults });
        assert.equal(queue.results(ROUND_TEAMS).list().filter((cell) => cell.inFlight === null).length, 0);

        // A live update keeps the flag - and drops it once a person's write came
        model.mergeEntries([{ ref: 'team:t-edge', tableNumber: null, result: seven, qualified: false, enteredAt: '2026-12-18T10:00:00+00:00', enteredBy: null, enteredAutomatically: true }]);
        assert.equal(model.team('t-edge').enteredAutomatically, true);
        model.mergeEntries([{ ref: 'team:t-edge', tableNumber: null, result: seven, qualified: false, enteredAt: '2026-12-18T10:01:00+00:00', enteredBy: { name: 'Eva' } }]);
        assert.equal(model.team('t-edge').enteredAutomatically, false);
    });

    test('"entered by Eva · 10:42" in the round\'s time zone', () => {
        assert.equal(enteredLabel('Eva', '2026-10-08T08:42:00+00:00', { locale: 'en-GB', timeZone: 'Europe/Prague', template: 'entered by %name% · %time%' }), 'entered by Eva · 10:42');
        assert.equal(enteredLabel('Eva', '2026-10-08T17:42:00+00:00', { locale: 'en', timeZone: 'Europe/Prague' }), 'Eva · 19:42', 'an English page has 24 hours too');
        assert.equal(enteredLabel(null, null), '');
    });

    test('pieces placed of another total are refused: 499/1000 in a 500-piece round is not 499 of this puzzle', () => {
        assert.deepEqual(parseResultInput('499/1000', { piecesCount: 500 }), { kind: 'error', reason: 'pieces_total', total: 500 });
        assert.deepEqual(parseResultInput('499 / 500', { piecesCount: 500 }), { kind: 'result', result: { piecesPlaced: 499 } });
        // A round without one puzzle takes the typed total
        assert.deepEqual(parseResultInput('499/1000'), { kind: 'result', result: { piecesPlaced: 499 } });
        assert.equal(resultPreview(parseResultInput('499/1000', { piecesCount: 500 }), { ...PREVIEW, piecesTotal: 'this puzzle has %total%' }), 'this puzzle has 500');
    });

    test('a kind picked from the Alt+Down list reads digits its way: "Didn\'t finish" + 479 = 479 pieces placed', () => {
        assert.deepEqual(parseResultAs('unfinished', '479', { piecesCount: 500 }), { kind: 'result', result: { piecesPlaced: 479 } });
        assert.deepEqual(parseResultAs('unfinished', '479p', { piecesCount: 500 }), { kind: 'result', result: { piecesPlaced: 479 } });
        assert.deepEqual(parseResultAs('unfinished', '500', { piecesCount: 500 }), { kind: 'error', reason: 'pieces_range', max: 499 });
        // "Finished" keeps the cell's own grammar: digits right-aligned as h:mm:ss
        assert.deepEqual(parseResultAs('finished', '123', { piecesCount: 500 }), { kind: 'result', result: { seconds: 83 } });
        assert.deepEqual(parseResultAs(null, '479', { piecesCount: 500 }), { kind: 'error', reason: 'invalid' });
    });

    test('table labels: a labelled round reads a typed table as a label (folded key, numerals a label too), never a number beyond the list', () => {
        const lookup = tableLabels(['A1-1', 'A1-2', 'B1 L', '12']);
        assert.deepEqual(parseTableInput('a1 2', lookup), { kind: 'number', value: 2 });
        assert.deepEqual(parseTableInput(' b1l ', lookup), { kind: 'number', value: 3 });
        // "12" names table 4 here - not table number 12
        assert.deepEqual(parseTableInput('12', lookup), { kind: 'number', value: 4 });
        // "3" is no label of this round - the number 3 is never sent
        assert.deepEqual(parseTableInput('3', lookup), { kind: 'error', reason: 'unknown_table_label', label: '3' });
        assert.deepEqual(parseTableInput('Z9', lookup), { kind: 'error', reason: 'unknown_table_label', label: 'Z9' });
        assert.deepEqual(parseTableInput('  ', lookup), { kind: 'empty' });
        // A round of plain numbers parses exactly as before
        for (const text of ['', '7', '#7', '0', 'A1', '10000']) {
            assert.deepEqual(parseTableInput(text, null), parseTableNumber(text));
        }
    });
}
