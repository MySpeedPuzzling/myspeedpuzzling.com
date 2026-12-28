// Who hears whom in the hall of an online event (docs/features/online-competitions/venue-parts.md §3 "Whose microphone is
// heard"): the compete page's video (compete_video_runtime.js) with the panels that tell it what the server said (stage_panel.js,
// lounge_talk_panel.js, mounted and let go by the real panels.js host) - every speaker against every listener, and the
// moments between two answers. Prints {scenario: "ok" | error} as JSON - tests/OnlineHostVoicesScriptTest.php.
// Pure: fake elements, fake rooms, no waits.

import assert from 'node:assert/strict';
import { ParticipantVideo } from '../assets/online/compete_video_runtime.js';
import { createPanelHost, createRegistry } from '../assets/online/panels.js';
import { createStagePanel } from '../assets/online/stage_panel.js';
import { createLoungeTalkPanel } from '../assets/online/lounge_talk_panel.js';
import { hostPerson, isCall } from '../assets/online/host_voices.js';

const ANNA = 'h:0a1b2c3d4e5f6071';
const ANNA_CALLS = `${ANNA}call`;
const BEN = 'h:1a1b2c3d4e5f6072';
const BEN_CALLS = `${BEN}call`;
const VERA = 'p:2a1b2c3d4e5f6073';

async function flush() {
    for (let i = 0; i < 30; i++) {
        await new Promise((resolve) => setImmediate(resolve));
    }
}

function element(tag = 'div') {
    const attributes = {};

    return {
        tagName: tag.toUpperCase(),
        children: [],
        parentNode: null,
        hidden: true,
        dataset: {},
        className: '',
        textContent: '',
        ownerDocument: { createElement: (name) => element(name) },
        setAttribute(name, value) { attributes[name] = String(value); },
        getAttribute: (name) => attributes[name] ?? null,
        addEventListener() {},
        append(...nodes) {
            nodes.forEach((node) => { node.parentNode = this; });
            this.children.push(...nodes);
        },
        replaceChildren(...nodes) {
            this.children = [];
            this.append(...nodes);
        },
        remove() {
            if (this.parentNode !== null) {
                this.parentNode.children = this.parentNode.children.filter((child) => child !== this);
                this.parentNode = null;
            }
        },
    };
}

// A microphone as the session hands it out; `asked` = whether it was ever asked for
function microphone(isMuted = false) {
    return {
        trackSid: `mic-${Math.random()}`,
        isMuted,
        isDesired: false,
        asked: false,
        track: { volume: 1, setVolume(volume) { this.volume = volume; } },
        setSubscribed(on) {
            this.isDesired = on;
            this.asked ||= on;
        },
    };
}

const host = (identity, mic) => ({ identity, name: identity.startsWith(ANNA) ? 'Anna' : 'Ben', kind: 'moderator', id: identity.slice(2), camera: null, microphone: mic, screen: null });
const person = (identity, mic) => ({ identity, name: 'Vera', kind: 'participant', id: identity, camera: null, microphone: mic, screen: null });
const heard = (mic) => mic.isDesired && !mic.isMuted && mic.track.volume > 0;

/**
 * Somebody's page in the hall, on one screen. `answers`: what the server says - changed by a test, read again with
 * signal(); `silent`: no answer of the stage yet
 */
