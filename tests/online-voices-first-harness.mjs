/**
 * Runs the rule of assets/online/voices_first.js outside the browser, with a false clock - see OnlineVoicesFirstScriptTest.
 */
import assert from 'node:assert/strict';
import { CLEAN_SECONDS, HEAVY_SECONDS, LARGE_AFTER_MS, lostBetween, receivedOf, SLEPT_MS, STEP_AFTER_MS, TRIED_AGAIN_AFTER_MS, VoicesFirst } from '../assets/online/voices_first.js';

const results = {};

const scenario = (name, run) => {
    try {
        run();
        results[name] = 'ok';
    } catch (e) {
        results[name] = String(e?.stack ?? e);
    }
};

const BOTH = { voice: 40, pictures: 30 };
const CLEAN = { voice: 0, pictures: 0 };
const QUIET = { voice: null, pictures: 0 };

// A page that shows `wanted`, second by second
function line(wanted) {
    const rule = new VoicesFirst();
    let nowMs = 0;

    return {
        rule,
        wanted,
        run(seconds, lost) {
            let changes = 0;

            for (let second = 0; second < seconds; second++) {
                nowMs += 1000;
                changes += rule.second(lost, this.wanted, nowMs) ? 1 : 0;
            }

            return changes;
        },
        sleep(ms) {
            nowMs += ms;
        },
        shows() {
            const { large, small } = rule.view(this.wanted);

            return [large, small];
        },
    };
}

const STEP = STEP_AFTER_MS / 1000;
const WAIT = TRIED_AGAIN_AFTER_MS / 1000;

scenario('a good line: everything as it always was', () => {
    const page = line({ large: true, small: 24 });
    assert.equal(page.run(600, CLEAN), 0);
    assert.deepEqual(page.shows(), ['large', 24]);
    assert.equal(page.rule.view(page.wanted).isLess, false);
});

scenario('voices and pictures break for three seconds: every picture is let go, once', () => {
    const page = line({ large: true, small: 24 });
    assert.equal(page.run(HEAVY_SECONDS - 1, BOTH), 0);
    assert.equal(page.run(1, BOTH), 1);
    assert.deepEqual(page.shows(), ['none', 0]);
    assert.equal(page.rule.view(page.wanted).isLess, true);
    assert.equal(page.run(60, BOTH), 0);
});

scenario('a speaker whose own line is bad takes nobody\'s pictures', () => {
    const page = line({ large: true, small: 24 });
    page.run(60, { voice: 60, pictures: 0 });
    page.run(60, { voice: 60, pictures: null });
    assert.deepEqual(page.shows(), ['large', 24]);
});

scenario('pictures that break alone are let be: no voice is in danger', () => {
    const page = line({ large: true, small: 24 });
    page.run(60, { voice: 0, pictures: 60 });
    page.run(60, { voice: null, pictures: 60, everyPicture: 0, picturesRead: 4 });
    assert.deepEqual(page.shows(), ['large', 24], 'nobody talks, one picture comes broken from its own phone');
});

scenario('nobody talks and every picture breaks: let go before the next one speaks', () => {
    const page = line({ large: true, small: 24 });
    page.run(HEAVY_SECONDS, { voice: null, pictures: 60, everyPicture: 40, picturesRead: 2 });
    assert.deepEqual(page.shows(), ['none', 0]);
    page.run(CLEAN_SECONDS, { voice: null, pictures: null, everyPicture: null, picturesRead: 0 });
    assert.deepEqual(page.shows(), ['small', 0]);
});

const ONE_BROKEN = { voice: null, pictures: 60, everyPicture: 60, picturesRead: 1 };

scenario('nobody talks and the only picture breaks: it may be that person\'s own line, it stays', () => {
    const page = line({ large: false, small: 1 });
    page.run(60, ONE_BROKEN);
    assert.deepEqual(page.shows(), ['large', 1]);
});

scenario('... but the one taken back after a fall goes again', () => {
    const page = line({ large: true, small: 3 });
    page.run(HEAVY_SECONDS, BOTH);
    page.run(CLEAN_SECONDS, CLEAN);
    assert.deepEqual(page.shows(), ['small', 0]);
    page.run(HEAVY_SECONDS, ONE_BROKEN);
    assert.deepEqual(page.shows(), ['none', 0]);
});

