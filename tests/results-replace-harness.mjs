// Runs assets/official_results_replace.js (when replacing a saved result asks, and the words of the question) and
// assets/live_entry_replace.js (this tab's own saves, the carried result) through their scenarios and prints
// {scenario: "ok" | error} as JSON - tests/ResultsReplaceScriptTest.php asserts every one is "ok". The texts of the
// question come from the PHP test (the real English and Czech catalogues), as the pages hand them over.

import assert from 'node:assert/strict';
import { mostlyFilled, otherRound, replacedEntries, replaceQuestion, replacesValue, ReplaceTexts, saveQuestion } from '../assets/official_results_replace.js';
import { entryOfCarry, isOwnRecentSave, rememberOwnSave, takeCarry, writeCarry } from '../assets/live_entry_replace.js';
import { todo } from '../assets/live_entry_my_tables.js';
import { roundDay, roundOptions } from '../assets/live_entry_page.js';

const TEXTS = JSON.parse(process.argv[2] ?? '{}');
const A = '018d0020-0000-0000-0000-00000000000a';
const B = '018d0020-0000-0000-0000-00000000000b';
const NOW = Date.parse('2026-03-17T20:00:00Z');
const results = {};

function scenario(name, run) {
    try {
        run();
        results[name] = 'ok';
    } catch (e) {
        results[name] = `${e.message}`;
    }
}

function change(ref, from, to, field = 'result') {
    return { roundId: 'r1', ref, field, from, to };
}

function storage() {
    const values = new Map();

    return { getItem: (key) => values.get(key) ?? null, setItem: (key, value) => values.set(key, value), removeItem: (key) => values.delete(key) };
}

scenario('a first result, the same result and other fields replace nothing', () => {
    assert.equal(replacesValue('result', null, { seconds: 60 }), false);
    assert.equal(replacesValue('result', { seconds: 60 }, { seconds: 60 }), false);
    assert.equal(replacesValue('table_number', 4, 5), false);
    assert.equal(replacesValue('qualified', true, false), false);
});

scenario('another time, unfinished, did not start and cleared replace', () => {
    for (const to of [{ seconds: 61 }, { piecesPlaced: 400 }, { didNotStart: true }, null]) {
        assert.equal(replacesValue('result', { seconds: 60 }, to), true, JSON.stringify(to));
    }

    assert.equal(replacesValue('result', { didNotStart: true }, { seconds: 60 }), true);
});

scenario('a puzzle record completed replaces nothing, another puzzle, order or split does', () => {
    const b = { roundPuzzleId: B, done: false };
    assert.equal(replacesValue('puzzles', [b], [{ roundPuzzleId: B, done: true, atSeconds: 900 }]), false);
    assert.equal(replacesValue('puzzles', [{ roundPuzzleId: B, done: true, atSeconds: 900 }], [{ roundPuzzleId: B, done: true, atSeconds: 900 }, { roundPuzzleId: A, done: false }]), false);
    assert.equal(replacesValue('puzzles', [b], [{ roundPuzzleId: A, done: false }]), true);
    assert.equal(replacesValue('puzzles', [b], null), true);
    assert.equal(replacesValue('puzzles', [{ roundPuzzleId: A, done: true }, { roundPuzzleId: B, done: true }], [{ roundPuzzleId: B, done: true }, { roundPuzzleId: A, done: true }]), true);
    assert.equal(replacesValue('puzzles', [{ roundPuzzleId: B, done: true, atSeconds: 900 }], [{ roundPuzzleId: B, done: true, atSeconds: 910 }]), true);
});

scenario('changes of one entry count once, with what stays', () => {
    const replaced = replacedEntries([
        change('team:1', { seconds: 60 }, { seconds: 70 }),
        change('team:1', [{ roundPuzzleId: A, done: true }], [{ roundPuzzleId: B, done: true }], 'puzzles'),
        change('team:2', null, { seconds: 70 }),
        change('team:3', { seconds: 60 }, null),
        change('team:4', { seconds: 60 }, { seconds: 60 }),
        change('team:4', [{ roundPuzzleId: A, done: true }], [{ roundPuzzleId: B, done: true }], 'puzzles'),
        change('team:5', 3, 4, 'table_number'),
    ]);
    assert.deepEqual(replaced.map((entry) => [entry.ref, entry.cleared, entry.hadResult]), [['team:1', false, true], ['team:3', true, true], ['team:4', false, true]]);
    assert.deepEqual(replaced[2].from.result, { seconds: 60 });
});

