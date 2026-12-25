// Runs the online review's pure modules - assets/online/review_logic.js (the review page) and
// assets/online/review_control.js (the control room) - through their scenarios and prints {scenario: "ok" | error} as
// JSON. tests/OnlineReviewScriptTest.php asserts every one is "ok".

import assert from 'node:assert/strict';
import {
    finishMoments,
    openingMoment,
    formatAdjustment,
    formatElapsed,
    frameSlices,
    momentConfirmation,
    nearestFrame,
    nextMoment,
    nextToReview,
    piecesConfirmation,
    photosAround,
    piecesPlaced,
    reloadedLine,
    officialLine,
    resultRemoved,
    resultSeconds,
    reviewKey,
    roundMarks,
    splitByRun,
    stepIndex,
    summarize,
    checkFirst,
    confirmedCount,
    initialFilter,
    hasSomethingToCheck,
    lookAtCounts,
    lookLine,
    mainConfirmation,
} from '../assets/online/review_logic.js';
import { EXTRA, GROUP_DONE, GROUP_FINE, GROUP_PROBLEM, endedLeadsTo, extraLeftText, extraPhase, freshness, offlineToCome, rowOrder, rowState, summaryOf, urgencyOf, waitingForReview } from '../assets/online/control_rows.js';
import {
    agoParts,
    countsOf,
    detectorStatus,
    matchesFilter,
    ONLINE_FRESH_MS,
    participantView,
    photoChanged,
    startReach,
} from '../assets/online/review_control.js';
import { gapMark, GapMarks } from '../assets/online/review_gaps.js';

// The start on a whole second
const START = 1_792_000_000_000;
const TAP = START + (47 * 60 + 12) * 1000 + 345;

/**
 * A burst as frame_buffer.js builds it: frames 100 ms apart around `momentMs`, `size` bytes each, one after another.
 */
function burstManifest(momentMs, { before = 5, after = 5, size = 1000, jitter = 0 } = {}) {
    const manifest = [];
    let offset = 0;

    for (let step = -before; step <= after; step++) {
        manifest.push({ offset, length: size, captureMs: momentMs + step * 100 + jitter * (step % 2) });
        offset += size;
    }

    return manifest;
}

function participant(overrides = {}) {
    return {
        participantId: 'p-1',
        entryId: 'e-1',
        name: 'Olivia Online',
        country: 'cz',
        seen: true,
        readyAtMs: START - 600_000,
        activeDeviceId: 'phone-a',
        readyClockRttMs: 40,
        presence: {
            lastSeenMs: START - 5_000,
            deviceId: 'phone-a',
            visible: true,
            camera: { ok: true, w: 1920, h: 1080, fps: 30 },
            clock: { offsetMs: -12.5, rttMs: 38 },
            outbox: { events: 0, media: 2 },
        },
        finish: null,
        reported: null,
        review: 'pending',
        flags: [],
        photo: null,
        ...overrides,
    };
}

