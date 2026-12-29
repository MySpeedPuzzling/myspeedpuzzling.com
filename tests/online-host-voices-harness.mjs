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
import { HostsVoice } from '../assets/online/hosts_voice.js';
import { hostPerson, isCall } from '../assets/online/host_voices.js';

const ANNA = 'h:0a1b2c3d4e5f6071';
const ANNA_CALLS = `${ANNA}call`;
const BEN = 'h:1a1b2c3d4e5f6072';
const BEN_CALLS = `${BEN}call`;
const VERA = 'p:2a1b2c3d4e5f6073';
const OLGA = 'p:3a1b2c3d4e5f6074';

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
const person = (identity, mic) => ({ identity, name: identity === VERA ? 'Vera' : 'Olga', kind: 'participant', id: identity, camera: null, microphone: mic, screen: null });
const heard = (mic) => mic.isDesired && !mic.isMuted && mic.track.volume > 0;

/**
 * Somebody's page in the hall, on one screen. `answers`: what the server says - changed by a test, read again with
 * signal(); `silent`: no answer of the stage yet; `silenced`: "Sound off" was tapped (hosts_voice.js); `byTap`: a simple
 * timer before "Hear the hosts"
 */
async function listener({ screen, silenced = false, byTap = false, live = false, voices = ['h:*'], silent = false, stageVoices = null }) {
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
    const noTimers = { set: () => 1, clear() {} };
    const registry = createRegistry();
    registry.register(createStagePanel({ fetch: fetchStage, timers: noTimers, readerOptions: readerOptions }));
    registry.register(createLoungeTalkPanel({ fetch: fetchStage, readerOptions: readerOptions }));
    // What compete_video_page.js adds for the panels: the person's own word about the hosts (hosts_voice.js)
    const hosts = new HostsVoice();
    hosts.round('round');
    silenced && hosts.silence();
    let changed = () => {};
    const page = new Proxy(video, {
        get: (target, name) => ({
            hostsWish: () => hosts.wish(byTap),
            onHosts: (told) => { changed = told; return () => { changed = () => {}; }; },
            stageAir: (on) => { world.air = on; },
        }[name] ?? (typeof target[name] === 'function' ? target[name].bind(target) : target[name])),
    });
    const tap = async (what) => {
        hosts[what]();
        changed();
        video.apply({ ...video.plan, hostsSilenced: hosts.silenced });
        await flush();
    };
    const panels = createPanelHost({
        registry,
        element: () => { const mount = element(); mount.setAttribute('data-compete-stage-url', '/stage'); return mount; },
        context: () => ({
            t: (key) => key,
            video: () => page,
            device: () => ({ sound: true, look: 'full' }),
            streamLive: () => true,
            clock: { serverNow: () => 0 },
            people: () => null,
            api: { venue: async () => ({ kind: 'ok', data: { lounge: { open: true, heard: world.voices }, me: { refused: 'still_solving' } } }) },
        }),
        report: (error) => { throw error; },
    });

    video.apply({ hall: 'camera', publish: false, camera: null, strip: false, hostVideo: false, studio: false, voiceVolume: 1, hostsSilenced: silenced });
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

    return { video, world, told, there, show, signal, tap, start: async () => { show(screen); await flush(); } };
}

const LISTENERS = {
    'solving, silenced': { screen: 'running', silenced: true },
    solving: { screen: 'running' },
    finished: { screen: 'finished' },
    waiting: { screen: 'waiting' },
    'waiting, no answer yet': { screen: 'waiting', silent: true },
    'solving, no answer yet': { screen: 'running', silent: true },
};

