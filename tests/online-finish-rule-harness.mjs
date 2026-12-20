// Runs the finish rule's twin - assets/online/compete_flow.js finishOf() and the page's merge of its own taps with the
// state's (pageFinish()) - through the cases src/Value/OnlineFinishRule.php is pinned against
// (tests/fixtures/online-finish-cases.json) and prints {scenario: "ok" | error} as JSON.
// tests/OnlineFinishRuleScriptTest.php asserts every one is "ok".

import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import {
    cameraMissing,
    codePartners,
    CONFIRM_POLL_MS,
    CONFIRM_FIRST_MS,
    CONFIRM_LONG_MS,
    confirmationPollMs,
    DECISION_POLL_MS,
    DECISION_WATCH_MS,
    HOST_POLL_MS,
    ownTapMoment,
    resultSettled,
    controlsOffer,
    currentFinish,
    effectiveMode,
    nextDeviceMode,
    deviceLook,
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
    PAIRED_POLL_MS,
    PAIRING_POLL_MS,
    pairingLive,
    pairingPollMs,
    pairingsOf,
    PARTNER_GONE_MS,
    PARTNER_POLL_MS,
    PARTNER_SILENT_MS,
    partnerSilenceMs,
    readyBlocker,
    readyRoles,
    rolesStale,
    saveDeviceMode,
    saveProgress,
    screenFor,
    takenByPartner,
    unpairedElsewhere,
    waitReason,
    waitsForHost,
    withoutEndedPairs,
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

scenario('a real Done after an undo on the other device stays: this page never flips back to running', () => {
    const startedAtMs = 1_792_000_000_000;
    const at = (ms) => startedAtMs + ms;
    const state = {
        round: { id: 'r1', startedAtMs, stoppedAtMs: null, minutesLimit: 60, status: 'running' },
        entry: {
            taps: 0,
            review: 'pending',
            confirmedMomentMs: null,
            runTaps: [{ eventId: 'a1', deviceId: 'A', momentMs: at(100000), receivedAtMs: at(100100), undone: true, continued: false, takenBackAtMs: at(102000) }],
        },
    };
    // B tapped 7 s after A's tap, 5 s after A took it back - in its outbox, then known to the server
    const progress = { ...emptyProgress(), ready: true, finishes: [{ eventId: 'b1', momentMs: at(107000), undone: false, continued: false }] };
    const view = deriveView(state, at(108000));

    assert.equal(pageFinish(state, progress, 'B')?.eventId, 'b1');
    assert.equal(screenFor({ state, view, consent: true, progress, finish: pageFinish(state, progress, 'B') }), 'finished');

    state.entry.runTaps.push({ eventId: 'b1', deviceId: 'B', momentMs: at(107000), receivedAtMs: at(107100), undone: false, continued: false, takenBackAtMs: null });
    assert.equal(pageFinish(state, progress, 'B')?.eventId, 'b1');
    assert.equal(pageFinish(state, { ...emptyProgress(), ready: true }, 'A')?.eventId, 'b1', 'on the device that took its tap back too');
});

scenario('a take-back made here counts from its own moment, before the state knows it', () => {
    const runTaps = [
        { eventId: 'a1', deviceId: 'A', momentMs: 100000, receivedAtMs: 100100, undone: false, continued: false, takenBackAtMs: null },
        { eventId: 'b1', deviceId: 'B', momentMs: 108000, receivedAtMs: 108100, undone: false, continued: false, takenBackAtMs: null },
    ];
    const state = { entry: { review: 'pending', confirmedMomentMs: null, runTaps } };

    for (const how of ['undone', 'continued']) {
        // Of the other device's tap (takenBack), and of its own (the tap itself)
        assert.equal(pageFinish(state, { finishes: [], takenBack: { a1: { how, atMs: 103000 } } }, 'B')?.eventId, 'b1', how);
        assert.equal(pageFinish(state, { finishes: [{ eventId: 'a1', momentMs: 100000, [how]: true, takenBackAtMs: 103000 }], takenBack: {} }, 'A')?.eventId, 'b1', how);
    }

    const storage = memoryStorage();
    const progress = { ...emptyProgress(), finishes: [{ eventId: 'b1', momentMs: 108000, undone: true, continued: false, takenBackAtMs: 109000 }], takenBack: { a1: { how: 'undone', atMs: 103000 } } };
    saveProgress(storage, 'p1', 'round-1', progress, 1000);
    const loaded = loadProgress(storage, 'p1', 'round-1', 1000);
    assert.equal(loaded.finishes[0].takenBackAtMs, 109000, 'kept over a reload');
    assert.deepEqual(loaded.takenBack, { a1: { how: 'undone', atMs: 103000 } });
});

// A camera round whose entry has these devices, A and B paired with a code
const devices = (...rows) => ({ round: { settings: { camera: 'required' } }, entry: { devices: rows, pairs: [['A', 'B']] } });
const alone = { round: { settings: { camera: 'required' } }, entry: { devices: [], pairs: [] } };

scenario('a device alone is exactly what it was: no pairing, every role, the sound', () => {
    assert.deepEqual(devicePlan({ mode: 'both', state: alone, deviceId: 'A' }), { paired: false, partner: null, films: true, controls: true, sound: true, mode: 'both' });
    assert.deepEqual(readyRoles({ mode: 'both', paired: false, sound: true }), { paired: false, roles: { camera: true, controls: true, sound: true } });
    assert.equal(rolesStale({ mode: 'both', state: alone, deviceId: 'A' }), false, 'it says what it is once, as before');
    assert.equal(cameraMissing({ mode: 'both', state: alone, deviceId: 'A' }), false);
    assert.equal(controlsOffer({ mode: 'both', state: alone, deviceId: 'A' }), 'no');
});

scenario('who is paired is the server\'s record: a chain of codes counts, a stranger\'s pair does not', () => {
    const state = { entry: { pairs: [['A', 'B'], ['B', 'C'], ['X', 'Y']] } };

    assert.deepEqual(codePartners(state, 'A'), ['B', 'C']);
    assert.deepEqual(codePartners(state, 'X'), ['Y']);
    assert.deepEqual(codePartners(state, 'Z'), []);
    assert.equal(codePartners({ entry: null }, 'A'), null, 'nothing known: nothing changes');
    assert.equal(pairingsOf(state, 'B'), 2);
});

scenario('the Done button of a pair: no camera, the sound until the state says otherwise', () => {
    const before = devicePlan({ mode: 'controls', state: devices(), deviceId: 'B' });
    assert.deepEqual(before, { paired: true, partner: null, films: false, controls: true, sound: true, mode: 'controls' });
    assert.deepEqual(readyRoles({ mode: 'controls', paired: true, sound: true }), { paired: true, roles: { camera: false, controls: true, sound: true } });

    const known = devicePlan({ mode: 'controls', state: devices({ deviceId: 'B', camera: false, controls: true, sound: false }, { deviceId: 'A', camera: true, controls: false, sound: true }), deviceId: 'B' });
    assert.equal(known.sound, false, 'the state names who has the sound');
    assert.equal(known.partner.deviceId, 'A');
});

scenario('a Done button without a camera: not ready in a camera round until another device films', () => {
    const filming = { deviceId: 'A', camera: true, controls: true, sound: false };

    // Just paired, the phone not ready yet - and the next round, before anybody is
    assert.equal(cameraMissing({ mode: 'controls', state: devices(), deviceId: 'B' }), true);
    assert.equal(cameraMissing({ mode: 'controls', state: devices({ deviceId: 'B', camera: false, controls: true, sound: true }), deviceId: 'B' }), true);
    assert.equal(cameraMissing({ mode: 'controls', state: devices({ ...filming, camera: false }), deviceId: 'B' }), true, 'the other one is there but does not film');
    assert.equal(cameraMissing({ mode: 'controls', state: devices(filming), deviceId: 'B' }), false);
    assert.equal(cameraMissing({ mode: 'controls', state: { ...devices(), round: { settings: { camera: 'none' } } }, deviceId: 'B' }), false, 'the simple timer needs no camera');
    assert.equal(devicePlan({ mode: 'controls', state: devices(), deviceId: 'B' }).films, false, 'a fresh Done button is never asked for the camera');
});

scenario('the saved mode never outlives the pairing', () => {
    for (const mode of ['controls', 'camera']) {
        assert.equal(devicePlan({ mode, state: alone, deviceId: 'B' }).mode, 'both', mode);
        assert.equal(devicePlan({ mode, state: alone, deviceId: 'B' }).films, true, mode);
        assert.equal(nextDeviceMode({ mode, state: alone, deviceId: 'B' }), 'both', `${mode} is forgotten`);
        assert.equal(nextDeviceMode({ mode, state: { entry: null }, deviceId: 'B' }), mode, 'a page without a round forgets nothing');
    }
});

scenario('the Done button is offered next to a device that films - after a code', () => {
    const filming = devices({ deviceId: 'B', camera: true, controls: true, sound: true }, { deviceId: 'A', camera: false, controls: true, sound: false });

    assert.equal(controlsOffer({ mode: 'both', state: filming, deviceId: 'A' }), 'yes');
    assert.equal(controlsOffer({ mode: 'both', state: filming, deviceId: 'B' }), 'no', 'never the only device that films');
    assert.equal(controlsOffer({ mode: 'both', state: alone, deviceId: 'C', otherDeviceActive: true }), 'pair', 'opened without a code: one is typed first');
});

scenario('the pairing code: looked for while it works, dropped when it has run out', () => {
    const pairing = { expiresAtMs: 600000 };
    const poll = (serverNowMs, more = {}) => pairingPollMs({ pairing, serverNowMs, paired: false, running: false, waitsForCamera: false, ...more });

    assert.equal(pairingLive(pairing, 599999), true);
    assert.equal(pairingLive(pairing, 600000), false);
    assert.equal(pairingLive(null, 0), false);
    assert.equal(poll(599999), PAIRING_POLL_MS);
    assert.equal(poll(600000), null, 'no more looking');
    assert.equal(poll(600000, { paired: true, running: true }), PAIRED_POLL_MS);
    assert.equal(poll(600000, { paired: true }), null);
    assert.equal(poll(600000, { waitsForCamera: true }), PAIRED_POLL_MS, 'the Done button looks for the camera device');
});

scenario('the device that showed the code films once the other one typed it, and keeps Done until that one is there', () => {
    assert.equal(nextDeviceMode({ mode: 'both', state: devices(), deviceId: 'A', partnerCame: true }), 'camera');
    assert.equal(nextDeviceMode({ mode: 'both', state: devices(), deviceId: 'A', partnerCame: true, otherDeviceActive: true }), 'both', 'not while another device films');
    assert.equal(nextDeviceMode({ mode: 'controls', state: devices(), deviceId: 'A', partnerCame: true }), 'controls');

    const before = devicePlan({ mode: 'camera', state: devices({ deviceId: 'A', camera: true, controls: true, sound: true }), deviceId: 'A' });
    assert.equal(before.controls, true, 'Done stays until the other device is ready');

    const there = devices({ deviceId: 'A', camera: true, controls: true, sound: false }, { deviceId: 'B', camera: false, controls: true, sound: true });
    const plan = devicePlan({ mode: 'camera', state: there, deviceId: 'A' });
    assert.equal(plan.sound, false, 'the Done button has the sound');
    assert.equal(plan.controls, false, 'no Done button on the camera device');
    assert.equal(rolesStale({ mode: 'camera', state: there, deviceId: 'A' }), true, 'it tells the server');
});

scenario('a device that was ready before it was paired tells the server - once it is listed right, no more', () => {
    assert.equal(rolesStale({ mode: 'camera', state: devices(), deviceId: 'A' }), true);
    assert.equal(rolesStale({ mode: 'camera', state: devices({ deviceId: 'A', camera: true, controls: true, sound: true }), deviceId: 'A' }), false);
    // The other device took the camera meanwhile: never taken back by an announcement
    assert.equal(rolesStale({ mode: 'camera', state: devices({ deviceId: 'A', camera: false, controls: false, sound: false }, { deviceId: 'B', camera: true, controls: true, sound: true }), deviceId: 'A' }), false);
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
    mode = nextDeviceMode({ mode, state: withPartner, deviceId: 'A', partnerCame: true });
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

    const next = devicePlan({ mode: 'camera', state: devices(), deviceId: 'A' });
    assert.equal(next.mode, 'both');
    assert.equal(next.controls, true);
    assert.equal(next.paired, false);
});

// The notebook (B) is the Done button of the phone (A), which films; each was heard of so long before the answer
const heardOf = ({ phone = 1000, notebook = 1000, camera = 'required' } = {}) => ({
    serverNowMs: 1_000_000,
    round: { id: 'r1', settings: { camera, autoConfirm: true } },
    entry: {
        devices: [
            { deviceId: 'A', camera: true, controls: false, sound: false, lastSeenMs: phone === null ? null : 1_000_000 - phone },
            { deviceId: 'B', camera: false, controls: true, sound: true, lastSeenMs: notebook === null ? null : 1_000_000 - notebook },
        ],
        pairs: [['A', 'B']],
    },
});

scenario('the filming phone dies: the Done button says so after 45 s and no sooner - and is calm again when it is back', () => {
    const notebook = (more) => deviceLook({ mode: 'controls', state: heardOf(more), deviceId: 'B' });

    // A healthy phone beats every 15 s - a late answer on top of it is still nothing
    for (const phone of [0, 15_000, 19_000, PARTNER_GONE_MS - 1]) {
        assert.deepEqual(notebook({ phone }), { look: 'controls', partner: 'answers', silentSinceMs: null, finish: 'full', gone: null, partnerGone: false }, String(phone));
    }

    assert.equal(notebook({ phone: PARTNER_GONE_MS }).gone, 'camera');
    assert.equal(notebook({ phone: 2000 }).gone, null, 'back again');
    assert.equal(notebook({ phone: null }).gone, null, 'the server does not know now: nothing is claimed');
    // Its own silence is not the other one's
    assert.equal(notebook({ notebook: 500_000 }).gone, null);
});

scenario('the Done button dies: the filming phone always has Finished, small while the other one answers, full once it does not', () => {
    const phone = (more) => deviceLook({ mode: 'camera', state: heardOf(more), deviceId: 'A' });

    assert.deepEqual(phone(), { look: 'camera', partner: 'answers', silentSinceMs: null, finish: 'small', gone: null, partnerGone: false });
    assert.equal(phone({ notebook: PARTNER_SILENT_MS - 1 }).finish, 'small');
    assert.deepEqual(phone({ notebook: PARTNER_SILENT_MS }), { look: 'camera', partner: 'answers', silentSinceMs: null, finish: 'full', gone: null, partnerGone: false });
    assert.equal(phone({ notebook: PARTNER_GONE_MS }).gone, 'finish');
    assert.equal(phone({ notebook: null }).finish, 'small');
    // Its roles stay what they are: what the page shows never makes the two fight over the link
    assert.deepEqual(readyRoles({ mode: 'camera', paired: true, sound: false }).roles, { camera: true, controls: false, sound: false });
});

scenario('one fact per device: each goes silent and comes back - one warning that fits it, the panel and Finished agree', () => {
    // What the page shows from deviceLook(): the warning (one at most), the panel's line, the size of Finished
    const page = (look) => ({
        warning: look.gone,
        panel: look.partner === 'silent' ? `not answering since ${look.silentSinceMs}` : (look.partner === 'answers' ? 'connected' : null),
        finish: look.finish,
    });
    const phone = (more, heard) => page(deviceLook({ mode: 'camera', state: heardOf(more), deviceId: 'A', heard }));
    const notebook = (more, heard) => page(deviceLook({ mode: 'controls', state: heardOf(more), deviceId: 'B', heard }));

    // Both answer
    assert.deepEqual(phone(), { warning: null, panel: 'connected', finish: 'small' });
    assert.deepEqual(notebook(), { warning: null, panel: 'connected', finish: 'full' });

    // The notebook (Done button) goes silent: the phone films on - never "no pictures are taken" there
    assert.deepEqual(phone({ notebook: PARTNER_SILENT_MS }), { warning: null, panel: 'connected', finish: 'full' }, 'the big button first, quietly');
    assert.deepEqual(phone({ notebook: PARTNER_GONE_MS }), { warning: 'finish', panel: `not answering since ${1_000_000 - PARTNER_GONE_MS}`, finish: 'full' });
    assert.deepEqual(phone({ notebook: 2_000 }), { warning: null, panel: 'connected', finish: 'small' }, 'back again');

    // The phone (camera) goes silent: the notebook says nobody films and offers to
    assert.deepEqual(notebook({ phone: PARTNER_GONE_MS + 10_000 }), { warning: 'camera', panel: `not answering since ${1_000_000 - PARTNER_GONE_MS - 10_000}`, finish: 'full' });
    assert.deepEqual(notebook({ phone: 2_000 }), { warning: null, panel: 'connected', finish: 'full' }, 'back again');

    // Each device judges only the other one - its own silence (its page was the one away) is nothing to warn about
    assert.deepEqual(phone({ phone: 500_000 }), { warning: null, panel: 'connected', finish: 'small' });
    assert.deepEqual(notebook({ notebook: 500_000 }), { warning: null, panel: 'connected', finish: 'full' });

    // A page without answers of its own claims nothing new: no warning, and the panel does not say "not answering" either
    assert.deepEqual(phone({ notebook: PARTNER_GONE_MS }, false), { warning: null, panel: 'connected', finish: 'full' });
    assert.deepEqual(notebook({ phone: PARTNER_GONE_MS }, false), { warning: null, panel: 'connected', finish: 'full' });

    // Never two warnings, never "no pictures" on a device that films, never "connected" beside a warning
    for (const mode of ['camera', 'controls', 'both']) {
        for (const deviceId of ['A', 'B']) {
            for (const silence of [0, PARTNER_SILENT_MS, PARTNER_GONE_MS, 600_000, null]) {
                for (const heard of [true, false]) {
                    const look = deviceLook({ mode, state: heardOf({ phone: deviceId === 'B' ? silence : 1000, notebook: deviceId === 'A' ? silence : 1000 }), deviceId, heard });
                    const what = `${mode} ${deviceId} ${silence} ${heard}`;
                    assert.ok(look.gone === null || ['camera', 'finish'].includes(look.gone), what);
                    assert.ok(!(look.gone === 'camera' && look.look !== 'controls'), what);
                    assert.equal(look.gone !== null, look.partner === 'silent' && look.look !== 'both', what);
                    assert.equal(look.silentSinceMs !== null, look.partner === 'silent', what);
                    assert.equal(look.partnerGone, look.partner === 'silent', what);
                }
            }
        }
    }
});

scenario('a round without a camera: every device is simply a timer, whatever it was for', () => {
    for (const [mode, deviceId] of [['camera', 'A'], ['controls', 'B'], ['both', 'A']]) {
        const look = deviceLook({ mode, state: heardOf({ camera: 'none' }), deviceId });
        assert.deepEqual([look.look, look.finish, look.gone], ['both', 'full', null], mode);
        assert.equal(controlsOffer({ mode, state: heardOf({ camera: 'none' }), deviceId }), 'no', mode);
    }

    // Nobody needs the other one there - only the sound it may have
    assert.deepEqual(deviceLook({ mode: 'camera', state: heardOf({ camera: 'none', notebook: 60_000 }), deviceId: 'A' }), { look: 'both', partner: 'silent', silentSinceMs: 940_000, finish: 'full', gone: null, partnerGone: true });
    // Alone, in either round: exactly the page of before two devices
    assert.deepEqual(deviceLook({ mode: 'both', state: alone, deviceId: 'A' }), { look: 'both', partner: null, silentSinceMs: null, finish: 'full', gone: null, partnerGone: false });
});

scenario('a device that is missed is asked about more often for a moment, then as before', () => {
    const poll = (phone, more = {}) => pairingPollMs({
        pairing: null, serverNowMs: 0, paired: true, running: true, waitsForCamera: false,
        partnerSilence: partnerSilenceMs({ mode: 'controls', state: heardOf({ phone }), deviceId: 'B' }), ...more,
    });

    assert.equal(poll(15_500), PAIRED_POLL_MS);
    assert.equal(poll(16_000), PARTNER_POLL_MS);
    assert.equal(poll(PARTNER_GONE_MS - 1), PARTNER_POLL_MS);
    assert.equal(poll(PARTNER_GONE_MS), PAIRED_POLL_MS, 'gone is gone - it is heard of when it comes back');
    assert.equal(poll(null), PAIRED_POLL_MS);
    assert.equal(pairingPollMs({ pairing: null, serverNowMs: 0, paired: false, running: true, waitsForCamera: false }), null, 'a device alone: as before');
});

scenario('why "I\'m ready" waits: the first thing missing, in order', () => {
    const on = { camera: { status: 'live' }, clock: { synced: true }, mode: 'required' };
    const off = { status: 'off' };
    const notSynced = { synced: false };

    assert.equal(readyBlocker(on), null);
    assert.equal(readyBlocker({ ...on, camera: off, clock: notSynced }), 'camera_clock');
    assert.equal(readyBlocker({ ...on, camera: off }), 'camera');
    assert.equal(readyBlocker({ ...on, clock: notSynced, detectionBlocks: true }), 'clock');
    assert.equal(readyBlocker({ ...on, detectionBlocks: true }), 'detection');
    // The Done button next to a phone that is not ready: its clock is fine, nobody films
    assert.equal(readyBlocker({ camera: off, clock: { synced: true }, mode: 'none', cameraMissing: true }), 'partner');
    assert.equal(readyBlocker({ camera: off, clock: notSynced, mode: 'none', cameraMissing: true }), 'clock');
    assert.equal(readyBlocker({ camera: off, clock: { synced: true }, mode: 'none' }), null);
});

scenario('"Use only this device": the other one is no partner at once, before the server knows - and may be paired again', () => {
    const ended = new Set(['A|B']);
    const state = withoutEndedPairs(heardOf(), ended);

    assert.deepEqual(codePartners(state, 'A'), []);
    assert.equal(devicePlan({ mode: 'both', state, deviceId: 'A' }).paired, false, 'its row stays for the review - it is no partner');
    assert.equal(devicePlan({ mode: 'both', state, deviceId: 'A' }).sound, true, 'the sound comes back with it');
    assert.equal(deviceLook({ mode: 'both', state, deviceId: 'A' }).finish, 'full');
    assert.equal(ended.size, 1, 'the server still lists them');

    const told = { ...heardOf(), entry: { ...heardOf().entry, pairs: [] } };
    assert.equal(withoutEndedPairs(told, ended), told);
    assert.equal(ended.size, 0, 'it knows now');
    assert.deepEqual(codePartners(withoutEndedPairs(heardOf(), ended), 'A'), ['B'], 'paired again later');
});

scenario('the device that was let go says so and has no Finished any more', () => {
    const before = heardOf();
    const after = { ...before, entry: { ...before.entry, pairs: [] } };

    assert.equal(unpairedElsewhere(before, after, 'B'), true);
    assert.equal(unpairedElsewhere(after, after, 'B'), false, 'once');
    assert.equal(unpairedElsewhere(null, after, 'B'), false, 'a page just loaded');
    assert.equal(unpairedElsewhere(before, before, 'B'), false);
    assert.equal(unpairedElsewhere(before, { ...after, entry: null }, 'B'), false, 'nothing known');
    assert.equal(unpairedElsewhere(before, { ...after, round: { ...after.round, id: 'r2' } }, 'B'), false, 'another round');

    // It never agreed to the photos (it was only the Done button): still said, before they are asked for
    const running = { ...after, round: { id: 'r1', status: 'running', startedAtMs: 900_000, stoppedAtMs: null, endsAtMs: 4_500_000, minutesLimit: 60 } };
    const screen = (more) => screenFor({ state: running, view: deriveView(running, 1_000_000), consent: false, progress: { ...emptyProgress(), ready: true }, finish: null, ...more });
    assert.equal(screen({ takenOver: true }), 'taken_over');
    assert.equal(screen({ takenOver: false }), 'welcome');
});

scenario('a result is settled only by the server - and never by a tap its puzzler took back', () => {
    const tap = (more) => ({ eventId: 'a1', deviceId: 'A', momentMs: 920_000, undone: false, continued: false, ...more });
    const second = tap({ eventId: 'a2', momentMs: 990_000 });
    const entry = (more) => ({ entry: { review: 'pending', confirmedMomentMs: null, ...more } });

    assert.equal(resultSettled(entry(), [tap()]), false);
    assert.equal(resultSettled(entry({ review: 'confirmed', confirmedMomentMs: 920_000 }), [tap()]), true);
    assert.equal(resultSettled(entry({ review: 'confirmed', confirmedMomentMs: 921_500 }), [tap()]), true, 'the organiser moved it');
    assert.equal(resultSettled(entry({ review: 'confirmed', confirmedMomentMs: null }), []), true, 'the pieces');
    assert.equal(resultSettled(entry({ decidedByPerson: { seconds: 920 } }), [tap()]), true, 'typed at the results desk');
    assert.equal(resultSettled(entry({ review: 'confirmed', confirmedMomentMs: 920_000 }), [tap({ continued: true }), second]), false, 'the old result goes');
    // A person decided - published, qualified, typed the same: settled whatever was tapped since, nothing polled for it
    const person = entry({ review: 'confirmed', confirmedMomentMs: 920_000, decidedByPerson: { seconds: 20 } });
    assert.equal(resultSettled(person, [tap({ continued: true }), second]), true, 'a person\'s result is never "saved" again');
    assert.equal(resultSettled(entry({ decidedByPerson: { piecesPlaced: 412 } }), []), true);
    assert.equal(resultSettled(entry({ decidedByPerson: {} }), [tap()]), false, 'nothing readable: not decided');
    assert.equal(resultSettled(entry({ review: 'confirmed', confirmedMomentMs: 920_000 }), [tap({ undone: true })]), false);
    assert.equal(resultSettled(null, null), false);
});

scenario('a device let go says which of its own taps is saved', () => {
    const tap = (more) => ({ eventId: 'a1', deviceId: 'A', momentMs: 920_000, undone: false, continued: false, ...more });

    assert.equal(ownTapMoment([tap(), tap({ deviceId: 'B', momentMs: 950_000 })], 'A'), 920_000);
    assert.equal(ownTapMoment([tap({ deviceId: 'B' })], 'A'), null);
    assert.equal(ownTapMoment([tap({ undone: true }), tap({ continued: true })], 'A'), null);
    assert.equal(ownTapMoment([tap({ continued: true }), tap({ momentMs: 990_000 })], 'A'), 990_000);
    assert.equal(ownTapMoment(null, 'A'), null);
});

scenario('an automatic camera round: the page asks whether its finish was confirmed, and says why it waits', () => {
    const finish = { eventId: 'b1', momentMs: 950_000 };
    const state = heardOf();

    const ask = (more) => confirmationPollMs({ state, report: finish, settled: false, serverNowMs: 950_000, ...more });

    assert.equal(ask(), CONFIRM_FIRST_MS, 'asked right after its turn');
    assert.equal(ask({ serverNowMs: 970_000 }), CONFIRM_FIRST_MS - 20_000);
    assert.equal(ask({ serverNowMs: 950_000 + CONFIRM_FIRST_MS }), CONFIRM_POLL_MS);
    assert.equal(ask({ serverNowMs: 950_000 + CONFIRM_LONG_MS }), HOST_POLL_MS);
    assert.equal(ask({ settled: true }), DECISION_POLL_MS, 'recorded: now and then, whether a person changed it');
    assert.equal(ask({ settled: true, serverNowMs: 950_000 + DECISION_WATCH_MS }), null, 'not for ever');
    assert.equal(ask({ report: null }), null);
    assert.equal(ask({ state: heardOf({ camera: 'none' }) }), CONFIRM_FIRST_MS, 'the simple timer too');
    const reviewed = { ...state, round: { settings: { camera: 'required' } } };
    assert.equal(ask({ state: reviewed }), DECISION_POLL_MS, 'a person confirms: the page learns it without a reload');
    assert.equal(ask({ state: reviewed, decided: true }), null, 'decided: nothing more to ask');
    assert.equal(ask({ decided: true }), null);
    assert.equal(ask({ state: reviewed, serverNowMs: 950_000 + DECISION_WATCH_MS - 1 }), DECISION_POLL_MS);
    assert.equal(ask({ state: reviewed, serverNowMs: 950_000 + DECISION_WATCH_MS }), null);

    const poll = (more) => pairingPollMs({ pairing: null, serverNowMs: 0, paired: false, running: true, waitsForCamera: false, ...more });
    assert.equal(poll({ confirmIn: CONFIRM_POLL_MS }), CONFIRM_POLL_MS);
    assert.equal(poll({ paired: true, confirmIn: CONFIRM_POLL_MS }), CONFIRM_POLL_MS, 'the sooner of the two');
    assert.equal(poll({ paired: true, confirmIn: CONFIRM_FIRST_MS }), PAIRED_POLL_MS);
    assert.equal(poll(), null);

    const waiting = { ...state, entry: { ...state.entry, waitsForHost: true, waitsForPictures: true, finish } };
    assert.equal(waitsForHost({ state: waiting, finish, progress: emptyProgress(), isPending: () => false, serverNowMs: 1_000_000 }), true);
    assert.equal(waitReason(waiting), 'pictures');
    assert.equal(waitReason({ ...waiting, entry: { ...waiting.entry, waitsForPictures: undefined } }), 'late');
    assert.equal(waitReason({ ...waiting, entry: { ...waiting.entry, waitsForPictures: undefined, waitsAfterRemoval: true } }), 'removal');
});

process.stdout.write(JSON.stringify(results));