async function listener({ screen, hearTalk = null, live = false, voices = ['h:*'], silent = false, stageVoices = null, hostsAlwaysHeard = false }) {
    let tell = null;
    const told = [];
    const session = {
        room: { canPlaybackAudio: true, localParticipant: {}, on() {}, off() {} },
        onParticipants(fn) { tell = fn; fn([]); return () => {}; },
        onConnectionState: () => () => {},
        attach: () => () => {},
        setVoices: (list) => told.push(list),
        async publish(track, { source }) { return { track, source }; },
        async unpublish() {},
        async leave() {},
    };
    const video = new ParticipantVideo({
        requestToken: async () => ({ kind: 'ok', data: { provider: 'realtimekit', token: 't', room: 'hall' } }),
        join: async () => session,
        getMicrophone: async () => { throw new Error('nobody speaks here'); },
        containers: { audio: element(), strip: element(), host: element(), studio: element() },
        createElement: element,
        timers: { set: () => 1, clear() {} },
        now: () => 1000,
        isVisible: () => true,
    });
    // `stageVoices`: the answer's `voices` (venue-parts.md §3 "As built: A - Stage") - null = an answer of before, without
    const world = { live, voices, silent, reads: 0, stageVoices, asked: [] };
    const fetchStage = async (url) => {
        world.reads += 1;
        world.asked.push(url);

        if (world.silent) {
            return new Promise(() => {});
        }

        const solving = world.screen === 'running';
        const voices = Array.isArray(world.stageVoices) ? { voices: world.live ? world.stageVoices : [] } : {};
        const data = solving
            ? { stage: null, refused: 'still_solving', live: world.live, ...voices }
            : { stage: { scene: world.live ? 'host' : null, live: world.live, speaker: null, cameras: [], screen: null, slide: null, logo: null, quiet: world.live ? [] : [ANNA, BEN] }, ...voices };

        return { ok: true, json: async () => data };
    };
    // Waits are skipped: a signal reads at once
    const readerOptions = { timers: { set: (task, ms) => { ms < 5000 && Promise.resolve().then(task); return 1; }, clear() {} }, random: () => 0, now: (() => { let t = 0; return () => (t += 60_000); })() };
    const storage = { getItem: () => hearTalk };
    const noTimers = { set: () => 1, clear() {} };
    const registry = createRegistry();
    registry.register(createStagePanel({ fetch: fetchStage, timers: noTimers, readerOptions: readerOptions }));
    registry.register(createLoungeTalkPanel({ storage, fetch: fetchStage, readerOptions: readerOptions, hostsAlwaysHeard }));
    const panels = createPanelHost({
        registry,
        element: () => { const mount = element(); mount.setAttribute('data-compete-stage-url', '/stage'); return mount; },
        context: () => ({
            t: (key) => key,
            video: () => video,
            device: () => ({ sound: true, look: 'full' }),
            streamLive: () => true,
            clock: { serverNow: () => 0 },
            people: () => null,
            api: { venue: async () => ({ kind: 'ok', data: { lounge: { open: true, heard: world.voices }, me: { refused: 'still_solving' } } }) },
        }),
        report: (error) => { throw error; },
    });

    video.apply({ hall: 'camera', publish: false, camera: null, strip: false, hostVideo: false, studio: false, voiceVolume: 1 });
    await flush();
    // Everybody who is there before any answer is
    const there = (list) => tell(list);
    const show = (next) => {
        world.screen = next;
        panels.sync(next, {});

        // The lounge's own panel is another harness's (online-lounge-panel-harness.mjs): what it tells the video
        if (next !== 'running') {
            video.lounge({ voices: world.voices, hear: true, speak: false });
        }
    };
    const signal = async (type = 'online.stage') => { panels.received({ type }); await flush(); };

    return { video, world, told, there, show, signal, start: async () => { show(screen); await flush(); } };
}

const LISTENERS = {
    'solving, Hear the talk off': { screen: 'running' },
    'solving, Hear the talk on': { screen: 'running', hearTalk: 'on' },
    finished: { screen: 'finished' },
    waiting: { screen: 'waiting' },
    'waiting, no answer yet': { screen: 'waiting', silent: true },
    'solving, on, no answer yet': { screen: 'running', hearTalk: 'on', silent: true },
};

// Who speaks → [the stage is on air, who has an open microphone, who of them is heard by each listener above]
const SPEAKERS = {
    'the stage\'s host, on air': [true, [ANNA], [0, 1, 1, 1, 0, 0]],
    // Their own page closes the microphone too; here it did not (yet)
    'the stage\'s host, off air': [false, [ANNA], [0, 0, 0, 0, 0, 0]],
    'push-to-talk from the control room': [false, [ANNA_CALLS], [1, 1, 1, 1, 1, 1]],
    'push-to-talk, another host is on air': [true, [BEN_CALLS], [1, 1, 1, 1, 1, 1]],
};

