// What a host's page plays of the lounge and of the other hosts (docs/features/online-competitions/venue-parts.md §4
// "Hosts hear the lounge"): assets/online/lounge_sound.js, the one module behind the stage page and the moderation page.
// Prints {scenario: "ok" | error} as JSON - tests/OnlineLoungeSoundScriptTest.php. Pure: fake elements, a fake session,
// fake Web Locks, timers moved by hand, no waits.

import assert from 'node:assert/strict';
import { levelHeard, LoungeSound, loungeLine, soundWanted, SoundTurn, storedChoice, storeChoice, ELSEWHERE_AFTER_MS, LEVEL_EVERY_MS, LIST_COUNTS_FOR_MS, SPEAKING_FOR_MS } from '../assets/online/lounge_sound.js';

const VERA = 'p:aaaa';
const OTTO = 'p:bbbb';
const SOLVER = 'p:cccc';
const BEN = 'h:1a1b2c';
const BEN_CALLS = 'h:1a1b2ccall';
const DAY = 'hall:cup:2026-10-14';

async function flush() {
    for (let i = 0; i < 20; i++) {
        await Promise.resolve();
    }
}

function fakeTimers() {
    let now = 0;
    let next = 1;
    const tasks = new Map();

    return {
        now: () => now,
        set(task, ms) {
            tasks.set(next, { at: now + ms, task });

            return next++;
        },
        clear: (id) => tasks.delete(id),
        advance(ms) {
            const until = now + ms;

            for (;;) {
                const due = [...tasks.entries()].filter(([, one]) => one.at <= until).sort((a, b) => a[1].at - b[1].at)[0];

                if (due === undefined) {
                    break;
                }

                tasks.delete(due[0]);
                now = due[1].at;
                due[1].task();
            }

            now = until;
        },
        size: () => tasks.size,
    };
}

/** Web Locks as a browser has them, shared by its windows: exclusive, in line, `steal`, `signal` */
function fakeLocks() {
    const held = new Map();
    const line = [];

    const grant = (name) => {
        if (held.has(name)) {
            return;
        }

        const at = line.findIndex((one) => one.name === name);

        if (at === -1) {
            return;
        }

        const [one] = line.splice(at, 1);
        held.set(name, one);
        Promise.resolve(one.callback({ name })).then((value) => {
            if (held.get(name) === one) {
                held.delete(name);
                one.resolve(value);
                grant(name);
            }
        });
    };

    return {
        request(name, options, callback) {
            return new Promise((resolve, reject) => {
                const one = { name, callback, resolve, reject };
                options.signal?.addEventListener('abort', () => {
                    const at = line.indexOf(one);

                    if (at !== -1) {
                        line.splice(at, 1);
                        reject(Object.assign(new Error('aborted'), { name: 'AbortError' }));
                    }
                });

                if (options.steal === true) {
                    const before = held.get(name);
                    held.delete(name);
                    before?.reject(Object.assign(new Error('stolen'), { name: 'AbortError' }));
                    line.unshift(one);
                } else {
                    line.push(one);
                }

                Promise.resolve().then(() => grant(name));
            });
        },
        holders: () => held.size,
    };
}

// A microphone as the session hands it out
function microphone(isMuted = false) {
    return {
        isMuted,
        isDesired: false,
        everAsked: false,
        track: { volume: 1, setVolume(volume) { this.volume = volume; } },
        setSubscribed(on) {
            this.isDesired = on;
            this.everAsked ||= on;
        },
    };
}

const person = (identity, mic, name = 'Vera') => ({ identity, id: identity.slice(2), name, kind: identity.startsWith('h:') ? 'moderator' : 'participant', microphone: mic, camera: null, screen: null });

