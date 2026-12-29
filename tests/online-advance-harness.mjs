// Runs a solve recorded in advance - assets/online/advance_flow.js, advance_frames.js, advance_panel.js (venue-parts.md §7)
// - through its scenarios and prints {scenario: "ok" | error} as JSON. tests/OnlineAdvanceScriptTest.php asserts every one.

import assert from 'node:assert/strict';
import { codeRanOut, emptyProgress, filmsHere, finishedInVain, finishOf, mayPrepare, picturesLeft, readProgress, secondsOf, stepOf, STEPS, writeProgress } from '../assets/online/advance_flow.js';
import * as flow from '../assets/online/advance_flow.js';
import { frameAt, framesOf } from '../assets/online/advance_frames.js';
import { forgetRun, forgetSentRun } from '../assets/online/advance_store.js';
import { cardsOf, createAdvancePanel } from '../assets/online/advance_panel.js';
import { ScreenWakeLock } from '../assets/online/wake_lock.js';

const T0 = 1_000_000;
const LIMIT = 3_600_000;
const run = (extra = {}) => ({
    id: 'r1', status: 'running', code: null, codeValid: false, codeValidUntilMs: null, boxPicture: true, startedAtMs: T0, endsAtMs: T0 + LIMIT, deviceId: 'a',
    finish: null, pieces: null, measure: null, anotherTry: false, reason: null, result: null, official: false, video: null, ...extra,
});
const prepared = (extra = {}) => run({ status: 'prepared', startedAtMs: null, endsAtMs: null, code: 'ACEF', codeValid: true, codeValidUntilMs: T0, boxPicture: false, ...extra });
const step = (theRun, nowMs, progress = emptyProgress(), problem = null) => stepOf({ state: { run: theRun, problem }, progress, nowMs });
const tap = (id, ms, undone = false) => ({ id, ms, undone });
const progress = (...taps) => ({ ...emptyProgress(), taps });