scenario('back in parts, a clean minute between, the large picture after ten', () => {
    const page = line({ large: true, small: 24 });
    page.run(HEAVY_SECONDS, BOTH);
    page.run(CLEAN_SECONDS - 1, CLEAN);
    assert.deepEqual(page.shows(), ['none', 0]);
    page.run(1, CLEAN);
    assert.deepEqual(page.shows(), ['small', 0]);

    for (const small of [2, 8, 24]) {
        page.run(STEP - 1, CLEAN);
        assert.notEqual(page.shows()[1], small);
        page.run(1, CLEAN);
        assert.deepEqual(page.shows(), ['small', small]);
    }

    assert.equal(page.rule.view(page.wanted).isLess, false, 'a smaller size is no picture let go');
    page.run(LARGE_AFTER_MS / 1000 - 3 * STEP - CLEAN_SECONDS - 1, CLEAN);
    assert.deepEqual(page.shows(), ['small', 24]);
    page.run(1, CLEAN);
    assert.deepEqual(page.shows(), ['large', 24]);
});

scenario('nobody talks: nothing is in danger, the pictures come back as after a clean voice', () => {
    const page = line({ large: false, small: 24 });
    page.run(HEAVY_SECONDS, BOTH);
    page.run(CLEAN_SECONDS, QUIET);
    assert.deepEqual(page.shows(), ['large', 2], 'nobody large: two small ones at once, no empty step');
});

scenario('a little loss holds the step', () => {
    const page = line({ large: false, small: 24 });
    page.run(HEAVY_SECONDS, BOTH);
    page.run(CLEAN_SECONDS, CLEAN);
    page.run(600, { voice: 10, pictures: 10 });
    assert.equal(page.shows()[1], 2);
});

scenario('the second fall from the same pictures: they stay away for ten minutes, then once more; a fall from there doubles the wait', () => {
    const page = line({ large: false, small: 5 });

    for (let fall = 0; fall < 2; fall++) {
        page.run(HEAVY_SECONDS, BOTH);
        assert.equal(page.shows()[1], 0);
        page.run(CLEAN_SECONDS + STEP + 1, CLEAN);
        assert.equal(page.shows()[1], fall === 0 ? 5 : 2);
    }

    // Two small ones are shown since the last second of the loop
    page.run(WAIT - STEP - 2, CLEAN);
    assert.equal(page.shows()[1], 2);
    page.run(STEP, CLEAN);
    assert.equal(page.shows()[1], 5);

    for (const times of [2, 4]) {
        page.run(HEAVY_SECONDS, BOTH);
        page.run(CLEAN_SECONDS + 1, CLEAN);
        assert.equal(page.shows()[1], 2);
        page.run(times * WAIT - 10, CLEAN);
        assert.equal(page.shows()[1], 2, `not before ${times} times the wait`);
        page.run(20, CLEAN);
        assert.equal(page.shows()[1], 5);
    }
});

scenario('a line that was bad for ten minutes and is good again: nobody is without pictures to the end', () => {
    const page = line({ large: true, small: 24 });
    // Falls from everything, then twice from the first step
    page.run(HEAVY_SECONDS, BOTH);

    for (let fall = 0; fall < 2; fall++) {
        page.run(CLEAN_SECONDS, CLEAN);
        assert.deepEqual(page.shows(), ['small', 0]);
        page.run(HEAVY_SECONDS, BOTH);
    }

    page.run(300, { voice: 40, pictures: null });
    page.run(WAIT - 1, CLEAN);
    assert.deepEqual(page.shows(), ['none', 0], 'the wait begins with the last heavy second');
    page.run(1, CLEAN);
    assert.deepEqual(page.shows(), ['small', 0]);
    page.run(3 * STEP, CLEAN);
    assert.deepEqual(page.shows(), ['small', 24]);
    page.run(STEP, CLEAN);
    assert.deepEqual(page.shows(), ['large', 24]);
});

scenario('a step above that fell twice, too, waits for its own turn', () => {
    const page = line({ large: false, small: 24 });
    const climb = (small) => {
        for (let second = 0; page.shows()[1] < small; second++) {
            assert.ok(second < 300, 'no test otherwise');
            page.run(1, CLEAN);
        }
    };

    for (const small of [24, 24, 8, 8]) {
        climb(small);
        page.run(HEAVY_SECONDS, BOTH);
    }

    climb(2);
    page.run(WAIT, CLEAN);
    assert.equal(page.shows()[1], 8);
    page.run(WAIT - 1, CLEAN);
    assert.equal(page.shows()[1], 8);
    page.run(1, CLEAN);
    assert.equal(page.shows()[1], 24);
});