/** A session of the hall: everybody in it, whatever the server says - the module must not rely on the session's own filter */
function fakeSession(list, { canPlaybackAudio = true } = {}) {
    const listeners = new Map();
    const calls = [];
    const session = {
        calls,
        list,
        attached: [],
        room: {
            canPlaybackAudio,
            started: 0,
            on: (event, listener) => listeners.set(event, listener),
            off: (event) => listeners.delete(event),
            async startAudio() {
                this.started += 1;
                this.canPlaybackAudio = true;
                listeners.get('audioPlaybackChanged')?.(true);
            },
        },
        blockAudio() {
            session.room.canPlaybackAudio = false;
            listeners.get('audioPlaybackChanged')?.(false);
        },
        listeners,
        setVoices: (voices) => calls.push(['setVoices', [...voices]]),
        attach(publication, element) {
            const one = { publication, element };
            session.attached.push(one);
            element.srcObject = publication;

            return () => {
                session.attached = session.attached.filter((other) => other !== one);
            };
        },
    };

    return session;
}

function fakeBox() {
    const box = {
        children: [],
        ownerDocument: {
            createElement: (tag) => {
                const element = {
                    tagName: tag.toUpperCase(),
                    autoplay: false,
                    srcObject: null,
                    remove: () => {
                        box.children = box.children.filter((child) => child !== element);
                    },
                };

                return element;
            },
        },
        append: (...nodes) => box.children.push(...nodes),
    };

    return box;
}

function page({ list = [], locks = fakeLocks(), playsHosts = false, session = fakeSession(list), timers = fakeTimers(), createAnalysers = null } = {}) {
    const box = fakeBox();
    let changes = 0;
    let asked = 0;
    const sound = new LoungeSound({ box, locks, day: DAY, playsHosts, timers, createAnalysers, onChange: () => { changes += 1; }, ask: () => { asked += 1; } });
    sound.setSession(session);
    sound.setList(list);

    return { sound, session, box, locks, timers, changes: () => changes, asked: () => asked };
}

/** Whom a page plays right now: the microphones attached to an element that stands in the page */
const played = ({ session, box }) => session.attached
    .filter(({ element, publication }) => box.children.includes(element) && publication.isDesired && !publication.isMuted && publication.track.volume > 0)
    .map(({ publication }) => publication);

async function listening(options, lounge) {
    const one = page(options);
    one.sound.setLounge(lounge);
    one.sound.setOn(true, { tap: true });
    await flush();

    return one;
}

const open = (...heard) => ({ open: true, heard: ['h:*', ...heard] });
// What every session is told before the server's answer: hosts only
const NOBODY = ['setVoices', ['h:*']];