const scenarios = {
    async 'the official time of a moment: whole seconds since the start, rounded down'() {
        assert.equal(resultSeconds(TAP, START), 47 * 60 + 12);
        assert.equal(resultSeconds(START + 999, START), 0);
        assert.equal(resultSeconds(START + 1000, START), 1);
        assert.equal(resultSeconds(START - 1, START), null, 'before the start gives no time');
    },

    async 'a burst manifest becomes its frames in capture order, each a slice of the one object'() {
        const manifest = burstManifest(TAP, { size: 900 });
        const shuffled = [manifest[3], manifest[0], ...manifest.slice(4), manifest[1], manifest[2]];
        const frames = frameSlices(shuffled, 900 * manifest.length);

        assert.equal(frames.length, 11);
        assert.deepEqual(frames.map((frame) => frame.index), [0, 1, 2, 3, 4, 5, 6, 7, 8, 9, 10]);
        assert.deepEqual(frames.map((frame) => frame.offset), [0, 900, 1800, 2700, 3600, 4500, 5400, 6300, 7200, 8100, 9000]);
        assert.ok(frames.every((frame, index) => index === 0 || frame.captureMs > frames[index - 1].captureMs));
        assert.equal(frames[5].captureMs, TAP);
    },

    async 'a frame outside the object, or without a capture time, is left out'() {
        const frames = frameSlices([
            { offset: 0, length: 500, captureMs: START + 1 },
            { offset: 500, length: 600, captureMs: START + 2 },
            // past the end of the 1100-byte object
            { offset: 1000, length: 200, captureMs: START + 3 },
            { offset: 100, length: 0, captureMs: START + 4 },
            { offset: -1, length: 10, captureMs: START + 5 },
            { offset: 10, length: 10, captureMs: 'soon' },
            null,
        ], 1100);

        assert.deepEqual(frames.map((frame) => frame.captureMs), [START + 1, START + 2]);
        // Without a known size every well-formed frame is taken
        assert.equal(frameSlices([{ offset: 900, length: 200, captureMs: START }], null).length, 1);
        assert.deepEqual(frameSlices(null), []);
    },

    async 'the moment of a frame is its capture time to the millisecond'() {
        const frames = frameSlices([{ offset: 0, length: 10, captureMs: START + 1234.6 }, { offset: 10, length: 10, captureMs: START + 1334.4 }]);

        assert.deepEqual(frames.map((frame) => frame.momentMs), [START + 1235, START + 1334]);
    },

    async 'the burst opens at the frame closest to the tap - the earlier one on a tie'() {
        const frames = frameSlices(burstManifest(TAP));

        assert.equal(nearestFrame(frames, TAP), 5);
        assert.equal(nearestFrame(frames, TAP + 49), 5);
        assert.equal(nearestFrame(frames, TAP + 51), 6);
        assert.equal(nearestFrame(frames, TAP + 50), 5, 'a tie takes the earlier frame');
        assert.equal(nearestFrame(frames, TAP - 10_000), 0);
        assert.equal(nearestFrame([], TAP), -1);
    },

    async 'stepping through frames and participants stops at the ends'() {
        assert.equal(stepIndex(5, 1, 11), 6);
        assert.equal(stepIndex(10, 1, 11), 10);
        assert.equal(stepIndex(0, -1, 11), 0);
        assert.equal(stepIndex(-1, 1, 3), 0, 'nothing selected: down picks the first');
        assert.equal(stepIndex(-1, -1, 3), 2, 'nothing selected: up picks the last');
        assert.equal(stepIndex(0, 1, 0), -1);
    },

    async 'a confirmed moment is the button when it is a tap, the reviewer when moved'() {
        const taps = [{ momentMs: TAP }, { momentMs: TAP + 60_000 }];

        assert.deepEqual(momentConfirmation(TAP, taps), { momentMs: TAP, source: 'button', pieces: null });
        assert.deepEqual(momentConfirmation(TAP + 400.4, taps), { momentMs: TAP + 400, source: 'reviewer', pieces: null });
        assert.deepEqual(momentConfirmation(TAP + 60_000, taps), { momentMs: TAP + 60_000, source: 'button', pieces: null });
        assert.equal(momentConfirmation(null, taps), null);
    },

    async 'pieces placed: a whole number from 1, below the puzzle\'s pieces'() {
        assert.deepEqual(piecesConfirmation(' 2688 ', 3000), { momentMs: null, source: 'reviewer', pieces: 2688 });
        assert.equal(piecesConfirmation('3000', 3000), null, 'a complete puzzle is a time, not pieces');
        assert.equal(piecesConfirmation('0', 3000), null);
        assert.equal(piecesConfirmation('12.5', 3000), null);
        assert.equal(piecesConfirmation('', 3000), null);
        assert.deepEqual(piecesConfirmation('99999', null), { momentMs: null, source: 'reviewer', pieces: 99999 });
    },

    async 'reported pieces left convert through the puzzle\'s piece count'() {
        assert.equal(piecesPlaced('left', 312, 3000), 2688);
        assert.equal(piecesPlaced('placed', 312, 3000), 312);
        assert.equal(piecesPlaced('left', 312, null), null, 'unknown piece count');
        assert.equal(piecesPlaced('left', 3500, 3000), 0);
        assert.equal(piecesPlaced(null, 312, 3000), null);
        assert.equal(piecesPlaced('left', null, 3000), null);
    },

    async 'moments on the round clock with tenths, never rounded up'() {
        assert.equal(formatElapsed((47 * 60 + 12) * 1000 + 345), '00:47:12.3');
        assert.equal(formatElapsed(999), '00:00:00.9');
        assert.equal(formatElapsed(3_600_000 + 99), '01:00:00.0');
        assert.equal(formatElapsed(-1500), '-00:00:01.5');
        assert.equal(formatElapsed(null), '');
    },

    async 'the timeline keeps the moments of earlier runs (before a Reset) apart'() {
        const old = { id: 'a', type: 'start.seen', earlierRun: true };
        const ready = { id: 'b', type: 'device.ready', earlierRun: false };
        const unmarked = { id: 'c', type: 'finish.button' };

        assert.deepEqual(splitByRun([old, ready, unmarked]), { current: [ready, unmarked], earlier: [old] });
        assert.deepEqual(splitByRun(undefined), { current: [], earlier: [] });
        assert.deepEqual(splitByRun([{ earlierRun: 'yes' }]).earlier, [], 'only a true flag');
    },

    async 'a reload in the timeline says how long the page was gone when the phone knew (stream RP)'() {
        // With tenths, like the timeline's moments
        assert.deepEqual(reloadedLine({ goneMs: 12_345, screen: 'running' }), { key: 'event_page_reloaded_gone', params: { time: '00:00:12.3' } });
        assert.deepEqual(reloadedLine({ goneMs: 2 * 3_600_000 + 61_000 }), { key: 'event_page_reloaded_gone', params: { time: '02:01:01.0' } });
        assert.deepEqual(reloadedLine({ goneMs: 37 }), { key: 'event_page_reloaded_gone', params: { time: '00:00:00.0' } });

        // Not known (a private window keeps nothing, a mark of another round) - the plain line
        for (const data of [{ goneMs: null }, {}, null, { goneMs: -1 }, { goneMs: '12' }]) {
            assert.deepEqual(reloadedLine(data), { key: 'event_page_reloaded', params: {} }, JSON.stringify(data));
        }
    },

    async 'the adjustment reads with a sign and a tenth of a second'() {
        assert.equal(formatAdjustment(400), '+0.4 s');
        assert.equal(formatAdjustment(-1250), '−1.3 s');
        assert.equal(formatAdjustment(40), '0.0 s');
        assert.equal(formatAdjustment(0), '0.0 s');
        assert.equal(formatAdjustment(undefined), '');
    },

    // The same cases as AccuracySummaryTest (PHP) - the review page and the accuracy report say the same
    async 'statistics: count, median, quartiles and IQR by linear interpolation'() {
        assert.deepEqual(summarize([]), { count: 0, median: null, q1: null, q3: null, iqr: null });
        assert.deepEqual(summarize([400]), { count: 1, median: 400, q1: 400, q3: 400, iqr: 0 });
        assert.deepEqual(summarize([300, -100, 500, 100]), { count: 4, median: 200, q1: 50, q3: 350, iqr: 300 });
        assert.deepEqual(summarize([1, 2, 3, 4, 5]), { count: 5, median: 3, q1: 2, q3: 4, iqr: 2 });
        assert.deepEqual(summarize([-1200, 0, 0, 100, 250, 400, 3000]), { count: 7, median: 100, q1: 0, q3: 325, iqr: 325 });
        assert.deepEqual(summarize([5, null, 'x', NaN, 7]), { count: 2, median: 6, q1: 5.5, q3: 6.5, iqr: 1 });
    },

    async 'the keys: arrows, C and U - never while typing or with a modifier'() {
        const button = { tagName: 'BUTTON' };

        assert.equal(reviewKey({ key: 'ArrowDown', target: button }), 'down');
        assert.equal(reviewKey({ key: 'ArrowUp', target: document() }), 'up');
        assert.equal(reviewKey({ key: 'ArrowLeft', target: button }), 'left');
        assert.equal(reviewKey({ key: 'ArrowRight', target: button }), 'right');
        assert.equal(reviewKey({ key: 'c', target: button }), 'confirm');
        assert.equal(reviewKey({ key: 'C', target: button }), 'confirm');
        assert.equal(reviewKey({ key: 'u', target: button }), 'unfinished');
        assert.equal(reviewKey({ key: 'x', target: button }), null);
        assert.equal(reviewKey({ key: 'c', target: button, ctrlKey: true }), null, 'copy stays copy');
        assert.equal(reviewKey({ key: 'ArrowDown', target: { tagName: 'INPUT', type: 'number' } }), null, 'the pieces field');
        assert.equal(reviewKey({ key: 'u', target: { tagName: 'INPUT', type: 'text' } }), null);
        assert.equal(reviewKey({ key: 'c', target: { tagName: 'TEXTAREA' } }), null);
        assert.equal(reviewKey({ key: 'ArrowDown', target: { tagName: 'SELECT' } }), null);
        assert.equal(reviewKey({ key: 'c', target: { tagName: 'DIV', isContentEditable: true } }), null);
        // The frame slider: its own ←/→, the review's ↑/↓ and letters
        assert.equal(reviewKey({ key: 'ArrowLeft', target: { tagName: 'INPUT', type: 'range' } }), null);
        assert.equal(reviewKey({ key: 'ArrowDown', target: { tagName: 'INPUT', type: 'range' } }), 'down');
        assert.equal(reviewKey({ key: 'c', target: { tagName: 'INPUT', type: 'range' } }), 'confirm');
    },

    async 'after a confirmation the next one to look at comes, wrapping round'() {
        const rows = [{ status: 'confirmed' }, { status: 'needs_look' }, { status: 'no_finish' }, { status: 'unfinished' }];

        assert.equal(nextToReview(rows, 1), 3);
        assert.equal(nextToReview(rows, 3), 1, 'wraps round');
        assert.equal(nextToReview(rows, -1), 1);
        assert.equal(nextToReview([{ status: 'confirmed' }, { status: 'no_finish' }], 0), -1, 'nothing left');
        assert.equal(nextToReview([], 0), -1);
    },

    async 'control room: ready, waiting, never seen'() {
        const now = START - 60_000;

        assert.equal(participantView(participant(), { serverNowMs: now }).readiness, 'ready');
        assert.equal(participantView(participant({ readyAtMs: null }), { serverNowMs: now }).readiness, 'waiting');
        assert.equal(participantView(participant({ readyAtMs: null, seen: false }), { serverNowMs: now }).readiness, 'waiting', 'a heartbeat is contact');
        assert.equal(participantView(participant({ readyAtMs: null, seen: false, presence: null }), { serverNowMs: now }).readiness, 'not_seen');
    },

    async 'control room: online for three heartbeats, then offline - the camera only counts while online'() {
        const lastSeen = START - 5_000;
        const fresh = participantView(participant(), { serverNowMs: lastSeen + ONLINE_FRESH_MS });
        const stale = participantView(participant(), { serverNowMs: lastSeen + ONLINE_FRESH_MS + 1 });

        assert.equal(fresh.online, true);
        assert.equal(fresh.camera, 'ok');
        assert.equal(fresh.lastSeenAgoMs, ONLINE_FRESH_MS);
        assert.equal(stale.online, false);
        assert.equal(stale.camera, 'unknown');
        assert.equal(participantView(participant({ presence: null }), { serverNowMs: START }).online, null);

        const cameraOff = participant();
        cameraOff.presence = { ...cameraOff.presence, camera: { ok: false }, visible: false };
        const view = participantView(cameraOff, { serverNowMs: START });
        assert.equal(view.camera, 'off');
        assert.equal(view.hidden, true);
    },

    async 'control room: before GO, how many of the phones reporting back have the start and who does not'() {
        const row = (name, extra, lastSeenMs = START - 1_000) => {
            const entered = participant();
            entered.presence = { ...entered.presence, lastSeenMs, ...extra };

            return { name, view: participantView(entered, { serverNowMs: START, startedAtMs: START + 8_000 }) };
        };
        const reach = startReach([
            row('Has it', { startReported: true, startedAtMs: START + 8_000 }),
            row('The moment before it was moved', { startReported: true, startedAtMs: START + 3_000 }),
            row('Has none', { startReported: true, startedAtMs: null }),
            row('An older page', { startReported: false, startedAtMs: null }),
            row('Offline', { startReported: true, startedAtMs: null }, START - ONLINE_FRESH_MS - 1),
        ]);

        assert.deepEqual(reach, { have: 1, present: 3, missing: ['The moment before it was moved', 'Has none'] });
        // No start: nobody "has" it
        assert.equal(participantView(participant(), { serverNowMs: START }).hasStart, null);
    },

    async 'control room: another device open on the link - shown while it beats, gone when it stops'() {
        // online_live's `otherDevice`: a device beating on the link that does not hold the entry (OnlinePresenceRecords)
        const lastSeen = START - 5_000;
        const withOther = participant({ otherDevice: { deviceId: 'laptop-1', lastSeenMs: lastSeen } });

        assert.equal(participantView(withOther, { serverNowMs: lastSeen + ONLINE_FRESH_MS }).otherDevice, true);
        assert.equal(participantView(withOther, { serverNowMs: lastSeen + ONLINE_FRESH_MS + 1 }).otherDevice, false, 'it stopped beating');
        assert.equal(participantView(participant(), { serverNowMs: START }).otherDevice, false);
        assert.equal(participantView(participant({ otherDevice: null }), { serverNowMs: START }).otherDevice, false);
        assert.equal(participantView(participant({ otherDevice: { deviceId: 'laptop-1', lastSeenMs: null } }), { serverNowMs: START }).otherDevice, false, 'no time, no claim');

        // Two devices paired with a code are one puzzler's (venue.md §4) - a stranger's is not
        const paired = participant({ otherDevice: { deviceId: 'laptop-1', lastSeenMs: lastSeen, paired: true } });
        assert.equal(participantView(paired, { serverNowMs: START }).otherDevicePaired, true);
        assert.equal(participantView(paired, { serverNowMs: lastSeen + ONLINE_FRESH_MS + 1 }).otherDevicePaired, false);
        assert.equal(participantView(withOther, { serverNowMs: START }).otherDevicePaired, false);

        // Only the other device beats - the holder's presence is not known, the other device still shows
        const onlyOther = participantView(participant({ presence: null, otherDevice: { deviceId: 'laptop-1', lastSeenMs: lastSeen } }), { serverNowMs: START });
        assert.equal(onlyOther.otherDevice, true);
        assert.equal(onlyOther.online, null);

        // Neither a count nor a filter changes
        const plain = participantView(participant(), { serverNowMs: START });
        const other = participantView(withOther, { serverNowMs: START });
        assert.deepEqual(countsOf([other]), countsOf([plain]));
        assert.deepEqual(['not_ready', 'offline', 'finished'].map((filter) => matchesFilter(other, filter)), ['not_ready', 'offline', 'finished'].map((filter) => matchesFilter(plain, filter)));
    },

    async 'control room: the clock quality from the round trip, its error half of it'() {
        const now = START;

        assert.deepEqual(
            [participantView(participant(), { serverNowMs: now }).clockQuality, participantView(participant(), { serverNowMs: now }).clockErrorMs],
            ['good', 19],
        );

        const slow = participant();
        slow.presence = { ...slow.presence, clock: { offsetMs: 1, rttMs: 600 } };
        assert.equal(participantView(slow, { serverNowMs: now }).clockQuality, 'fair');

        slow.presence = { ...slow.presence, clock: { offsetMs: 1, rttMs: 1500 } };
        assert.equal(participantView(slow, { serverNowMs: now }).clockQuality, 'poor');

        // No heartbeat: the sample the phone was ready with
        assert.equal(participantView(participant({ presence: null, readyClockRttMs: 300 }), { serverNowMs: now }).clockQuality, 'fair');
        assert.equal(participantView(participant({ presence: null, readyClockRttMs: null }), { serverNowMs: now }).clockQuality, 'unknown');
    },

    async 'control room: a finish as an elapsed time, marked after the end'() {
        const finished = participant({ finish: { eventId: 't', momentMs: TAP, receivedAtMs: TAP + 300 } });
        const view = participantView(finished, { serverNowMs: TAP + 1000, startedAtMs: START, endedAtMs: null });

        assert.equal(view.finished, true);
        assert.equal(view.finishElapsedMs, TAP - START);
        assert.equal(view.finishAfterEnd, false);
        assert.equal(participantView(finished, { serverNowMs: TAP + 1000, startedAtMs: START, endedAtMs: TAP - 1 }).finishAfterEnd, true);
    },

    async 'control room, detection on: raised hands count as a finish at once - the later of tap and detection is shown'() {
        const DETECTED = TAP - 2_400;
        const candidate = { eventId: 'c', momentMs: DETECTED, receivedAtMs: DETECTED + 900, count: 1 };
        const context = { serverNowMs: TAP + 1000, startedAtMs: START, endedAtMs: null, detection: 'on' };

        const detected = participantView(participant({ candidate }), context);
        assert.equal(detected.finished, true);
        assert.equal(detected.finishSource, 'detection');
        assert.equal(detected.finishMomentMs, DETECTED);
        assert.equal(detected.finishElapsedMs, DETECTED - START);
        assert.equal(detected.detectedElapsedMs, DETECTED - START);
        assert.equal(detected.tapElapsedMs, null);
        assert.deepEqual(countsOf([detected]).finished, 1, 'counted as finished');
        assert.equal(matchesFilter(detected, 'finished'), true);

        // A tap after the detection: the tap is shown, the detection stays readable next to it
        const both = participantView(participant({ candidate, finish: { eventId: 't', momentMs: TAP, receivedAtMs: TAP + 300 } }), context);
        assert.equal(both.finishSource, 'button');
        assert.equal(both.finishMomentMs, TAP);
        assert.equal(both.detectedElapsedMs, DETECTED - START);

        // Raised again after a tap (a piece was missing): the newer detection
        const later = participantView(participant({ candidate: { ...candidate, momentMs: TAP + 30_000 }, finish: { eventId: 't', momentMs: TAP, receivedAtMs: TAP } }), context);
        assert.equal(later.finishSource, 'detection');
        assert.equal(later.tapElapsedMs, TAP - START);

        // Shadow and off: a candidate is never a finish on the tile - the participant did not see it
        for (const detection of ['shadow', 'off', undefined]) {
            const view = participantView(participant({ candidate }), { ...context, detection });
            assert.equal(view.finished, false, String(detection));
            assert.equal(view.detectedElapsedMs, null);
        }
    },

    async 'control room: the phone\'s detector - ready, loading, button only - only while the round detects'() {
        const withDetector = (detector) => participant({ presence: { ...participant().presence, detector } });

        assert.equal(detectorStatus(withDetector({ state: 'ready', fps: 4.8 }), 'on'), 'ready');
        assert.equal(detectorStatus(withDetector({ state: 'loading' }), 'shadow'), 'loading');
        assert.equal(detectorStatus(withDetector({ state: 'unsupported' }), 'on'), 'button_only');
        assert.equal(detectorStatus(withDetector({ state: 'error' }), 'on'), 'button_only');
        assert.equal(detectorStatus(withDetector({ state: 'off' }), 'on'), 'button_only', 'switched off on the phone (a failed set-up test)');
        assert.equal(detectorStatus(withDetector({ state: 'weird' }), 'on'), 'unknown');
        assert.equal(detectorStatus(participant(), 'on'), 'unknown', 'a heartbeat without a detector (an older page)');
        assert.equal(detectorStatus(participant({ presence: null }), 'on'), 'unknown');
        assert.equal(detectorStatus(withDetector({ state: 'ready' }), 'off'), null, 'the round does not detect');
        assert.equal(participantView(withDetector({ state: 'ready' }), { serverNowMs: START, detection: 'on' }).detector, 'ready');
        assert.equal(participantView(withDetector({ state: 'ready' }), { serverNowMs: START }).detector, null);
    },

    async 'review: opens on the suggested finish, never on a tap the participant went on from'() {
        const first = { eventId: 't-1', momentMs: TAP, continued: true };
        const second = { eventId: 't-2', momentMs: TAP + 60_000, continued: false };
        const open = (entry, taps, keep = null) => openingMoment({ entry, moments: finishMoments(taps, []), keep });

        assert.deepEqual(open({ confirmed: { momentMs: TAP + 59_000 } }, [first, second]), { id: 't-2', momentMs: TAP + 59_000 });
        assert.deepEqual(open({ confirmed: null, suggestion: { tapEventId: 't-2' } }, [first, second]), { id: 't-2', momentMs: null });
        assert.deepEqual(open({ suggestion: { tapEventId: null } }, [first]), { id: null, momentMs: null }, 'they puzzle still');
        assert.deepEqual(open({ suggestion: { tapEventId: 't-1' } }, [first]), { id: 't-1', momentMs: null }, 'after the end it is better than nothing');
        assert.deepEqual(open({}, []), { id: null, momentMs: null });

        // Open in front of the reviewer while the participant goes on and finishes again
        const stood = { tapId: 't-1', momentMs: TAP, continued: false };
        assert.equal(open({ suggestion: { tapEventId: 't-2' } }, [first, second], stood).id, 't-2');
        assert.equal(open({ suggestion: { tapEventId: 't-2' } }, [first, second], { ...stood, continued: true }).id, 't-1', 'the reviewer chose it');
        assert.deepEqual(open({ suggestion: { tapEventId: 't-2' } }, [{ ...first, continued: false }, second], { ...stood, momentMs: TAP + 500 }), { id: 't-1', momentMs: TAP + 500 });
    },

    async 'review: taps and raised hands in time, G steps to the next, a candidate confirms as detection'() {
        const taps = [{ eventId: 't-1', momentMs: TAP }, { eventId: 't-2', momentMs: TAP + 60_000 }];
        const candidates = [{ eventId: 'c-1', momentMs: TAP - 30_000 }, { eventId: 'c-2', momentMs: TAP }];
        const moments = finishMoments(taps, candidates);

        assert.deepEqual(moments.map((moment) => [moment.kind, moment.id, moment.number]), [
            ['candidate', 'c-1', 1],
            ['candidate', 'c-2', 2],
            ['tap', 't-1', 1],
            ['tap', 't-2', 2],
        ], 'in time, each kind numbered on its own; a candidate first on the same millisecond');
        assert.equal(nextMoment(moments, 'c-1').id, 'c-2');
        assert.equal(nextMoment(moments, 't-1').id, 't-2');
        assert.equal(nextMoment(moments, 't-2'), null, 'the last one');
        assert.equal(nextMoment(moments, 'nope'), null);
        assert.deepEqual(finishMoments(null, [{ eventId: 'x' }, null]), [], 'nothing usable');

        assert.deepEqual(momentConfirmation(TAP - 30_000, taps, candidates), { momentMs: TAP - 30_000, source: 'detection', pieces: null });
        assert.deepEqual(momentConfirmation(TAP, taps, candidates).source, 'detection', 'a tap and a candidate on one millisecond: the detection');
        assert.deepEqual(momentConfirmation(TAP + 60_000, taps, candidates).source, 'button');
        assert.deepEqual(momentConfirmation(TAP + 60_000.4, taps, candidates).source, 'button', 'rounded first');
        assert.deepEqual(momentConfirmation(TAP - 29_900, taps, candidates).source, 'reviewer', 'a frame the reviewer moved to');
        assert.deepEqual(momentConfirmation(TAP + 60_000, taps).source, 'button', 'Phase 1 calls - no candidates');

        assert.equal(reviewKey({ key: 'g', target: document() }), 'gap');
        assert.equal(reviewKey({ key: 'G', target: document() }), 'gap');
        assert.equal(reviewKey({ key: 'g', target: { tagName: 'INPUT', type: 'number' } }), null, 'typing pieces');
        assert.equal(reviewKey({ key: 'g', target: document(), ctrlKey: true }), null);
    },

    async 'control room: counts and filters'() {
        const now = START;
        const views = [
            participant(),
            participant({ readyAtMs: null }),
            participant({ readyAtMs: null, seen: false, presence: null }),
            participant({ finish: { eventId: 't', momentMs: TAP, receivedAtMs: TAP } }),
            participant({ reported: { measure: 'left', pieces: 12 }, presence: { ...participant().presence, lastSeenMs: now - 120_000 } }),
        ].map((item) => participantView(item, { serverNowMs: now, startedAtMs: START - 3_600_000 }));

        assert.deepEqual(countsOf(views), { entered: 5, seen: 4, ready: 3, online: 3, cameraOff: 0, finished: 1, reported: 1, ahead: 0, staying: 0 });
        assert.deepEqual(views.map((view) => matchesFilter(view, 'not_ready')), [false, true, true, false, false]);
        assert.deepEqual(views.map((view) => matchesFilter(view, 'offline')), [false, false, true, false, true]);
        assert.deepEqual(views.map((view) => matchesFilter(view, 'finished')), [false, false, false, true, false]);
        assert.ok(views.every((view) => matchesFilter(view, 'all')));
    },

    async 'control room: last seen in the largest whole unit'() {
        assert.deepEqual(agoParts(12_400), { value: 12, unit: 's' });
        assert.deepEqual(agoParts(59_999), { value: 59, unit: 's' });
        assert.deepEqual(agoParts(60_000), { value: 1, unit: 'min' });
        assert.deepEqual(agoParts(3_599_999), { value: 59, unit: 'min' });
        assert.deepEqual(agoParts(7_200_000), { value: 2, unit: 'h' });
        assert.equal(agoParts(null), null);
    },

    async 'control room: a tile\'s photo changes for another photo, never for a new signature'() {
        const shown = { mediaId: 'm-1', url: 'https://store/m-1?sig=1' };

        assert.equal(photoChanged(null, { mediaId: 'm-1', url: 'https://store/m-1?sig=1' }), true, 'the first photo');
        assert.equal(photoChanged(shown, { mediaId: 'm-1', url: 'https://store/m-1?sig=2' }), false, 'the same photo signed again');
        assert.equal(photoChanged(shown, { mediaId: 'm-2', url: 'https://store/m-2?sig=1' }), true, 'a newer photo');
        assert.equal(photoChanged({ ...shown, failed: true }, { mediaId: 'm-1', url: 'https://store/m-1?sig=2' }), true, 'it failed to load - a fresh URL');
        assert.equal(photoChanged(shown, null), false, 'no photo this time - the shown one stays');
    },

    async 'G stores the mark: shown at once, the request made, marking again sends nothing'() {
        const sent = [];
        let changes = 0;
        const marks = new GapMarks({
            send: async (request) => {
                sent.push(request);

                return { kind: 'ok', status: 200, data: { status: 'marked', eventId: request.eventId, gap: true, gaps: ['raise-1'] } };
            },
            changed: () => {
                changes += 1;
            },
        });
        marks.load('p-1', []);

        assert.equal(marks.set('p-1', 'RAISE-1', true), true);
        assert.equal(marks.isGap('p-1', 'raise-1'), true, 'shown before the answer');
        assert.equal(marks.isUnsaved('p-1', 'raise-1'), true);
        assert.deepEqual(gapMark(marks, 'p-1', 'raise-1'), { text: 'gap_mark', title: 'gap_mark_unsaved', unsaved: true });

        await marks.flush();

        assert.deepEqual(sent, [{ participantId: 'p-1', eventId: 'raise-1', gap: true }]);
        assert.equal(marks.isGap('p-1', 'raise-1'), true);
        assert.equal(marks.isUnsaved('p-1', 'raise-1'), false, 'saved');
        assert.deepEqual(gapMark(marks, 'p-1', 'raise-1'), { text: 'gap_mark', title: 'gap_mark_title', unsaved: false });
        assert.ok(changes >= 2, 'the page re-renders when shown and when saved');

        assert.equal(marks.set('p-1', 'raise-1', true), false, 'G again: nothing to do');
        await marks.flush();
        assert.equal(sent.length, 1);
        assert.equal(gapMark(marks, 'p-1', 'tap-1'), null, 'a moment without a mark has none');
        assert.equal(marks.isGap('p-2', 'raise-1'), false, 'marks are per participant');
    },

    async 'offline: the mark stays on the page, is said once, and is sent when back online'() {
        const reports = [];
        let online = false;
        const sent = [];
        const marks = new GapMarks({
            send: async (request) => {
                sent.push(request);

                return online ? { kind: 'ok', status: 200, data: { gaps: sent.filter((item) => item.gap).map((item) => item.eventId) } } : { kind: 'offline' };
            },
            report: (report) => reports.push(report.kind),
        });
        marks.load('p-1', []);

        marks.set('p-1', 'raise-1', true);
        await marks.flush();
        assert.equal(marks.isGap('p-1', 'raise-1'), true, 'still shown - G moved on locally');
        assert.equal(marks.isUnsaved('p-1', 'raise-1'), true);
        assert.deepEqual(reports, ['offline']);

        // A second G while offline is not said again; a retry while offline neither
        marks.set('p-1', 'tap-1', true);
        await marks.flush();
        await marks.retry();
        assert.deepEqual(reports, ['offline']);

        // A reload of the detail meanwhile (the server has nothing yet): the wishes still show
        marks.load('p-1', []);
        assert.equal(marks.isGap('p-1', 'tap-1'), true);

        online = true;
        await marks.retry();
        assert.deepEqual(reports, ['offline', 'saved']);
        assert.equal(marks.isUnsaved('p-1', 'raise-1'), false);
        assert.equal(marks.isUnsaved('p-1', 'tap-1'), false);
        assert.equal(marks.isGap('p-1', 'raise-1') && marks.isGap('p-1', 'tap-1'), true);
        assert.deepEqual(sent.slice(-2).map((item) => item.eventId), ['raise-1', 'tap-1'], 'both sent again, in order');

        // Signed out: kept as well, said as such
        const signedOut = new GapMarks({ send: async () => ({ kind: 'auth', status: 401 }), report: (report) => reports.push(report.kind) });
        signedOut.set('p-1', 'tap-2', true);
        await signedOut.flush();
        assert.equal(signedOut.isUnsaved('p-1', 'tap-2'), true);
        assert.equal(reports.at(-1), 'auth');
    },

    async 'a refused mark is dropped and said with the answer'() {
        const reports = [];
        const refusal = { kind: 'client', status: 422, data: { error: 'moment_not_found', message: 'reload' } };
        const marks = new GapMarks({ send: async () => refusal, report: (report) => reports.push(report) });
        marks.load('p-1', []);

        marks.set('p-1', 'gone', true);
        await marks.flush();

        assert.equal(marks.isGap('p-1', 'gone'), false);
        assert.equal(marks.isUnsaved('p-1', 'gone'), false);
        assert.deepEqual(reports, [{ kind: 'refused', answer: refusal }]);
    },

    async 'Not a gap takes the mark back - the latest wish wins, a mark after a reload included'() {
        const sent = [];
        let release = null;
        const marks = new GapMarks({
            send: (request) => {
                sent.push(request);

                // The first answer waits until released - the reviewer changes their mind meanwhile
                if (sent.length === 1) {
                    return new Promise((resolve) => {
                        release = () => resolve({ kind: 'ok', status: 200, data: { gaps: ['raise-1'] } });
                    });
                }

                return Promise.resolve({ kind: 'ok', status: 200, data: { gaps: request.gap ? [request.eventId] : [] } });
            },
        });
        marks.load('p-1', []);

        marks.set('p-1', 'raise-1', true);
        const run = marks.flush();
        assert.equal(marks.set('p-1', 'raise-1', false), true, 'Not a gap while the mark is on its way');
        assert.equal(marks.isGap('p-1', 'raise-1'), false);
        release();
        await run;
        await marks.flush();

        assert.deepEqual(sent.map((item) => item.gap), [true, false], 'the mark, then its undo');
        assert.equal(marks.isGap('p-1', 'raise-1'), false);
        assert.equal(marks.isUnsaved('p-1', 'raise-1'), false);

        // A mark the detail brought (a reload): Not a gap sends its removal
        marks.load('p-1', ['tap-1']);
        assert.equal(marks.isGap('p-1', 'tap-1'), true);
        assert.deepEqual(gapMark(marks, 'p-1', 'tap-1'), { text: 'gap_mark', title: 'gap_mark_title', unsaved: false });
        marks.set('p-1', 'tap-1', false);
        await marks.flush();
        assert.deepEqual(sent.at(-1), { participantId: 'p-1', eventId: 'tap-1', gap: false });
        assert.equal(gapMark(marks, 'p-1', 'tap-1'), null);

        // A wish taken back before it could be sent (offline) needs no request at all
        const offline = [];
        const quiet = new GapMarks({ send: async (request) => { offline.push(request); return { kind: 'offline' }; } });
        quiet.load('p-1', []);
        quiet.set('p-1', 'tap-9', true);
        await quiet.flush();
        quiet.set('p-1', 'tap-9', false);
        await quiet.flush();
        assert.equal(quiet.isUnsaved('p-1', 'tap-9'), false);
        assert.equal(offline.length, 1, 'back to what the server has - nothing to send');
    },
};

