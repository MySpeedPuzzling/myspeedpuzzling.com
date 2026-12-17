// Runs the finish rule's twin - assets/online/compete_flow.js finishOf() and the page's merge of its own taps with the
// state's (pageFinish()) - through the cases src/Value/OnlineFinishRule.php is pinned against
// (tests/fixtures/online-finish-cases.json) and prints {scenario: "ok" | error} as JSON.
// tests/OnlineFinishRuleScriptTest.php asserts every one is "ok".

import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { currentFinish, finishOf, mergeFinishTaps, pageFinish } from '../assets/online/compete_flow.js';

const results = {};

function scenario(name, run) {
    try {
        run();
        results[name] = 'ok';
    } catch (error) {
        results[name] = String(error?.stack ?? error);
    }
}

const fixture = JSON.parse(readFileSync(new URL('./fixtures/online-finish-cases.json', import.meta.url), 'utf8'));

for (const testCase of fixture.cases) {
    scenario(`case: ${testCase.name}`, () => {
        const taps = testCase.taps.map((tap) => ({
            eventId: tap.id,
            deviceId: tap.device,
            momentMs: tap.momentMs,
            arrivalMs: tap.arrivalMs,
            undone: tap.undone === true,
            continued: tap.continued === true,
        }));
        const options = { confirmedMomentMs: testCase.confirmedMomentMs ?? null, fromMs: testCase.fromMs ?? null };
        const page = finishOf(taps, { ...options, keepPuzzlingTakesBack: true });
        const review = finishOf(taps, { ...options, keepPuzzlingTakesBack: false });
        const expect = testCase.expect;

        if (expect.page === null) {
            assert.equal(page.finish, null, 'page');
        } else {
            assert.equal(page.finish?.eventId, expect.page.id, 'page');
            assert.equal(page.finish.momentMs, expect.page.momentMs, 'page');
            assert.equal(page.finish.lastMomentMs, expect.page.lastMomentMs, 'page');
        }

        if (expect.review === null) {
            assert.equal(review.finish, null, 'review');
        } else {
            assert.equal(review.finish?.eventId, expect.review.id, 'review');
            assert.equal(review.finish.momentMs, expect.review.momentMs, 'review');
        }

        assert.deepEqual(review.earlierElsewhere, expect.earlierElsewhere);
        assert.equal(page.countingFinishes, expect.countingFinishes);
        assert.deepEqual(page.continuedMomentsMs, expect.continuedMomentsMs ?? []);
    });
}

scenario('one device: currentFinish() is its last tap neither undone nor continued, as before', () => {
    const first = { eventId: 'a1', momentMs: 100000, undone: false, continued: false };
    const second = { eventId: 'a2', momentMs: 104000, undone: true, continued: false };
    const third = { eventId: 'a3', momentMs: 120000, undone: false, continued: false };

    assert.equal(currentFinish({ finishes: [first, second, third] }), third);
    assert.equal(currentFinish({ finishes: [first, second] }), first);
    assert.equal(currentFinish({ finishes: [{ ...first, continued: true }] }), null);
    assert.equal(currentFinish(null), null);
});

scenario('the merge: the state\'s taps, then this device\'s own not there yet; take-backs from either side count', () => {
    const state = {
        entry: {
            runTaps: [
                { eventId: 'a1', deviceId: 'A', momentMs: 100000, receivedAtMs: 100100, undone: false, continued: false },
                { eventId: 'b1', deviceId: 'B', momentMs: 103000, receivedAtMs: 103100, undone: false, continued: false },
            ],
        },
    };
    // This device (B) took back A's tap - the state does not know yet
    const progress = {
        finishes: [{ eventId: 'b1', momentMs: 103000, undone: false, continued: false }],
        takenBack: { a1: 'undone' },
    };
    const taps = mergeFinishTaps(state, progress, 'B');

    assert.equal(taps.length, 2);
    assert.equal(taps.find((tap) => tap.eventId === 'a1').undone, true);
    assert.equal(pageFinish(state, progress, 'B'), null);

    // A tap of this device still in its outbox comes after everything the server has
    const later = { ...progress, takenBack: {}, finishes: [...progress.finishes, { eventId: 'b2', momentMs: 300000, undone: false, continued: false }] };
    assert.equal(mergeFinishTaps(state, later, 'B').find((tap) => tap.eventId === 'b2').arrivalMs, null);
    assert.equal(pageFinish(state, later, 'B').eventId, 'b2');
});

scenario('the merge: another device\'s tap the state names is this page\'s finish too', () => {
    const state = {
        entry: {
            review: 'pending',
            confirmedMomentMs: null,
            runTaps: [{ eventId: 'a1', deviceId: 'A', momentMs: 100000, receivedAtMs: 100100, undone: false, continued: false }],
        },
    };
    const finish = pageFinish(state, { finishes: [], takenBack: {} }, 'B');

    assert.equal(finish.eventId, 'a1');
    assert.equal(finish.deviceId, 'A');
    assert.equal(finish.lastMomentMs, 100000);
    assert.equal(finish.own, false);
});

scenario('the merge: a result confirmed from a tap freezes the time the page shows', () => {
    const state = {
        entry: {
            review: 'confirmed',
            confirmedMomentMs: 100000,
            runTaps: [
                { eventId: 'a1', deviceId: 'A', momentMs: 100000, receivedAtMs: 100100, undone: false, continued: false },
                { eventId: 'b1', deviceId: 'B', momentMs: 97000, receivedAtMs: 300000, undone: false, continued: false },
            ],
        },
    };

    assert.equal(pageFinish(state, { finishes: [], takenBack: {} }, 'B').momentMs, 100000);
});

scenario('the merge: without the state\'s taps (an older server) only this device\'s own count', () => {
    const progress = { finishes: [{ eventId: 'a1', momentMs: 100000, undone: false, continued: false }] };

    assert.equal(pageFinish({ entry: { taps: 3 } }, progress, 'A').eventId, 'a1');
    assert.equal(pageFinish({ entry: { taps: 3 } }, { finishes: [] }, 'A'), null);
});

process.stdout.write(JSON.stringify(results));