scenario('a round is mostly filled from more than half of its entries', () => {
    assert.equal(mostlyFilled({ total: 21, withResult: 21 }), true);
    assert.equal(mostlyFilled({ total: 20, withResult: 10 }), false);
    assert.equal(mostlyFilled({ total: 20, withResult: 11 }), true);
    assert.equal(mostlyFilled({ total: 0, withResult: 0 }), false);
});

scenario('the live entry asks about the round once per page session', () => {
    const replaced = replacedEntries([change('team:1', { seconds: 60 }, { seconds: 70 })]);
    assert.equal(saveQuestion({ replaced: [], published: true }), 'none');
    assert.equal(saveQuestion({ replaced, published: false, filledAtOpen: false }), 'button');
    assert.equal(saveQuestion({ replaced, published: true }), 'round');
    assert.equal(saveQuestion({ replaced, filledAtOpen: true }), 'round');
    assert.equal(saveQuestion({ replaced, published: true, confirmed: 'published' }), 'button');
    assert.equal(saveQuestion({ replaced, filledAtOpen: true, confirmed: 'saved' }), 'button');
    // Published since the answer: asked again
    assert.equal(saveQuestion({ replaced, published: true, filledAtOpen: true, confirmed: 'saved' }), 'round');
    // This device's own value of moments ago
    assert.equal(saveQuestion({ replaced, published: true, filledAtOpen: true, own: true }), 'button');
    // A puzzle chosen at the table, no result yet
    assert.equal(saveQuestion({ replaced: replacedEntries([change('team:1', [{ roundPuzzleId: A, done: false }], [{ roundPuzzleId: B, done: false }], 'puzzles')]), published: true }), 'button');
});

const week = (number, startsAt, withResult, more = {}) => ({ id: `week-${number}`, name: `Week ${number}`, category: 'duo', startsAt, resultsPublished: withResult > 0, entries: { total: 21, withResult }, ...more });

scenario('tonight\'s empty night is offered, never one still to come', () => {
    const rounds = [
        week(1, '2026-03-03T18:00:00Z', 21), week(2, '2026-03-10T18:00:00Z', 20), week(3, '2026-03-17T18:00:00Z', 0),
        week(4, '2026-03-24T18:00:00Z', 0), week(5, '2026-03-31T18:00:00Z', 0), week(6, '2026-04-07T18:00:00Z', 0),
    ];
    assert.equal(otherRound(rounds, 'week-1', NOW)?.id, 'week-3');
    // The results are typed in the morning after
    assert.equal(otherRound(rounds, 'week-1', NOW + 14 * 3600 * 1000)?.id, 'week-3');
    // A night without its teams yet is still the right one
    assert.equal(otherRound(rounds.map((round) => (round.id === 'week-3' ? { ...round, entries: { total: 0, withResult: 0 } } : round)), 'week-1', NOW)?.id, 'week-3');
    assert.equal(otherRound(rounds.slice(0, 2), 'week-1', NOW), null);
    assert.equal(otherRound(rounds.filter((round) => round.id !== 'week-3'), 'week-1', NOW), null);
});

scenario('two rounds that fit equally are no offer, a running one wins', () => {
    const rounds = [week(1, '2026-03-03T18:00:00Z', 21), week('3a', '2026-03-17T18:00:00Z', 0), week('3b', '2026-03-17T18:00:00Z', 2, { resultsPublished: false })];
    assert.equal(otherRound(rounds, 'week-1', NOW), null);
    rounds[2].stopwatch = { status: 'running' };
    assert.equal(otherRound(rounds, 'week-1', NOW)?.id, 'week-3b');
    assert.equal(otherRound(rounds.map((round) => ({ ...round, category: round.id === 'week-1' ? 'solo' : 'duo' })), 'week-1', NOW), null);
});