scenarios['the photos around the moment the camera moved: the last before it, the first after it'] = () => {
    const media = [
        { id: 'p3', kind: 'periodic', takenMs: 300 },
        { id: 'p1', kind: 'periodic', takenMs: 100 },
        { id: 'old', kind: 'periodic', takenMs: 190, earlierRun: true },
        { id: 'burst', kind: 'burst', takenMs: 195 },
        { id: 'p2', kind: 'periodic', takenMs: 180 },
        { id: 'p4', kind: 'end', takenMs: 400 },
    ];

    assert.deepEqual([photosAround(media, 200).before.id, photosAround(media, 200).after.id], ['p2', 'p3']);
    assert.deepEqual(photosAround(media, 50), { before: null, after: media[1] });
    assert.deepEqual(photosAround(undefined, 50), { before: null, after: null });
};

scenarios['a confirmed finish whose official result a host removed says so, never "Confirmed"'] = () => {
    assert.equal(resultRemoved({ status: 'confirmed', confirmed: { automatic: true }, official: null }), true);
    assert.equal(resultRemoved({ status: 'confirmed', official: { seconds: 113 } }), false);
    assert.equal(resultRemoved({ status: 'confirmed', official: { didNotStart: true } }), false);
    assert.equal(resultRemoved({ status: 'needs_look', official: null }), false, 'nobody decided yet');

    // The line under the name: not "No official result yet", not "Confirmed from the Finished tap"
    const confirmed = { status: 'confirmed', confirmed: { source: 'button' }, official: { seconds: 113 } };
    assert.deepEqual(officialLine({ ...confirmed, official: null }), { key: 'result_removed', source: null });
    assert.deepEqual(officialLine(confirmed), { key: 'official_now', source: 'button' });
    assert.deepEqual(officialLine({ status: 'needs_look', official: null }), { key: 'no_result', source: null });

    // ...and "Everything is confirmed" only while every result is
    const removed = { ...confirmed, official: null };
    assert.deepEqual(lookLine([confirmed, { status: 'no_finish', official: null }]), { key: 'look_done', parameters: {}, removed: 0 });
    assert.deepEqual(lookLine([confirmed, removed]), { key: 'look_done_removed', parameters: { count: 1 }, removed: 1 });
    assert.deepEqual(lookLine([removed, { status: 'needs_look' }]), { key: 'look_confirm', parameters: { confirm: 1 }, removed: 1 }, 'first what is left');
    assert.deepEqual(lookLine([{ status: 'needs_look', flags: [{ code: 'offline' }] }]), { key: 'look_examine_confirm', parameters: { check: 1, confirm: 0 }, removed: 0 });
    assert.equal(lookLine([]), null);
    assert.equal(confirmedCount([confirmed, removed, { status: 'needs_look' }]), 1, 'a removed result is not confirmed');
    assert.equal(confirmedCount(undefined), 0);
};