const scenarios = {
    'a host\'s page is a call only when its key says so - any other is the stage': () => {
        assert.deepEqual([ANNA_CALLS, ANNA, 'h:call', VERA, `${VERA}call`, null].map(isCall), [true, false, false, false, false, false]);
        assert.deepEqual([ANNA_CALLS, ANNA, VERA].map(hostPerson), [ANNA, ANNA, VERA]);
    },

    async 'nobody speaks: nothing is played, whoever listens'() {
        for (const options of Object.values(LISTENERS)) {
            const page = await listener({ ...options, live: true });
            await page.start();
            page.there([host(ANNA, null), host(BEN_CALLS, null)]);
            assert.equal(page.video.hall.audio.size, 0);
            assert.deepEqual(page.video.snapshot().speaking, []);
        }
    },

    async 'a lounge voice: never while solving - "Hear the stage" plays the stage alone'() {
        const expected = [false, false, true, true, true, false];

        for (const [index, [name, options]] of Object.entries(LISTENERS).entries()) {
            const page = await listener({ ...options, live: true, voices: ['h:*', VERA] });
            await page.start();
            const vera = microphone();
            page.there([person(VERA, vera)]);
            await flush();
            assert.equal(heard(vera), expected[index], name);
            assert.equal(vera.asked, expected[index], `${name}: not even asked for`);
        }
    },

    async 'a guest standing on the stage: heard with the stage by every page that has it, the Lounge closed or not listed'() {
        // Solving with "Hear the stage" too (its voices only); without the switch, a solver hears nobody of the stage
        const expected = [false, true, true, true, false, false];

        for (const [index, [name, options]] of Object.entries(LISTENERS).entries()) {
            const page = await listener({ ...options, live: true, voices: ['h:*'], stageVoices: [ANNA, VERA] });
            await page.start();
            const vera = microphone();
            page.there([person(VERA, vera)]);
            await flush();
            assert.equal(heard(vera), expected[index], name);

            if (expected[index]) {
                assert.ok(page.told.some((list) => list.includes(VERA)), `${name}: the session is told the guest's voice`);
            }
        }
    },

    async 'the stage\'s voices are a list: a host with a page in the hall but not on the stage is not heard'() {
        for (const screen of ['finished', 'waiting']) {
            const page = await listener({ screen, live: true, stageVoices: [BEN] });
            await page.start();
            const [anna, ben] = [microphone(), microphone()];
            page.there([host(ANNA, anna), host(BEN, ben)]);
            await flush();
            assert.deepEqual([heard(anna), anna.asked, heard(ben)], [false, false, true], screen);
        }
    },

    async '"Hear the stage" reads the stage as a listener (?hear=1) and never the Lounge'() {
        const page = await listener({ screen: 'running', hearTalk: 'on', live: true, stageVoices: [ANNA] });
        await page.start();
        assert.ok(page.world.asked.length > 0);
        assert.ok(page.world.asked.every((url) => url === '/stage?hear=1'), JSON.stringify(page.world.asked));
    },

    async 'the same host on air and calling at once is heard once - the call; the stage goes on the moment they let go'() {
        for (const screen of ['finished', 'waiting']) {
            const page = await listener({ screen, live: true });
            await page.start();
            const [stage, call] = [microphone(), microphone(true)];
            const people = [host(ANNA, stage), host(ANNA_CALLS, call)];
            page.there(people);
            assert.deepEqual([heard(stage), heard(call)], [true, false]);
            call.isMuted = false;
            page.there([...people]);
            assert.deepEqual([heard(stage), heard(call)], [false, true], 'never twice');
            assert.equal(stage.isDesired, true, 'still received: no gap when the call ends');
            assert.deepEqual(page.video.snapshot().speaking, ['Anna']);
            call.isMuted = true;
            page.there([...people]);
            assert.deepEqual([heard(stage), heard(call)], [true, false]);
        }
    },

    async 'Off air while calling: the stage stops, the call goes on'() {
        const page = await listener({ screen: 'finished', live: true });
        await page.start();
        const [stage, call] = [microphone(), microphone()];
        page.there([host(ANNA, stage), host(ANNA_CALLS, call)]);
        page.world.live = false;
        await page.signal();
        assert.deepEqual([stage.isDesired, heard(call)], [false, true]);
    },

    async 'two hosts: one is on air, the other calls - both are heard, a solver hears the call alone'() {
        for (const [screen, expected] of [['waiting', [true, true]], ['running', [false, true]]]) {
            const page = await listener({ screen, live: true });
            await page.start();
            const [stage, call] = [microphone(), microphone()];
            page.there([host(ANNA, stage), host(BEN_CALLS, call)]);
            assert.deepEqual([heard(stage), heard(call)], expected, screen);
            assert.deepEqual(page.video.snapshot().speaking, expected[0] ? ['Anna', 'Ben'] : ['Ben'], 'the page names only whom it plays');
        }
    },

    async 'the round starts: the stage is gone in the same moment, also with Hear the talk until the server says it is on air'() {
        for (const hearTalk of [null, 'on']) {
            const page = await listener({ screen: 'waiting', live: true, hearTalk });
            await page.start();
            const [stage, call] = [microphone(), microphone()];
            page.there([host(ANNA, stage), host(BEN_CALLS, call)]);
            assert.equal(heard(stage), true);
            page.show('running');
            assert.deepEqual([stage.isDesired, heard(call)], [false, true]);
            stage.asked = false;
            await flush();
            assert.equal(stage.asked, hearTalk === 'on');
            page.show('finished');
            assert.equal(stage.isDesired, false, 'and until the stage is read again');
            await flush();
            assert.equal(heard(stage), true);
        }
    },

    async 'solving with Hear the talk: the stage follows on and off air, a lounge that is closed changes nothing'() {
        const page = await listener({ screen: 'running', hearTalk: 'on', live: false });
        await page.start();
        const stage = microphone();
        page.there([host(ANNA, stage)]);
        assert.equal(stage.asked, false);
        page.world.live = true;
        await page.signal();
        assert.equal(heard(stage), true);
        page.world.live = false;
        await page.signal();
        assert.equal(stage.isDesired, false);
    },

    async 'solving without Hear the talk nobody is asked anything'() {
        const page = await listener({ screen: 'running', live: true });
        await page.start();
        await page.signal();
        assert.equal(page.world.reads, 0);
    },

    async 'the hosts always heard, if decided so: a solver without the switch hears the stage\'s hosts and no guest, with it both'() {
        for (const [hearTalk, guest] of [[null, false], ['off', false], ['on', true]]) {
            const page = await listener({ screen: 'running', hearTalk, live: true, stageVoices: [ANNA, VERA], hostsAlwaysHeard: true });
            await page.start();
            const [anna, vera, ben] = [microphone(), microphone(), microphone()];
            page.there([host(ANNA, anna), person(VERA, vera), host(BEN, ben)]);
            await flush();
            assert.deepEqual([heard(anna), heard(vera), heard(ben)], [true, guest, false], String(hearTalk));
            assert.ok(page.world.asked.every((url) => url === '/stage?hear=1'));
            page.world.live = false;
            await page.signal();
            assert.equal(anna.isDesired, false, 'off air');
        }
    },

    async 'a microphone between two answers: a host who joins and speaks at once is not heard by a solver for a moment'() {
        const page = await listener({ screen: 'running', live: true });
        await page.start();
        const stage = microphone();

        for (const muted of [true, false, true, false]) {
            stage.isMuted = muted;
            page.there([host(ANNA, stage)]);
            page.video.apply({ ...page.video.plan, voiceVolume: muted ? 0.2 : 1 });
        }

        assert.equal(stage.asked, false);
    },
};

for (const [speaker, [live, identities, expected]] of Object.entries(SPEAKERS)) {
    scenarios[`${speaker}: who hears it`] = async () => {
        const got = [];

        for (const options of Object.values(LISTENERS)) {
            const page = await listener({ ...options, live });
            await page.start();
            const mics = identities.map(() => microphone());
            page.there(identities.map((identity, index) => host(identity, mics[index])));
            await flush();
            got.push(Number(mics.every(heard)));
            assert.equal(mics.some((mic) => mic.asked), mics.every(heard), 'who does not hear it does not even ask for it');
        }

        assert.deepEqual(got, expected, Object.keys(LISTENERS).join(' | '));
    };
}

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
