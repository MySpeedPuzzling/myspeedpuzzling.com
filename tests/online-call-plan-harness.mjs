// The rules of the puzzlers' call (assets/online/call_plan.js) run under node by OnlineCallPlanScriptTest.
import assert from 'node:assert/strict';
import {
    BigSpeaker, CallPictures, GIVES_BACK_AFTER_MS, LOOK_EVERY_MS, PLACE_KEPT_MS, SIGNS, STAYS_BIG_MS, StepLadder,
} from '../assets/online/call_plan.js';
import { signsBetween } from '../assets/online/call_measurement_peers.js';
import { LEVEL_EVERY_MS, VoiceActivity } from '../assets/online/voice_activity.js';

const results = {};

async function scenario(name, run) {
    try {
        await run();
        results[name] = 'ok';
    } catch (e) {
        results[name] = String(e.message ?? e);
    }
}

// ---- who talks: the real measuring of voices, with levels written by hand

/** says = {key: [[fromMs, untilMs], ...]}; answers who is big at every measured moment */
function talk(says, untilMs, { present = Object.keys(says), leaves = {} } = {}) {
    let now = 0;
    let task = null;
    const voices = new VoiceActivity({
        createAnalysers: () => ({
            level: (key) => (says[key].some(([from, until]) => now >= from && now < until) ? 0.5 : 0),
            forget: () => {},
            close: () => {},
        }),
        makeStream: (track) => track,
        timers: { set: (next) => { task = next; return 1; }, clear: () => {}, now: () => now },
    });
    voices.follow(Object.keys(says).map((key) => ({ key, track: key })));
    const speaker = new BigSpeaker();
    const changes = [];

    for (now = LEVEL_EVERY_MS; now <= untilMs; now += LEVEL_EVERY_MS) {
        task();
        const here = present.filter((key) => now < (leaves[key] ?? Infinity));
        const big = speaker.look(voices.stretches(), here, now);

        if (big !== (changes.at(-1)?.[1] ?? null)) {
            changes.push([now, big]);
        }
    }

    return changes;
}

await scenario('a second of talking makes big; gaps between words do not count', () => {
    assert.deepEqual(talk({ a: [[200, 600], [1000, 5000]] }, 5000), [[1200, 'a']]);
});

await scenario('a cough or a short "yes" changes nothing', () => {
    assert.deepEqual(talk({ a: [[200, 6000]], b: [[7000, 7200], [9000, 9400], [11000, 11800]] }, 15000), [[1200, 'a']]);
    assert.deepEqual(talk({ a: [[200, 1000]] }, 9000), []);
});

await scenario('who is big stays while they talk, whoever talks at the same time', () => {
    assert.deepEqual(talk({ a: [[200, 20000]], b: [[3000, 18000]] }, 19000), [[1200, 'a']]);
});

await scenario('a change comes at most every five seconds', () => {
    const changes = talk({ a: [[200, 2000]], b: [[2000, 4500]], c: [[4600, 20000]] }, 20000);
    assert.deepEqual(changes, [[1200, 'a'], [1200 + STAYS_BIG_MS, 'c']]);
});

await scenario('in silence the last one stays', () => {
    assert.deepEqual(talk({ a: [[200, 2000]], b: [[8000, 10000]] }, 120000), [[1200, 'a'], [9000, 'b']]);
});

await scenario('who is big goes: whoever talked before takes over at once', () => {
    assert.deepEqual(talk({ a: [[200, 2000]], b: [[8000, 10000]] }, 15000, { leaves: { b: 10000 } }), [[1200, 'a'], [9000, 'b'], [10000, 'a']]);
});

// ---- the steps

const LOST = { lostShare: 20 };
const HOT = { slowedByProcessor: true };
const GOOD = { lostShare: 0, frozenMs: 0, slowedByProcessor: false };

function ladderAt(taken = []) {
    const ladder = new StepLadder({ taken });
    let at = 0;

    return {
        ladder,
        /** Looks for so long, answers the steps taken and given back with their second */
        run(signs, ms) {
            const changes = [];

            for (const until = at + ms; at < until;) {
                at += LOOK_EVERY_MS;
                const changed = ladder.look(signs, at);

                if (changed !== null) {
                    changes.push(`${at / 1000} ${changed.down ? '-' : '+'}${changed.step}`);
                }
            }

            return changes;
        },
        sleep(ms) {
            at += ms;
        },
        at: () => at,
    };
}