scenarios['control room rows: one word of state, problems first, the finished folded at the end'] = () => {
    const base = { readiness: 'ready', online: true, camera: 'ok', hidden: false, otherDevice: false, otherDevicePaired: false, finished: false, confirmed: false, reported: null };
    const state = (view, participant = {}, screen = 'running', camera = true) => rowState({ ...base, ...view }, participant, { screen, camera });

    assert.deepEqual(state({}), { word: 'solving', kind: 'ok', group: GROUP_FINE, urgency: 0 });
    assert.equal(state({}, {}, 'waiting').word, 'ready');
    assert.equal(state({}, {}, 'countdown').word, 'ready');
    assert.deepEqual(state({ readiness: 'not_seen', online: null }), { word: 'not_opened', kind: 'bad', group: GROUP_PROBLEM, urgency: 2 });
    assert.equal(state({ online: false }).word, 'offline');
    assert.equal(state({ readiness: 'waiting' }, {}, 'waiting').word, 'not_ready');
    // Once it runs, not ready = not started while their time runs (it counts from the official start)
    assert.deepEqual(state({ readiness: 'waiting' }), { word: 'not_started', kind: 'bad', group: GROUP_PROBLEM, urgency: 1 });
    assert.equal(state({ online: false }).urgency, 0);
    assert.equal(state({ readiness: 'waiting' }, {}, 'waiting').urgency, 0, 'before the start not ready is as urgent as offline');
    assert.equal(state({ readiness: 'waiting' }, {}, 'countdown').word, 'not_ready', 'no time runs yet during the countdown');
    assert.equal(state({ readiness: 'waiting' }, {}, 'ended').word, 'no_finish', 'after the end nobody is chased');
    assert.equal(state({ camera: 'off' }).word, 'camera_off');
    assert.equal(state({ camera: 'off' }, {}, 'running', false).word, 'solving', 'the simple timer has no camera');
    assert.equal(state({ hidden: true }).word, 'page_hidden');
    assert.equal(state({ otherDevice: true }).word, 'other_device');
    assert.equal(state({ otherDevice: true, otherDevicePaired: true }).word, 'solving', 'two paired devices are nothing unusual');
    assert.deepEqual(state({ finished: true }), { word: 'finished', kind: 'ok', group: GROUP_DONE, urgency: 0 });
    assert.equal(state({ finished: true, confirmed: true }).word, 'confirmed');
    assert.deepEqual(state({ finished: true, confirmed: true }, { resultRemoved: true }), { word: 'removed', kind: 'muted', group: GROUP_DONE, urgency: 0 }, 'a host removed the result at the desk');
    assert.equal(state({ confirmed: true, reported: { measure: 'left', pieces: 3 } }, { resultRemoved: true }).word, 'removed');
    assert.equal(state({ confirmed: true }, { resultRemoved: true }).word, 'solving', 'they keep puzzling');
    assert.deepEqual(state({ finished: true }, { waitsLateMs: 21000 }), { word: 'late', kind: 'warn', group: GROUP_PROBLEM, urgency: 0 }, 'a late finish waits for a host');
    assert.equal(state({ finished: true }, { waitsForPictures: true }).word, 'no_pictures');
    assert.deepEqual(state({ finished: true }, { waitsAfterRemoval: true, waitsLateMs: 60_000 }), { word: 'finished_again', kind: 'warn', group: GROUP_PROBLEM, urgency: 0 }, 'another finish after a host removed the result');
    assert.deepEqual(state({ reported: { measure: 'left', pieces: 3 } }), { word: 'reported', kind: 'info', group: GROUP_DONE, urgency: 0 });
    assert.equal(state({ online: false }, {}, 'ended').word, 'no_finish', 'after the end nobody is chased');

    const rows = [{ id: 'a', group: GROUP_DONE }, { id: 'b', group: GROUP_FINE }, { id: 'c', group: GROUP_PROBLEM }, { id: 'd', group: GROUP_FINE }, { id: 'e', group: GROUP_PROBLEM }];
    assert.deepEqual(rowOrder(rows), ['c', 'e', 'b', 'd', 'a']);
    // Held while a row is open: nobody moves, a new one comes last, a gone one leaves
    assert.deepEqual(rowOrder([...rows.filter((row) => row.id !== 'e'), { id: 'f', group: GROUP_PROBLEM }], ['c', 'e', 'b', 'd', 'a']), ['c', 'b', 'd', 'a', 'f']);
    assert.deepEqual(rowOrder(undefined), []);

    // Inside the problems the most urgent first: the one who dropped out before who has not started, the no-shows last
    const problems = [
        { id: 'ada', group: GROUP_PROBLEM, urgency: urgencyOf('not_opened') },
        { id: 'bram', group: GROUP_PROBLEM, urgency: urgencyOf('not_started') },
        { id: 'cleo', group: GROUP_FINE, urgency: 0 },
        { id: 'dario', group: GROUP_PROBLEM, urgency: urgencyOf('offline') },
        { id: 'elin', group: GROUP_PROBLEM, urgency: urgencyOf('not_opened') },
        { id: 'felix', group: GROUP_PROBLEM, urgency: urgencyOf('camera_off') },
    ];
    assert.deepEqual(rowOrder(problems), ['dario', 'felix', 'bram', 'ada', 'elin', 'cleo']);
};

