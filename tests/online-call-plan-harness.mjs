// The rules of the puzzlers' call (assets/online/call_plan.js) run under node by OnlineCallPlanScriptTest.
import assert from 'node:assert/strict';
import {
    BigSpeaker, CallPictures, CLEAN_SECONDS, GIVES_BACK_AFTER_MS, HEAVY_SECONDS, LARGE_AGAIN_AFTER_HEAVY_MS, LOOK_EVERY_MS, PLACE_KEPT_MS, SIGNS, STARTS_LARGE_AFTER_SECONDS, STAYS_BIG_MS, StepLadder,
} from '../assets/online/call_plan.js';
import { SignReader } from '../assets/online/call_measurement_peers.js';
import { lostBetween } from '../assets/online/voices_first.js';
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
    assert.deepEqual(ladder.view(), { small: Infinity, big: 'small', paused: false, cut: false });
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

await scenario('a step comes back once: after its second fall it stays for the rest of the round', () => {
    const { run, ladder, at } = ladderAt();
    assert.deepEqual(run(LOST, 10000), ['10 -small']);
    assert.deepEqual(run(GOOD, GIVES_BACK_AFTER_MS), ['70 +small']);
    assert.deepEqual(run(LOST, 10000), ['80 -small']);
    assert.deepEqual(run(GOOD, 60 * 60000), []);
    ladder.showAgain(at());
    assert.deepEqual(run(GOOD, 60 * 60000), [], 'a tap makes no line better');
});

await scenario('every step has its own second chance', () => {
    const { run } = ladderAt();
    run(LOST, 10000);
    run(GOOD, GIVES_BACK_AFTER_MS);
    assert.deepEqual(run(LOST, 20000), ['80 -small', '90 -fewer']);
    assert.deepEqual(run(GOOD, 10 * 60000), ['150 +fewer']);
});

await scenario('a big picture that comes slowly is a thin line, one that is sent slowly is not', () => {
    assert.deepEqual(ladderAt().run({ bigRate: { now: 4, usual: 20 } }, 10000), ['10 -small']);
    assert.deepEqual(ladderAt().run({ bigRate: { now: 8, usual: 9 } }, 60000), []);
    assert.deepEqual(ladderAt().run({ bigRate: { now: 13, usual: 30 } }, 60000), []);
});

await scenario('measured: a line that only delays, and one that drops', () => {
    const steps = (readings) => {
        const ladder = new StepLadder();

        return readings.map((signs, index) => ladder.look(signs, index * LOOK_EVERY_MS)?.sign ?? null);
    };
    const rate = (now) => ({ lostShare: 0, droppedShare: 0, frozenMs: 0, bigRate: { now, usual: 24.2 } });
    assert.deepEqual(steps([18.8, 17, 10.6, 10.8].map(rate)), [null, null, null, 'bigRate']);
    assert.deepEqual(steps([
        { lostShare: 0, droppedShare: 0, frozenMs: 0, bigRate: { now: 24, usual: 24 } },
        { lostShare: 21.2, droppedShare: 3.7, frozenMs: 1015, bigRate: { now: 17.2, usual: 24 } },
        { lostShare: 72, droppedShare: 50, frozenMs: 4122, bigRate: { now: 0.8, usual: 24 } },
    ]), [null, null, 'lostShare']);
});

await scenario('"Show again" brings the pictures back from the pause', () => {
    const { run, ladder, at } = ladderAt();
    run(LOST, 40000);
    assert.equal(ladder.view().paused, true);
    ladder.showAgain(at());
    assert.deepEqual(ladder.view(), { small: 0, big: 'small', paused: false, cut: false });
});