await scenario('one bad look is none, two in a row are a step', () => {
    const { run, ladder } = ladderAt();
    assert.deepEqual([...run(LOST, 5000), ...run(GOOD, 5000), ...run(LOST, 5000)], []);
    assert.deepEqual(run(LOST, 5000), ['20 -small']);
    assert.deepEqual(ladder.view(), { small: Infinity, big: 'small', paused: false });
});

await scenario('a thin line gives back the large size first, a tired device the number of pictures', () => {
    assert.deepEqual(ladderAt().run(LOST, 60000), ['10 -small', '20 -fewer', '30 -alone', '40 -paused']);
    assert.deepEqual(ladderAt().run(HOT, 60000), ['10 -fewer', '20 -alone', '30 -small', '40 -paused']);
});

await scenario('a page that hangs or an empty battery pauses everything at once', () => {
    assert.deepEqual(ladderAt().run({ stoodStillMs: 900 }, 10000), ['10 -paused']);
    assert.deepEqual(ladderAt().run({ battery: { level: 0.1, charging: false } }, 10000), ['10 -paused']);
    assert.deepEqual(ladderAt().run({ battery: { level: 0.1, charging: true } }, 10000), []);
});

await scenario('what is not told is no sign', () => {
    assert.deepEqual(ladderAt().run(Object.fromEntries(Object.keys(SIGNS).map((name) => [name, null])), 60000), []);
    assert.deepEqual(ladderAt().run({}, 60000), []);
});

await scenario('after a quiet minute one step comes back, the last one first', () => {
    const { run } = ladderAt();
    run(LOST, 20000);
    assert.deepEqual(run(GOOD, 3 * GIVES_BACK_AFTER_MS), ['80 +fewer', '140 +small']);
});

await scenario('given back twice and needed again: it stays, until the person asks', () => {
    const { run, ladder, at } = ladderAt();
    const down = () => run(LOST, 10000).length;
    const back = () => run(GOOD, GIVES_BACK_AFTER_MS).length;
    assert.deepEqual([down(), back(), down(), back(), down()], [1, 1, 1, 1, 1]);
    assert.deepEqual(run(GOOD, 30 * 60000), []);
    ladder.showAgain(at());
    assert.equal(ladder.view().big, 'small', 'a tap shows the pictures again, it does not make the line better');
    assert.equal(run(GOOD, GIVES_BACK_AFTER_MS).length, 1);
});

await scenario('"Show again" brings the pictures back from the pause', () => {
    const { run, ladder, at } = ladderAt();
    run(LOST, 40000);
    assert.equal(ladder.view().paused, true);
    ladder.showAgain(at());
    assert.deepEqual(ladder.view(), { small: 0, big: 'small', paused: false });
});

await scenario('a step that stays does not hold back another one, "fewer" never comes back before "alone"', () => {
    const { run, ladder } = ladderAt(['fewer', 'alone']);
    ladder.givenBack.set('alone', 2);
    assert.deepEqual(run(GOOD, 5 * GIVES_BACK_AFTER_MS), []);
    const other = ladderAt(['fewer', 'small']);
    other.ladder.givenBack.set('small', 2);
    assert.deepEqual(other.run(GOOD, 2 * GIVES_BACK_AFTER_MS), ['65 +fewer']);
});

await scenario('time away is no quiet time and no bad look', () => {
    const { run, sleep } = ladderAt(['small']);
    run(GOOD, 30000);
    sleep(10 * 60000);
    assert.deepEqual(run(GOOD, 30000), []);
    run(LOST, 5000);
    run(null, 5000);
    assert.deepEqual(run(LOST, 5000), []);
});

// ---- readings of the connection

const reading = (id, track, counters) => ({ id, kind: 'received', track, counters: { framesDecoded: 0, framesDropped: 0, packetsLost: 0, packetsReceived: 0, totalFreezesDuration: 0, ...counters }, values: {} });