scenarios['control room: the organiser\'s own lost connection never turns everybody offline'] = () => {
    const at = { nowMs: 100000, lastAnswerAt: 95000, staleAfterMs: 10000, connection: 'ok', serverNowMs: 5000000, answeredServerNowMs: 4995000 };

    // Fresh: the server's time as it runs
    assert.deepEqual(freshness(at), { stale: false, viewNowMs: 5000000 });
    // 45 s without an answer: stale, and who is online is decided at the last answer's time
    assert.deepEqual(freshness({ ...at, nowMs: 140000, serverNowMs: 5045000 }), { stale: true, viewNowMs: 4995000 });
    // A page that cannot ask at all (signed out, no access, gone) is stale at once
    assert.equal(freshness({ ...at, connection: 'sign_in' }).stale, true);
    // No answer yet to stop at: the time as it runs
    assert.equal(freshness({ ...at, nowMs: 140000, answeredServerNowMs: null }).viewNowMs, 5000000);

    // The same phone, its last heartbeat 10 s before that answer: online at the answer's time, offline 45 s later
    const phone = { participantId: 'p', readyAtMs: 4890000, seen: true, presence: { lastSeenMs: 4985000 } };
    const atAnswer = participantView(phone, { serverNowMs: freshness({ ...at, nowMs: 140000, serverNowMs: 5045000 }).viewNowMs, startedAtMs: 4900000, endedAtMs: null });
    const runningOn = participantView(phone, { serverNowMs: 5045000, startedAtMs: 4900000, endedAtMs: null });
    assert.equal(atAnswer.online, true, 'stale: drawn as the last answer saw it');
    assert.equal(runningOn.online, false, 'what a page without the freeze would have said');
    assert.equal(rowState(atAnswer, phone, { screen: 'running' }).word, 'solving');

    // The number beside the clock: unknown while stale - never a red count
    const counts = { entered: 3, seen: 3, ready: 3, online: 0, cameraOff: 0, finished: 0, reported: 0 };
    assert.equal(summaryOf(counts, 'running', [runningOn], { stale: true }).offline, null);
    assert.equal(summaryOf(counts, 'running', [runningOn]).offline, 1);

    // The "Offline" filter and the number count the same people
    const views = [runningOn, { ...runningOn, finished: true }, { ...runningOn, readiness: 'not_seen' }, { ...runningOn, reported: 37 }];
    assert.deepEqual(views.map((view) => offlineToCome(view, 'running')), [true, false, false, false]);
    assert.equal(views.filter((view) => offlineToCome(view, 'ended')).length, 0, 'after the end nobody is chased');
    assert.equal(summaryOf(counts, 'running', views).offline, views.filter((view) => offlineToCome(view, 'running')).length);
};