scenario('a large picture asked for soon after the loss comes small', () => {
    const page = line({ large: false, small: 3 });
    page.run(HEAVY_SECONDS, BOTH);
    page.run(CLEAN_SECONDS + 2 * STEP, CLEAN);
    assert.equal(page.shows()[1], 3);
    page.wanted = { large: true, small: 3 };
    assert.deepEqual(page.shows(), ['small', 3]);
});

scenario('nothing shown: nothing to let go, and nothing is held against it later', () => {
    const page = line({ large: false, small: 0 });
    assert.equal(page.run(60, BOTH), 0);
    page.wanted = { large: true, small: 4 };
    page.run(1, CLEAN);
    assert.deepEqual(page.shows(), ['large', 4]);
});

scenario('a page that slept or could not read counts from the beginning', () => {
    const page = line({ large: false, small: 4 });
    page.run(HEAVY_SECONDS - 1, BOTH);
    page.sleep(SLEPT_MS);
    page.run(HEAVY_SECONDS, BOTH);
    assert.equal(page.shows()[1], 4, 'the first look after the sleep does not count');
    page.run(1, null);
    page.run(HEAVY_SECONDS - 1, BOTH);
    assert.equal(page.shows()[1], 4);
    page.run(1, BOTH);
    assert.equal(page.shows()[1], 0);
});

scenario('what was lost is counted per kind, of the streams of both readings; silence says nothing', () => {
    const stat = (id, kind, packetsLost, packetsReceived, type = 'inbound-rtp') => [id, { id, type, kind, packetsLost, packetsReceived }];
    const before = receivedOf(new Map([stat('v', 'audio', 0, 100), stat('p', 'video', 10, 100), stat('x', 'audio', 5, 5, 'outbound-rtp')]));
    const now = receivedOf(new Map([stat('v', 'audio', 10, 130), stat('p', 'video', 10, 190), stat('new', 'video', 900, 900)]));
    assert.deepEqual(lostBetween(before, now), { voice: 25, pictures: 0, everyPicture: 0, picturesRead: 1, othersComeWhole: null, isTheirLine: false });
    assert.deepEqual(lostBetween(now, now), { voice: null, pictures: null, everyPicture: null, picturesRead: 0, othersComeWhole: null, isTheirLine: false });
    const pictures = receivedOf(new Map([stat('v', 'audio', 0, 100), stat('p', 'video', 40, 130), stat('q', 'video', 5, 95)]));
    const pictures0 = receivedOf(new Map([stat('v', 'audio', 0, 100), stat('p', 'video', 10, 100), stat('q', 'video', 0, 0)]));
    assert.equal(lostBetween(pictures0, pictures).everyPicture, 5);

    // A full lounge: 24 voices, one of them broken, is one voice among many
    const voices = (lostOfOne) => receivedOf(new Map(Array.from({ length: 24 }, (_, n) => stat(`v${n}`, 'audio', n === 0 ? lostOfOne : 0, 50))));
    const before24 = voices(0).map((group) => ({ ...group, counters: { packetsLost: 0, packetsReceived: 0 } }));
    assert.equal(Math.round(lostBetween(before24, voices(50)).voice), 4);
});

// A page that receives `streams`, second by second as the browser counts them: [kind, whose, packets a second]. run() loses
// so much (of 100) of each, by its place in the list
function room(streams, wanted = { large: true, small: 3 }) {
    const page = line(wanted);
    const counts = streams.map(() => [0, 0]);
    let owners = streams.map(([, from]) => from);
    const read = () => receivedOf(new Map(streams.map(([kind], n) => [`s${n}`, { id: `s${n}`, type: 'inbound-rtp', kind, from: owners[n], packetsLost: counts[n][0], packetsReceived: counts[n][1] }])));
    let before = read();

    return {
        page,
        shows: () => page.shows(),
        handedOn(to) {
            owners = to;
        },
        run(seconds, lost) {
            let last = null;

            for (let second = 0; second < seconds; second++) {
                streams.forEach(([, , packets], n) => {
                    const gone = Math.round((packets * lost[n]) / 100);
                    counts[n][0] += gone;
                    counts[n][1] += packets - gone;
                });
                const now = read();
                last = lostBetween(before, now);
                page.run(1, last);
                before = now;
            }

            return last;
        },
    };
}

const IDA = 'h:ida';
const OTHERS = [['video', 'p:1', 25], ['video', 'p:2', 25], ['video', 'p:3', 25]];
const EVERYTHING = ['large', 3];