const describe = (values) => (values.result ? `${values.result.seconds} s` : '');
const question = (locale, count, facts = {}) => replaceQuestion(new ReplaceTexts(TEXTS[locale]), {
    replaced: replacedEntries(Array.from({ length: count }, (_, index) => change(`team:${index}`, { seconds: 60 }, facts.clear && index < facts.clear ? null : { seconds: 70 + index }))),
    roundName: 'Week 1',
    published: true,
    describe,
    nameOf: (entry) => `Team ${entry.ref.slice(5)}`,
    ...facts,
});

scenario('the question names the round, how many results it has, three lines and the rest', () => {
    const asked = question('en', 12, { existing: 21 });
    assert.deepEqual(asked, {
        title: 'Replace 12 published results?',
        round: 'Week 1',
        note: 'This round has 21 results and they are public.',
        what: '12 results of Week 1 will be replaced:',
        lines: [0, 1, 2].map((index) => ({ name: `Team ${index}`, from: '60 s', to: `${70 + index} s` })),
        more: 'and 9 more',
        back: 'Go back',
        confirm: 'Replace 12 results',
        other: null,
    });
});

scenario('one result, cleared results and a mix have their own words', () => {
    const one = question('en', 1, { other: { id: 'week-3', name: 'Week 3' } });
    assert.equal(one.title, 'Replace a published result?');
    assert.equal(one.note, 'The results of this round are public.');
    assert.equal(one.confirm, 'Replace');
    assert.equal(one.more, '');
    assert.equal(one.other, 'Enter into Week 3 instead');
    const cleared = question('en', 2, { clear: 2, published: false });
    assert.deepEqual([cleared.title, cleared.what, cleared.confirm, cleared.note, cleared.lines[0].to], ['Remove 2 saved results?', '2 results of Week 1 will be removed:', 'Remove 2 results', '', 'no result']);
    const mixed = question('en', 4, { clear: 1 });
    assert.deepEqual([mixed.what, mixed.confirm, mixed.more], ['4 results of Week 1 will be replaced or removed:', 'Replace 4 results', 'and 1 more']);
});

scenario('Czech plurals', () => {
    assert.equal(question('cs', 3).title, 'Nahradit 3 zveřejněné výsledky?');
    assert.equal(question('cs', 12).what, 'V kole Week 1 se nahradí 12 výsledků:');
    assert.equal(new ReplaceTexts(TEXTS.cs).t('count_published', {}, 2), 'Nahrazeny 2 zveřejněné výsledky');
});