scenarios['control room: the number beside the clock and "Review · N"'] = () => {
    const counts = { entered: 24, seen: 22, ready: 20, online: 19, cameraOff: 0, finished: 9, reported: 1 };

    // Offline = still to come and gone: not who never opened the page, not who finished or sent pieces
    const views = [
        { finished: false, reported: null, readiness: 'ready', online: false },
        { finished: false, reported: null, readiness: 'waiting', online: false },
        { finished: false, reported: null, readiness: 'not_seen', online: false },
        { finished: true, reported: null, readiness: 'ready', online: false },
        { finished: false, reported: 37, readiness: 'ready', online: false },
        { finished: false, reported: null, readiness: 'ready', online: true },
    ];

    assert.deepEqual(summaryOf(counts, 'waiting', views), { key: 'ready', count: 20, of: 24, ahead: 0, offline: 2 });
    assert.deepEqual(summaryOf(counts, 'scheduled', views), { key: 'ready', count: 20, of: 24, ahead: 0, offline: 2 });
    assert.deepEqual(summaryOf(counts, 'running', views), { key: 'finished', count: 9, of: 24, ahead: 0, offline: 2 });
    // Without the "I'm ready" step (ready-step.md) every page is ready by itself: before the start, who is here now
    assert.deepEqual(summaryOf(counts, 'waiting', views, { asksReady: false }), { key: 'present', count: 19, of: 24, ahead: 0, offline: 2 });
    assert.deepEqual(summaryOf(counts, 'scheduled', views, { asksReady: false }), { key: 'present', count: 19, of: 24, ahead: 0, offline: 2 });
    assert.deepEqual(summaryOf(counts, 'running', views, { asksReady: false }), { key: 'finished', count: 9, of: 24, ahead: 0, offline: 2 });
    assert.equal(summaryOf(counts, 'ended', views).offline, 0, 'after the end nobody is chased');
    assert.equal(summaryOf(counts, 'running').offline, 0);
    assert.equal(waitingForReview([{ finished: true, confirmed: false }, { finished: true, confirmed: true }, { finished: false, confirmed: false }]), 1);
    assert.equal(waitingForReview(null), 0);
    // After the end the solid button is "Publish results" once nothing waits for a review
    assert.equal(endedLeadsTo(0), 'publish');
    assert.equal(endedLeadsTo(1), 'review');
};