await scenario('signs come only from pictures that are wanted: one just let go stands still as well', () => {
    const before = [reading('1', 'on', {}), reading('2', 'off', {})];
    const now = [reading('1', 'on', { framesDecoded: 100, packetsReceived: 90, packetsLost: 10, totalFreezesDuration: 0.4 }), reading('2', 'off', {})];
    assert.deepEqual(signsBetween(before, now, 5000, new Set(['on'])), { lostShare: 10, droppedShare: 0, frozenMs: 400 });
    assert.equal(signsBetween(before, now, 5000, new Set(['on', 'off'])).frozenMs, 5000, 'a freeze that still lasts is told by no counter');
    assert.equal(signsBetween(null, now, 5000, new Set(['on'])), null);
});

await scenario('our own picture lowered because of the processor, not because of the line', () => {
    const camera = (limit) => ({ id: 'c', kind: 'camera', counters: {}, values: { limit } });
    assert.equal(signsBetween([], [camera('cpu'), camera('none')], 5000, new Set()).slowedByProcessor, true);
    assert.equal(signsBetween([], [camera('bandwidth')], 5000, new Set()).slowedByProcessor, false);
});

// ---- who is big, who is small

const person = (key, kind = 'puzzler', more = {}) => ({ key, kind, camera: true, frame: true, ...more });
const ALL = { small: Infinity, big: 'keep', paused: false };
const A = person('A', 'host');
const B = person('B', 'host');
const G = person('G', 'guest');
const P = ['p1', 'p2', 'p3', 'p4', 'p5', 'p6'].map((key) => person(key));
const talks = (key, atMs, ms = 3000) => new Map([[key, { fromMs: atMs - ms, untilMs: atMs }]]);

function call(defaults = {}) {
    const pictures = new CallPictures();
    const state = { people: [A, B, ...P], steps: ALL, room: 4, ...defaults };

    return { pictures, at: (atMs, change = {}) => pictures.update({ ...state, ...change }, atMs) };
}

const receives = (plan) => Object.fromEntries(plan.receive);

await scenario('the first host is big, the other host and then puzzlers are small, nobody twice', () => {
    const plan = call().at(0);
    assert.deepEqual(plan.big, { key: 'A', why: 'host' });
    assert.deepEqual(plan.small, ['B', 'p1', 'p2', 'p3']);
    assert.deepEqual(receives(plan), { A: 'keep', B: 'small', p1: 'small', p2: 'small', p3: 'small' });
});

await scenario('a shared screen, the shown person, my own choice, the one who talks - in this order', () => {
    const { at } = call();
    const everything = { stretches: talks('B', 10000), pinned: 'p2', shown: { key: 'p1', since: 1 }, screen: { key: 'A', since: 1, frame: true } };
    const plan = at(10000, everything);
    assert.deepEqual(plan.big, { key: 'A', why: 'screen' });
    assert.equal(plan.screen, 'A');
    assert.deepEqual(plan.small, ['A', 'B', 'p1', 'p2'], 'whoever shares a screen keeps their own small picture');
    assert.deepEqual(at(10001, { ...everything, screen: null }).big, { key: 'p1', why: 'shown' });
    assert.deepEqual(at(10002, { ...everything, screen: null, shown: null }).big, { key: 'p2', why: 'pinned' });
    assert.deepEqual(at(10003, { stretches: talks('B', 10003) }).big, { key: 'B', why: 'talks' });
});

await scenario('nobody live: no big picture, the puzzlers stay small', () => {
    const plan = call({ people: P }).at(0);
    assert.equal(plan.big, null);
    assert.deepEqual(plan.small, ['p1', 'p2', 'p3', 'p4']);
});

await scenario('"Stop showing me" takes the picture away at once, whatever comes next', () => {
    const { at } = call({ people: [{ ...A, frame: false }, ...P] });
    assert.equal(at(0, { shown: { key: 'p6', since: 1 } }).big.key, 'p6');
    const after = at(1, { shown: null });
    assert.equal(after.big, null);
    assert.equal(after.coming, 'A');
    assert.equal(after.receive.has('p6'), false);
});

