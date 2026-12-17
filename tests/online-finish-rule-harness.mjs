// Runs the finish rule's twin - assets/online/compete_flow.js finishOf() and the page's merge of its own taps with the
// state's (pageFinish()) - through the cases src/Value/OnlineFinishRule.php is pinned against
// (tests/fixtures/online-finish-cases.json) and prints {scenario: "ok" | error} as JSON.
// tests/OnlineFinishRuleScriptTest.php asserts every one is "ok".

import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import {
    becomesCameraDevice,
    currentFinish,
    effectiveMode,
    nextDeviceMode,
    devicePlan,
    emptyProgress,
    evidenceWanted,
    finishOf,
    loadDeviceMode,
    loadProgress,
    memoryStorage,
    mergeFinishTaps,
    openedFromPairing,
    pageFinish,
    readyRoles,
    saveDeviceMode,
    saveProgress,
    screenFor,
    takenByPartner,
} from '../assets/online/compete_flow.js';
import { deriveView } from '../assets/online/round_state.js';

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
            takenBackAtMs: tap.takenBackAtMs ?? null,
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

const devices = (...rows) => ({ entry: { devices: rows } });

scenario('a device alone is exactly what it was: no pairing, every role, the sound', () => {
    assert.deepEqual(devicePlan({ mode: 'both', state: devices(), deviceId: 'A' }), { paired: false, partner: null, films: true, controls: true, sound: true, mode: 'both' });
    assert.deepEqual(readyRoles({ mode: 'both', paired: false, sound: true }), { paired: false, roles: { camera: true, controls: true, sound: true } });
});

scenario('the Done button of a pair: no camera, the sound until the state says otherwise', () => {
    const alone = devicePlan({ mode: 'controls', state: devices(), deviceId: 'B' });
    assert.deepEqual(alone, { paired: true, partner: null, films: false, controls: true, sound: true, mode: 'controls' });
    assert.deepEqual(readyRoles({ mode: 'controls', paired: true, sound: true }), { paired: true, roles: { camera: false, controls: true, sound: true } });

    const known = devicePlan({ mode: 'controls', state: devices({ deviceId: 'B', camera: false, controls: true, sound: false }, { deviceId: 'A', camera: true, controls: false, sound: true }), deviceId: 'B' });
    assert.equal(known.sound, false, 'the state names who has the sound');
    assert.equal(known.partner.deviceId, 'A');
});

scenario('the device that showed the code films once a Done-button device of its entry is there', () => {
    const partnerCame = devices({ deviceId: 'B', camera: false, controls: true, sound: true });

    assert.equal(becomesCameraDevice({ mode: 'both', state: partnerCame, deviceId: 'A', otherDeviceActive: false }), true);
    assert.equal(becomesCameraDevice({ mode: 'both', state: partnerCame, deviceId: 'A', otherDeviceActive: true }), false, 'not while another device films');
    assert.equal(becomesCameraDevice({ mode: 'both', state: devices(), deviceId: 'A', otherDeviceActive: false }), false);
    assert.equal(becomesCameraDevice({ mode: 'controls', state: partnerCame, deviceId: 'A', otherDeviceActive: false }), false);

    const plan = devicePlan({ mode: 'camera', state: partnerCame, deviceId: 'A' });
    assert.equal(plan.sound, false, 'the Done button has the sound');
    assert.equal(plan.controls, false, 'no Done button on the camera device');
});

scenario('a camera taken by the other device of the pair is no takeover - one taken by a stranger is', () => {
    const pair = devices({ deviceId: 'B', camera: true, controls: true, sound: true }, { deviceId: 'A', camera: false, controls: true, sound: false });

    assert.equal(takenByPartner(pair, 'A', 'B'), true);
    assert.equal(takenByPartner(pair, 'A', 'C'), false);
    assert.equal(takenByPartner(devices(), 'A', 'B'), false);
    assert.equal(takenByPartner(pair, 'A', null), false);
});

scenario('/pair opens the link with #paired - nothing else does', () => {
    assert.equal(openedFromPairing('#paired'), true);
    assert.equal(openedFromPairing('paired'), true);
    assert.equal(openedFromPairing(''), false);
    assert.equal(openedFromPairing('#ABC123'), false);
});

scenario('the mode and the take-backs of another device\'s taps are kept on the device', () => {
    const storage = memoryStorage();

    assert.equal(loadDeviceMode(storage, 'p1'), 'both');
    saveDeviceMode(storage, 'p1', 'controls');
    assert.equal(loadDeviceMode(storage, 'p1'), 'controls');
    saveDeviceMode(storage, 'p1', 'nonsense');
    assert.equal(loadDeviceMode(storage, 'p1'), 'both');

    const progress = { ...emptyProgress(), ready: true, takenBack: { a1: 'undone', x: 'junk' }, evidence: ['b1'] };
    saveProgress(storage, 'p1', 'round-1', progress, 1000);
    const loaded = loadProgress(storage, 'p1', 'round-1', 1000);
    assert.deepEqual(loaded.takenBack, { a1: { how: 'undone', atMs: null } }, 'the word an older page kept still reads');
    assert.deepEqual(loaded.evidence, ['b1']);
    assert.deepEqual(loadProgress(storage, 'p1', 'round-1', 2000).takenBack, {}, 'another run starts with none');

    // A device alone keeps its run as it always did
    saveProgress(storage, 'p2', 'round-1', emptyProgress(), 1000);
    assert.deepEqual(JSON.parse(storage.getItem('msp-compete:p2:round-1:run:1000')), { finishes: [], pieces: null });
});

