// Runs assets/online/people.js - who is who in an online event, read from our server - on a clock of its own: when it
// reads (the first listener, an unknown camera, the server's signal, the slow net), never more often than once per 3 s,
// what it keeps when a read fails and how it backs off, when it stops. Prints {scenario: "ok" | error} as JSON; tests/OnlinePeopleScriptTest.php
// asserts every one is "ok".

import assert from 'node:assert/strict';
import { MIN_BETWEEN_READS_MS, NET_MS, noAnswer, PeopleDirectory, readPeople, SPREAD_MS, UNKNOWN_TRIES, UNSEEN_DELAY_MS, UNSEEN_SPREAD_MS, VOICE_CLOSED_MS } from '../assets/online/people.js';
import { STALE_ANSWER_MS, STALE_WITHOUT_STREAM_MS } from '../assets/online/paced_reader.js';

const ANN = { id: 'AAAA-1', name: 'Ann', country: 'gb', avatar: null, video: 'p:aaaa' };
const BOB = { id: 'bbbb-2', name: 'Bob', country: null, avatar: null, video: null };

/** A directory on a clock the test turns */
function directory({ answer = { people: [ANN, BOB], hosts: [] }, random = () => 0, live = true } = {}) {
    const world = { live, now: 1_000_000, answer, reads: [], tasks: new Map(), next: 1, changes: 0 };
    world.people = new PeopleDirectory({
        load: async () => {
            world.reads.push(world.now);

            if (world.hold) {
                await world.hold;
            }

            if (world.answer instanceof Error) {
                throw world.answer;
            }

            return world.answer;
        },
        now: () => world.now,
        random,
        stream: () => ({ live: world.live, heardUntilMs: world.live ? world.now : world.heardUntilMs }),
        timers: {
            set: (task, ms) => {
                world.tasks.set(world.next, { task, at: world.now + ms });

                return world.next++;
            },
            clear: (timer) => world.tasks.delete(timer),
        },
    });
    world.settle = async () => {
        for (let i = 0; i < 5; i++) {
            await new Promise((resolve) => setImmediate(resolve));
        }
    };
    world.pass = async (ms) => {
        const until = world.now + ms;

        for (;;) {
            const due = [...world.tasks.entries()].filter(([, { at }]) => at <= until).sort(([, a], [, b]) => a.at - b.at)[0];

            if (!due) {
                break;
            }

            world.tasks.delete(due[0]);
            world.now = Math.max(world.now, due[1].at);
            due[1].task();
            await world.settle();
        }

        world.now = until;
    };
    world.listen = () => world.people.onChange(() => {
        world.changes += 1;
    });
    // ms from the first read
    world.readsAt = () => world.reads.map((at) => at - world.reads[0]);

    return world;
}