const scenarios = {
    async 'a browser without locks (Safari before 15.4): the hosts\' page opens and plays the other hosts at once'() {
        const { sound } = page({ locks: null, playsHosts: true });
        assert.equal(sound.hostsTurn.mine, true);
        sound.close();
    },

    'a guest on the stage is heard on the Stage page with "Listen to the Lounge" off - the Lounge\'s voices are not': async () => {
        const [vera, nora] = [microphone(), microphone()];
        const NORA = 'p:0b2c3d4e5f607182';
        const one = page({ playsHosts: true, list: [person(VERA, vera), person(NORA, nora, 'Nora')] });
        await flush();
        one.sound.setLounge(open(NORA));
        one.sound.setStageVoices([VERA]);
        await flush();
        assert.deepEqual(played(one), [vera], 'the guest, never the Lounge with the switch off');
        assert.ok(one.session.calls.some(([, voices]) => voices.includes(VERA)), 'the session is told the guest\'s voice');
        assert.equal(one.sound.status().playing, 0, 'the line counts the Lounge only');

        one.sound.setOn(true, { tap: true });
        await flush();
        assert.deepEqual(new Set(played(one)), new Set([vera, nora]), 'the switch on: the Lounge too');
        one.sound.setStageVoices([]);
        one.sound.setLounge(open(NORA));
        await flush();
        assert.deepEqual(played(one), [nora], 'off the stage: the guest goes with it');
    },

    'a lounge voice the server lists is played once, through one element': async () => {
        const vera = microphone();
        const one = await listening({ list: [person(VERA, vera)] }, open(VERA));
        one.sound.setList(one.session.list);
        one.sound.setLounge(open(VERA));
        assert.deepEqual(played(one), [vera]);
        assert.equal(one.box.children.length, 1);
        assert.equal(one.session.attached.length, 1);
        assert.deepEqual(one.session.calls, [NOBODY, ['setVoices', ['h:*', VERA]]], 'the same list is not said twice');
    },

    'a microphone the server does not list is never asked for: a solver, the microphone test, somebody taken out': async () => {
        const [vera, solver] = [microphone(), microphone()];
        const one = await listening({ list: [person(VERA, vera), person(SOLVER, solver)] }, open(VERA));
        assert.deepEqual(played(one), [vera]);
        assert.equal(solver.everAsked, false);
        assert.equal(one.sound.status().playing, 1);
    },

    'muted by a host (off the list): silent at once, not received any more, the element gone': async () => {
        const [vera, otto] = [microphone(), microphone()];
        const one = await listening({ list: [person(VERA, vera), person(OTTO, otto, 'Otto')] }, open(VERA, OTTO));
        assert.equal(played(one).length, 2);
        one.sound.setLounge(open(OTTO));
        assert.deepEqual(played(one), [otto]);
        assert.equal(vera.isDesired, false);
        assert.equal(one.box.children.length, 1);
        // The session hears it first: RealtimeKit keeps sending a while, the session silences at once
        assert.deepEqual(one.session.calls.at(-1), ['setVoices', ['h:*', OTTO]]);
        // Let speak again
        one.sound.setLounge(open(VERA, OTTO));
        assert.equal(played(one).length, 2);
    },

    'the lounge closed, no answer yet, the switch off: nothing': async () => {
        const vera = microphone();
        const closed = await listening({ list: [person(VERA, vera)] }, { open: false, heard: ['h:*', VERA] });
        assert.equal(vera.everAsked, false);
        assert.deepEqual(closed.session.calls, [NOBODY], 'hosts stay allowed');

        const unanswered = page({ list: [person(VERA, vera)] });
        unanswered.sound.setOn(true, { tap: true });
        await flush();
        assert.equal(vera.everAsked, false);
        assert.deepEqual(unanswered.session.calls, [NOBODY]);

        const off = page({ list: [person(VERA, vera)] });
        off.sound.setLounge(open(VERA));
        await flush();
        assert.equal(vera.everAsked, false);
        off.sound.setOn(true, { tap: true });
        await flush();
        assert.deepEqual(played(off), [vera]);
        off.sound.setOn(false);
        assert.deepEqual(played(off), []);
        assert.equal(vera.isDesired, false);
    },

    'reads that fail: what was playing stays for 15 s from the last good answer, then nobody - and the line says it': async () => {
        const vera = microphone();
        const one = await listening({ playsHosts: true, list: [person(VERA, vera), person(BEN, microphone(), 'Ben')] }, open(VERA));
        one.sound.setLounge(null);
        one.sound.setLounge(undefined);
        one.sound.setLounge({ open: true });
        one.timers.advance(LIST_COUNTS_FOR_MS - 1);
        assert.equal(played(one).length, 2);
        assert.equal(loungeLine(one.sound.status()), 'lounge_hearing');
        one.timers.advance(1);
        assert.equal(vera.isDesired, false);
        assert.equal(played(one).length, 1, 'the other host is no matter of the list');
        assert.deepEqual(one.session.calls.at(-1), NOBODY);
        assert.equal(loungeLine(one.sound.status()), 'lounge_stale');
        one.sound.setLounge(open(VERA));
        assert.equal(played(one).length, 2);
        assert.equal(loungeLine(one.sound.status()), 'lounge_hearing');
        // Good answers keep it going
        one.timers.advance(LIST_COUNTS_FOR_MS - 1);
        one.sound.setLounge(open(VERA));
        one.timers.advance(LIST_COUNTS_FOR_MS - 1);
        assert.equal(played(one).length, 2);
    },

    'the age of an answer counts from when the server built it, not from when it came': async () => {
        const vera = microphone();
        const one = await listening({ list: [person(VERA, vera)] }, null);
        const slow = one.sound.reading();
        one.timers.advance(10_000);
        one.sound.setLounge({ ...open(VERA), ageMs: 1000 }, slow);
        assert.deepEqual(played(one), [vera]);
        one.timers.advance(4000);
        assert.deepEqual(played(one), []);

        // An answer asked for before the one in hand says nothing new
        const older = one.sound.reading();
        one.timers.advance(10);
        one.sound.setLounge(open());
        one.sound.setLounge(open(VERA), older);
        assert.deepEqual(played(one), []);
        assert.equal(loungeLine(one.sound.status()), 'lounge_quiet');

        // Asked too long ago: not even for a moment
        const hung = one.sound.reading();
        one.timers.advance(LIST_COUNTS_FOR_MS);
        one.sound.setLounge(open(VERA), hung);
        assert.deepEqual(played(one), []);
        assert.equal(loungeLine(one.sound.status()), 'lounge_stale');
    },

    'joined again: nobody before an answer asked for after it, which is asked for at once': async () => {
        const [before, after, ben] = [microphone(), microphone(), microphone()];
        const one = await listening({ playsHosts: true, list: [person(VERA, before)] }, open(VERA));
        const onItsWay = one.sound.reading();
        one.sound.setSession(null);
        const asked = one.asked();
        const session = fakeSession([]);
        one.sound.setSession(session);
        one.sound.setList([person(VERA, after), person(BEN, ben, 'Ben')]);
        assert.equal(one.asked(), asked + 1);
        assert.equal(after.everAsked, false, 'the list from before the drop is forgotten');
        assert.equal(ben.isDesired, true);
        assert.deepEqual(session.calls, [NOBODY]);
        assert.equal(loungeLine(one.sound.status()), 'connecting');
        one.sound.setLounge(open(VERA), onItsWay);
        assert.equal(after.everAsked, false, 'asked for before the hall was joined');
        one.sound.setLounge(open());
        assert.equal(after.everAsked, false, 'muted meanwhile');
        one.sound.setLounge(open(VERA));
        assert.deepEqual(played({ session, box: one.box }), [ben, after]);

        // No answer at all after a join: said, not "connecting" for good
        one.sound.setSession(fakeSession([]));
        one.timers.advance(LIST_COUNTS_FOR_MS);
        assert.equal(loungeLine(one.sound.status()), 'lounge_stale');
    },

    'the connection came back without a new join: the list is asked for anew, too': async () => {
        const vera = microphone();
        const one = await listening({ list: [person(VERA, vera)] }, open(VERA));
        one.sound.setLink('connected');
        one.sound.setLounge(open(VERA));
        assert.deepEqual(played(one), [vera]);
        one.sound.setLink('reconnecting');
        assert.equal(vera.isDesired, false);
        assert.equal(loungeLine(one.sound.status()), 'reconnecting');
        const asked = one.asked();
        one.sound.setLounge(open(VERA));
        one.sound.setLink('connected');
        assert.equal(one.asked(), asked + 1, 'an answer from before it was back does not count either');
        assert.equal(vera.isDesired, false);
        one.sound.setLounge(open(VERA));
        assert.deepEqual(played(one), [vera]);
    },

    'switched off and on again: nobody before a new answer': async () => {
        const vera = microphone();
        const one = await listening({ list: [person(VERA, vera)] }, open(VERA));
        const onItsWay = one.sound.reading();
        one.sound.setOn(false);
        one.sound.setLounge(open(VERA), onItsWay);
        const asked = one.asked();
        one.sound.setOn(true, { tap: true });
        await flush();
        assert.equal(one.asked(), asked + 1);
        assert.equal(vera.isDesired, false);
        assert.equal(one.session.attached.length, 0);
        one.sound.setLounge(open());
        assert.equal(vera.isDesired, false, 'muted while it was off');
        assert.equal(one.timers.size(), 1, 'the list\'s age');
        one.sound.setOn(false);
        assert.equal(one.timers.size(), 0);
    },

    'no hall to be had: the turn goes to another window, both say why': async () => {
        for (const broken of ['unavailable', 'forbidden', 'sign_in', 'unreachable']) {
            const locks = fakeLocks();
            const first = await listening({ locks, playsHosts: true, list: [person(VERA, microphone())] }, open(VERA));
            const other = page({ locks, playsHosts: true, list: [person(VERA, microphone()), person(BEN, microphone(), 'Ben')] });
            other.sound.setOn(true);
            await flush();
            other.sound.setLounge(open(VERA));
            assert.deepEqual([played(first).length, played(other).length], [1, 0]);
            first.sound.setSession(null);
            first.sound.setLink(broken);
            await flush();
            assert.deepEqual([first.sound.playsHere(), other.sound.playsHere()], [false, true], broken);
            assert.equal(played(other).length, 2, 'the hosts, too');
            assert.equal(loungeLine(first.sound.status()), broken);
            first.timers.advance(ELSEWHERE_AFTER_MS);
            assert.equal(loungeLine(first.sound.status()), broken);
            assert.equal(first.sound.needsHall(), true, 'the page keeps the link that says so (and, unreachable, tries again)');

            // Nothing to play with: a tap here takes the sound from nobody
            first.sound.setOn(false);
            first.sound.setOn(true, { tap: true });
            first.sound.takeOver();
            await flush();
            assert.equal(other.sound.playsHere(), true);
            assert.equal(loungeLine(first.sound.status()), broken);

            // Back in the hall: in line, never from the window that plays
            first.sound.setLink('connected');
            first.sound.setSession(fakeSession([]));
            await flush();
            assert.equal(first.sound.needsHall(), true);
            assert.equal(other.sound.playsHere(), true);
            first.timers.advance(ELSEWHERE_AFTER_MS);
            assert.equal(loungeLine(first.sound.status()), 'lounge_elsewhere');
            assert.equal(first.sound.needsHall(), false);
            other.sound.close();
            await flush();
            assert.equal(first.sound.playsHere(), true);
        }
    },

    'leaving the lounge or the hall: the voice goes with the microphone': async () => {
        const vera = microphone();
        const one = await listening({ list: [person(VERA, vera)] }, open(VERA));
        one.sound.setList([person(VERA, null)]);
        assert.equal(one.box.children.length, 0);
        assert.equal(vera.isDesired, false);
        one.sound.setList([]);
        assert.equal(one.sound.status().playing, 0);
    },

    'a new microphone of the same person and a new session: still one element a voice': async () => {
        const [first, second, third] = [microphone(), microphone(), microphone()];
        const one = await listening({ list: [person(VERA, first)] }, open(VERA));
        one.sound.setList([person(VERA, second)]);
        assert.deepEqual(played(one), [second]);
        assert.equal(one.box.children.length, 1);

        one.sound.setSession(null);
        assert.equal(loungeLine(one.sound.status()), 'connecting');
        assert.equal(one.box.children.length, 0);
        const session = fakeSession([]);
        one.sound.setSession(session);
        one.sound.setList([person(VERA, third)]);
        one.sound.setLounge(open(VERA));
        assert.deepEqual(played({ session, box: one.box }), [third]);
        assert.deepEqual(session.calls, [NOBODY, ['setVoices', ['h:*', VERA]]], 'the new session is told again');
    },

    'a session that tells of every change at once (in the middle of ours): still one element a voice': async () => {
        const one = page();
        const list = [person(VERA, microphone()), person(OTTO, microphone(), 'Otto')];
        const tell = () => one.sound.setList([...list]);
        const telling = (mic) => {
            const setSubscribed = mic.setSubscribed.bind(mic);
            mic.setSubscribed = (on) => {
                setSubscribed(on);
                tell();
            };

            return mic;
        };
        list.forEach((entry) => telling(entry.microphone));
        one.session.setVoices = tell;
        one.sound.setLounge(open(VERA, OTTO));
        one.sound.setOn(true, { tap: true });
        await flush();
        assert.equal(one.box.children.length, 2);
        list[0] = person(VERA, telling(microphone()));
        tell();
        assert.deepEqual(new Set(played(one)), new Set(list.map(({ microphone: mic }) => mic)));
        assert.deepEqual([one.box.children.length, one.session.attached.length], [2, 2]);
    },

    'two windows of one browser: the lounge plays in one, the one tapped last': async () => {
        const locks = fakeLocks();
        const [inStage, inModeration] = [microphone(), microphone()];
        const stage = await listening({ locks, list: [person(VERA, inStage)] }, open(VERA));
        const moderation = await listening({ locks, list: [person(VERA, inModeration)] }, open(VERA));
        assert.deepEqual([played(stage).length, played(moderation).length], [0, 1]);
        assert.equal(inStage.isDesired, false);
        assert.deepEqual([stage.sound.status().on, stage.sound.status().elsewhere], [true, true]);

        // That window turned off (or closed): the first one takes over by itself
        moderation.sound.close();
        await flush();
        assert.deepEqual([played(stage).length, played(moderation).length], [1, 0]);
        assert.equal(stage.sound.status().elsewhere, false);
    },

    'a page that turns itself on (remembered) never takes the sound from another window': async () => {
        const locks = fakeLocks();
        const stage = await listening({ locks, list: [person(VERA, microphone())] }, open(VERA));
        const second = page({ locks, list: [person(VERA, microphone())] });
        second.sound.setLounge(open(VERA));
        second.sound.setOn(true);
        await flush();
        assert.deepEqual([played(stage).length, played(second).length], [1, 0]);
        // Said only when it lasts: a lock is granted a moment after it is asked for
        assert.equal(second.sound.status().elsewhere, false);
        second.timers.advance(ELSEWHERE_AFTER_MS);
        assert.equal(second.sound.status().elsewhere, true);
        assert.deepEqual([stage.sound.playsHere(), second.sound.playsHere()], [true, false]);
        second.sound.setOn(false);
        stage.sound.setOn(false);
        await flush();
        assert.equal(locks.holders(), 0);
    },

    'a browser without Web Locks, or one that refuses them, plays': async () => {
        for (const locks of [null, { request: async () => { throw Object.assign(new Error('no'), { name: 'SecurityError' }); } }, { request() { throw new Error('no'); } }]) {
            const vera = microphone();
            assert.deepEqual(played(await listening({ locks, list: [person(VERA, vera)] }, open(VERA))), [vera]);
        }
    },

    'the stage page: another host once - their stage microphone silent while they call from the control room': async () => {
        const [onStage, call] = [microphone(), microphone(true)];
        const one = page({ playsHosts: true, list: [person(BEN, onStage, 'Ben'), person(BEN_CALLS, call, 'Ben')] });
        await flush();
        // Without the lounge switch and before the server's first answer
        assert.deepEqual(played(one), [onStage]);
        call.isMuted = false;
        one.sound.setList([person(BEN, onStage, 'Ben'), person(BEN_CALLS, call, 'Ben')]);
        assert.deepEqual(played(one), [call]);
        call.isMuted = true;
        one.sound.setList([person(BEN, onStage, 'Ben'), person(BEN_CALLS, call, 'Ben')]);
        assert.deepEqual(played(one), [onStage]);
        assert.equal(one.sound.status().playing, 0, 'hosts are no lounge voices');
    },

    'two stage pages of one host: the other hosts play in one of them, too': async () => {
        const locks = fakeLocks();
        const first = page({ locks, playsHosts: true, list: [person(BEN, microphone(), 'Ben')] });
        await flush();
        const second = page({ locks, playsHosts: true, list: [person(BEN, microphone(), 'Ben')] });
        await flush();
        assert.deepEqual([played(first).length, played(second).length], [1, 0]);
        second.sound.takeOver();
        await flush();
        assert.deepEqual([played(first).length, played(second).length], [0, 1]);
        second.sound.close();
        await flush();
        assert.deepEqual([played(first).length, played(second).length], [1, 0]);
    },

    'the moderation page plays no host: the stage page does, a host is never heard twice': async () => {
        const ben = microphone();
        const one = await listening({ list: [person(BEN, ben, 'Ben')] }, open());
        assert.equal(ben.everAsked, false);
        assert.equal(one.box.children.length, 0);
    },

    'the browser refuses to play: "Tap to hear", and the tap starts it': async () => {
        const one = await listening({ list: [person(VERA, microphone())] }, open(VERA));
        assert.equal(one.sound.status().blocked, false);
        const before = one.changes();
        one.session.blockAudio();
        assert.equal(one.sound.status().blocked, true);
        assert.ok(one.changes() > before, 'the page draws the button');
        await one.sound.startAudio();
        assert.equal(one.session.room.started, 1);
        assert.equal(one.sound.status().blocked, false);
        // Nothing to hear = nothing to tap for
        one.session.blockAudio();
        one.sound.setLounge(open());
        assert.equal(one.sound.status().blocked, false);
    },

    'only a host\'s voice is blocked: the line says what the tap is for, whatever the lounge does': async () => {
        const one = page({ playsHosts: true, list: [person(BEN, microphone(), 'Ben')] });
        await flush();
        one.session.blockAudio();
        assert.equal(one.sound.status().blocked, true);
        assert.equal(loungeLine(one.sound.status()), 'hosts_blocked');
        one.sound.setOn(true, { tap: true });
        await flush();
        one.sound.setLounge(open());
        assert.equal(loungeLine(one.sound.status()), 'hosts_blocked');
        await one.sound.startAudio();
        assert.equal(loungeLine(one.sound.status()), 'lounge_quiet');
    },

    'who speaks: marked by how loud the voice is, for a moment after it, never a muted or silent one': async () => {
        const levels = new Map();
        const closed = [];
        const analysers = () => ({ level: (stream) => levels.get(stream) ?? 0, forget: (stream) => closed.push(stream), close: () => closed.push('all') });
        const [vera, otto] = [microphone(), microphone()];
        const one = await listening({ createAnalysers: analysers, list: [person(VERA, vera), person(OTTO, otto, 'Otto')] }, open(VERA, OTTO));
        levels.set(vera, 0.4);
        levels.set(otto, 0.01);
        one.timers.advance(LEVEL_EVERY_MS);
        assert.deepEqual(one.sound.status().speaking.map(({ id, name }) => [id, name]), [['aaaa', 'Vera']]);
        levels.set(vera, 0);
        one.timers.advance(LEVEL_EVERY_MS);
        assert.equal(one.sound.status().speaking.length, 1, 'between two words');
        one.timers.advance(SPEAKING_FOR_MS + LEVEL_EVERY_MS);
        assert.deepEqual(one.sound.status().speaking, []);
        levels.set(otto, 0.5);
        one.timers.advance(LEVEL_EVERY_MS);
        one.sound.setLounge(open(VERA));
        assert.deepEqual(one.sound.status().speaking, [], 'muted: gone with the voice');
        assert.ok(closed.includes(otto));
        one.sound.close();
        assert.ok(closed.includes('all'));
        assert.equal(one.timers.size(), 0, 'no timer stays');
        assert.equal(levelHeard(0.01), false);
        assert.equal(levelHeard(0.2), true);
    },

    'closed: everything let go': async () => {
        const locks = fakeLocks();
        const vera = microphone();
        const one = await listening({ locks, playsHosts: true, list: [person(VERA, vera), person(BEN, microphone(), 'Ben')] }, open(VERA));
        assert.equal(locks.holders(), 2);
        one.sound.close();
        await flush();
        assert.equal(locks.holders(), 0);
        assert.equal(one.box.children.length, 0);
        assert.equal(one.session.listeners.size, 0);
        one.sound.setList(one.session.list);
        one.sound.setLounge(open(VERA));
        assert.equal(one.box.children.length, 0, 'a late answer plays nothing');
    },

    '"Listen to the Lounge": off until this browser turns it on - joining the stage never does, the old key is not read': () => {
        assert.equal(soundWanted({ stored: null }), false);
        assert.equal(soundWanted({ stored: null, joined: true }), false, 'a join turns nothing on (Jan, 12-24)');
        assert.equal(soundWanted({ stored: 'off' }), false);
        assert.equal(soundWanted({ stored: 'on' }), true);

        const kept = new Map([['msp:stage:lounge-sound', 'on']]);
        const storage = { getItem: (key) => kept.get(key) ?? null, setItem: (key, value) => kept.set(key, value) };
        assert.equal(storedChoice(storage), null, 'the key of before (on by itself at a join) counts for nothing');
        storeChoice(storage, false);
        assert.equal(storedChoice(storage), 'off');
        storeChoice(storage, true);
        assert.equal(storedChoice(storage), 'on');
        const broken = { getItem() { throw new Error('private'); }, setItem() { throw new Error('private'); } };
        storeChoice(broken, true);
        assert.equal(storedChoice(broken), null);
        assert.equal(storedChoice(null), null);
    },

    'the line beside the switch says why nothing is heard': () => {
        const status = { on: true, open: true, elsewhere: false, playing: 1, blocked: false, speaking: [] };
        assert.equal(loungeLine({ ...status, on: false }), 'lounge_off');
        assert.equal(loungeLine({ ...status, elsewhere: true }), 'lounge_elsewhere');
        assert.equal(loungeLine({ ...status, open: false }), 'lounge_closed');
        assert.equal(loungeLine({ ...status, playing: 0 }), 'lounge_quiet');
        assert.equal(loungeLine(status), 'lounge_hearing');
        // "Tap to hear" stands beside it: the line does not say that somebody is heard
        assert.equal(loungeLine({ ...status, blocked: true }), 'lounge_blocked');
        assert.equal(loungeLine({ ...status, blocked: true, playing: 0 }), 'hosts_blocked');
        assert.equal(loungeLine({ ...status, open: null }), 'connecting');
        assert.equal(loungeLine({ ...status, open: null, stale: true }), 'lounge_stale');
        assert.equal(loungeLine({ ...status, connection: 'unreachable' }), 'unreachable');
        assert.equal(loungeLine({ ...status, connection: 'connected' }), 'lounge_hearing');
    },

    'a turn let go before it came is not taken': async () => {
        const locks = fakeLocks();
        const first = new SoundTurn({ locks, name: 'x' });
        const second = new SoundTurn({ locks, name: 'x' });
        first.ask();
        second.ask();
        second.release();
        await flush();
        first.release();
        await flush();
        assert.deepEqual([first.mine, second.mine, locks.holders()], [false, false, 0]);
    },
};

const results = {};

for (const [name, run] of Object.entries(scenarios)) {
    try {
        await run();
        results[name] = 'ok';
    } catch (e) {
        results[name] = String(e?.stack ?? e);
    }
}

process.stdout.write(JSON.stringify(results, null, 2));