scenario('one bad speaker among clean pictures takes nobody\'s picture away, their own large one neither', () => {
    // What a third computer read while one speaker's line lost 30 %: the voice 30 %, their picture 16 %
    const page = room([['audio', IDA, 50], ['video', IDA, 100], ...OTHERS]);
    const lost = page.run(60, [30, 16, 0, 0, 0]);
    assert.ok(lost.pictures > 5, 'all pictures together would look like this line');
    assert.deepEqual(page.shows(), EVERYTHING);
    assert.deepEqual([lost.othersComeWhole, lost.isTheirLine], [true, true]);
});

scenario('one bad speaker and one more weak phone among the others: half of their pictures whole is enough, everything stays', () => {
    const three = room([['audio', IDA, 50], ['video', IDA, 100], ...OTHERS]);
    assert.equal(three.run(60, [30, 16, 0, 0, 32]).isTheirLine, true);
    assert.deepEqual(three.shows(), EVERYTHING);

    const two = room([['audio', IDA, 50], ['video', IDA, 100], ...OTHERS.slice(0, 2)], { large: true, small: 2 });
    assert.equal(two.run(60, [30, 16, 0, 32]).isTheirLine, true);
    assert.deepEqual(two.shows(), ['large', 2]);
});

scenario('... all of them broken, or two of three: this line, they go', () => {
    for (const lost of [[30, 16, 32, 28, 32], [30, 16, 0, 28, 32]]) {
        const page = room([['audio', IDA, 50], ['video', IDA, 100], ...OTHERS]);
        page.run(HEAVY_SECONDS, lost);
        assert.deepEqual(page.shows(), ['none', 0]);
    }
});

scenario('a line of 350 kbit/s as it was measured: recognised in three seconds, whoever the large picture belongs to', () => {
    // [lost, got] of two voices, the large picture and three small ones, from the second the voices broke (1 January 2027)
    const seconds = [
        [[24, 21], [27, 15], [13, 12], [11, 13], [19, 6], [7, 19]],
        [[41, 13], [42, 12], [22, 7], [20, 12], [16, 17], [14, 11]],
        [[40, 10], [40, 8], [17, 24], [15, 10], [16, 9], [8, 5]],
    ];
    const kinds = ['audio', 'audio', 'video', 'video', 'video', 'video'];

    for (const owners of [[IDA, 'p:1', IDA, 'p:1', 'p:2', 'p:3'], [IDA, 'p:1', 'p:2', 'p:3', 'p:4', 'p:5']]) {
        const page = line({ large: true, small: 3 });
        const counts = kinds.map(() => [0, 0]);
        const read = () => receivedOf(new Map(kinds.map((kind, n) => [`s${n}`, { id: `s${n}`, type: 'inbound-rtp', kind, from: owners[n], packetsLost: counts[n][0], packetsReceived: counts[n][1] }])));
        let before = read();
        const shown = seconds.map((streams) => {
            streams.forEach(([lost, got], n) => {
                counts[n][0] += lost;
                counts[n][1] += got;
            });
            const now = read();
            page.run(1, lostBetween(before, now));
            before = now;

            return page.shows()[0];
        });
        assert.deepEqual(shown, ['large', 'large', 'none']);
    }
});

scenario('everything let go and the only one who talks has a bad line: a pause of five seconds brings two small ones, and they are the witness', () => {
    const streams = [['audio', IDA, 50], ['video', IDA, 100], ...OTHERS];
    const page = room(streams, { large: false, small: 3 });
    page.run(HEAVY_SECONDS, [40, 30, 28, 32, 28]);
    assert.deepEqual(page.shows(), ['large', 0]);
    // No picture comes now. As long as nothing but this voice is heard nobody can tell (docs/TODO.md)
    page.page.run(300, { voice: 30, pictures: null, everyPicture: null, picturesRead: 0, othersComeWhole: null, isTheirLine: false });
    assert.deepEqual(page.shows(), ['large', 0]);
    page.page.run(CLEAN_SECONDS, QUIET);
    assert.deepEqual(page.shows(), ['large', 2]);
    page.run(STEP, [30, 16, 0, 0, 0]);
    assert.deepEqual(page.shows(), ['large', 3]);
});

scenario('one small picture of somebody else is witness enough: some 20 packets a second', () => {
    const page = room([['audio', IDA, 50], ['video', IDA, 100], ['video', 'p:1', 18]], { large: true, small: 1 });
    page.run(60, [40, 30, 0]);
    assert.deepEqual(page.shows(), ['large', 1]);
});

scenario('one voice breaks, another one comes whole in the same second: nobody\'s picture goes, without any other picture, too', () => {
    const page = room([['audio', IDA, 50], ['audio', 'p:1', 50], ['video', IDA, 100]], { large: true, small: 0 });
    page.run(60, [80, 0, 40]);
    assert.deepEqual(page.shows(), ['large', 0]);
});