await scenario('tapped away: back to the talking host, until the hosts show somebody anew', () => {
    const { at, pictures } = call();
    const shown = { key: 'p1', since: 1 };
    at(0, { shown });
    pictures.tapAway();
    assert.equal(at(1, { shown }).big.key, 'A');
    assert.equal(at(2, { shown: { key: 'p2', since: 2 } }).big.key, 'p2');
    assert.equal(at(3, { shown: { key: 'p1', since: 3 } }).big.key, 'p1', 'the same person shown again is new');
    pictures.tapAway();
    assert.equal(at(4, { shown: { key: 'p1', since: 3 }, stretches: talks('B', 4) }).big.key, 'B');
});

await scenario('a host shown and tapped away does not stay as "the one before"', () => {
    const { at, pictures } = call();
    at(0, { shown: { key: 'B', since: 1 } });
    pictures.tapAway();
    assert.equal(at(1, { shown: { key: 'B', since: 1 } }).big.key, 'A');
});

await scenario('the old picture stays until the first picture of the new one is there', () => {
    const { at } = call();
    at(0);
    const late = [A, B, person('p1', 'puzzler', { frame: false }), ...P.slice(1)];
    const waiting = at(1, { people: late, shown: { key: 'p1', since: 1 } });
    assert.equal(waiting.big.key, 'A');
    assert.equal(waiting.coming, 'p1');
    assert.equal(waiting.receive.get('p1'), 'keep');
    assert.equal(at(2, { shown: { key: 'p1', since: 1 } }).big.key, 'p1');
});

await scenario('puzzlers keep their places: somebody new takes only a free one', () => {
    const { at } = call({ people: P.slice(0, 5) });
    assert.deepEqual(at(0).small, ['p1', 'p2', 'p3', 'p4']);
    const without2 = P.slice(0, 5).filter((one) => one.key !== 'p2');
    assert.deepEqual(at(1000, { people: without2 }).small, ['p1', 'p3', 'p4'], 'a camera gone for a moment');
    assert.deepEqual(at(2000).small, ['p1', 'p2', 'p3', 'p4']);
    assert.deepEqual(at(2000 + PLACE_KEPT_MS + 1, { people: without2 }).small, ['p1', 'p5', 'p3', 'p4']);
    assert.deepEqual(at(90000, { people: [P[5], ...P.slice(0, 5)] }).small, ['p1', 'p5', 'p3', 'p4'], 'the server\'s order moves nobody');
});

await scenario('a puzzler who becomes the guest is there once', () => {
    const { at } = call();
    at(0);
    const plan = at(1, { people: [A, B, { ...P[0], kind: 'guest' }, ...P.slice(1)] });
    assert.deepEqual(plan.small, ['B', 'p1', 'p2', 'p3']);
});

await scenario('the steps: two small, none, the big one small, nothing at all', () => {
    const steps = (taken) => call({ people: [A, G, ...P] }).at(0, { steps: new StepLadder({ taken }).view() });
    assert.deepEqual(receives(steps(['fewer'])), { A: 'keep', G: 'small', p1: 'small' });
    assert.deepEqual(receives(steps(['fewer', 'alone'])), { A: 'keep' });
    assert.deepEqual(receives(steps(['small'])), { A: 'small', G: 'small', p1: 'small', p2: 'small', p3: 'small' });
    const nothing = call().at(0, { steps: new StepLadder({ taken: ['paused'] }).view(), screen: { key: 'A', since: 1, frame: true } });
    assert.deepEqual([nothing.big, nothing.coming, nothing.small, nothing.receive.size, nothing.screen], [null, null, [], 0, null]);
});

await scenario('around the start nobody changes place; who is gone is gone', () => {
    const { at } = call({ people: [A, B, P[0], P[1]] });
    at(0);
    const plan = at(1, { still: true, stretches: talks('B', 1), shown: { key: 'p2', since: 1 }, people: [A, B, ...P] });
    assert.deepEqual([plan.big.key, plan.small], ['A', ['B', 'p1', 'p2']]);
    assert.equal(at(2, { still: true, people: [B, P[0]] }).big.key, 'B');
});

await scenario('a talking host without a camera leaves the picture as it is', () => {
    const plan = call({ people: [A, { ...B, camera: false, frame: false }, ...P] }).at(10000, { stretches: talks('B', 10000) });
    assert.equal(plan.big.key, 'A');
    assert.equal(plan.small.includes('B'), false);
});

process.stdout.write(JSON.stringify(results));