function storage() {
    const kept = new Map();

    return { getItem: (key) => kept.get(key) ?? null, setItem: (key, value) => kept.set(key, value), removeItem: (key) => kept.delete(key) };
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

function panelOn(cards, options = {}) {
    const page = node('div');
    const mount = node('div');
    mount.ownerDocument = { createElement: node };
    mount.closest = () => page;

    if (cards !== null) {
        mount.setAttribute('data-compete-advance-cards', JSON.stringify(cards));
        mount.setAttribute('data-compete-advance-cards-url', '/api/compete/x/advance');
    }

    const panel = createAdvancePanel({ fetch: async () => ({ ok: false, status: 500 }), page: null, every: () => 1, stop: () => {}, ...options });
    panel.mount(mount, { t: (key, params = {}) => `${key}${params.round ? `:${params.round}` : ''}${params.date ? `:${params.date}` : ''}` });

    return { panel, mount, page };
}

const settled = () => new Promise((resolve) => { setTimeout(resolve, 0); });

// navigator.wakeLock as a browser in power saving (denies) or not: every ask counted
function lockOn({ deny }) {
    const asked = { count: 0, sentinel: null, deny };
    const visibility = { state: 'visible', listener: null };
    const lock = new ScreenWakeLock({
        wakeLock: {
            request() {
                asked.count += 1;

                if (asked.deny) {
                    return Promise.reject(Object.assign(new Error('no'), { name: 'NotAllowedError' }));
                }

                asked.sentinel = { released: false, listeners: [], addEventListener(type, listener) { this.listeners.push(listener); }, release: async () => {} };

                return Promise.resolve(asked.sentinel);
            },
        },
        document: { get visibilityState() { return visibility.state; }, addEventListener(type, listener) { visibility.listener = listener; }, removeEventListener() {} },
    }).attach();

    return { lock, asked, visibility };
}

async function ticks(lock, count = 50) {
    for (let i = 0; i < count; i += 1) {
        lock.keep();

        if (i % 10 === 0) {
            await settled();
        }
    }

    await settled();
}

const scenarios = {
    async 'a wake lock the browser denies is asked for once, not with every tick of the clock - then by a tap or on the way back'() {
        const { lock, asked, visibility } = lockOn({ deny: true });
        await ticks(lock);
        assert.equal(asked.count, 1);
        assert.equal(lock.state, 'denied');
        await lock.request();
        assert.equal(asked.count, 2, 'a tap may ask again');
        await ticks(lock);
        assert.equal(asked.count, 2);
        visibility.listener();
        await ticks(lock);
        assert.equal(asked.count, 3, 'the page is back');
    },

    async 'a wake lock the browser let go is asked for once more'() {
        const { lock, asked } = lockOn({ deny: false });
        await ticks(lock);
        assert.equal(asked.count, 1);
        assert.equal(lock.state, 'active');
        const letGo = () => { asked.sentinel.released = true; asked.sentinel.listeners.forEach((listener) => listener()); };
        letGo();
        asked.deny = true;
        await ticks(lock);
        assert.equal(asked.count, 2);
        asked.deny = false;
        await lock.request();
        letGo();
        await ticks(lock);
        assert.equal(asked.count, 4, 'granted again and let go again');
        assert.equal(lock.state, 'active');
    },

    async 'the cards are read again: on opening, after Back, and gone when the permission is'() {
        const card = { name: 'Round 1', url: '/compete/x/advance/1', status: 'open' };
        const answers = [
            { ok: true, status: 200, json: async () => ({ cards: [{ ...card, status: 'going' }] }) },
            { ok: false, status: 503 },
            { ok: true, status: 200, json: async () => ({ cards: [{ ...card, status: 'sent' }] }) },
            { ok: false, status: 404 },
        ];
        const asked = [];
        const back = [];
        const { panel, mount } = panelOn([card], {
            fetch: async (url) => { asked.push(url); return answers.shift(); },
            page: { addEventListener: (type, listener) => back.push([type, listener]), removeEventListener: (type, listener) => back.splice(back.findIndex((one) => one[1] === listener), 1) },
        });
        panel.update({});
        const shown = () => mount.children.map((box) => box.children[1].textContent);
        assert.deepEqual(shown(), ['advance_open']);
        await settled();
        assert.deepEqual(shown(), ['advance_going'], 'a page kept from before the start (Back)');
        panel.resumed();
        await settled();
        assert.deepEqual(shown(), ['advance_going'], 'no answer: what is known stays');
        assert.equal(back[0][0], 'pageshow');
        back[0][1]({ persisted: false });
        assert.equal(asked.length, 2, 'an ordinary load has just read them');
        back[0][1]({ persisted: true });
        await settled();
        assert.deepEqual(shown(), ['advance_sent']);
        panel.resumed();
        await settled();
        assert.deepEqual(shown(), []);
        panel.unmount();
        assert.equal(back.length, 0);
        assert.deepEqual([...new Set(asked)], ['/api/compete/x/advance']);
    },

    async 'after the round the card has its own words'() {
        const card = { round: 'r1', name: 'Round 1', url: '/compete/x/advance/1', status: 'open', after: true, until: '4 January 2027' };
        const { panel, mount, page } = panelOn([card], { fetch: async () => ({ ok: true, status: 200, json: async () => ({ cards: [{ ...card, status: 'accepted' }] }) }) });
        panel.update({ round: { id: 'r1' } });
        assert.equal(page.attributes['data-still-to-solve'], '1', 'no thanks for a round not solved yet');
        const shown = () => mount.children.map((box) => box.children[1].textContent);
        assert.deepEqual(shown(), ['advance_open_after:4 January 2027']);
        await settled();
        panel.update({ round: { id: 'r1' }, solvedInAdvance: true });
        assert.deepEqual(shown(), ['advance_solved_text_after', 'advance_accepted_after']);
        assert.equal(page.attributes['data-still-to-solve'], undefined);
        panel.unmount();
    },

    async 'the days after the round have passed: said of the page\'s own round, with nothing to open'() {
        const card = { round: 'r1', name: 'Round 1', url: '/compete/x/advance/1', status: 'over', after: false, until: null };
        const { panel, mount, page } = panelOn([card, { ...card, round: 'r2' }], { fetch: async () => ({ ok: false, status: 500 }) });
        panel.update({ round: { id: 'r1' } });
        assert.deepEqual(mount.children.map((box) => box.children.map((node) => node.textContent)), [['advance_over_title', 'advance_over']]);
        assert.equal(page.attributes['data-still-to-solve'], '1', 'no thanks for a round not solved');
        await settled();
        panel.unmount();
    },

    async 'without cards the panel asks nothing'() {
        const asked = [];
        const { panel } = panelOn(null, { fetch: async (url) => { asked.push(url); } });
        panel.update({});
        panel.resumed();
        await settled();
        assert.equal(asked.length, 0);
    },

    async 'prepare: nothing yet, or another try given by a host - never by itself'() {
        assert.equal(step(null, T0), 'prepare');
        assert.equal(step(null, T0, emptyProgress(), 'not_yet'), 'blocked');
        assert.equal(step(run({ status: 'refused' }), T0), 'refused');
        assert.equal(step(run({ status: 'refused', anotherTry: true }), T0), 'prepare');
        assert.equal(mayPrepare(run({ status: 'accepted', anotherTry: true })), false);
    },

    async 'another try given while the phone heard nothing: an honest solve goes on and is sent - whichever comes first'() {
        const open = (extra = {}) => run({ anotherTry: true, ...extra });
        const at = (theRun, nowMs, taps = emptyProgress(), extra = {}) => stepOf({ state: { run: theRun, problem: null }, progress: taps, nowMs, deviceId: 'a', ...extra });

        // The word of the other try comes first: still on the clock, then Done, its undo, the check
        assert.equal(at(open(), T0 + 2_100_000), 'running');
        const done = progress(tap('t1', T0 + 2_200_000));
        assert.equal(at(open(), T0 + 2_201_000, done), 'undo');
        assert.equal(at(open(), T0 + 2_300_000, done), 'check');
        // Done comes first (kept on the phone), then the word
        assert.equal(at(run(), T0 + 2_300_000, done), 'check');
        assert.equal(at(open(), T0 + LIMIT + 9_000_000, done), 'check', 'also long after its time');
        // Sent: it waits for the hosts, refused: the other try is there
        assert.equal(at(open({ status: 'sent' }), T0 + LIMIT, done), 'sent');
        assert.equal(at(open({ status: 'refused' }), T0 + LIMIT, done), 'prepare');

        // The time ran out on this page: how many pieces are left is still asked - on a page opened anew nobody is at it
        assert.equal(at(open(), T0 + LIMIT, emptyProgress(), { here: true }), 'pieces');
        assert.equal(at(open(), T0 + LIMIT), 'prepare');
        assert.equal(at(open(), T0 + LIMIT, { ...emptyProgress(), pieces: { count: 4, measure: 'left' } }), 'check');
        // Another device never filmed it, and "Start again instead" is the person's own word
        assert.equal(at(open(), T0 + 5000, emptyProgress(), { deviceId: 'b' }), 'prepare');
        assert.equal(at(open(), T0 + 2_300_000, done, { again: true }), 'prepare');
        assert.equal(stepOf({ state: { run: open(), problem: 'round_started' }, progress: done, nowMs: T0 + 2_300_000, deviceId: 'a' }), 'check', 'a round that has begun takes nothing away');
    },

    async 'a finished solve that counts no more is said - not a run nobody finished, nor the one shown'() {
        const kept = { r1: progress(tap('t1', T0)), r2: progress(tap('t2', T0, true)), r3: { ...emptyProgress(), pieces: { count: 3, measure: 'left' } } };
        const read = (id) => kept[id] ?? emptyProgress();
        assert.equal(finishedInVain({ goneRuns: ['r1'], run: run({ id: 'r9' }), read }), true);
        assert.equal(finishedInVain({ goneRuns: ['r2', 'r4'], run: run({ id: 'r9' }), read }), false, 'taken back, or nothing of it here');
        assert.equal(finishedInVain({ goneRuns: ['r3'], run: run({ id: 'r9' }), read }), true);
        assert.equal(finishedInVain({ goneRuns: ['r1'], run: run({ id: 'r1', status: 'dropped' }), read }), false, 'its own page says it');
        assert.equal(finishedInVain({ goneRuns: undefined, run: null, read }), false, 'an answer of a server before this');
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
        assert.equal(step(run({ status: 'accepted', official: false }), T0), 'accepted');
        assert.equal(step(run({ status: 'accepted', official: true }), T0), 'official');
        assert.equal(step(run({ status: 'dropped' }), T0), 'dropped');
        assert.ok(STEPS.includes(step(run({ status: 'something new' }), T0)));
    },

    async 'what the device remembers: kept per run, a broken store is nothing'() {
        const store = storage();
        writeProgress(store, 'r1', { taps: [tap('t1', 5)], pieces: { count: 3, measure: 'left' }, endPhoto: true });
        assert.deepEqual(readProgress(store, 'r1'), { taps: [tap('t1', 5)], pieces: { count: 3, measure: 'left' }, endPhoto: true, consent: false, firstTry: null });
        // "First try?" as they answered it - a No is an answer too, and nothing else is one
        for (const [kept, read] of [[true, true], [false, false], ['yes', null]]) {
            writeProgress(store, 'r5', { ...emptyProgress(), firstTry: kept });
            assert.equal(readProgress(store, 'r5').firstTry, read);
        }
        assert.deepEqual(readProgress(store, 'r2'), emptyProgress());
        store.setItem('msp-advance:r3', '{"taps":[{"id":1},null],"pieces":{"count":"x"}}');
        assert.deepEqual(readProgress(store, 'r3'), emptyProgress());
        store.setItem('msp-advance:r4', 'not json');
        assert.deepEqual(readProgress(store, 'r4'), emptyProgress());
        assert.deepEqual(readProgress(null, 'r1'), emptyProgress());
        writeProgress({ setItem() { throw new Error('full'); } }, 'r1', emptyProgress());
    },

    async 'the device keeps nothing of a run that no longer counts, nor of one that is with the server'() {
        const kept = storage();
        writeProgress(kept, 'r1', progress(tap('t1', T0)));
        writeProgress(kept, 'r2', progress(tap('t2', T0)));
        const asked = [];
        const store = (name, answer = true) => ({ forget: async (options = {}) => { asked.push([name, options.evenUnsent === true]); return answer; } });

        // Dropped or replaced: both stores of that run alone, sent or not - one that does not open stops nothing
        await forgetRun({ runId: 'r1', storage: kept, open: [
            async (scope) => store(`events ${scope}`),
            async () => { throw new Error('no store'); },
            async (scope) => store(`media ${scope}`),
        ] });
        assert.deepEqual(asked, [['events advance:r1', true], ['media advance:r1', true]]);
        assert.deepEqual(readProgress(kept, 'r1'), emptyProgress());
        assert.equal(readProgress(kept, 'r2').taps.length, 1);

        // Sent: only once nothing waits - what the page remembers goes last
        assert.equal(await forgetSentRun({ runId: 'r2', storage: kept, media: store('media', false), events: store('events') }), false);
        assert.equal(await forgetSentRun({ runId: 'r2', storage: kept, media: store('media'), events: store('events', false) }), false);
        assert.equal(readProgress(kept, 'r2').taps.length, 1);
        assert.equal(await forgetSentRun({ runId: 'r2', storage: kept, media: store('media'), events: store('events') }), true);
        assert.deepEqual(readProgress(kept, 'r2'), emptyProgress());
        assert.ok(asked.slice(2).every(([, evenUnsent]) => evenUnsent === false));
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

    async 'the panel: a clock still running is not "solved already"'() {
        const { panel, mount, page } = panelOn([{ name: 'Round 1', status: 'going', url: '/en/compete/x/advance/y' }]);
        panel.update({ solvedInAdvance: true });
        assert.equal(mount.children.length, 1);
        assert.equal(mount.children[0].children[1].textContent, 'advance_going');
        // "You are not entered" stays away all the same
        assert.equal(page.attributes['data-solved-in-advance'], '1');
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

    async 'the cards never contradict each other: "solved already" only beside a recording that still counts'() {
        const solvedBeside = (status, extra = {}) => {
            const { panel, mount } = panelOn([{ round: 'r1', name: 'Round 1', status, url: '/en/compete/x/advance/r1', ...extra }]);
            panel.update({ solvedInAdvance: true, round: { id: 'r1' } });

            return mount.children.some((box) => box.children[0].textContent === 'advance_solved_title');
        };

        for (const status of ['sent', 'accepted']) {
            assert.equal(solvedBeside(status), true, status);
        }

        // "You can solve it", "your clock runs", "was not accepted", "is official" - the card alone
        for (const status of ['open', 'going', 'refused', 'official', 'dropped']) {
            assert.equal(solvedBeside(status), false, status);
        }

        // A card of another round says nothing of this one
        const { panel, mount } = panelOn([{ round: 'r2', name: 'Round 2', status: 'open', url: '/x' }, { round: 'r1', name: 'Round 1', status: 'sent', url: '/y' }]);
        panel.update({ solvedInAdvance: true, round: { id: 'r1' } });
        assert.equal(mount.children.length, 3);
        panel.update({ round: { id: 'r2' } });
        assert.equal(mount.children.length, 2);
    },

    async 'a recording sent from another device: an open page reads again by itself, only while something may move'() {
        const card = { round: 'r1', name: 'Round 1', url: '/x', status: 'going' };
        const answers = ['going', 'sent', 'official'].map((status) => ({ ok: true, status: 200, json: async () => ({ cards: [{ ...card, status }] }) }));
        const timers = new Map();
        const page = { document: { visibilityState: 'visible' }, addEventListener() {}, removeEventListener() {} };
        let asked = 0;
        const { panel, mount } = panelOn([card], {
            fetch: async () => { asked += 1; return answers.shift(); },
            page,
            every: (task, ms) => { timers.set(ms, task); return ms; },
            stop: (timer) => timers.delete(timer),
        });
        panel.update({ round: { id: 'r1' } });
        await settled();
        const [beat] = timers.values();
        page.document.visibilityState = 'hidden';
        beat();
        assert.equal(asked, 1, 'a hidden page asks nothing');
        page.document.visibilityState = 'visible';
        beat();
        await settled();
        assert.equal(mount.children[0].children[1].textContent, 'advance_sent');
        beat();
        await settled();
        assert.equal(mount.children[0].children[1].textContent, 'advance_official');
        beat();
        assert.equal(asked, 3, 'nothing more to come');
        panel.unmount();
        assert.equal(timers.size, 0);
    },

    async 'the result that counts is the one the server says, and only a time is drawn as a clock'() {
        const counts = (extra) => ({ seconds: null, piecesPlaced: null, piecesLeft: null, ...extra });
        const solved = { eventId: 'e1', momentMs: T0 + 126_000, lastMomentMs: T0 + 126_000 };
        const shown = (theRun, theProgress = emptyProgress()) => flow.resultOf(theRun, theProgress);
        // Corrected to pieces: neither the Done of the server nor the one this device remembers
        assert.deepEqual(shown(run({ status: 'accepted', finish: solved, result: counts({ piecesPlaced: 480 }) }), progress(tap('e1', T0 + 126_000))), counts({ piecesPlaced: 480 }));
        assert.deepEqual(shown(run({ status: 'sent', finish: solved, result: counts({ seconds: 125 }) }), progress(tap('e1', T0 + 126_000))), counts({ seconds: 125 }));
        // Not sent yet: what this device knows
        assert.deepEqual(shown(run(), progress(tap('e1', T0 + 126_900))), counts({ seconds: 126 }));
        assert.deepEqual(shown(run(), { ...emptyProgress(), pieces: { count: 150, measure: 'left' } }), counts({ piecesLeft: 150 }));
        assert.deepEqual(shown(run({ pieces: 12 })), counts({ piecesLeft: 12 }));
        assert.deepEqual(shown(run()), counts());
        assert.deepEqual(shown(null), counts());
    },

    async 'the panel without cards draws nothing'() {
        const { panel, mount, page } = panelOn(null);
        panel.update({ solvedInAdvance: true });
        assert.equal(mount.children.length, 0);
        assert.equal(page.attributes['data-solved-in-advance'], undefined);
    },

    async 'a page opened before its person came into a pair with a recording loads itself again, once'() {
        const kept = new Map();
        let loads = 0;
        const browser = {
            addEventListener() {},
            removeEventListener() {},
            sessionStorage: { getItem: (key) => kept.get(key) ?? null, setItem: (key, value) => kept.set(key, value), removeItem: (key) => kept.delete(key) },
            location: { reload: () => { loads += 1; } },
        };
        const opened = () => panelOn(null, { page: browser }).panel;
        const panel = opened();
        panel.update({ round: { id: 'r1' } });
        assert.equal(loads, 0);
        panel.update({ solvedInAdvance: true, round: { id: 'r1' } });
        panel.update({ solvedInAdvance: true, round: { id: 'r1' } });
        opened().update({ solvedInAdvance: true, round: { id: 'r1' } });
        assert.equal(loads, 1, 'a server without cards makes no loop');
        // Another try in the same tab (the first was given up): its words are asked for too - once
        panel.update({ round: { id: 'r1' } });
        panel.update({ solvedInAdvance: true, round: { id: 'r1' } });
        panel.update({ solvedInAdvance: true, round: { id: 'r1' } });
        assert.equal(loads, 2, 'per run, not per round and tab');
        // With its cards the page says it itself
        panelOn([{ round: 'r2', name: 'Round 2', url: '/x', status: 'accepted' }], { page: browser }).panel.update({ solvedInAdvance: true, round: { id: 'r2' } });
        assert.equal(loads, 2);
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