scenario('the camera device takes the evidence of the other device\'s taps once, while its buffer holds them', () => {
    const state = {
        entry: {
            runTaps: [
                { eventId: 'b1', deviceId: 'B', momentMs: 100000, receivedAtMs: 100100, undone: false, continued: false },
                { eventId: 'b0', deviceId: 'B', momentMs: 90000, receivedAtMs: 90100, undone: true, continued: false },
                { eventId: 'a1', deviceId: 'A', momentMs: 101000, receivedAtMs: 101100, undone: false, continued: false },
                { eventId: 'b2', deviceId: 'B', momentMs: 20000, receivedAtMs: 20100, undone: false, continued: false },
            ],
        },
    };

    assert.deepEqual(evidenceWanted(state, { evidence: [] }, 'A', 115000).map((tap) => tap.eventId), ['b1']);
    assert.deepEqual(evidenceWanted(state, { evidence: ['b1'] }, 'A', 115000), [], 'once');
});

scenario('the other device\'s Done puts this page on its finished screen; an undo here takes it off', () => {
    const startedAtMs = 1_792_000_000_000;
    const state = {
        round: { id: 'r1', startedAtMs, stoppedAtMs: null, minutesLimit: 60, status: 'running' },
        entry: { taps: 1, review: 'pending', confirmedMomentMs: null, runTaps: [{ eventId: 'a1', deviceId: 'A', momentMs: startedAtMs + 60000, receivedAtMs: startedAtMs + 60100, undone: false, continued: false }] },
    };
    const view = deriveView(state, startedAtMs + 65000);
    const progress = { ...emptyProgress(), ready: true };

    assert.equal(screenFor({ state, view, consent: true, progress, finish: pageFinish(state, progress, 'B') }), 'finished');

    const undone = { ...progress, takenBack: { a1: 'undone' } };
    assert.equal(screenFor({ state, view, consent: true, progress: undone, finish: pageFinish(state, undone, 'B') }), 'running');
});

scenario('the Done-button device dies: "Use only this device" stays, the dead partner\'s row changes nothing', () => {
    const withPartner = devices({ deviceId: 'B', camera: false, controls: true, sound: true }, { deviceId: 'A', camera: true, controls: false, sound: false });
    let mode = 'both';

    // The code is on screen and the notebook comes: the phone films from now on
    mode = nextDeviceMode({ mode, state: withPartner, deviceId: 'A', awaitingPartner: true });
    assert.equal(mode, 'camera');
    assert.equal(devicePlan({ mode, state: withPartner, deviceId: 'A' }).controls, false);

    // Polls later, the code gone: still the camera device
    assert.equal(nextDeviceMode({ mode, state: withPartner, deviceId: 'A' }), 'camera');

    // The notebook died - "Use only this device"; every later state still names its row
    mode = 'both';

    for (let poll = 0; poll < 3; poll++) {
        mode = nextDeviceMode({ mode, state: withPartner, deviceId: 'A' });
    }

    assert.equal(mode, 'both');
    assert.equal(devicePlan({ mode, state: withPartner, deviceId: 'A' }).controls, true, 'the Done button is back');
});

scenario('the camera device dies: the Done-button device films and keeps Done while the dead phone is still named', () => {
    const pair = devices({ deviceId: 'B', camera: false, controls: true, sound: true }, { deviceId: 'A', camera: true, controls: false, sound: false });
    // "Film with this device" (compete_controller.js useAsCamera()): both, its own claim on the way
    let mode = 'both';

    // Heartbeats before its claim is stored still name the dead phone
    for (let beat = 0; beat < 3; beat++) {
        mode = nextDeviceMode({ mode, state: pair, deviceId: 'B', takenOver: true, holder: 'A', filmChosen: true });
    }

    assert.equal(mode, 'both');

    // Its claim is through: the server names it - the next state has the rows swapped
    const swapped = devices({ deviceId: 'B', camera: true, controls: true, sound: true }, { deviceId: 'A', camera: false, controls: false, sound: false });
    assert.equal(nextDeviceMode({ mode, state: swapped, deviceId: 'B', holder: 'B' }), 'both');
    assert.deepEqual(readyRoles({ mode, paired: true, sound: true }).roles, { camera: true, controls: true, sound: true });
});

scenario('a plain swap: the other device of the pair takes the camera, this one becomes its Done button', () => {
    const pair = devices({ deviceId: 'B', camera: true, controls: true, sound: true }, { deviceId: 'A', camera: false, controls: false, sound: false });

    assert.equal(nextDeviceMode({ mode: 'camera', state: pair, deviceId: 'A', takenOver: true, holder: 'B' }), 'controls');
    assert.equal(nextDeviceMode({ mode: 'camera', state: pair, deviceId: 'A', takenOver: true, holder: 'C' }), 'camera', 'a stranger is a takeover, as before');
    assert.equal(nextDeviceMode({ mode: 'controls', state: pair, deviceId: 'A', takenOver: true, holder: 'B' }), 'controls');
});

scenario('a camera device without its partner (the next round, another day) films and has Done', () => {
    assert.equal(effectiveMode('camera', []), 'both');
    assert.equal(effectiveMode('camera', [{ deviceId: 'B' }]), 'camera');
    assert.equal(effectiveMode('controls', []), 'controls');

    const alone = devicePlan({ mode: 'camera', state: devices(), deviceId: 'A' });
    assert.equal(alone.mode, 'both');
    assert.equal(alone.controls, true);
    assert.equal(alone.paired, false);
});

process.stdout.write(JSON.stringify(results));