scenarios['control room: whoever solved the round in advance is nobody to wait for - no alarm, counted apart'] = () => {
    const at = { serverNowMs: START, startedAtMs: START - 600_000 };
    // Their page never opened on the day; one whose page is open and silent since; one whose clock still runs
    const people = [
        participant({ readyAtMs: null, seen: false, presence: null, ahead: 'solved' }),
        participant({ ahead: 'solved', presence: { ...participant().presence, lastSeenMs: START - 120_000, camera: { ok: false } }, otherDevice: { deviceId: 'b', lastSeenMs: START } }),
        participant({ readyAtMs: null, seen: false, presence: null, ahead: 'solving' }),
        participant({ readyAtMs: null, seen: false, presence: null }),
    ];
    const views = people.map((item) => participantView(item, at));
    const counts = countsOf(views);

    for (const screen of ['waiting', 'running', 'ended']) {
        const states = views.map((view, index) => rowState(view, people[index], { screen }));
        assert.deepEqual(states.slice(0, 3).map((state) => state.word), ['solved_ahead', 'solved_ahead', 'solving_ahead'], screen);
        assert.ok(states.slice(0, 3).every((state) => state.kind === 'info' && state.group !== GROUP_PROBLEM), screen);
        assert.equal(summaryOf(counts, screen, views).ahead, 3);
        assert.equal(summaryOf(counts, screen, views).of, 1, 'the number beside the clock can be reached');
    }

    assert.equal(rowState(views[3], people[3], { screen: 'running' }).word, 'not_opened', 'anybody else still alarms');
    assert.deepEqual(counts, { entered: 4, seen: 0, ready: 0, online: 0, cameraOff: 0, finished: 0, reported: 0, ahead: 3, staying: 0 });
    assert.deepEqual(views.map((view) => matchesFilter(view, 'offline')), [false, false, false, true]);
    assert.deepEqual(views.map((view) => matchesFilter(view, 'not_ready')), [false, false, false, true]);
    assert.deepEqual(views.map((view) => offlineToCome(view, 'running')), [false, false, false, false]);
    assert.deepEqual(startReach(views.map((view, index) => ({ name: String(index), view }))).missing, []);
};

// Between two rounds (README §5.4 "After a round"): an open page that stays with the result of the round before is not missing
scenarios['control room: whoever still looks at the result of the round before is not missing'] = () => {
    const at = { serverNowMs: START, startedAtMs: null };
    const people = [
        participant({ readyAtMs: null, seen: false, presence: null, staysOn: 'Solo' }),
        // Their page came here since, or another phone of the pair is here: what it says counts
        participant({ readyAtMs: null, staysOn: 'Solo' }),
        participant({ staysOn: 'Solo', presence: null }),
        participant({ readyAtMs: null, seen: false, presence: null, staysOn: null }),
    ];
    const views = people.map((item) => participantView(item, at));
    const states = views.map((view, index) => rowState(view, people[index], { screen: 'waiting' }));
    assert.equal(states[0].word, 'staying');
    assert.equal(states[0].kind, 'info');
    assert.notEqual(states[0].group, GROUP_PROBLEM);
    assert.ok(states.slice(1).every((state) => state.word !== 'staying'));
    assert.equal(states[3].word, 'not_opened');
    assert.equal(countsOf(views).staying, 1);
    assert.deepEqual(views.map((view) => matchesFilter(view, 'offline')), [false, false, true, true]);
    assert.deepEqual([views[0].online, views[0].readiness], [null, 'staying']);
};

scenarios['review: something to check first, then the rest as they were; which confirmation is the main one'] = () => {
    const rows = [
        { id: 1, status: 'confirmed', flags: [{ code: 'offline' }] },
        { id: 2, status: 'needs_look', flags: [] },
        { id: 3, status: 'needs_look', flags: [{ code: 'offline' }] },
        { id: 4, status: 'unfinished', flags: [], late: { waiting: true } },
        { id: 5, status: 'no_finish', flags: [{ code: 'offline' }] },
        { id: 6, status: 'unfinished', flags: [] },
    ];

    // Something to check, then the others still open, then the rest - a "Needs a look" never below a "No finish"
    assert.deepEqual(checkFirst(rows).map((row) => row.id), [3, 4, 2, 6, 1, 5]);
    // The late one waiting (4, unfinished) comes first - a "Needs a look" filter would hide it
    assert.equal(initialFilter(rows), 'all');
    assert.equal(initialFilter(rows.filter((row) => row.id !== 4)), 'needs_look');
    assert.equal(initialFilter([{ status: 'unfinished' }, { status: 'confirmed' }]), 'all');
    assert.equal(initialFilter(undefined), 'all');
    assert.equal(hasSomethingToCheck(rows[0]), false, 'a confirmed one is done, whatever its flags');
    assert.deepEqual(lookAtCounts(rows), { check: 2, confirm: 2, open: 4 });
    assert.deepEqual(checkFirst(undefined), []);
    assert.equal(mainConfirmation({ suggestion: { kind: 'finished' } }), 'finish');
    assert.equal(mainConfirmation({ suggestion: { kind: 'unfinished' } }), 'unfinished');
    assert.equal(mainConfirmation({ suggestion: { kind: 'finished' }, official: { piecesPlaced: 400 } }), 'unfinished');
    assert.equal(mainConfirmation(null), 'finish');
};