await scenario('a step that stays does not hold back another one, "fewer" never comes back before "alone"', () => {
    const { run, ladder } = ladderAt(['fewer', 'alone']);
    ladder.givenBack.set('alone', 1);
    assert.deepEqual(run(GOOD, 5 * GIVES_BACK_AFTER_MS), []);
    const other = ladderAt(['fewer', 'small']);
    other.ladder.givenBack.set('small', 1);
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

// ---- second by second: the voices first

/** So many seconds of this loss; answers what changed with its second */
function seconds(ladder, lostShare, count, from = 0) {
    const changes = [];

    for (let s = from + 1; s <= from + count; s += 1) {
        const changed = ladder.second(lostShare, s * 1000);

        if (changed !== null) {
            changes.push(`${s} ${changed.down ? '-' : '+'}${changed.step}`);
        }
    }

    return { ladder, changes };
}

await scenario('a round starts with the big picture small, the large one is asked for after ten clean seconds', () => {
    const ladder = new StepLadder();
    assert.equal(ladder.view().big, 'small');
    assert.deepEqual(seconds(ladder, 0, 9).changes, []);
    assert.deepEqual(seconds(ladder, 8, 1, 9).changes, []);
    assert.deepEqual(seconds(ladder, null, 30, 10).changes, ['20 +start'], 'nobody talks: nothing is lost');
    assert.equal(ladder.view().big, 'keep');
});

await scenario('heavy loss: every picture goes at once and comes back small when the voices are clean, not after a fixed time', () => {
    const { ladder } = seconds(new StepLadder(), 0, 20);
    assert.deepEqual(seconds(ladder, 60, HEAVY_SECONDS - 1, 20).changes, []);
    assert.deepEqual(seconds(ladder, 60, 1, 19 + HEAVY_SECONDS).changes, ['23 -cut']);
    assert.deepEqual([ladder.view().cut, ladder.view().small], [true, 0]);
    assert.deepEqual(seconds(ladder, 40, 20, 23).changes, [], 'still lost: no picture yet');
    assert.deepEqual(seconds(ladder, 0, CLEAN_SECONDS, 43).changes, ['48 +cut']);
    assert.deepEqual(ladder.view(), { small: 2, big: 'small', paused: false, cut: false });
});

await scenario('nobody talks while the pictures are gone: no voice can break, so they come back', () => {
    const { ladder } = seconds(new StepLadder(), 60, HEAVY_SECONDS);
    assert.deepEqual(seconds(ladder, null, CLEAN_SECONDS, HEAVY_SECONDS).changes, [`${HEAVY_SECONDS + CLEAN_SECONDS} +cut`]);
});

/** Clean seconds and looks from..to; answers what changed, with its second */
function clean(ladder, from, to, now = () => ({})) {
    const changes = [];

    for (let s = from + 1; s <= to; s += 1) {
        const all = [ladder.second(0, s * 1000), s * 1000 % LOOK_EVERY_MS === 0 ? ladder.look({}, s * 1000, now(s)) : null];
        changes.push(...all.filter((one) => one !== null).map((one) => `${s} ${one.down ? '-' : '+'}${one.step}`));
    }

    return changes;
}

await scenario('after one heavy loss the large picture comes back once, after ten clean minutes', () => {
    const ladder = new StepLadder();
    clean(ladder, 0, 300);
    seconds(ladder, 60, HEAVY_SECONDS, 300);
    // The cut ends at 308, its last fault is the second before
    const again = 308 + LARGE_AGAIN_AFTER_HEAVY_MS / 1000;
    const changes = clean(ladder, 303, 1200);
    assert.deepEqual(changes.map((change) => change.split(' ')[1]), ['+cut', '+fewer', '+small']);
    const back = Number(changes[2].split(' ')[0]);
    assert.ok(back >= again && back <= again + 10, `${back}`);
    assert.equal(ladder.view().big, 'keep');
});

await scenario('a second of heavy loss begins the ten minutes anew, and nobody gets it while somebody finishes', () => {
    const ladder = new StepLadder();
    seconds(ladder, 60, HEAVY_SECONDS);
    clean(ladder, 3, 500);
    ladder.second(60, 501_000);
    assert.deepEqual(clean(ladder, 501, 1100), []);
    assert.deepEqual(clean(ladder, 1100, 1300, () => ({ finishing: true })), []);
    assert.deepEqual(clean(ladder, 1300, 1310), ['1305 +small']);
});

await scenario('the voices break again once the large picture is back: small to the end of the round', () => {
    const ladder = new StepLadder();
    seconds(ladder, 60, HEAVY_SECONDS);
    assert.equal(clean(ladder, 3, 700).at(-1).split(' ')[1], '+small');
    seconds(ladder, 60, HEAVY_SECONDS, 700);
    const later = clean(ladder, 703, 4 * 3600);
    assert.equal(later.some((change) => change.endsWith('+small')), false, later.join());
    assert.equal(ladder.view().big, 'small');
});

await scenario('a short hole in the line lets no picture go; a slow thin line keeps its own order', () => {
    const { ladder } = seconds(new StepLadder(), 0, 20);
    assert.deepEqual(seconds(ladder, 90, 2, 20).changes, []);
    assert.deepEqual(seconds(ladder, 0, 5, 22).changes, []);
    assert.deepEqual(seconds(ladder, 15, 60, 27).changes, []);
    assert.deepEqual([ladder.look({ lostShare: 15 }, 100000), ladder.look({ lostShare: 15 }, 105000)?.step], [null, 'small']);
});

await scenario('heavy loss again: one step less each time they come back, in the end a pause', () => {
    const ladder = new StepLadder();
    const views = [];

    for (let round = 0; round < 3; round += 1) {
        seconds(ladder, 60, HEAVY_SECONDS, round * 10);
        seconds(ladder, 0, CLEAN_SECONDS, round * 10 + HEAVY_SECONDS);
        views.push([ladder.view().small, ladder.view().big, ladder.view().paused]);
    }

    assert.deepEqual(views, [[2, 'small', false], [0, 'small', false], [0, 'small', true]]);
});

await scenario('while every picture is let go nothing is judged by the pictures', () => {
    const { ladder } = seconds(new StepLadder(), 60, HEAVY_SECONDS);
    assert.deepEqual([ladder.look({ frozenMs: 5000 }, 5000), ladder.look({ frozenMs: 5000 }, 10000)], [null, null]);
});

await scenario('lost of a second: the voices and the pictures apart, too few packets say nothing', () => {
    const group = (id, kind, packetsLost, packetsReceived) => ({ id, kind, counters: { packetsLost, packetsReceived } });
    const before = [group('v', 'voice', 5, 100), group('p', 'received', 0, 0)];
    assert.deepEqual(lostBetween(before, [group('v', 'voice', 30, 125), group('p', 'received', 10, 90), group('new', 'received', 900, 0)]), { voice: 50, pictures: 10, everyPicture: 10, picturesRead: 1, othersComeWhole: null, isTheirLine: false });
    assert.deepEqual(lostBetween(before, [group('v', 'voice', 5, 104)]), { voice: null, pictures: null, everyPicture: null, picturesRead: 0, othersComeWhole: null, isTheirLine: false });
});

// ---- readings of the connection

/** Readings every 5 s; each = [groups, options] */
function read(...readings) {
    const reader = new SignReader();

    return readings.map(([groups, options], index) => reader.read(groups, index * 5000, { tracks: new Set(['on']), ...options }));
}

const reading = (id, track, counters) => ({ id, kind: 'received', track, counters: { framesDecoded: 0, framesDropped: 0, packetsLost: 0, packetsReceived: 0, totalFreezesDuration: 0, ...counters }, values: {} });

await scenario('signs come only from pictures that are wanted: one just let go stands still as well', () => {
    const before = [reading('1', 'on', {}), reading('2', 'off', {})];
    const now = [reading('1', 'on', { framesDecoded: 100, packetsReceived: 90, packetsLost: 10, totalFreezesDuration: 0.4 }), reading('2', 'off', {})];
    const [first, signs] = read([before], [now]);
    assert.equal(first, null);
    assert.deepEqual(signs, { stoodStillMs: 0, lostShare: 10, droppedShare: 0, frozenMs: 400 });
    const both = { tracks: new Set(['on', 'off']) };
    assert.equal(read([before, both], [now, both])[1].frozenMs, 5000, 'a freeze that still lasts is told by no counter');
    assert.deepEqual(read([before, { tracks: new Set() }], [now])[1], { stoodStillMs: 0 }, 'asked for only now');
});

await scenario('the rate of the big picture: what arrived, beside what the same camera gave before', () => {
    const big = { bigTrack: 'on' };
    const at = (framesReceived, framesDecoded = framesReceived) => [reading('1', 'on', { framesReceived, framesDecoded })];
    const rates = read([at(0)], [at(100)], [at(200), big], [at(300), big], [at(320), big], [at(420, 330), big], [at(425), { ...big, stoodStillMs: 900 }]).map((signs) => signs?.bigRate);
    assert.deepEqual(rates, [
        undefined,
        undefined,
        undefined,
        { now: 20, usual: 20 },
        { now: 4, usual: 20 },
        { now: 20, usual: 20 },
        undefined,
    ], 'small before counts as usual; a slow device is no thin line; a page that hung says nothing');
});

await scenario('a room that got dark is a thin line for a minute at most', () => {
    const readings = [0, 100, 200, ...Array.from({ length: 14 }, (_, index) => 230 + index * 30)].map((framesReceived) => [[reading('1', 'on', { framesReceived })], { bigTrack: 'on' }]);
    const signs = read(...readings);
    assert.deepEqual(signs[4].bigRate, { now: 6, usual: 20 });
    assert.deepEqual(signs.at(-1).bigRate, { now: 6, usual: 6 });
});

await scenario('our own picture lowered because of the processor, not because of the line', () => {
    const camera = (limit) => ({ id: 'c', kind: 'camera', counters: {}, values: { limit } });
    assert.equal(read([[]], [[camera('cpu'), camera('none')]])[1].slowedByProcessor, true);
    assert.equal(read([[]], [[camera('bandwidth')]])[1].slowedByProcessor, false);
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
    const steps = (taken) => call({ people: [A, G, ...P] }).at(0, { steps: seconds(new StepLadder({ taken }), 0, STARTS_LARGE_AFTER_SECONDS).ladder.view() });
    assert.deepEqual(receives(steps(['fewer'])), { A: 'keep', G: 'small', p1: 'small' });
    assert.deepEqual(receives(steps(['fewer', 'alone'])), { A: 'keep' });
    assert.deepEqual(receives(steps(['small'])), { A: 'small', G: 'small', p1: 'small', p2: 'small', p3: 'small' });
    const nothing = call().at(0, { steps: new StepLadder({ taken: ['paused'] }).view(), screen: { key: 'A', since: 1, frame: true } });
    assert.deepEqual([nothing.big, nothing.coming, nothing.small, nothing.receive.size, nothing.screen], [null, null, [], 0, null]);
});

await scenario('heavy loss: no picture at all is received', () => {
    const plan = call().at(0, { steps: seconds(new StepLadder(), 60, HEAVY_SECONDS).ladder.view() });
    assert.deepEqual([plan.big, plan.coming, plan.small, plan.receive.size], [null, null, [], 0]);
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