scenario('every text of every locale reads for every count', () => {
    for (const [locale, texts] of Object.entries(TEXTS)) {
        for (const key of Object.keys(texts)) {
            for (const count of [1, 2, 5, 21]) {
                const text = new ReplaceTexts(texts).t(key, { round: 'R' }, count);
                assert.ok(text !== '' && !/[%{}|]|\[|results_replace/.test(text), `${locale} ${key} ${count}: ${text}`);
            }
        }
    }
});

scenario('a value this device saved moments ago is its own, ten minutes and that value only', () => {
    const session = storage();
    const saved = { result: { seconds: 60 }, puzzles: [{ roundPuzzleId: A, done: true }] };
    rememberOwnSave(session, 'team:1', saved, NOW);
    assert.equal(isOwnRecentSave(session, 'team:1', { ...saved, puzzles: [{ roundPuzzleId: A, done: true, atSeconds: 60 }] }, NOW + 60000), true);
    assert.equal(isOwnRecentSave(session, 'team:1', { ...saved, result: { seconds: 61 } }, NOW + 60000), false);
    assert.equal(isOwnRecentSave(session, 'team:2', saved, NOW + 60000), false);
    assert.equal(isOwnRecentSave(session, 'team:1', saved, NOW + 11 * 60000), false);
    // No storage (a private window): nothing is own, nothing throws
    rememberOwnSave(null, 'team:1', saved, NOW);
    assert.equal(isOwnRecentSave(null, 'team:1', saved, NOW), false);
});

scenario('a typed result goes along to the same people only', () => {
    const session = storage();
    const pair = (ref, ids, name = null) => ({ ref, name, members: ids.map((participantId) => ({ participantId })) });
    writeCarry(session, 'week-3', pair('team:1', ['p2', 'P1']), { seconds: 3600 }, NOW);
    assert.equal(takeCarry(session, 'week-4', NOW + 1000), null);
    assert.equal(takeCarry(session, 'week-3', NOW + 1000), null, 'read once');
    writeCarry(session, 'week-3', pair('team:1', ['p2', 'P1']), { seconds: 3600 }, NOW);
    const carry = takeCarry(session, 'week-3', NOW + 1000);
    assert.equal(entryOfCarry([pair('team:7', ['p1', 'p3']), pair('team:8', ['p1', 'p2'])], carry)?.ref, 'team:8');
    assert.equal(entryOfCarry([pair('team:7', ['p1', 'p2', 'p3'])], carry), null);
    assert.equal(entryOfCarry([pair('team:8', ['p1', 'p2'])], { ...carry, value: null }), null);
    writeCarry(session, 'week-3', pair('team:1', [], 'Córner Crew'), { seconds: 3600 }, NOW);
    const named = takeCarry(session, 'week-3', NOW);
    assert.equal(entryOfCarry([pair('team:9', [], 'Corner crew')], named)?.ref, 'team:9');
    assert.equal(entryOfCarry([pair('team:9', [], 'Corner crew'), pair('team:10', [], 'Corner crew')], named), null);
    writeCarry(session, 'week-3', pair('team:1', ['p1']), { seconds: 3600 }, NOW);
    assert.equal(takeCarry(session, 'week-3', NOW + 3 * 60000), null, 'outdated');
});

scenario('who has no result yet: the whole round by table, then by name', () => {
    const entry = (ref, name, tableNumber, result = null) => ({ ref, displayName: name, tableNumber, result });
    const entries = [entry('team:1', 'Zed', null), entry('team:2', 'Amy', null), entry('team:3', 'Cid', 7), entry('team:4', 'Bob', 2), entry('team:5', 'Eva', 1, { seconds: 60 })];
    const waiting = new Map([['team:4', [{ entryRef: 'team:4', field: 'result', to: { seconds: 5 }, seq: 1, state: 'pending' }]]]);
    assert.deepEqual(todo(entries, null, new Map()).entries.map((item) => item.ref), ['team:4', 'team:3', 'team:2', 'team:1']);
    assert.deepEqual(todo(entries, null, waiting, 2), { entries: [entries[2], entries[1]], count: 3 });
});

scenario('the round picker says the day and how many results a round has', () => {
    const rounds = [week(1, '2026-03-03T12:00:00Z', 21), week(3, '2026-03-17T12:00:00Z', 0, { stopwatch: { status: 'running' } })];
    assert.deepEqual(roundOptions(rounds, 'week-3', 'Running', (round) => [roundDay(round.startsAt, 'en', NOW), `${round.entries.withResult}/${round.entries.total}`, '']).map((option) => option.label.replace(/,/g, '')), ['Week 1 · Tue 3 Mar · 21/21', 'Week 3 · Tue 17 Mar · 0/21 · Running']);
    assert.equal(roundDay('2025-03-04T12:00:00Z', 'en', NOW).replace(/,/g, ''), 'Tue 4 Mar 2025');
    // The day at the venue, whatever zone the device is in (18:00 in Chicago is the next day in UTC and in Europe)
    const evening = (zone) => roundDay('2026-03-04T00:00:00Z', 'en', NOW, zone).replace(/,/g, '');
    assert.equal(evening('America/Chicago'), 'Tue 3 Mar');
    assert.equal(evening('Europe/Prague'), 'Wed 4 Mar');
    assert.equal(roundDay('2026-01-01T00:30:00Z', 'en', NOW, 'America/Denver').replace(/,/g, ''), 'Wed 31 Dec 2025');
    assert.equal(evening('Not/AZone'), evening(undefined), 'an unknown zone = the device\'s');
    assert.equal(roundDay(null, 'en', NOW), '');
    assert.equal(roundDay('', 'en', NOW), '');
});

process.stdout.write(JSON.stringify(results));
