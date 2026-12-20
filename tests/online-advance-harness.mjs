// Runs a solve recorded in advance - assets/online/advance_flow.js, advance_frames.js, advance_panel.js (venue-parts.md §7)
// - through its scenarios and prints {scenario: "ok" | error} as JSON. tests/OnlineAdvanceScriptTest.php asserts every one.

import assert from 'node:assert/strict';
import { codeRanOut, emptyProgress, filmsHere, finishOf, mayPrepare, picturesLeft, readProgress, secondsOf, stepOf, STEPS, writeProgress } from '../assets/online/advance_flow.js';
import { frameAt, framesOf } from '../assets/online/advance_frames.js';
import { cardsOf, createAdvancePanel } from '../assets/online/advance_panel.js';

const T0 = 1_000_000;
const LIMIT = 3_600_000;
const run = (extra = {}) => ({
    id: 'r1', status: 'running', code: null, codeValid: false, codeValidUntilMs: null, boxPicture: true, startedAtMs: T0, endsAtMs: T0 + LIMIT, deviceId: 'a',
    finish: null, pieces: null, measure: null, anotherTry: false, reason: null, result: null, video: null, ...extra,
});
const prepared = (extra = {}) => run({ status: 'prepared', startedAtMs: null, endsAtMs: null, code: 'ACEF', codeValid: true, codeValidUntilMs: T0, boxPicture: false, ...extra });
const step = (theRun, nowMs, progress = emptyProgress(), problem = null) => stepOf({ state: { run: theRun, problem }, progress, nowMs });
const tap = (id, ms, undone = false) => ({ id, ms, undone });
const progress = (...taps) => ({ ...emptyProgress(), taps });

function storage() {
    const kept = new Map();

    return { getItem: (key) => kept.get(key) ?? null, setItem: (key, value) => kept.set(key, value) };
}

// Just enough of a document for the panel's cards
function node(tag) {
    const attributes = {};

    return {
        tag, className: '', textContent: '', children: [], attributes,
        append(...nodes) { this.children.push(...nodes); },
        replaceChildren(...nodes) { this.children = nodes; },
        setAttribute(name, value) { attributes[name] = value; },
        getAttribute(name) { return attributes[name] ?? null; },
        removeAttribute(name) { delete attributes[name]; },
    };
}

function panelOn(cards) {
    const page = node('div');
    const mount = node('div');
    mount.ownerDocument = { createElement: node };
    mount.closest = () => page;

    if (cards !== null) {
        mount.setAttribute('data-compete-advance-cards', JSON.stringify(cards));
    }

    const panel = createAdvancePanel();
    panel.mount(mount, { t: (key, params = {}) => `${key}${params.round ? `:${params.round}` : ''}` });

    return { panel, mount, page };
}