// The extra time after the limit (docs/features/online-competitions/extra-time.md): a 45-minute round with 10 minutes more
scenarios['control room in the extra time: still going, stopped at the limit, finished in extra time - and no end before it'] = () => {
    const LIMIT = START + 45 * 60_000;
    const EXTRA_END = LIMIT + 10 * 60_000;
    const NOW = LIMIT + 3 * 60_000;
    const round = { serverNowMs: NOW, startedAtMs: START, endedAtMs: LIMIT, extraEndsAtMs: EXTRA_END };
    const presence = { ...participant().presence, lastSeenMs: NOW - 5_000 };

    // The phase: ended at the limit, as the phones say - `extra` while its time runs, ended after it
    assert.equal(extraPhase({ screen: 'ended', inExtraTime: true }), EXTRA);
    assert.equal(extraPhase({ screen: 'ended', inExtraTime: false }), 'ended');
    assert.equal(extraPhase({ screen: 'ended' }), 'ended', 'a round without extra time keeps its screen');
    assert.equal(extraPhase({ screen: 'running' }), 'running');

    const going = participantView(participant({ presence }), round);
    const stopped = participantView(participant({ presence, timeUpStop: { momentMs: LIMIT + 30_000, atLimit: true }, reported: { measure: 'left', pieces: 12 } }), round);
    const stoppedLater = participantView(participant({ presence, timeUpStop: { momentMs: LIMIT + 150_000, atLimit: false } }), round);
    const finishedExtra = participantView(participant({ presence, finish: { eventId: 't', momentMs: LIMIT + 90_000, receivedAtMs: LIMIT + 90_400 } }), round);
    const finishedInTime = participantView(participant({ presence, finish: { eventId: 't', momentMs: LIMIT - 60_000, receivedAtMs: LIMIT - 59_600 } }), round);
    const tooLate = participantView(participant({ presence, finish: { eventId: 't', momentMs: EXTRA_END + 1_000, receivedAtMs: EXTRA_END + 1_400 } }), round);
    const noShow = participantView(participant({ seen: false, readyAtMs: null, presence: null }), round);

    assert.equal(finishedExtra.finishInExtraTime, true);
    assert.equal(finishedExtra.finishAfterEnd, false, 'a finish in the extra time is no finish after the end');
    assert.equal(finishedInTime.finishInExtraTime, false);
    assert.equal(tooLate.finishAfterEnd, true, 'after the extra time it is');
    assert.deepEqual(stopped.stop, { momentMs: LIMIT + 30_000, atLimit: true });
    assert.equal(going.stop, null);

    const word = (view, screen = EXTRA) => rowState(view, {}, { screen }).word;
    assert.equal(word(going), 'still_going');
    assert.deepEqual(rowState(stopped, {}, { screen: EXTRA }), { word: 'stopped_at_limit', kind: 'info', group: GROUP_DONE, urgency: 0 });
    assert.equal(word(stoppedLater), 'stopped_extra');
    assert.equal(word(finishedExtra), 'finished_extra');
    assert.equal(word(finishedInTime), 'finished');
    assert.equal(word(going, 'ended'), 'no_finish', 'after the extra time the rows read as after any end');

    // Still chased while it runs (offline and still going), never who stopped; the summary counts who is still going
    const offlineGoing = participantView(participant({ presence: { ...presence, lastSeenMs: NOW - 120_000 } }), round);
    const offlineStopped = participantView(participant({ presence: { ...presence, lastSeenMs: NOW - 120_000 }, timeUpStop: { momentMs: LIMIT + 1_000, atLimit: true } }), round);
    assert.equal(offlineToCome(offlineGoing, EXTRA), true);
    assert.equal(offlineToCome(offlineStopped, EXTRA), false);
    assert.equal(offlineToCome(offlineGoing, 'ended'), false);

    const views = [going, stopped, stoppedLater, finishedExtra, finishedInTime, noShow, offlineGoing];
    const summary = summaryOf(countsOf(views), EXTRA, views);
    assert.equal(summary.key, 'finished');
    assert.equal(summary.stillGoing, 2, 'the one going and the one offline - not the no-show');
    assert.equal(summary.offline, 1);
    assert.equal('stillGoing' in summaryOf(countsOf(views), 'ended', views), false, 'only while the extra time runs');

    // Everybody done inside the extra time: nobody still going, yet the phase is the extra time's until its end - the
    // clock decides, never who is done (no "Publish results" before it)
    const allDone = [stopped, stoppedLater, finishedExtra, finishedInTime];
    assert.equal(summaryOf(countsOf(allDone), EXTRA, allDone).stillGoing, 0);
    assert.equal(extraPhase({ screen: 'ended', inExtraTime: true }), EXTRA);

    // The time left reads as the phones say it: m:ss (an extra time is at most an hour)
    assert.equal(extraLeftText(108_000), '1:48');
    assert.equal(extraLeftText(38_200), '0:39', 'rounded up, as a countdown');
    assert.equal(extraLeftText(3_600_000), '60:00');
    assert.equal(extraLeftText(-5), '0:00');
};

scenarios['control room without extra time: every view and word as before'] = () => {
    const LIMIT = START + 45 * 60_000;
    const view = participantView(participant({ finish: { eventId: 't', momentMs: LIMIT + 1_000, receivedAtMs: LIMIT + 1_200 } }), { serverNowMs: LIMIT + 5_000, startedAtMs: START, endedAtMs: LIMIT });
    assert.equal(view.finishAfterEnd, true);
    assert.equal('finishInExtraTime' in view, false);
    assert.equal('stop' in view, false);
    assert.equal('stillGoing' in summaryOf(countsOf([view]), 'running', [view]), false);
};

scenarios['the timeline names the limit and the extra time\'s end, once it has passed'] = () => {
    const LIMIT = START + 45 * 60_000;
    const EXTRA_END = LIMIT + 10 * 60_000;
    const round = { status: 'ended', startedAtMs: START, endsAtMs: LIMIT, extraEndsAtMs: EXTRA_END };

    assert.deepEqual(roundMarks(round, LIMIT + 60_000), [
        { atMs: START, key: 'timeline_start' },
        { atMs: LIMIT, key: 'timeline_limit' },
    ], 'during the extra time only the limit');
    assert.deepEqual(roundMarks(round, EXTRA_END + 1), [
        { atMs: START, key: 'timeline_start' },
        { atMs: LIMIT, key: 'timeline_limit' },
        { atMs: EXTRA_END, key: 'timeline_extra_end' },
    ]);

    // Without extra time: the start and the end, as before
    assert.deepEqual(roundMarks({ status: 'ended', startedAtMs: START, endsAtMs: LIMIT }, LIMIT + 60_000), [
        { atMs: START, key: 'timeline_start' },
        { atMs: LIMIT, key: 'timeline_end' },
    ]);
    assert.deepEqual(roundMarks({ status: 'running', startedAtMs: START, endsAtMs: LIMIT, extraEndsAtMs: EXTRA_END }, START + 60_000), [
        { atMs: START, key: 'timeline_start' },
    ], 'running: no end yet');
    assert.deepEqual(roundMarks(null, null), []);
};

function document() {
    return { tagName: 'BODY' };
}

const results = {};

for (const [name, run] of Object.entries(scenarios)) {
    try {
        await run();
        results[name] = 'ok';
    } catch (error) {
        results[name] = String(error?.stack ?? error);
    }
}

process.stdout.write(JSON.stringify(results));