scenario('every voice breaks and the pictures of the others, too: this line, all go at once', () => {
    const page = room([['audio', IDA, 50], ['audio', 'p:1', 50], ['video', IDA, 100], ...OTHERS]);
    page.run(HEAVY_SECONDS - 1, [30, 34, 30, 28, 32, 28]);
    assert.deepEqual(page.shows(), EVERYTHING);
    assert.equal(page.run(1, [30, 34, 30, 28, 32, 28]).isTheirLine, false);
    assert.deepEqual(page.shows(), ['none', 0]);
});

scenario('one person talks: the pictures of the others say whose line it is', () => {
    const page = room([['audio', IDA, 50], ['video', IDA, 100], ...OTHERS]);
    page.run(HEAVY_SECONDS, [40, 30, 28, 32, 28]);
    assert.deepEqual(page.shows(), ['none', 0]);
});

scenario('no witness, the voice comes first: the one who talks is the only one whose picture comes', () => {
    const page = room([['audio', IDA, 50], ['video', IDA, 100]], { large: true, small: 0 });
    assert.deepEqual([page.run(HEAVY_SECONDS, [40, 30]).isTheirLine], [false]);
    assert.deepEqual(page.shows(), ['none', 0]);
});

scenario('... or the pictures of the others are there and nothing came of them in that second', () => {
    const page = room([['audio', IDA, 50], ['video', IDA, 100], ['video', 'p:1', 0], ['video', 'p:2', 3]]);
    page.run(HEAVY_SECONDS, [40, 30, 0, 0]);
    assert.deepEqual(page.shows(), ['none', 0]);
});

scenario('... or a few packets of another voice: whole by chance', () => {
    const page = room([['audio', IDA, 50], ['audio', 'p:1', 12], ['video', IDA, 100]], { large: true, small: 0 });
    page.run(HEAVY_SECONDS, [40, 0, 30]);
    assert.deepEqual(page.shows(), ['none', 0]);
});

scenario('... or nobody knows whose the broken voice or the pictures are', () => {
    for (const streams of [[['audio', null, 50], ['video', IDA, 100], ...OTHERS], [['audio', IDA, 50], ['video', null, 100], ['video', null, 25]]]) {
        const page = room(streams);
        page.run(HEAVY_SECONDS, streams.map((_, n) => [40, 30][n] ?? 0));
        assert.deepEqual(page.shows(), ['none', 0]);
    }
});

scenario('one person, two devices: the picture of the one that films belongs to the voice of the other, a host\'s call to the host', () => {
    for (const [voice, picture] of [['p:9:screen', 'p:9'], ['h:0123456789abcall', 'h:0123456789ab']]) {
        const page = room([['audio', voice, 50], ['video', picture, 100], ...OTHERS]);
        page.run(60, [60, 30, 0, 0, 0]);
        assert.deepEqual(page.shows(), EVERYTHING);
    }
});

scenario('one voice whole among many broken ones is chance: this line', () => {
    const page = room([...Array.from({ length: 6 }, (_, n) => ['audio', `p:${n + 10}`, 50]), ...OTHERS]);
    page.run(HEAVY_SECONDS, [30, 30, 30, 30, 30, 4, 20, 24, 20]);
    assert.deepEqual(page.shows(), ['none', 0]);
});

scenario('this line is good again while one speaker\'s stays bad: the pictures come back', () => {
    const page = room([['audio', IDA, 50], ['audio', 'p:1', 50], ['video', IDA, 100], ...OTHERS]);
    page.run(HEAVY_SECONDS, [40, 40, 30, 28, 28, 28]);
    assert.deepEqual(page.shows(), ['none', 0]);
    page.run(CLEAN_SECONDS, [40, 0, 0, 0, 0, 0]);
    assert.deepEqual(page.shows(), ['small', 0]);
    page.run(2 * STEP, [40, 0, 0, 0, 0, 0]);
    assert.deepEqual(page.shows(), ['small', 3]);
});

scenario('a stream handed on to somebody else says nothing in that second', () => {
    const page = room([['audio', IDA, 50], ['audio', 'p:1', 50]]);
    page.run(1, [0, 0]);
    page.handedOn(['h:paul', 'p:1']);
    const lost = page.run(1, [80, 0]);
    assert.deepEqual([lost.voice, lost.isTheirLine], [0, false]);
    assert.equal(page.run(1, [80, 0]).isTheirLine, true);
});

process.stdout.write(JSON.stringify(results));