const scenarios = {
    async 'prepare: nothing yet, or another try given by a host - never by itself'() {
        assert.equal(step(null, T0), 'prepare');
        assert.equal(step(null, T0, emptyProgress(), 'not_yet'), 'blocked');
        assert.equal(step(run({ status: 'refused' }), T0), 'refused');
        assert.equal(step(run({ status: 'refused', anotherTry: true }), T0), 'prepare');
        assert.equal(mayPrepare(run({ status: 'accepted', anotherTry: true })), false);
    },

    async 'the box comes first, and its code runs out'() {
        assert.equal(step(prepared(), T0 - 1), 'box');
        assert.equal(step(prepared({ boxPicture: true }), T0 - 1), 'ready');
        assert.equal(step(prepared({ boxPicture: true }), T0), 'box', 'the picture shows a code that is too old');
        assert.equal(codeRanOut(prepared({ codeValid: false }), 0), true);
        assert.equal(step(prepared({ boxPicture: true }), T0 - 1, emptyProgress(), 'round_started'), 'blocked');
    },

    async 'the clock: countdown, running, its end - whatever the page did meanwhile'() {
        assert.equal(step(run(), T0 - 1), 'countdown');
        assert.equal(step(run(), T0), 'running');
        assert.equal(step(run(), T0 + LIMIT - 1), 'running');
        assert.equal(step(run(), T0 + LIMIT), 'pieces');
        assert.equal(step(run(), T0 + LIMIT, { ...emptyProgress(), pieces: { count: 12, measure: 'left' } }), 'check');
        assert.equal(step(run({ pieces: 12 }), T0 + LIMIT), 'check');
        // A run that was going stays its person's, whatever the hosts changed since
        assert.equal(step(run(), T0, emptyProgress(), 'not_allowed'), 'running');
    },

    async 'Done without a network: at once on the page, at the tap\'s own moment'() {
        const own = progress(tap('t1', T0 + 1_500_900));
        assert.equal(step(run(), T0 + 1_501_000, own), 'undo');
        assert.equal(step(run(), T0 + 1_520_000, own), 'check');
        assert.equal(secondsOf(run(), finishOf(run(), own)), 1500);
    },

    async 'Done taken back, and tapped again'() {
        assert.equal(step(run(), T0 + 20_000, progress(tap('t1', T0 + 5000, true))), 'running');
        assert.equal(finishOf(run(), progress(tap('t1', T0 + 5000, true), tap('t2', T0 + 9000))).id, 't2');
        // Two taps standing: the first is the time, the last opens the undo window
        assert.deepEqual(finishOf(run(), progress(tap('t1', T0 + 5000), tap('t2', T0 + 9000))), { id: 't1', ms: T0 + 5000, lastMs: T0 + 9000 });
        // The server has not heard of the undo yet: this device knows better
        const heard = run({ finish: { eventId: 't1', momentMs: T0 + 5000, lastMomentMs: T0 + 5000 } });
        assert.equal(finishOf(heard, progress(tap('t1', T0 + 5000, true))), null);
        // … but not about another device's Done
        assert.equal(finishOf(heard, progress(tap('t9', T0 + 5000, true))).id, 't1');
        assert.equal(finishOf(heard, emptyProgress()).id, 't1');
    },

    async 'after the sending: the server\'s word, official only once it is'() {
        assert.equal(step(run({ status: 'sent' }), T0), 'sent');
        assert.equal(step(run({ status: 'accepted', result: { seconds: 1, pieces: null, official: false } }), T0), 'accepted');
        assert.equal(step(run({ status: 'accepted', result: { seconds: 1, pieces: null, official: true } }), T0), 'official');
        assert.equal(step(run({ status: 'dropped' }), T0), 'dropped');
        assert.ok(STEPS.includes(step(run({ status: 'something new' }), T0)));
    },

    async 'what the device remembers: kept per run, a broken store is nothing'() {
        const store = storage();
        writeProgress(store, 'r1', { taps: [tap('t1', 5)], pieces: { count: 3, measure: 'left' }, endPhoto: true });
        assert.deepEqual(readProgress(store, 'r1'), { taps: [tap('t1', 5)], pieces: { count: 3, measure: 'left' }, endPhoto: true });
        assert.deepEqual(readProgress(store, 'r2'), emptyProgress());
        store.setItem('msp-advance:r3', '{"taps":[{"id":1},null],"pieces":{"count":"x"}}');
        assert.deepEqual(readProgress(store, 'r3'), emptyProgress());
        store.setItem('msp-advance:r4', 'not json');
        assert.deepEqual(readProgress(store, 'r4'), emptyProgress());
        assert.deepEqual(readProgress(null, 'r1'), emptyProgress());
        writeProgress({ setItem() { throw new Error('full'); } }, 'r1', emptyProgress());
    },

    async 'one device films: the one that started, or the one the person said'() {
        assert.equal(filmsHere({ run: run(), deviceId: 'a', chosen: false }), true);
        assert.equal(filmsHere({ run: run(), deviceId: 'b', chosen: false }), false);
        assert.equal(filmsHere({ run: run(), deviceId: 'b', chosen: true }), true);
        assert.equal(filmsHere({ run: null, deviceId: 'b', chosen: false }), true);
    },

    async 'what is still on its way, and what never arrives'() {
        const media = { pendingCount: () => 2, timelapsePendingCount: () => 3, status: () => ({ refused: 1, timelapse: { refused: 1, dropped: 2 } }) };
        assert.deepEqual(picturesLeft({ media, events: { pendingCount: () => 4 } }), { waiting: 9, pictures: 5, lost: 4 });
        assert.deepEqual(picturesLeft({ media: null, events: null }), { waiting: 0, pictures: 0, lost: 0 });
    },

    async 'the host\'s pictures: every chunk in one line of time, from the start on'() {
        const frames = framesOf({
            startedAtMs: T0,
            chunks: [
                { url: 'b', frames: [[0, 10, T0 + 6000], [10, 5, T0 + 9000]] },
                { url: 'a', frames: [[0, 10, T0 - 3000], [10, 7, T0], [17, 0, T0 + 1], ['x', 1, T0 + 2], [17, 8, T0 + 3000]] },
            ],
        });
        assert.deepEqual(frames.map((frame) => [frame.chunk, frame.offset, frame.length, frame.atMs - T0]), [[1, 10, 7, 0], [1, 17, 8, 3000], [0, 0, 10, 6000], [0, 10, 5, 9000]]);
        assert.equal(frameAt(frames, T0 + 5999), 1);
        assert.equal(frameAt(frames, T0 - 100), 0);
        assert.equal(frameAt(frames, T0 + 99_999), 3);
        assert.deepEqual(framesOf(null), []);
    },

    async 'the cards: only whole ones of this site'() {
        assert.deepEqual(cardsOf(null), []);
        assert.deepEqual(cardsOf('{'), []);
        assert.equal(cardsOf(JSON.stringify([{ name: 'A', status: 'open', url: '/x' }, { name: 'B', status: 'open', url: 'https://elsewhere' }, { name: 'C', status: 'new', url: '/x' }])).length, 1);
    },

    async 'the panel: a card per round, and "solved already" in the place of "not entered"'() {
        const { panel, mount, page } = panelOn([{ name: 'Round <1>', status: 'open', url: '/en/compete/x/advance/y' }]);
        panel.update({});
        assert.equal(mount.children.length, 1);
        assert.equal(mount.children[0].children[0].textContent, 'advance_title:Round <1>');
        assert.equal(mount.children[0].children[2].attributes.href, '/en/compete/x/advance/y');
        assert.equal(page.attributes['data-solved-in-advance'], undefined);
        panel.update({ solvedInAdvance: true });
        assert.equal(mount.children.length, 2);
        assert.equal(mount.children[0].children[0].textContent, 'advance_solved_title');
        assert.equal(page.attributes['data-solved-in-advance'], '1');
        panel.unmount();
        assert.equal(page.attributes['data-solved-in-advance'], undefined);
    },

    async 'the panel without cards draws nothing'() {
        const { panel, mount, page } = panelOn(null);
        panel.update({ solvedInAdvance: true });
        assert.equal(mount.children.length, 0);
        assert.equal(page.attributes['data-solved-in-advance'], undefined);
    },
};

const results = {};

for (const [name, scenario] of Object.entries(scenarios)) {
    try {
        await scenario();
        results[name] = 'ok';
    } catch (error) {
        results[name] = String(error?.stack ?? error);
    }
}

process.stdout.write(JSON.stringify(results));