// Who speaks → [the stage is on air, who has an open microphone, who of them is heard by each listener above]
const SPEAKERS = {
    'the stage\'s host, on air': [true, [ANNA], [0, 1, 1, 1, 0, 0]],
    // Their own page closes the microphone too; here it did not (yet)
    'the stage\'s host, off air': [false, [ANNA], [0, 0, 0, 0, 0, 0]],
    'push-to-talk from the control room': [false, [ANNA_CALLS], [0, 1, 1, 1, 1, 1]],
    'push-to-talk, another host is on air': [true, [BEN_CALLS], [0, 1, 1, 1, 1, 1]],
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

    async 'a lounge voice: never while solving - the stage alone plays there'() {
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
        // Solving too, unless silenced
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

    async 'a solver who hears the hosts reads the stage as a listener (?hear=1) and never the Lounge'() {
        const page = await listener({ screen: 'running', live: true, stageVoices: [ANNA] });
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

    async 'two hosts: one is on air, the other calls - both are heard, also while solving'() {
        for (const screen of ['waiting', 'running']) {
            const page = await listener({ screen, live: true, stageVoices: [ANNA] });
            await page.start();
            const [stage, call] = [microphone(), microphone()];
            page.there([host(ANNA, stage), host(BEN_CALLS, call)]);
            assert.deepEqual([heard(stage), heard(call)], [true, true], screen);
            assert.deepEqual(page.video.snapshot().speaking, ['Anna', 'Ben']);
        }
    },

    async 'the round starts: the voices go on without a gap, and at Done the stage is read again'() {
        const page = await listener({ screen: 'waiting', live: true, stageVoices: [ANNA, VERA] });
        await page.start();
        const [stage, guest] = [microphone(), microphone()];
        page.there([host(ANNA, stage), person(VERA, guest)]);
        assert.deepEqual([heard(stage), heard(guest)], [true, true]);

        for (const next of ['countdown', 'running']) {
            page.show(next);
            assert.deepEqual([heard(stage), heard(guest)], [true, true], `${next}: before any answer`);
            await flush();
            assert.deepEqual([heard(stage), heard(guest)], [true, true], next);
        }

        page.show('finished');
        assert.equal(stage.isDesired, false, 'until the stage is read again');
        await flush();
        assert.equal(heard(stage), true);
    },

    async 'the hosts went off air in the lobby: nothing of before plays at the countdown'() {
        const page = await listener({ screen: 'waiting', live: true, stageVoices: [ANNA] });
        await page.start();
        const stage = microphone();
        page.there([host(ANNA, stage)]);
        page.world.live = false;
        await page.signal();
        page.show('countdown');
        assert.equal(stage.isDesired, false);
        await flush();
        assert.equal(stage.isDesired, false);
    },

    async 'solving: the voices follow on and off air, a lounge that is closed changes nothing'() {
        const page = await listener({ screen: 'running', live: false });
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

    async 'only who is on the stage: a host with a page in the hall is not heard by a solver'() {
        const page = await listener({ screen: 'running', live: true, stageVoices: [ANNA, VERA] });
        await page.start();
        const [anna, vera, ben] = [microphone(), microphone(), microphone()];
        page.there([host(ANNA, anna), person(VERA, vera), host(BEN, ben)]);
        await flush();
        assert.deepEqual([heard(anna), heard(vera), heard(ben), ben.asked], [true, true, false, false]);
    },

    async '"Sound off" while solving: nobody of the hosts is received and nothing is read; "Sound on" brings them at once'() {
        const page = await listener({ screen: 'running', live: true, stageVoices: [ANNA, VERA] });
        await page.start();
        const [stage, guest, call] = [microphone(), microphone(), microphone()];
        page.there([host(ANNA, stage), person(VERA, guest), host(BEN_CALLS, call)]);
        await flush();
        assert.deepEqual([stage, guest, call].map(heard), [true, true, true]);
        await page.tap('silence');
        assert.deepEqual([stage, guest, call].map((mic) => mic.isDesired), [false, false, false]);
        const reads = page.world.reads;
        await page.signal();
        assert.equal(page.world.reads, reads, 'nothing is read for a page that plays nothing');
        await page.tap('hear');
        assert.equal(page.world.reads, reads + 1, 'read by the tap');
        assert.deepEqual([stage, guest, call].map(heard), [true, true, true]);
        assert.deepEqual([stage, guest, call].map((mic) => mic.track.volume), [1, 1, 1]);
    },

    async '"Sound off" beside the stage\'s picture: the voices are received at volume 0 - received and how loud are two things'() {
        for (const screen of ['waiting', 'finished']) {
            const page = await listener({ screen, live: true, voices: ['h:*', OLGA], stageVoices: [ANNA, VERA] });
            await page.start();
            const [stage, guest, lounge] = [microphone(), microphone(), microphone()];
            page.there([host(ANNA, stage), person(VERA, guest), person(OLGA, lounge)]);
            await flush();
            await page.tap('silence');
            assert.deepEqual([stage, guest].map((mic) => [mic.isDesired, mic.track.volume]), [[true, 0], [true, 0]], screen);
            assert.equal(heard(lounge), true, `${screen}: the Lounge has its own switch`);
            await page.tap('hear');
            assert.deepEqual([stage, guest].map(heard), [true, true], screen);
        }
    },

    async 'a simple timer before "Hear the hosts": the page learns the hosts are live, is counted by nobody, plays nothing'() {
        const page = await listener({ screen: 'running', byTap: true, live: true, stageVoices: [ANNA] });
        await page.start();
        const stage = microphone();
        page.there([host(ANNA, stage)]);
        await flush();
        assert.deepEqual([page.world.air, stage.asked, [...new Set(page.world.asked)]], [true, false, ['/stage']]);
        await page.tap('hear');
        assert.equal(heard(stage), true);
        assert.equal(page.world.asked.at(-1), '/stage?hear=1');
    },

    async 'a microphone between two answers: a host who joins and speaks at once is not heard for a moment by whoever silenced them'() {
        const page = await listener({ screen: 'running', silenced: true, live: true });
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