const scenarios = {
    async 'the stream drops long after the last read: it would have told until then, so the strip stays - and is trusted on only by new reads'() {
        const zoe = { ...ANN, strip: true };
        const world = directory({ answer: { people: [zoe, BOB], hosts: [] } });
        world.listen();
        await world.pass(NET_MS - 5_000);
        assert.equal(world.reads.length, 1);
        world.heardUntilMs = world.now;
        world.live = false;
        assert.equal(world.people.onStrip(zoe), true, 'not a minute old answer but a live stream a moment ago');

        world.answer = new Error('offline');
        await world.pass(STALE_WITHOUT_STREAM_MS);
        assert.equal(world.people.onStrip(zoe), false);
        assert.equal(world.people.onStrip({ ...zoe, stripStays: true }), true);
    },

    async 'who is shown while people puzzle: only whom the answer marks, and nobody once it is too old - the own team neither'() {
        const mate = { ...ANN, strip: true, stripStays: true, whilePuzzling: true };
        const shown = (world) => world.people.isShownWhilePuzzling(world.people.personById('aaaa-1'));
        const fresh = async (options = {}) => {
            const world = directory({ answer: { people: [mate, BOB], hosts: [] }, ...options });
            world.listen();
            await world.pass(0);
            assert.equal(shown(world), true);

            return world;
        };

        // A quiet page keeps them, somebody unmarked is never one of them
        let world = await fresh();
        await world.pass(NET_MS * 3);
        assert.deepEqual([shown(world), world.people.isShownWhilePuzzling(world.people.personById('bbbb-2')), world.people.isShownWhilePuzzling({ ...mate, whilePuzzling: 'true' })], [true, false, false]);

        // Something changed and no answer comes: gone, the listeners hear it, the strip keeps the team
        world.answer = new Error('offline');
        world.people.changed();
        const { changes } = world;
        await world.pass(STALE_ANSWER_MS + 1);
        assert.deepEqual([shown(world), world.people.onStrip(mate), world.changes > changes], [false, true, true]);
        world.answer = { people: [mate, BOB], hosts: [] };
        await world.pass(NET_MS);
        assert.equal(shown(world), true, 'back with the next answer');

        // Taken back: the next answer has no mark
        world.answer = { people: [{ ...mate, whilePuzzling: undefined }, BOB], hosts: [] };
        world.people.changed();
        await world.pass(MIN_BETWEEN_READS_MS);
        assert.equal(shown(world), false);

        // The page was away: nobody until it has read again
        world = await fresh();
        world.answer = new Error('offline');
        world.people.away(world.now - 60_000);
        assert.equal(shown(world), false);

        // No live stream: nothing would tell of somebody who took it back, so it is read again and again
        world = await fresh({ live: false });
        await world.pass(NET_MS / 2);
        assert.ok(world.reads.length > 2);
        assert.equal(shown(world), true);
        world.answer = new Error('offline');
        await world.pass(STALE_WITHOUT_STREAM_MS + 1000);
        assert.equal(shown(world), false);
    },

    async 'without a live stream nothing is read for a strip nobody may leave'() {
        for (const strip of [{}, { strip: true, stripStays: true }]) {
            const world = directory({ live: false, answer: { people: [{ ...ANN, ...strip }, BOB], hosts: [] } });
            world.listen();
            await world.pass(NET_MS - 1);
            assert.equal(world.reads.length, 1);
        }
    },

    async 'read once somebody listens: people by their video id, whatever the case or the device, and by their id'() {
        const world = directory();
        await world.pass(10_000);
        assert.equal(world.reads.length, 0);
        assert.equal(world.people.person('p:aaaa'), null);

        world.listen();
        await world.pass(0);
        assert.equal(world.reads.length, 1);
        assert.equal(world.changes, 1);
        assert.equal(world.people.person('p:AAAA').name, 'Ann');
        assert.equal(world.people.person('p:aaaa:screen').name, 'Ann');
        assert.equal(world.people.personById('aaaa-1').name, 'Ann');
        assert.equal(world.people.personById('bbbb-2').name, 'Bob', 'before their first key');
        assert.equal(world.people.person('p:bbbb'), null);
        assert.equal(world.people.host('h:1'), null);
    },

    async 'somebody without a video id is known by name alone - solved ahead or not there yet, the page cannot tell'() {
        const world = directory({ answer: { people: [{ ...ANN, strip: true }, { ...BOB, strip: true, video: null }], hosts: [] } });
        world.listen();
        await world.pass(0);
        const bob = world.people.personById('bbbb-2');
        assert.equal(bob.name, 'Bob');
        assert.equal(world.people.onStrip(bob), world.people.onStrip(world.people.personById('aaaa-1')));
        assert.equal(world.people.cameraConnectionOf('p:bbbb'), undefined);
        // Talking in the lounge: the id is there for the voice, and no connection of theirs is a camera
        world.answer = { people: [ANN, { ...BOB, strip: true, video: 'p:bbbb', cameraConnection: null }], hosts: [] };
        await world.pass(NET_MS);
        assert.equal(world.people.person('p:bbbb').name, 'Bob');
        assert.equal(world.people.cameraConnectionOf('p:bbbb'), null);
    },

    async 'somebody unknown is looked up, at most once per 3 s, and given up after a few reads - left to the slow net'() {
        const world = directory();
        world.listen();
        await world.pass(0);

        // Every render asks again
        for (let i = 0; i < 100; i++) {
            world.people.missed('p:zzzz');
            await world.pass(300);
        }

        assert.deepEqual(world.readsAt(), [0, ...Array.from({ length: UNKNOWN_TRIES }, (_, i) => (i + 1) * MIN_BETWEEN_READS_MS)]);
        assert.equal(world.changes, 1, 'the same answer is no news');

        // The net finds them
        world.answer = { people: [ANN, { ...BOB, video: 'p:zzzz' }], hosts: [] };
        await world.pass(NET_MS);
        assert.equal(world.reads.length, UNKNOWN_TRIES + 2);
        assert.equal(world.people.person('p:zzzz').name, 'Bob');
        assert.equal(world.changes, 2);
    },

    async 'a camera given up on whose voice then opens in the lounge is asked for again at once - not a minute later'() {
        // The hall: a camera this page does not show (not waited for) - its person is not named to this viewer
        const world = directory({ answer: { people: [ANN], hosts: [] } });
        world.listen();
        await world.pass(0);

        for (let i = 0; i < 100; i++) {
            world.people.missed('p:cccc', { soon: false });
            await world.pass(300);
        }

        assert.equal(world.reads.length, 1 + UNKNOWN_TRIES, 'given up on');

        // A host lets them speak: the server names them now, and the page would play their microphone
        world.answer = { people: [ANN, { id: 'cccc-3', name: 'Cleo', country: null, avatar: null, video: 'p:cccc' }], hosts: [] };
        const openedAt = world.now;

        for (let i = 0; i < 20 && world.people.person('p:cccc') === null; i++) {
            world.people.missed('p:cccc', { soon: true });
            await world.pass(250);
        }

        assert.equal(world.people.person('p:cccc')?.name, 'Cleo');
        assert.ok(world.now - openedAt <= MIN_BETWEEN_READS_MS, `named after ${world.now - openedAt} ms`);

        // Never a loop: somebody still unknown after their fresh tries is given up on again
        const reads = world.reads.length;

        for (let i = 0; i < 60; i++) {
            world.people.missed('p:dddd', { soon: i >= 20 });
            await world.pass(300);
        }

        assert.ok(world.reads.length <= reads + 2 * UNKNOWN_TRIES, `${world.reads.length - reads} reads`);
    },

    async 'a shown camera given up on whose voice then opens is asked for again at once too'() {
        // The strip shows cameras (soon), but "Participants see each other" is off: their name never comes - given up on
        const world = directory({ answer: { people: [ANN], hosts: [] } });
        world.listen();
        await world.pass(0);

        for (let i = 0; i < 40; i++) {
            world.people.missed('p:eeee', { soon: true });
            await world.pass(300);
        }

        assert.equal(world.reads.length, 1 + UNKNOWN_TRIES, 'given up on');

        // A host lets them speak: named from now on, and a voice
        world.answer = { people: [ANN, { id: 'eeee-5', name: 'Eve', country: null, avatar: null, video: 'p:eeee' }], hosts: [] };
        const openedAt = world.now;

        for (let i = 0; i < 20 && world.people.person('p:eeee') === null; i++) {
            world.people.missed('p:eeee', { soon: true, voice: true });
            await world.pass(250);
        }

        assert.equal(world.people.person('p:eeee')?.name, 'Eve');
        assert.ok(world.now - openedAt <= MIN_BETWEEN_READS_MS, `named after ${world.now - openedAt} ms`);
    },

    async 'a voice that closed before anybody was named and opens again gets fresh tries again'() {
        const world = directory({ answer: { people: [ANN], hosts: [] } });
        world.listen();
        await world.pass(0);

        for (const part of ['first', 'second']) {
            const reads = world.reads.length;

            for (let i = 0; i < 40; i++) {
                world.people.missed('p:ffff', { soon: true, voice: true });
                await world.pass(300);
            }

            assert.equal(world.reads.length - reads, UNKNOWN_TRIES, `the ${part} time`);

            // Closed: said once or twice, when the room's list changes - and open again later than VOICE_CLOSED_MS
            world.people.missed('p:ffff', { soon: false });
            await world.pass(VOICE_CLOSED_MS);
        }
    },

    async 'one person on two devices, only one of them talking: no fresh tries with every look at the room'() {
        const talking = ['p:ffff', { soon: true, voice: true }];
        const silent = ['p:ffff:screen', { soon: true }];

        // Looked at all the time, or only now and then
        for (const everyMs of [250, 20_000]) {
            for (const devices of [[talking, silent], [silent, talking]]) {
                const world = directory({ answer: { people: [ANN], hosts: [] } });
                world.listen();
                await world.pass(0);
                const reads = world.reads.length;
                const startedAt = world.now;

                while (world.now - startedAt < 160_000) {
                    devices.forEach((device) => world.people.missed(...device));
                    await world.pass(everyMs);
                }

                // ... and the read every NET_MS
                assert.ok(world.reads.length - reads <= UNKNOWN_TRIES + 2, `${world.reads.length - reads} reads, every ${everyMs} ms`);
            }
        }
    },

    async 'several voices nobody is named for, on and off all the time: the tries of one voice each, not more'() {
        const world = directory({ answer: { people: [ANN], hosts: [] } });
        world.listen();
        await world.pass(0);
        const reads = world.reads.length;

        for (let i = 0; i < 180; i++) {
            ['p:f1', 'p:f2', 'p:f3'].forEach((identity, person) => world.people.missed(identity, { soon: true, voice: Math.floor(i / 12 + person) % 2 === 0 }));
            await world.pass(250);
        }

        assert.ok(world.reads.length - reads <= 3 * UNKNOWN_TRIES, `${world.reads.length - reads} reads in 45 s`);
    },

    async aSwitchTurnedOnBringsTheNamesWithinSeconds() {
        // "Participants see each other" off: four cameras the page may not know, given up on after UNKNOWN_TRIES reads
        const world = directory({ answer: { people: [ANN], hosts: [] } });
        world.listen();
        await world.pass(0);
        const others = ['p:c1', 'p:c2', 'p:c3', 'p:c4'];

        for (let i = 0; i < 40; i++) {
            others.forEach((identity) => world.people.missed(identity));
            await world.pass(300);
        }

        assert.equal(world.reads.length, 1 + UNKNOWN_TRIES);

        // The organiser turns it on: the server's signal, and the cameras render again
        // - the first read after it still gets the old answer (a server a moment behind), so the page keeps asking
        const after = { people: [ANN, ...others.map((video, i) => ({ id: `c-${i}`, name: `C${i}`, country: null, avatar: null, video }))], hosts: [] };
        const signalledAt = world.now;
        const readsBefore = world.reads.length;
        world.people.changed();

        for (let i = 0; i < 40 && world.people.person('p:c4') === null; i++) {
            if (world.reads.length > readsBefore) {
                world.answer = after;
            }

            others.forEach((identity) => world.people.missed(identity));
            await world.pass(250);
        }

        assert.equal(world.people.person('p:c4')?.name, 'C3');
        assert.ok(world.now - signalledAt <= 2 * MIN_BETWEEN_READS_MS + SPREAD_MS, `names after ${world.now - signalledAt} ms`);
        const reads = world.reads.length;

        // Somebody it still does not know (blocked) is given up on again after UNKNOWN_TRIES reads
        for (let i = 0; i < 100; i++) {
            world.people.missed('p:blocked');
            await world.pass(300);
        }

        assert.equal(world.reads.length, reads + UNKNOWN_TRIES);
    },

    async 'a newcomer is known with the next read; the next one gets tries of their own'() {
        const world = directory();
        world.listen();
        await world.pass(20_000);
        world.answer = { people: [ANN, { ...BOB, video: 'p:bbbb' }], hosts: [{ video: 'h:1', name: 'Paul' }] };
        world.people.missed('p:bbbb');
        await world.pass(0);
        assert.equal(world.people.person('p:bbbb').name, 'Bob');
        assert.equal(world.people.host('h:1').name, 'Paul');
        await world.pass(10_000);
        assert.equal(world.reads.length, 2);

        world.people.missed('p:cccc');
        await world.pass(0);
        assert.equal(world.reads.length, 3);
    },

    async 'somebody who appears during a read and is in its answer needs no second one'() {
        const world = directory();
        let release;
        world.hold = new Promise((resolve) => {
            release = resolve;
        });
        world.listen();
        await world.pass(0);
        world.people.missed('p:aaaa');
        world.hold = null;
        release();
        await world.settle();
        await world.pass(NET_MS - 1);
        assert.equal(world.reads.length, 1);
    },

    async 'a signal: read again within two seconds, spread; a burst of signals is one read per 3 s'() {
        const world = directory({ random: () => 0.5 });
        world.listen();
        await world.pass(10_000);
        world.answer = { people: [ANN], hosts: [] };
        world.people.changed();
        world.people.changed();
        await world.pass(SPREAD_MS / 2 - 1);
        assert.equal(world.reads.length, 1);
        await world.pass(1);
        assert.equal(world.reads.length, 2);
        assert.equal(world.people.personById(BOB.id), null);

        for (let i = 0; i < 60; i++) {
            world.people.changed();
            await world.pass(100);
        }

        assert.equal(world.reads.length, 4, '6 s of signals');
    },

    async 'a signal during a read: that answer may be older than the change - read once more'() {
        const world = directory();
        let release;
        world.hold = new Promise((resolve) => {
            release = resolve;
        });
        world.listen();
        await world.pass(0);
        world.people.changed();
        await world.pass(5000);
        assert.equal(world.reads.length, 1, 'never two at once');
        world.hold = null;
        release();
        await world.settle();
        await world.pass(0);
        assert.equal(world.reads.length, 2);
        await world.pass(NET_MS - 1);
        assert.equal(world.reads.length, 2);
    },

    async 'a failed read, a refusal or an odd answer keeps what was known and is tried again'() {
        const world = directory();
        world.listen();
        await world.pass(0);

        for (const odd of [new Error('offline'), null, 'text', { people: 'x' }]) {
            world.answer = odd;
            world.people.changed();
            const before = world.reads.length;
            await world.pass(NET_MS);
            assert.ok(world.reads.length > before);
            assert.equal(world.people.person('p:aaaa').name, 'Ann');
        }

        world.answer = { people: [{ id: 5, name: 'Odd', video: 'p:odd' }, { id: 'x' }, null, ANN], hosts: [null, { name: 'x' }] };
        await world.pass(NET_MS);
        assert.equal(world.people.person('p:odd'), null);
        assert.equal(world.people.person('p:aaaa').name, 'Ann');
        // The first answer, the reads starting to fail, the answer after them
        assert.equal(world.changes, 3);
    },

    async 'failed reads: 3, 6, 12, 24 s, then every 30 s, whoever asks meanwhile - an answer ends it'() {
        const world = directory({ answer: null, random: () => 0.5 });
        world.listen();

        for (let i = 0; i < 400; i++) {
            world.people.changed();
            world.people.missed('p:zzzz');
            await world.pass(1000);
        }

        const waits = (list) => list.slice(1).map((at, i) => at - list[i]);
        assert.deepEqual(waits(world.readsAt()).slice(0, 8), [3000, 6000, 12_000, 24_000, 30_000, 30_000, 30_000, 30_000]);

        // An answer, then the next failure starts at 3 s again
        world.answer = { people: [ANN], hosts: [] };
        await world.pass(NET_MS);
        world.answer = new Error('offline');
        world.reads.length = 0;
        world.people.changed();
        await world.pass(NET_MS);
        assert.deepEqual(waits(world.reads), [3000, 6000, 12_000, 24_000]);
    },

    async 'failed reads are spread: pages refused together do not come back together'() {
        const firstRetry = async (random) => {
            const world = directory({ answer: null, random: () => random });
            world.listen();
            await world.pass(10_000);

            return world.readsAt()[1];
        };
        // ±20 %: 2.4 s is not before the 3 s between two reads; the second retry tells it better
        assert.equal(await firstRetry(0), 3000);
        assert.equal(await firstRetry(1), 3600);

        const secondRetry = async (random) => {
            const world = directory({ answer: null, random: () => random });
            world.listen();
            await world.pass(20_000);

            return world.readsAt()[2] - world.readsAt()[1];
        };
        assert.deepEqual([await secondRetry(0), await secondRetry(0.5), await secondRetry(1)], [4800, 6000, 7200]);
    },

    async 'state: loading until the first answer, failing while reads fail (500, 429, a timeout) with the names kept, told to the page'() {
        const world = directory({ answer: noAnswer(null) });
        const states = [];
        world.people.onChange(() => states.push(world.people.state()));
        assert.equal(world.people.state(), 'loading');
        await world.pass(0);
        assert.equal(world.people.state(), 'loading', 'a 500 before any answer: still loading, nothing to tell');

        world.answer = { people: [ANN], hosts: [], self: 'AAAA-1' };
        await world.pass(10_000);
        assert.equal(world.people.state(), 'ready');
        assert.equal(world.people.self, 'aaaa-1');

        for (const failure of [noAnswer(null), noAnswer(5000), new Error('The operation was aborted due to timeout')]) {
            world.answer = failure;
            world.people.changed();
            await world.pass(40_000);
            assert.equal(world.people.state(), 'failing');
            assert.equal(world.people.person('p:aaaa').name, 'Ann', 'the last names stay');
            world.answer = { people: [ANN], hosts: [], self: 'AAAA-1' };
            await world.pass(40_000);
            assert.equal(world.people.state(), 'ready');
        }

        assert.deepEqual(states, ['ready', 'failing', 'ready', 'failing', 'ready', 'failing', 'ready']);
    },

    async 'a second listener of a directory that reads already asks nothing more'() {
        const world = directory();
        world.listen();
        await world.pass(0);
        const off = world.listen();
        await world.pass(10_000);
        assert.equal(world.reads.length, 1);
        off();
    },

    async 'Retry-After is waited for, whoever asks meanwhile - and only a sensible one'() {
        const world = directory({ answer: noAnswer(45_000) });
        world.listen();
        await world.pass(0);
        world.people.changed();
        world.people.missed('p:zzzz');
        await world.pass(44_999);
        assert.equal(world.reads.length, 1);
        await world.pass(1);
        assert.equal(world.reads.length, 2);

        world.answer = noAnswer(86_400_000);
        await world.pass(45_000);
        world.answer = { people: [ANN], hosts: [] };
        await world.pass(10 * 60_000);
        assert.equal(world.people.person('p:aaaa').name, 'Ann');
    },

    async 'people this page would not show yet: one read within 10-15 s for everybody who came, at once when it would show one'() {
        const world = directory({ random: () => 1 });
        world.listen();
        await world.pass(NET_MS / 2);
        const from = world.now;

        // 10 people in 10 s
        for (let i = 0; i < 10; i++) {
            world.people.missed(`p:aaa${i}`, { soon: false });
            await world.pass(1000);
        }

        assert.equal(world.reads.length, 1);
        world.answer = { people: Array.from({ length: 10 }, (_, i) => ({ ...ANN, id: `x${i}`, video: `p:aaa${i}` })), hosts: [] };
        await world.pass(UNSEEN_DELAY_MS + UNSEEN_SPREAD_MS - 10_000);
        assert.deepEqual(world.reads.slice(1), [from + UNSEEN_DELAY_MS + UNSEEN_SPREAD_MS]);

        // Nobody of ours: its next tries are as slow
        world.people.missed('p:zzzz', { soon: false });
        await world.pass(NET_MS * 2);
        const slow = world.reads.slice(2, 5).map((at, i) => at - world.reads[i + 1]);
        assert.deepEqual(slow, [15_000, 15_000, 15_000]);

        // Their camera can be shown now
        const reads = world.reads.length;
        world.people.missed('p:yyyy', { soon: false });
        world.people.missed('p:yyyy', { soon: true });
        await world.pass(MIN_BETWEEN_READS_MS);
        assert.equal(world.reads.length, reads + 1);
    },

    async 'nobody listens any more: no reads; back within 3 s: not at once'() {
        const world = directory();
        const off = world.listen();
        await world.pass(0);
        off();
        world.people.missed('p:zzzz');
        world.people.changed();
        await world.pass(1000);
        assert.equal(world.tasks.size, 0);
        world.listen();
        assert.equal(world.people.person('p:aaaa').name, 'Ann', 'kept for the room joined again');
        await world.pass(1999);
        assert.equal(world.reads.length, 1);
        await world.pass(1);
        assert.equal(world.reads.length, 2);
    },

    async 'readPeople: JSON of a 2xx, nothing for a redirect to the sign-in page'() {
        const asked = [];
        const request = (response) => async (url, init) => {
            asked.push([url, init.credentials, init.redirect, init.cache]);

            return response;
        };
        assert.deepEqual(await readPeople('/people', { fetch: request({ ok: true, json: async () => ({ people: [] }) }) }), { people: [] });
        assert.deepEqual(await readPeople('/people', { fetch: request({ ok: false, type: 'opaqueredirect', status: 0 }) }), noAnswer());
        assert.deepEqual(await readPeople('/people', { fetch: request({ ok: false, status: 429, headers: new Headers({ 'Retry-After': '7' }) }) }), noAnswer(7000));
        assert.deepEqual(asked[0], ['/people', 'same-origin', 'manual', 'no-store']);
    },
};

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
