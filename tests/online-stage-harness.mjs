// Runs the online venue's stage (venue-parts.md §3) through its scenarios and prints {scenario: "ok" | error} as JSON -
// tests/OnlineStageScriptTest.php asserts every one is "ok": the pure layout (assets/online/stage_layout.js - "Keep the
// door open" rule 3: state in, layout out) for every scene, a blocked host, a venue camera, video down and Off air; the
// panel on the compete page (assets/online/stage_panel.js) - what it reads and when, what it draws, what it hands the
// page's video, the results, a filming-only device, letting go; and its look (compete.scss: page tokens only, AA in light
// and dark, text wraps). Pure: a fake document and fake timers, no DOM, no waits.

import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import { initialsOf, LIVE_PUZZLES_COMPUTER, LIVE_PUZZLES_PHONE, MAX_TILES, stageLayout } from '../assets/online/stage_layout.js';
import { CHANGE_READ_AFTER_MS, createStagePanel, END_READ_AFTER_MS, guestPlace, HEIGHT_HOLD_MS, POLL_MS, roundEndsAtMs, SCREENS, STAGE_MESSAGE, URL_ATTRIBUTE } from '../assets/online/stage_panel.js';
import { drawStageResults, newestRow, RESULTS_ROWS, stageResults } from '../assets/online/stage_results.js';
import { registeredPanels } from '../assets/online/panels.js';
import { MIN_BETWEEN_READS_MS, SPREAD_MS } from '../assets/online/paced_reader.js';
import { cameraError, HostPublisher } from '../assets/online/host_publisher.js';
import { keepFresh, MAX_RETRIES, patchChildren, patchMain, patchSlideList, shareScreen, slidePicture } from '../assets/online/stage_host_draw.js';
import { SOURCE_CAMERA, SOURCE_MICROPHONE, SOURCE_SCREEN_SHARE } from '../assets/online/live_session.js';
import { LEVEL_EVERY_MS, SPEAKING_FOR_MS, VoiceActivity } from '../assets/online/voice_activity.js';
import { othersOnAir, startLine, startWord } from '../assets/online/stage_start.js';
import { streamAnalysers } from '../assets/online/lounge_sound.js';
import { joinPublicRoom, standingOnStage } from '../assets/online/stage_public_room.js';
import { callView } from '../assets/online/stage_call.js';
import { formatClock } from '../assets/online/round_state.js';

// ---- fakes

function fakeTimers() {
    let now = 0;
    let next = 1;
    const tasks = new Map();

    return {
        now: () => now,
        set: (task, ms) => {
            const id = next++;
            tasks.set(id, { at: now + Math.max(0, ms), task });

            return id;
        },
        clear: (id) => tasks.delete(id),
        size: () => tasks.size,
        async advance(ms) {
            const until = now + ms;

            for (;;) {
                const due = [...tasks.entries()].filter(([, t]) => t.at <= until).sort((a, b) => a[1].at - b[1].at)[0];

                if (due === undefined) {
                    break;
                }

                tasks.delete(due[0]);
                now = due[1].at;
                due[1].task();
                await flush();
            }

            now = until;
            await flush();
        },
    };
}

async function flush() {
    for (let i = 0; i < 10; i++) {
        await Promise.resolve();
    }
}

function fakeElement(doc, tag) {
    const attributes = {};
    const element = {
        tagName: tag,
        ownerDocument: doc,
        children: [],
        parentNode: null,
        hidden: false,
        dataset: {},
        className: '',
        _text: '',
        get textContent() {
            return this._text + this.children.map((child) => child.textContent).join('');
        },
        set textContent(value) {
            this._text = String(value);
            this.children = [];
        },
        set innerHTML(value) {
            throw new Error('innerHTML is never used: ' + value);
        },
        setAttribute: (name, value) => { attributes[name] = String(value); },
        removeAttribute: (name) => { delete attributes[name]; },
        getAttribute(name) {
            return name === 'src' ? (this.src ?? null) : (attributes[name] ?? null);
        },
        listeners: {},
        addEventListener(type, fn) {
            (this.listeners[type] ??= []).push(fn);
        },
        fire(type) {
            (this.listeners[type] ?? []).forEach((fn) => fn());
        },
        append(...nodes) {
            for (const node of nodes) {
                node.parentNode?.children && (node.parentNode.children = node.parentNode.children.filter((child) => child !== node));
                node.parentNode = this;
                this.children.push(node);
            }
        },
        after(node) {
            const parent = this.parentNode;
            node.parentNode?.children && (node.parentNode.children = node.parentNode.children.filter((child) => child !== node));
            parent.children.splice(parent.children.indexOf(this) + 1, 0, node);
            node.parentNode = parent;
        },
        replaceChildren(...nodes) {
            this.children.forEach((child) => { child.parentNode = null; });
            this._text = '';
            this.children = [];
            this.append(...nodes);
        },
        find(predicate) {
            if (predicate(this)) {
                return this;
            }

            for (const child of this.children) {
                const found = child.find?.(predicate);

                if (found) {
                    return found;
                }
            }

            return null;
        },
        findAll(predicate, out = []) {
            if (predicate(this)) {
                out.push(this);
            }

            this.children.forEach((child) => child.findAll?.(predicate, out));

            return out;
        },
        // A class selector only (`.name`) - what the panel asks for
        querySelectorAll(selector) {
            const name = selector.replace(/^\./, '');

            return this.children.flatMap((child) => child.findAll?.((node) => typeof node.className === 'string' && node.className.split(' ').includes(name)) ?? []);
        },
    };
    element.classList = {
        contains: (name) => element.className.split(' ').includes(name),
        toggle(name, on) {
            const names = new Set(element.className.split(' ').filter(Boolean));
            on ? names.add(name) : names.delete(name);
            element.className = [...names].join(' ');
        },
    };

    return element;
}

function fakeDocument() {
    const doc = { createElement: (tag) => fakeElement(doc, tag) };

    return doc;
}

function deepFreeze(value) {
    if (value !== null && typeof value === 'object') {
        Object.values(value).forEach(deepFreeze);
        Object.freeze(value);
    }

    return value;
}

function fakeTrack(kind) {
    const listeners = {};

    return {
        kind,
        readyState: 'live',
        enabled: true,
        stopped: false,
        stop() {
            this.stopped = true;
            this.readyState = 'ended';
        },
        addEventListener: (type, fn) => { listeners[type] = fn; },
        end() {
            this.readyState = 'ended';
            listeners.ended?.();
        },
        // The platform holds the capture (iOS: a hidden page) and gives it back
        platformMute() {
            this.muted = true;
            listeners.mute?.();
        },
        platformUnmute() {
            this.muted = false;
            listeners.unmute?.();
        },
    };
}

function fakeMedia({ fail = null, display = true } = {}) {
    const asked = [];
    const media = {
        asked,
        // Every track the devices gave
        given: [],
        async getUserMedia(constraints) {
            asked.push(constraints);

            if (fail !== null) {
                throw Object.assign(new Error(fail), { name: fail });
            }

            const video = constraints.video ? [fakeTrack('video')] : [];
            const audio = constraints.audio ? [fakeTrack('audio')] : [];
            media.given.push(...video, ...audio);

            return { getVideoTracks: () => video, getAudioTracks: () => audio, getTracks: () => [...video, ...audio] };
        },
    };

    if (display) {
        media.getDisplayMedia = async () => {
            const screen = [fakeTrack('video')];

            return { getVideoTracks: () => screen };
        };
    }

    return media;
}

function fakeHostSession() {
    const published = [];
    const unpublished = [];

    return {
        published,
        unpublished,
        async publish(track, options) {
            const publication = { track, options, muted: false, async mute() { this.muted = true; }, async unmute() { this.muted = false; } };
            published.push(publication);

            return publication;
        },
        async unpublish(track) {
            unpublished.push(track);
        },
    };
}

const HOST = { kind: 'host', video: 'h:anna' };
const CO_HOST = { kind: 'host', video: 'h:ben' };
const HIDDEN = { kind: 'host', video: null, hidden: true };
const SLIDE = { id: 'slide-1', url: 'https://img.test/slide-1.jpg?sig=1', width: 1920, height: 1080 };
const IN_HALL = { inHall: true, unreachable: false };

function stage(overrides = {}) {
    return { scene: 'host', live: true, speaker: HOST, cameras: [HOST], screen: null, slide: null, quiet: [], spotlight: [], logo: null, ...overrides };
}

function fakeVideo({ status = { inHall: true, unreachable: false } } = {}) {
    const calls = [];

    return {
        calls,
        status,
        loungeStatus() {
            return this.status;
        },
        stage(plan) {
            calls.push(plan);
        },
        last() {
            return calls[calls.length - 1] ?? null;
        },
    };
}

function setUpPanel({ answers = [{ stage: stage() }], boards = [], video = fakeVideo(), names = { 'h:anna': 'Anna Host' }, people = null, look = 'both', streamLive = true, slowReads = [], wide = false } = {}) {
    const timers = fakeTimers();
    const doc = fakeDocument();
    const element = fakeElement(doc, 'div');
    element.setAttribute(URL_ATTRIBUTE, '/api/compete/TOKEN/stage');
    const queue = [...answers];
    const boardQueue = [...boards];
    const log = { reads: [], urls: [], boards: 0 };
    const fetch = async (url) => {
        log.reads.push(timers.now());
        log.urls.push(url);
        const answer = queue.length > 1 ? queue.shift() : queue[0];
        await slowReads.shift();

        return { ok: answer !== 'offline', json: async () => answer };
    };
    const directory = people ?? {
        host: (id) => (names[id] === undefined ? null : { name: names[id] }),
        personById: (id) => (names[id] === undefined ? null : { name: names[id] }),
        onChange: () => () => {},
    };
    const device = { look };
    const panel = createStagePanel({ fetch, readerOptions: { now: timers.now, random: () => 0.5, timers }, timers, wide: () => wide });
    const context = {
        clock: { serverNow: () => 1_000_000 + timers.now() },
        api: {
            board: async () => {
                log.boards += 1;

                return { kind: 'ok', data: boardQueue.length > 1 ? boardQueue.shift() : boardQueue[0] ?? { rows: [] } };
            },
        },
        t: (key) => key,
        people: () => directory,
        streamLive: () => streamLive,
        video: () => video,
        device: () => device,
    };

    return { panel, element, context, timers, log, video, device };
}

async function mounted(options) {
    const setup = setUpPanel(options);
    setup.panel.mount(setup.element, setup.context);
    await setup.timers.advance(0);

    return setup;
}

const byClass = (name) => (node) => typeof node.className === 'string' && node.className.split(' ').includes(name);

// ---- scenarios

const scenarios = {
    'the module registers the stage on the screens around one\'s own solve, never while solving': () => {
        const panel = registeredPanels().list().find((one) => one.name === 'stage');
        assert.ok(panel);
        assert.deepEqual([...panel.screens].sort(), ['after', 'finished', 'not_entered', 'timeup', 'waiting']);
        assert.deepEqual([...SCREENS].sort(), [...panel.screens].sort());
        assert.ok(!panel.screens.includes('running'));
    },

    'the layout: a host speaking is the main picture, the others small beside it, never twice, at most four': () => {
        const others = Array.from({ length: 6 }, (_, i) => ({ kind: 'host', video: `h:${i}` }));
        const layout = stageLayout({ stage: deepFreeze(stage({ cameras: [HOST, ...others] })), video: IN_HALL });
        assert.equal(layout.show, true);
        assert.deepEqual(layout.main, { kind: 'video', video: 'h:anna', screen: false });
        assert.equal(layout.tiles.length, MAX_TILES);
        assert.ok(!layout.tiles.some((tile) => tile.video === 'h:anna'), 'the speaker not twice');
        assert.deepEqual(layout.videos, { cameras: ['h:anna', 'h:0', 'h:1', 'h:2', 'h:3'], screen: null }, 'the speaker first');
        assert.equal(layout.line, null);
    },

    'the layout: the Stage says call or presentation beside the old scene, an empty call hides, the Broadcast says nothing': () => {
        const call = stageLayout({ stage: deepFreeze(stage({ layout: 'call' })), video: IN_HALL });
        assert.equal(call.layout, 'call');
        assert.equal(call.scene, 'host', 'the pages of the release before draw the call as the host scene');
        assert.deepEqual(call.main, { kind: 'video', video: 'h:anna', screen: false });
        assert.equal(call.empty, false);

        const nobody = stageLayout({ stage: deepFreeze(stage({ scene: null, layout: 'call', speaker: null, cameras: [] })), video: IN_HALL });
        assert.equal(nobody.show, false);
        assert.equal(nobody.empty, true);
        assert.deepEqual(nobody.videos, { cameras: [], screen: null });

        const slide = stageLayout({ stage: deepFreeze(stage({ scene: 'presentation', layout: 'presentation', slide: SLIDE })), video: IN_HALL });
        assert.equal(slide.layout, 'presentation');
        assert.equal(slide.main.kind, 'slide');

        const broadcast = stageLayout({ stage: deepFreeze(stage()), video: IN_HALL });
        assert.equal(broadcast.layout, null);
        assert.equal(stageLayout({ stage: deepFreeze(stage({ layout: 'grid' })), video: IN_HALL }).layout, null, 'a word of a later release is no layout');
        assert.equal(stageLayout({ stage: deepFreeze(stage({ scene: null })) }).empty, false, 'nothing on the Broadcast is not an empty call');
    },

    'the layout: people on the stage stand beside the hosts, at most four, never on a break': () => {
        const guests = Array.from({ length: 6 }, (_, i) => ({ kind: 'participant', id: `id-${i}`, video: `p:${i}` }));
        const layout = stageLayout({ stage: deepFreeze(stage({ cameras: [HOST, CO_HOST], spotlight: [{ kind: 'participant', id: 'x', video: null }, ...guests] })), video: IN_HALL });
        // Two hosts are the pair (co-host stage): both in the main part, the guests after them
        assert.equal(layout.main.kind, 'pair');
        assert.deepEqual(layout.tiles, [0, 1, 2, 3].map((i) => ({ key: `participant:p:${i}`, video: `p:${i}`, guest: true })), 'a guest without a camera left out, four guests');
        const one = stageLayout({ stage: deepFreeze(stage({ cameras: [HOST, CO_HOST, { kind: 'host', video: 'h:cid' }], spotlight: guests })), video: IN_HALL });
        assert.deepEqual(one.tiles.map((tile) => tile.video), ['h:ben', 'h:cid', 'p:0', 'p:1', 'p:2', 'p:3'], 'three hosts: the others first, then the guests');
        assert.deepEqual(layout.videos.cameras, ['h:anna', 'h:ben', 'p:0', 'p:1', 'p:2', 'p:3']);
        // Whose table nobody may see yet (a round without the box picture): heard, no tile and no picture asked for
        const kept = stageLayout({ stage: deepFreeze(stage({ cameras: [HOST, CO_HOST], spotlight: [{ ...guests[0], cameraOff: true }, guests[1]] })), video: IN_HALL });
        assert.deepEqual(kept.tiles.map((tile) => tile.video), ['p:1']);
        assert.deepEqual(kept.videos.cameras, ['h:anna', 'h:ben', 'p:1']);
        assert.deepEqual(kept.heard, [{ key: 'participant:p:0', id: 'id-0', video: 'p:0' }], 'named beside the picture instead');
        assert.deepEqual(layout.heard, [], 'whoever is seen has their name on the picture');
        const off = (scene, video) => stageLayout({ stage: stage({ scene, slide: SLIDE, spotlight: [{ ...guests[0], cameraOff: true }, { ...guests[1], video: null, hidden: true, cameraOff: true }] }), video }).heard.map((one) => one.video);
        assert.deepEqual(['host', 'presentation', 'results', 'live', 'break'].map((scene) => off(scene, IN_HALL).length), [1, 1, 1, 1, 0], 'wherever their voice is, a blocked one nowhere');
        assert.deepEqual([off('host', null), off('results', { inHall: false, unreachable: true })], [[], []], 'no video, no voices');
        const pause = stageLayout({ stage: stage({ scene: 'break', spotlight: guests }), video: IN_HALL });
        assert.deepEqual(pause.tiles, []);
    },

    'the layout (a phone of before the Stage): a guest standing alone on the Stage - live, scene host, no host, no speaker - is shown': () => {
        const alone = stageLayout({ stage: deepFreeze(stage({ speaker: null, cameras: [], spotlight: [{ kind: 'participant', id: 'x', video: 'p:olivia' }] })), video: IN_HALL });
        assert.ok(alone.tiles.some((tile) => tile.video === 'p:olivia') || alone.main?.video === 'p:olivia', 'the guest has a picture');
        assert.deepEqual(alone.videos.cameras, ['p:olivia']);
    },

    // §12.2/§12.3 (sandbox walk): a guest was a small picture under the logo, or outside the box on the hosts' preview
    'the call (stage_call.js): with a guest on the Stage everybody is an equal tile - hosts first, then the guests; a slide or no guest keeps the layout': () => {
        const guest = { kind: 'participant', id: 'x', video: 'p:olivia' };
        const alone = callView(stageLayout({ stage: deepFreeze(stage({ layout: 'call', speaker: null, cameras: [], spotlight: [guest] })), video: IN_HALL }));
        assert.deepEqual(alone.main, { kind: 'call', people: [{ key: 'participant:p:olivia', video: 'p:olivia', guest: true }] }, 'a guest alone: no logo, no host needed');
        assert.deepEqual([alone.tiles, alone.videos], [[], { cameras: ['p:olivia'], screen: null }]);
        const one = callView(stageLayout({ stage: deepFreeze(stage({ layout: 'call', spotlight: [guest] })), video: IN_HALL }));
        assert.deepEqual(one.main.people.map((person) => person.video), ['h:anna', 'p:olivia']);
        const pair = callView(stageLayout({ stage: deepFreeze(stage({ layout: 'call', cameras: [CO_HOST, HOST], spotlight: [guest, { kind: 'participant', id: 'y', video: 'p:pia' }] })), video: IN_HALL }));
        assert.deepEqual(pair.main.people.map((person) => person.video), ['h:anna', 'h:ben', 'p:olivia', 'p:pia']);
        // The guest's own phone: the others only - the hall never sends a page its own camera, so no empty slot beside the host
        const own = callView(stageLayout({ stage: deepFreeze(stage({ layout: 'call', spotlight: [guest] })), video: IN_HALL }), { without: 'p:olivia' });
        assert.deepEqual([own.main.people.map((person) => person.video), own.videos.cameras], [['h:anna'], ['h:anna']]);
        const ownAlone = callView(stageLayout({ stage: deepFreeze(stage({ layout: 'call', speaker: null, cameras: [], spotlight: [guest] })), video: IN_HALL }), { without: 'p:olivia' });
        assert.deepEqual(ownAlone.main, { kind: 'call', people: [] }, 'alone on the stage: their own phone shows the results, no tile of themselves');
        assert.equal(callView(stageLayout({ stage: deepFreeze(stage({ layout: 'call' })), video: IN_HALL })), null, 'no guest: the host big as before');
        assert.equal(callView(stageLayout({ stage: deepFreeze(stage({ layout: 'presentation', scene: 'presentation', slide: { id: 's', url: '/s.png' }, spotlight: [guest] })), video: IN_HALL })), null, 'a slide: the presentation');
        assert.equal(callView(stageLayout({ stage: deepFreeze(stage({ layout: null, spotlight: [guest] })), video: IN_HALL })), null, 'the Broadcast is not a call');
    },

    'the panel: a guest on the Stage draws the call with its results beside it - the board read, no "be right back"': async () => {
        const answer = { stage: stage({ layout: 'call', speaker: null, cameras: [], spotlight: [{ kind: 'participant', id: 'x', video: 'p:olivia' }] }), voices: ['p:olivia'] };
        const { panel, element, video, log } = await mounted({ answers: [answer], boards: [{ rows: [] }] });
        const card = element.find(byClass('compete-live-stage'));
        assert.equal(card.dataset.main, 'call');
        assert.equal(element.find(byClass('compete-live-stage__live')).dataset.hosts, '1');
        assert.deepEqual(video.last().cameras, ['p:olivia']);
        assert.deepEqual(video.last().voices, ['p:olivia'], 'the answer\'s voices are what the page plays');
        assert.ok(log.boards >= 1, 'the results beside the call');
        assert.equal(element.find((node) => node.textContent === 'stage_host_away' || node.textContent === 'stage_break'), null);
        panel.unmount();
    },

    'the words over the logo: "The stage is empty" with nobody on it, never "the hosts are speaking" for a guest alone the page can\'t show': async () => {
        const empty = await mounted({ answers: [{ stage: stage({ layout: 'call', scene: null, live: false, speaker: null, cameras: [], logo: '/logo.png' }) }] });
        const card = empty.element.find(byClass('compete-live-stage'));
        assert.equal(card.hidden, false, 'the empty Stage shows');
        assert.ok(empty.element.find((node) => node.textContent === 'stage_empty'));
        assert.ok(empty.element.find(byClass('compete-live-stage__logo')));
        empty.panel.unmount();

        const away = await mounted({
            video: fakeVideo({ status: { inHall: false, unreachable: false, videoRole: false } }),
            answers: [{ stage: stage({ layout: 'call', speaker: null, cameras: [], spotlight: [{ kind: 'participant', id: 'x', video: 'p:olivia' }] }) }],
        });
        assert.ok(away.element.find((node) => node.textContent === 'stage_people_on'));
        assert.equal(away.element.find((node) => node.textContent === 'stage_on_air' || node.textContent === 'stage_break'), null);
        away.panel.unmount();

        // Never "Someone" for the reader: standing there alone, their own page says it is them
        const alone = setUpPanel({
            video: fakeVideo({ status: { inHall: false, unreachable: false, videoRole: false } }),
            answers: [{ stage: stage({ layout: 'call', speaker: null, cameras: [], guests: ['abc'], spotlight: [{ kind: 'participant', id: 'ABC', video: 'p:own' }] }), me: { invite: null, audience: 1 } }],
        });
        alone.context.participantId = 'abc';
        alone.context.tc = (key, count) => `${key}:${count}`;
        alone.panel.mount(alone.element, alone.context);
        await alone.timers.advance(0);
        assert.ok(alone.element.find((node) => node.textContent === 'stage_only_you'), 'their own page: "You\'re the only one on the stage"');
        assert.equal(alone.element.find((node) => node.textContent === 'stage_people_on'), null, 'never "Someone" for themselves');
        alone.panel.unmount();

        // 2026-12-24 walk: in the hall the Stage is a call - their own page draws nobody there, so the call says it itself
        const inCall = setUpPanel({
            answers: [{ stage: stage({ layout: 'call', speaker: null, cameras: [], guests: ['abc'], spotlight: [{ kind: 'participant', id: 'ABC', video: 'p:own' }] }), me: { invite: null, audience: 1 } }],
        });
        inCall.context.participantId = 'abc';
        inCall.context.tc = (key, count) => `${key}:${count}`;
        inCall.panel.mount(inCall.element, inCall.context);
        await inCall.timers.advance(0);
        const callCard = inCall.element.find((node) => String(node.className ?? '').includes('compete-live-stage') && node.dataset?.main !== undefined);
        assert.equal(callCard?.dataset.main, 'call', 'the call, as on a real phone');
        const aloneLine = inCall.element.find((node) => String(node.className ?? '').includes('compete-live-stage__alone'));
        assert.equal(aloneLine?.textContent, 'stage_only_you');
        assert.equal(aloneLine?.hidden, false, '"You\'re the only one on the stage" where the cameras would be');
        inCall.panel.unmount();
    },

    // Coordinator after the walk of #1398: a device that never got ready can't go on air - never "everyone sees you" there
    'a device that can\'t go on air (never "I\'m ready" here): the prompt says why, no Join, "Not now" frees the place; a pair\'s Done device keeps Join': async () => {
        const invited = { stage: stage(), me: { invite: 'inv-1', audience: 3 } };
        const notReady = fakeVideo();
        notReady.canStand = () => false;
        const setup = setUpPanel({ answers: [invited, { stage: { status: 'declined' } }], video: notReady });
        setup.context.participantId = 'abc';
        setup.panel.mount(setup.element, setup.context);
        await setup.timers.advance(0);
        const prompt = setup.element.find((node) => node.className === 'compete-stage-prompt');
        const buttons = () => prompt.find((node) => node.className === 'compete-stage-prompt__actions').children.map((node) => node.textContent);
        assert.equal(prompt.find((node) => node.className === 'compete-stage-prompt__truth').textContent, 'stage_camera_not_ready', 'the line, never the truth');
        assert.deepEqual(buttons(), ['stage_not_now'], 'no Join');
        prompt.find((node) => node.className === 'compete-stage-prompt__actions').children[0].fire('click');
        await setup.timers.advance(0);
        assert.ok(setup.log.urls.some((url) => url.endsWith('/stage/answer')), '"Not now" answers');
        setup.panel.unmount();

        // Not known yet (no plan): Join - the server refuses what nobody could see
        const unknown = fakeVideo();
        unknown.canStand = () => null;
        const early = setUpPanel({ answers: [invited], video: unknown });
        early.context.participantId = 'abc';
        early.panel.mount(early.element, early.context);
        await early.timers.advance(0);
        assert.deepEqual(early.element.find((node) => node.className === 'compete-stage-prompt__actions').children.map((node) => node.textContent), ['stage_join', 'stage_not_now']);
        early.panel.unmount();

        // A pair's Done device has no camera role, its filming device goes out for it: Join stays
        const controlsVideo = fakeVideo();
        controlsVideo.canStand = () => false;
        const controls = setUpPanel({ answers: [invited], video: controlsVideo, look: 'controls' });
        controls.context.participantId = 'abc';
        controls.panel.mount(controls.element, controls.context);
        await controls.timers.advance(0);
        const controlsPrompt = controls.element.find((node) => node.className === 'compete-stage-prompt');
        assert.deepEqual(controlsPrompt.find((node) => node.className === 'compete-stage-prompt__actions').children.map((node) => node.textContent), ['stage_join', 'stage_not_now']);
        assert.match(controlsPrompt.find((node) => node.className === 'compete-stage-prompt__truth').textContent, /^stage_truth/);
        controls.panel.unmount();
    },

    'a pair\'s phone without a part in the video: "Watch the stage here" by one tap, never by itself; it ends with the panel': async () => {
        const video = fakeVideo({ status: { inHall: false, unreachable: false, videoRole: false } });
        const watched = [];
        video.watchStage = (on) => watched.push(on);
        video.stageWatchOffered = () => true;
        const { panel, element } = await mounted({ video });
        const offer = element.find(byClass('compete-live-stage__watch'));
        assert.equal(offer.hidden, false, 'offered while the stage is live');
        assert.deepEqual(watched, [], 'never by itself');
        offer.find((node) => node.tagName === 'button' && node.textContent === 'stage_watch_here').fire('click');
        assert.deepEqual(watched, [true]);
        panel.unmount();
        assert.deepEqual(watched, [true, false], 'the stage gone: the phone leaves the hall again');

        const words = (root) => root.find(byClass('compete-live-stage__watch-words'));
        const partner = await mounted({ video });
        assert.equal(words(partner.element).hidden, false, 'a partner\'s phone: the line says where the stage shows');
        partner.panel.unmount();

        // A simple timer's own phone in the lobby (A4): the same tap, no line about a partner's phone
        const lobbyVideo = fakeVideo({ status: { inHall: false, unreachable: false, videoRole: false } });
        lobbyVideo.watchStage = (on) => watched.push(on);
        lobbyVideo.stageWatchOffered = () => true;
        lobbyVideo.stageWatchInLobby = () => true;
        const lobby = await mounted({ video: lobbyVideo });
        assert.equal(lobby.element.find(byClass('compete-live-stage__watch')).hidden, false);
        assert.equal(words(lobby.element).hidden, true);
        lobby.panel.unmount();

        const camera = await mounted({});
        assert.equal(camera.element.find(byClass('compete-live-stage__watch')).hidden, true, 'a page with its part in the video: nothing offered');
        camera.panel.unmount();
    },

    'a Stage this page may not see (a draft\'s): its voices are offered by the hosts\' row - never for a Stage it sees, nor while the server counts them as solving': async () => {
        const voices = ['h:anna'];

        for (const [answer, unseen, live] of [
            [{ stage: null, live: true, voices }, true, true],
            [{ stage: null, live: false, voices: [] }, false, false],
            [{ stage: null }, false, false],
            // A published event just after Done, the tap still on its way to the server
            [{ stage: null, refused: 'still_solving', live: true, voices }, false, true],
            [{ stage: null, refused: 'removed' }, false, false],
            [{ stage: stage(), live: true, voices }, false, true],
        ]) {
            const { panel, element, video, log } = await mounted({ answers: [answer] });
            const why = JSON.stringify(answer);
            assert.equal(video.last().unseen, unseen, why);
            assert.equal(video.last().live, live, why);
            assert.equal(log.reads.length, 1, 'no read more');

            if (answer.stage === null) {
                assert.equal(element.find(byClass('compete-live-stage')).hidden, true, 'no card, no picture, no name');
                assert.deepEqual([video.last().cameras, video.last().screen, video.last().puzzles], [[], null, []]);
            }

            panel.unmount();
            assert.notEqual(video.last()?.unseen, true, 'gone with the panel');
        }
    },

    'a guest\'s own place: asked until answered or said "Not now", on the stage by the server\'s list': () => {
        assert.equal(guestPlace(null, 'abc'), null);
        assert.deepEqual(guestPlace({ stage: { guests: [] }, me: { invite: 'inv-1' } }, 'abc'), { kind: 'asked', inviteId: 'inv-1' });
        assert.equal(guestPlace({ stage: { guests: [] }, me: { invite: 'inv-1' } }, 'abc', new Set(['inv-1'])), null, 'Not now: not asked again by the same invitation');
        assert.deepEqual(guestPlace({ stage: { guests: ['abc'] }, me: { invite: null } }, 'ABC'), { kind: 'on' });
        assert.equal(guestPlace({ stage: null, refused: 'still_solving' }, 'abc'), null, 'solving: nothing of the stage');
    },

    'the layout: exactly two hosts with a picture are two equal tiles in one order - who joined last or speaks moves neither': () => {
        const pair = { kind: 'pair', hosts: [{ key: 'host:h:anna', video: 'h:anna' }, { key: 'host:h:ben', video: 'h:ben' }] };
        const layout = stageLayout({ stage: deepFreeze(stage({ cameras: [HOST, CO_HOST] })), video: IN_HALL });
        assert.deepEqual([layout.main, layout.tiles, layout.line], [pair, [], null]);
        assert.deepEqual(layout.videos, { cameras: ['h:anna', 'h:ben'], screen: null });
        // Ben joined last (the server puts him first, his the speaker): the same two tiles in the same places
        const swapped = stageLayout({ stage: stage({ speaker: CO_HOST, cameras: [CO_HOST, HOST] }), video: IN_HALL });
        assert.deepEqual([swapped.main, swapped.videos], [pair, layout.videos]);

        // Three: the speaker big again, the others beside
        const three = stageLayout({ stage: stage({ cameras: [HOST, CO_HOST, { kind: 'host', video: 'h:cid' }] }), video: IN_HALL });
        assert.deepEqual([three.main.kind, three.tiles.map((tile) => tile.video)], ['video', ['h:ben', 'h:cid']]);
        // One of the two without a picture (camera off, coming back) or blocked by this viewer: the speaker's rule
        const off = stageLayout({ stage: stage({ cameras: [HOST, { ...CO_HOST, cameraOff: true }] }), video: IN_HALL });
        assert.deepEqual([off.main, off.tiles], [{ kind: 'video', video: 'h:anna', screen: false }, []]);
        const away = stageLayout({ stage: stage({ speaker: { ...HOST, away: true }, cameras: [{ ...HOST, away: true }, CO_HOST] }), video: IN_HALL });
        assert.deepEqual(away.main, { kind: 'person', video: 'h:anna', away: true });
        const blocked = stageLayout({ stage: stage({ cameras: [HOST, HIDDEN] }), video: IN_HALL });
        assert.deepEqual([blocked.main.kind, blocked.tiles], ['video', []]);

        // A shared screen or a slide keeps the main part, the two small beside it; Live and the break as ever
        const screen = stageLayout({ stage: stage({ scene: 'presentation', screen: CO_HOST, cameras: [HOST, CO_HOST] }), video: IN_HALL });
        // (the sharer's camera shares the screen's id: not received twice - as with one host)
        assert.deepEqual([screen.main, screen.tiles.map((tile) => tile.video)], [{ kind: 'video', video: 'h:ben', screen: true }, ['h:anna']]);
        const slide = stageLayout({ stage: stage({ scene: 'presentation', slide: SLIDE, cameras: [HOST, CO_HOST] }), video: IN_HALL });
        assert.deepEqual([slide.main.kind, slide.tiles.length], ['slide', 2]);
        const live = stageLayout({ stage: stage({ scene: 'live', cameras: [HOST, CO_HOST] }), video: IN_HALL });
        assert.deepEqual([live.main, live.tiles.length], [{ kind: 'live' }, 2]);
        assert.deepEqual(stageLayout({ stage: stage({ scene: 'break', cameras: [HOST, CO_HOST] }), video: IN_HALL }).tiles, []);
        // Presentation with nothing to present is the Host scene: the pair
        assert.deepEqual(stageLayout({ stage: stage({ scene: 'presentation', cameras: [HOST, CO_HOST] }), video: IN_HALL }).main, pair);

        // Video down: the logo with the line, nothing received
        const down = stageLayout({ stage: stage({ cameras: [HOST, CO_HOST] }), video: null });
        assert.deepEqual([down.main, down.line, down.videos.cameras], [{ kind: 'logo' }, 'video_down', []]);
    },

    'the panel: two hosts are one box of both tiles in the main part, no single name under them; three bring the caption back': async () => {
        const names = { 'h:anna': 'Anna Host', 'h:ben': 'Ben Commentator', 'h:cid': 'Cid' };
        const two = await mounted({ names, answers: [{ stage: stage({ speaker: CO_HOST, cameras: [CO_HOST, HOST] }) }] });
        const card = two.element.find(byClass('compete-live-stage'));
        const main = two.element.find(byClass('compete-live-stage__main'));
        assert.equal(card.dataset.main, 'pair');
        assert.equal(main.children[0], two.video.last().container, 'both tiles in the page\'s video box, in the main part');
        assert.deepEqual(two.video.last().cameras, ['h:anna', 'h:ben'], 'the pair\'s order for the page\'s video too');
        assert.equal(two.element.find(byClass('compete-live-stage__caption')).hidden, true);
        assert.equal(two.element.find(byClass('compete-live-stage__tiles')).children.length, 0);
        two.panel.unmount();

        const three = await mounted({ names, answers: [{ stage: stage({ cameras: [HOST, CO_HOST, { kind: 'host', video: 'h:cid' }] }) }] });
        assert.equal(three.element.find(byClass('compete-live-stage')).dataset.main, '');
        const caption = three.element.find(byClass('compete-live-stage__caption'));
        assert.deepEqual([caption.hidden, caption.textContent], [false, 'Anna Host']);
        three.panel.unmount();

        // A host turns the camera off (pair → one speaker): the card keeps its height HEIGHT_HOLD_MS, then eases back
        const turning = await mounted({ names, answers: [{ stage: stage({ cameras: [CO_HOST, HOST] }) }, { stage: stage({ cameras: [HOST, { ...CO_HOST, cameraOff: true }] }) }] });
        const box = turning.element.find(byClass('compete-live-stage'));
        box.style = {};
        box.getBoundingClientRect = () => ({ height: 419.6 });
        turning.panel.received({ type: STAGE_MESSAGE });
        await turning.timers.advance(MIN_BETWEEN_READS_MS + SPREAD_MS);
        assert.equal(box.dataset.main, '');
        assert.equal(box.style.minHeight, '420px', 'the lobby under the stage does not jump');
        await turning.timers.advance(HEIGHT_HOLD_MS);
        assert.equal(box.style.minHeight, '0px', 'then its own height, eased by CSS');
        turning.panel.unmount();
        assert.equal(turning.timers.size(), 0, 'nothing left waiting after unmount');
    },

    'the analysers (streamAnalysers): the page\'s context read at every measure - the one a later tap made is measured in, its own then closed, the page\'s never': () => {
        const made = [];
        class FakeContext {
            constructor(peak) {
                this.peak = peak;
                this.state = 'running';
                this.closed = false;
                this.sources = 0;
                made.push(this);
            }

            createMediaStreamSource() {
                this.sources++;

                return { connect: () => {}, disconnect: () => {} };
            }

            createAnalyser() {
                return { fftSize: 0, getByteTimeDomainData: (samples) => samples.fill(128 + this.peak) };
            }

            resume() { return Promise.resolve(); }

            close() { this.closed = true; return Promise.resolve(); }
        }
        const stream = { getAudioTracks: () => [{}] };
        let page = null;
        const analysers = streamAnalysers({ AudioContext: class extends FakeContext { constructor() { super(0); } }, context: () => page });

        assert.equal(analysers.level(stream), 0, 'before the tap: a context of its own (silent here)');
        assert.equal(made.length, 1);
        page = new FakeContext(64);
        assert.equal(analysers.level(stream), 1, 'the page\'s context now: measured in it');
        assert.equal(page.sources, 1);
        assert.equal(made[0].closed, true, 'its own context let go');
        analysers.level(stream);
        assert.equal(page.sources, 1, 'the same nodes while the context stays');
        analysers.close();
        assert.equal(page.closed, false, 'the page\'s context is never closed here');
        assert.equal(streamAnalysers({ AudioContext: null, context: () => null }).level(stream), 0);
    },

    'who speaks (voice_activity.js): by the level of the voices played, held over the gaps between words, measured only while somebody is followed': async () => {
        const timers = fakeTimers();
        const levels = new Map();
        const log = { forgot: [], closed: 0, changes: [] };
        const activity = new VoiceActivity({
            createAnalysers: () => ({ level: (stream) => levels.get(stream.track) ?? 0, forget: (stream) => log.forgot.push(stream.track), close: () => { log.closed += 1; } }),
            makeStream: (track) => ({ track }),
            timers,
            onChange: (speaking) => log.changes.push([...speaking]),
        });
        const [anna, ben] = ['mic-anna', 'mic-ben'];
        activity.follow([{ key: 'h:anna', track: anna }, { key: 'h:ben', track: ben }, { key: 'h:ben', track: 'twice' }, { key: '', track: 'nobody' }]);
        assert.deepEqual([...activity.speaking()], []);

        levels.set(anna, 0.4);
        await timers.advance(LEVEL_EVERY_MS);
        assert.deepEqual(log.changes, [['h:anna']]);
        // A gap between words keeps the ring; a longer silence takes it - then Ben speaks
        levels.set(anna, 0);
        await timers.advance(SPEAKING_FOR_MS - LEVEL_EVERY_MS);
        assert.deepEqual([...activity.speaking()], ['h:anna']);
        levels.set(ben, 0.3);
        await timers.advance(SPEAKING_FOR_MS);
        assert.deepEqual([...activity.speaking()], ['h:ben']);
        assert.ok(log.changes.length <= 4, 'told only when the set changes');

        // Ben's voice goes (off air, he left): let go at once, nothing measured while nobody is followed
        activity.follow([{ key: 'h:anna', track: anna }]);
        assert.deepEqual([log.forgot, [...activity.speaking()]], [[ben], []]);
        activity.follow([]);
        assert.equal(timers.size(), 0, 'no timer without a voice');
        activity.stop();
        assert.equal(log.closed, 1);
        activity.follow([{ key: 'h:anna', track: anna }]);
        assert.equal(timers.size(), 0, 'stopped for good');
    },

    'the layout: a host the viewer blocked has no picture and no tile': () => {
        const layout = stageLayout({ stage: stage({ speaker: HIDDEN, cameras: [HIDDEN, CO_HOST] }), video: IN_HALL });
        assert.deepEqual(layout.main, { kind: 'logo' });
        assert.deepEqual(layout.tiles, [{ key: 'host:h:ben', video: 'h:ben' }]);
        assert.deepEqual(layout.videos.cameras, ['h:ben']);
        assert.ok(!JSON.stringify(layout).includes('hidden'));

        // Hidden wins even over an id: never a picture of them
        const withId = stageLayout({ stage: stage({ speaker: { ...HOST, hidden: true }, cameras: [{ ...HOST, hidden: true }] }), video: IN_HALL });
        assert.deepEqual([withId.main, withId.tiles, withId.videos.cameras], [{ kind: 'logo' }, [], []]);
    },

    'the layout: Presentation shows the shared screen before the slide, the slide without any video': () => {
        const screen = stageLayout({ stage: stage({ scene: 'presentation', screen: CO_HOST, slide: SLIDE, cameras: [] }), video: IN_HALL });
        assert.deepEqual(screen.main, { kind: 'video', video: 'h:ben', screen: true });
        assert.deepEqual(screen.videos, { cameras: [], screen: 'h:ben' });

        const slide = stageLayout({ stage: stage({ scene: 'presentation', slide: SLIDE, cameras: [] }), video: null });
        assert.deepEqual(slide.main, { kind: 'slide', slide: { id: 'slide-1', url: SLIDE.url, width: 1920, height: 1080 } });
        assert.equal(slide.line, null, 'a slide needs no video: no line');
        assert.deepEqual(slide.videos, { cameras: [], screen: null });

        const blockedScreen = stageLayout({ stage: stage({ scene: 'presentation', screen: HIDDEN, slide: SLIDE, cameras: [] }), video: IN_HALL });
        assert.equal(blockedScreen.main.kind, 'slide', 'a blocked host\'s screen is not shown');
    },

    'the layout: video down - the slide, the results and the break go on, with the line; a camera becomes the logo': () => {
        for (const video of [null, { inHall: false, unreachable: false }, { inHall: true, unreachable: true }]) {
            const host = stageLayout({ stage: stage({ logo: 'https://img.test/logo.png' }), video });
            assert.deepEqual(host.main, { kind: 'logo' });
            assert.equal(host.line, 'video_down');
            assert.equal(host.logo, 'https://img.test/logo.png');
            assert.deepEqual(host.videos, { cameras: [], screen: null });

            const slide = stageLayout({ stage: stage({ scene: 'presentation', slide: SLIDE }), video });
            assert.equal(slide.main.kind, 'slide');
            assert.equal(slide.line, 'video_down', 'the host\'s small camera cannot show');
            assert.deepEqual(slide.tiles, []);
        }

        // A page with no part in the video (a pair's phone that only follows): the logo, never the line - nothing is down
        // there. A camera device still joining (no hall yet, a part in it) and an unreachable server keep the line
        const follower = stageLayout({ stage: stage({ logo: 'https://img.test/logo.png' }), video: { inHall: false, unreachable: false, noPart: true } });
        assert.deepEqual([follower.show, follower.main, follower.line, follower.videos], [true, { kind: 'logo' }, null, { cameras: [], screen: null }]);
        const followerSlide = stageLayout({ stage: stage({ scene: 'presentation', slide: SLIDE }), video: { inHall: false, unreachable: false, noPart: true } });
        assert.deepEqual([followerSlide.main.kind, followerSlide.tiles, followerSlide.line], ['slide', [], null]);
        assert.equal(stageLayout({ stage: stage(), video: { inHall: false, unreachable: false, noPart: false } }).line, 'video_down');
        assert.equal(stageLayout({ stage: stage(), video: { inHall: false, unreachable: true, noPart: false } }).line, 'video_down');

        assert.equal(stageLayout({ stage: stage({ scene: 'results', cameras: [] }), video: null }).line, null);
        const pause = stageLayout({ stage: stage({ scene: 'break' }), video: null });
        assert.deepEqual([pause.main, pause.tiles, pause.line], [{ kind: 'break' }, [], null], 'the break shows no cameras');
    },

    'the layout: Off air shows nothing of the hosts; no stage shows nothing': () => {
        const off = stageLayout({ stage: stage({ scene: null, live: false, speaker: null, cameras: [], quiet: ['h:anna', 'h:ben'] }), video: IN_HALL });
        assert.equal(off.show, false);
        assert.deepEqual(off.videos, { cameras: [], screen: null });
        assert.equal(stageLayout({ stage: null }).show, false);
        assert.equal(stageLayout().show, false);
        assert.equal(stageLayout({ stage: 'nonsense' }).show, false);
    },

    'the layout: every source is a typed reference - a venue camera is placed like a host, an unknown kind is skipped': () => {
        const venueCamera = { kind: 'camera', id: 'cam-1', video: 'c:hall-1' };
        const layout = stageLayout({ stage: stage({ cameras: [HOST, CO_HOST, venueCamera, { kind: 'drone', video: 'd:1' }, { video: 'x:1' }] }), video: IN_HALL });
        assert.deepEqual(layout.tiles, [{ key: 'host:h:ben', video: 'h:ben' }, { key: 'camera:c:hall-1', video: 'c:hall-1' }]);
        // A host and a venue camera are no pair (host + co-host only): the camera stays the host's small tile
        const two = stageLayout({ stage: stage({ cameras: [HOST, venueCamera, { kind: 'drone', video: 'd:1' }, { video: 'x:1' }] }), video: IN_HALL });
        assert.deepEqual(two.tiles, [{ key: 'camera:c:hall-1', video: 'c:hall-1' }]);
        assert.equal(two.main.kind, 'video');
        const participant = stageLayout({ stage: stage({ speaker: { kind: 'participant', id: 'p1', video: 'p:p1' }, cameras: [] }), video: IN_HALL });
        assert.deepEqual(participant.main, { kind: 'video', video: 'p:p1', screen: false });
    },

    'Start\'s words (stage_start.js): always "Go live", "Go live again" when something comes back; the co-host line only before joining one host': () => {
        const at = (hostsOnAir, me = false) => othersOnAir({ hostsOnAir, me: { onAir: me } });
        assert.equal(startWord(), 'start');
        assert.equal(startWord({ back: { known: true, muted: true } }), 'back_on_air');
        // On the stage already (this tab or another): nobody to join
        assert.equal(at(2, true), 0);
        assert.equal(at(2), 2);
        assert.equal(othersOnAir(null), 0);

        assert.equal(startLine({ others: 1 }), 'co_host_line');
        assert.equal(startLine({ others: 2 }), null, 'a third host: the speaker layout, no "side by side" promise');
        assert.equal(startLine({ others: 0 }), null);
        assert.equal(startLine({ others: 1, leftStage: true }), 'left_stage', 'after "Stop live": the competition goes on');
        assert.equal(startLine({ others: 1, withoutCamera: true }), 'camera_stays_off', 'without the camera last time: said before the tap');
        assert.equal(startLine({ others: 1, started: true }), null);
        // Back from a long while away (awayWatch.needsTap): the tap's own line, never the co-host's
        assert.equal(startLine({ others: 1, tapBack: true, started: true, back: { known: true, muted: false } }), 'back_on_air_as_it_was');
        assert.equal(startLine({ others: 1, back: { known: false, muted: true } }), 'back_on_air_muted');
        assert.equal(startLine({ started: true, cameraOff: true, others: 1 }), 'camera_is_off');
        assert.equal(startLine({ started: true, cameraOff: true, away: true }), null);
    },

    '"Go live" on the stage page (the real controller): joins the stage, "Go live again" never joins, a host on air from another tab is never joined twice': async () => {
        const { default: OnlineStageController } = await import('../assets/controllers/online_stage_controller.js');
        const host = (state, extra = {}) => {
            const acts = [];
            const media = [];
            const controller = Object.create(OnlineStageController.prototype);
            Object.assign(controller, {
                state,
                memory: null,
                leftStage: false,
                hidden: false,
                link: { retryNow: () => {} },
                linkStatus: 'connected',
                inRoom: true,
                awaited: null,
                guard: { rearm: () => {}, sync: () => {} },
                awayWatch: { needsTap: false, tap: async () => acts.push('tap') },
                publisher: { has: () => false, hold: async () => {}, start: async (options) => { media.push(options); return { ok: true }; } },
                micShouldBeMuted: () => true,
                showError: () => {},
                syncMicrophone: () => {},
                joinedWithSound: () => {},
                readOutputLabel: () => {},
                beat: () => {},
                render: () => {},
                renderStarting: () => {},
                actOnce: async (act) => acts.push(act),
            }, extra);

            return { controller, acts, media };
        };

        for (const hostsOnAir of [0, 1, 2]) {
            const { controller, acts, media } = host({ hostsOnAir, me: { onAir: false } });
            await controller.start();
            assert.deepEqual(acts, ['join'], `${hostsOnAir} on air: "Go live" joins the stage`);
            assert.equal(media[0].camera, true);
        }

        // Listed on air already (another tab, or the page before a reload): "Go live again" - join: false, nothing joined
        const elsewhere = host({ hostsOnAir: 2, me: { onAir: true } });
        assert.deepEqual(elsewhere.controller.comeBackNow(), { camera: true, muted: true, hidden: false, known: false });
        let asked = null;
        elsewhere.controller.startMedia = async (options) => { asked = options; };
        await elsewhere.controller.start();
        assert.deepEqual(asked, { camera: true, join: false }, 'comeBackNow() keeps join: false');

        // ... and even a joining start never joins twice while the state lists this host
        const listed = host({ hostsOnAir: 1, me: { onAir: true } });
        await listed.controller.startMedia({ camera: true, join: true });
        assert.deepEqual(listed.acts, [], 'already on the stage: no second join');

        // A remembered stage (the reload's memory): back as it was, not joined anew
        const remembered = host({ hostsOnAir: 1, me: { onAir: false } }, { memory: { camera: false, muted: false, hidden: true, known: true } });
        await remembered.controller.start();
        assert.deepEqual(remembered.acts, [], 'Go live again: join false');
        assert.equal(remembered.controller.hidden, true);

        // Back from a long while away: the tap only
        const away = host({ hostsOnAir: 1, me: { onAir: false } });
        away.controller.awayWatch.needsTap = true;
        await away.controller.start();
        assert.deepEqual(away.acts, ['tap']);
    },

    'the Stage page: "Back to the call" only while a slide is on, Share only with its switch (a screen shared stays stoppable)': async () => {
        const { slideOffShown, shareShown, default: OnlineStageController } = await import('../assets/controllers/online_stage_controller.js');
        assert.equal(slideOffShown({ stage: { layout: 'presentation', slide: { id: 's1' } } }), true);
        assert.equal(slideOffShown({ stage: { layout: 'call', slide: null } }), false);
        assert.equal(slideOffShown({ stage: { layout: 'presentation', slide: null } }), false, 'a shared screen: Stop sharing says it');
        assert.equal(slideOffShown({}), false);
        assert.equal(shareShown(true, false, { screenShare: false }), false, 'switch off: no Share');
        assert.equal(shareShown(true, false, { screenShare: true }), true);
        assert.equal(shareShown(true, true, { screenShare: false }), true, 'sharing when it went off: Stop sharing stays');
        assert.equal(shareShown(true, false, {}), true, 'an answer of before: as before');
        assert.equal(shareShown(false, false, { screenShare: true }), false, 'a browser that cannot share');

        const acts = [];
        const controller = Object.create(OnlineStageController.prototype);
        controller.act = (act) => acts.push(act);
        controller.slideOff();
        assert.deepEqual(acts, ['slide_off']);

        // Joining is going on air: the Stage page says so under "Go live" until the host is in
        const page = readFileSync(new URL('../templates/online_stage/page.html.twig', import.meta.url), 'utf8');
        assert.ok(page.indexOf('data-online-stage-target="start"') < page.indexOf('data-online-stage-target="publicLine"'));
        assert.match(page, /data-online-stage-target="publicLine">\{\{ 'online_stage\.me\.public_line'\|trans \}\}/);
        const source = readFileSync(new URL('../assets/controllers/online_stage_controller.js', import.meta.url), 'utf8');
        assert.match(source, /this\.publicLineTarget\.hidden = started \|\| back !== null;/);
    },

    'the hosts\' preview names a guest who is heard and not seen, and follows their voice (online_stage_controller.js)': async () => {
        const { default: OnlineStageController } = await import('../assets/controllers/online_stage_controller.js');
        const doc = globalThis.document;
        globalThis.document = fakeDocument();

        try {
            const followed = [];
            const placed = [];
            let loud = new Set();
            const microphone = { isMuted: false, track: { mediaStreamTrack: { id: 'mic-nora' } } };
            const controller = Object.assign(Object.create(OnlineStageController.prototype), {
                state: { guests: [{ participantId: 'NORA', muted: false }], me: { video: 'h:anna' } },
                people: { person: (video) => (video === 'p:nora' ? { name: 'Nora' } : null), host: () => null, onChange: () => () => {} },
                list: [{ kind: 'participant', identity: 'p:nora', microphone }],
                previewTarget: { after: (node) => placed.push(node) },
                hostTiles: new Map(),
                voiceActivity: { follow: (list) => followed.push(list.map(({ key }) => key)), speaking: () => loud },
                t: (key) => key,
            });
            const heard = [{ key: 'participant:p:nora', id: 'nora', video: 'p:nora' }, { key: 'participant:p:gone', id: 'gone', video: 'p:gone' }];
            controller.drawHeard(heard);
            controller.drawHostTiles();
            const pills = () => controller.heardRow.element.findAll(byClass('online-stage__heard-person'));
            assert.deepEqual(pills().map((pill) => pill.textContent), ['Nora']);
            assert.deepEqual(followed.at(-1), ['p:nora']);
            loud = new Set(['p:nora']);
            controller.drawSpeaking();
            assert.equal(pills()[0].classList.contains('is-speaking'), true);

            controller.state.guests[0].muted = true;
            controller.drawHeard(heard);
            assert.equal(pills()[0].textContent, 'Nora host_muted');
            assert.equal(pills()[0].classList.contains('is-speaking'), false);
            controller.drawHeard([]);
            assert.equal(controller.heardRow.element.hidden, true);
            assert.deepEqual(placed, [controller.heardRow.element], 'under the picture, placed once');
        } finally {
            globalThis.document = doc;
        }
    },

    'the layout is a pure function: no DOM, no session, no fetch, the same answer twice': () => {
        const source = readFileSync(new URL('../assets/online/stage_layout.js', import.meta.url), 'utf8').replace(/\/\*[\s\S]*?\*\/|\/\/.*$/gm, '');
        for (const word of ['document', 'window', 'fetch', 'localStorage', 'import ', 'Date', 'Math.random', 'setTimeout']) {
            assert.ok(!source.includes(word), word);
        }

        const input = deepFreeze(stage({ cameras: [HOST, CO_HOST] }));
        assert.deepEqual(stageLayout({ stage: input, video: IN_HALL }), stageLayout({ stage: input, video: IN_HALL }));
    },

    'the panel reads its own URL at once, draws the slide and hands the page\'s video what the layout shows': async () => {
        const { panel, element, log, video } = await mounted({ answers: [{ stage: stage({ scene: 'presentation', slide: SLIDE }) }] });
        assert.deepEqual(log.urls, ['/api/compete/TOKEN/stage']);
        assert.equal(panel.isShown(), true);
        const img = element.find(byClass('compete-live-stage__slide'));
        assert.equal(img.src, SLIDE.url);
        assert.equal(img.alt, 'stage_slide');
        assert.deepEqual([img.width, img.height], [1920, 1080]);
        const plan = video.last();
        assert.deepEqual([plan.cameras, plan.screen, plan.live], [['h:anna'], null, true]);
        assert.equal(plan.container, element.find(byClass('compete-live-stage__video')), 'the stage\'s own box');
        assert.equal(element.find(byClass('compete-live-stage__caption')).textContent, 'Anna Host', 'names from people only');
        assert.equal(element.find(byClass('compete-live-stage__line')).hidden, true);
        panel.unmount();
    },

    'a guest who is heard and not seen: a pill with their name under the picture, the ring by class alone, Muted, never one\'s own': async () => {
        const quiet = (id) => ({ kind: 'participant', id, video: `p:${id}`, cameraOff: true });
        const video = fakeVideo();
        const listeners = new Set();
        const options = [];
        video.onVoices = (listener, given) => {
            listeners.add(listener);
            options.push(given);

            return () => listeners.delete(listener);
        };
        const loud = (...ids) => listeners.forEach((listener) => listener({ stage: new Set(ids), lounge: [] }));
        const answer = (spotlight, muted = []) => ({ stage: stage({ layout: 'call', spotlight }), muted, me: { invite: null } });
        const names = { 'h:anna': 'Anna Host', 'nora': 'Nora', 'me': 'Me', 'ola': 'Ola' };
        const setup = setUpPanel({ video, names, answers: [answer([quiet('nora'), quiet('me'), quiet('gone')]), answer([quiet('nora')], ['p:nora']), answer([quiet('nora'), { ...quiet('ola'), cameraOff: false }]), answer([])] });
        setup.context.participantId = 'me';
        setup.panel.mount(setup.element, setup.context);
        await setup.timers.advance(0);
        const row = () => setup.element.find(byClass('compete-live-stage__heard'));
        const pills = () => setup.element.findAll(byClass('compete-live-stage__heard-person'));
        const again = async () => {
            setup.panel.received({ type: STAGE_MESSAGE });
            await setup.timers.advance(MIN_BETWEEN_READS_MS + SPREAD_MS);
        };
        const { card, tiles } = { card: setup.element.find(byClass('compete-live-stage')), tiles: setup.element.find(byClass('compete-live-stage__tiles')) };
        assert.deepEqual(pills().map((pill) => pill.textContent), ['Nora'], 'not the reader, not somebody without a name here');
        assert.equal(row().hidden, false);
        assert.equal(card.children.indexOf(row()), card.children.indexOf(tiles) + 1, 'under the picture');
        assert.deepEqual(setup.video.last().cameras, ['h:anna'], 'no picture of theirs is asked for');
        assert.deepEqual(options, [undefined], 'the stage\'s voices alone, asked for once');

        const [nora] = pills();
        const plans = video.calls.length;
        loud('p:nora');
        assert.equal(nora.classList.contains('is-speaking'), true);
        loud();
        assert.equal(nora.classList.contains('is-speaking'), false);
        assert.equal(video.calls.length, plans, 'a voice draws nothing anew');

        loud('p:nora');
        await again();
        assert.deepEqual(pills(), [nora], 'the same pill');
        assert.equal(nora.textContent, 'Nora stage_muted');
        assert.equal(nora.classList.contains('is-speaking'), false, 'muted: no ring');

        // Another guest with a picture: the call - the pill under its cameras, before the results
        await again();
        const live = setup.element.find(byClass('compete-live-stage__live'));
        assert.equal(row().parentNode, live);
        assert.equal(live.dataset.heard, '1');
        assert.equal(nora.classList.contains('is-speaking'), true, 'unmuted and still loud');

        await again();
        assert.equal(row().hidden, true);
        assert.equal(live.dataset.heard, '');
        setup.panel.unmount();
        assert.equal(listeners.size, 0);
    },

    'the panel: a blocked host has no name and no picture; the speaking host\'s picture is the page\'s video box': async () => {
        const blocked = await mounted({ answers: [{ stage: stage({ speaker: HIDDEN, cameras: [HIDDEN] }) }] });
        assert.equal(blocked.element.find(byClass('compete-live-stage__caption')).hidden, true);
        assert.ok(!blocked.element.textContent.includes('Anna'));
        assert.deepEqual(blocked.video.last().cameras, []);
        assert.equal(blocked.element.find(byClass('compete-live-stage__words')).textContent, 'stage_on_air');
        blocked.panel.unmount();

        const speaking = await mounted();
        const main = speaking.element.find(byClass('compete-live-stage__main'));
        assert.equal(main.children[0], speaking.video.last().container);
        speaking.panel.unmount();
    },

    'the panel: the speaker named in the pill loses the name in their own camera tile\'s corner, their shared screen and another host keep theirs': async () => {
        // Three hosts: two would be the pair, side by side without a pill (the co-host stage)
        const setup = setUpPanel({ answers: [{ stage: stage({ cameras: [HOST, CO_HOST, { kind: 'host', video: 'h:cid' }] }) }] });
        const { panel, element, timers } = setup;
        // The page's video adds its tiles whenever it likes: the panel watches its box
        const observers = [];
        element.ownerDocument.defaultView = {
            MutationObserver: class {
                constructor(callback) {
                    this.callback = callback;
                    this.on = false;
                    observers.push(this);
                }

                observe() {
                    this.on = true;
                }

                disconnect() {
                    this.on = false;
                }
            },
        };
        panel.mount(element, setup.context);
        await timers.advance(0);
        const box = element.find(byClass('compete-live-stage__video'));
        const caption = element.find(byClass('compete-live-stage__caption')).textContent;
        const tile = (key) => {
            const node = element.ownerDocument.createElement('div');
            node.className = 'compete-video-tile';
            node.setAttribute('data-tile', key);
            const label = element.ownerDocument.createElement('span');
            label.className = 'compete-video-tile-name';
            // The same name on both: whose tile it is goes by identity, never by a name
            label.textContent = caption;
            node.append(label);
            box.append(node);
            observers.filter((one) => one.on).forEach((one) => one.callback([]));

            return label;
        };
        // The speaker shares a screen too: that tile is theirs, but not their camera
        const screen = tile(`${HOST.video}:stage-screen`);
        const speaker = tile(`${HOST.video}:stage-camera`);
        const other = tile(`${CO_HOST.video}:stage-camera`);
        assert.equal(speaker.classList.contains('is-named-above'), true, 'named once, in the pill');
        assert.equal(other.classList.contains('is-named-above'), false, 'the other host keeps their name');
        assert.equal(speaker.parentNode.classList.contains('is-speaking'), false, 'the voice ring is the page video\'s, never the pill\'s');
        assert.equal(screen.classList.contains('is-named-above'), false, 'the shared screen keeps its corner label');
        panel.unmount();
        assert.equal(observers.some((one) => one.on), false, 'no watching after unmount');
        delete element.ownerDocument.defaultView;
    },

    'the panel reads again on the signal (paced), every POLL_MS anyway, and not on another panel\'s message': async () => {
        const { panel, log, timers } = await mounted({ answers: [{ stage: stage() }, { stage: stage({ scene: 'break' }) }] });
        assert.equal(log.reads.length, 1);
        panel.received({ type: 'online.board' });
        await timers.advance(MIN_BETWEEN_READS_MS + SPREAD_MS);
        assert.equal(log.reads.length, 1, 'the board moves the stage only in the results scene');

        panel.received({ type: STAGE_MESSAGE });
        await timers.advance(MIN_BETWEEN_READS_MS + SPREAD_MS);
        assert.equal(log.reads.length, 2);
        assert.ok(log.reads[1] - log.reads[0] >= MIN_BETWEEN_READS_MS);

        await timers.advance(POLL_MS);
        assert.ok(log.reads.length >= 3, 'a host who left for good falls back within a read');
        panel.unmount();
    },

    'the panel: after Done the stage comes back as soon as the server has the Done, and goes with its undo': async () => {
        // As on the page: the finished screen mounts the stage a moment before the Done is posted
        const solving = { stage: null, refused: 'still_solving' };
        const { panel, log, timers } = await mounted({ answers: [solving, { stage: stage() }, solving, { stage: stage() }] });
        panel.update({ round: { id: 'r-1' }, entry: { taps: 0 } });
        assert.equal(panel.isShown(), false);

        await timers.advance(1100);
        panel.saved();
        await timers.advance(0);
        assert.deepEqual(log.reads, [0, 1100], 'at once - not after MIN_BETWEEN_READS_MS or the poll');
        assert.equal(panel.isShown(), true);

        await timers.advance(200);
        panel.saved();
        await timers.advance(0);
        assert.equal(panel.isShown(), false, 'undone: away again');

        // A result arrives with the state (the host typed it): nothing of this page was posted
        panel.update({ round: { id: 'r-1' }, entry: { taps: 0, decidedByPerson: { seconds: 900 } } });
        await timers.advance(0);
        assert.equal(log.reads.length, 4);
        assert.equal(panel.isShown(), true);
        panel.update({ round: { id: 'r-1' }, entry: { taps: 0, decidedByPerson: { seconds: 900 } } });
        await timers.advance(0);
        assert.equal(log.reads.length, 4, 'the same state asks nothing');
        panel.unmount();
        panel.saved();
    },

    'the panel: a Done saved while a read is under way is read again right after it': async () => {
        let answer;
        const slow = new Promise((resolve) => { answer = resolve; });
        const { panel, log, timers } = await mounted({ answers: [{ stage: null, refused: 'still_solving' }, { stage: stage() }], slowReads: [slow] });
        panel.saved();
        panel.received({ type: STAGE_MESSAGE });
        answer();
        await flush();
        await flush();
        await timers.advance(0);
        assert.deepEqual(log.reads, [0, 0]);
        assert.equal(panel.isShown(), true);
        panel.unmount();
    },

    'the panel: refused as still solving, the board moving is a reason to ask': async () => {
        const { panel, log, timers } = await mounted({ answers: [{ stage: null, refused: 'still_solving' }, { stage: stage() }] });
        panel.received({ type: 'online.board' });
        await timers.advance(MIN_BETWEEN_READS_MS + SPREAD_MS);
        assert.equal(log.reads.length, 2);
        panel.unmount();
    },

    'the panel reads when the last host counts as gone - nobody is left to signal it - and polls no more than before': async () => {
        const { panel, log, timers } = await mounted({ answers: [{ stage: stage({ changesAtMs: 1_000_000 + 8000 }) }, { stage: stage({ changesAtMs: null }) }] });
        await timers.advance(8000 + CHANGE_READ_AFTER_MS + SPREAD_MS);
        assert.equal(log.reads.length, 2);
        assert.ok(log.reads[1] >= 8000 + CHANGE_READ_AFTER_MS, 'after the moment and the second the answer is kept');
        await timers.advance(POLL_MS - 1);
        assert.equal(log.reads.length, 2, 'the poll counts from the last answer');
        await timers.advance(SPREAD_MS);
        assert.equal(log.reads.length, 3);
        panel.unmount();
        assert.equal(timers.size(), 0);
    },

    'the panel: the results scene reads the board and draws only people it may name, at most RESULTS_ROWS': async () => {
        const names = { 'h:anna': 'Anna Host', a: 'Ada', b: 'Bo' };
        const rows = [
            { place: 1, ids: ['a'], state: 'official', seconds: 3723, pieces: null },
            { place: 2, ids: ['blocked'], state: 'official', seconds: 3800, pieces: null },
            { place: null, ids: ['b'], state: 'waiting', seconds: 3900, pieces: null },
            ...Array.from({ length: 20 }, (_, i) => ({ place: 4 + i, ids: ['b'], state: 'just_now', seconds: 4000, pieces: null })),
        ];
        const { panel, element, log } = await mounted({ names, answers: [{ stage: stage({ scene: 'results', cameras: [] }) }], boards: [{ rows }] });
        assert.equal(log.boards, 1);
        const items = element.findAll(byClass('compete-live-stage__result'));
        assert.equal(items.length, RESULTS_ROWS);
        assert.equal(items[0].textContent, '1Ada01:02:03', 'place, name, time');
        assert.equal(items[1].textContent, '4Bo01:06:40', 'the blocked one and a time waiting for a host are not drawn - places keep their numbers');
        assert.equal(element.find(byClass('compete-live-stage')).dataset.scene, 'results');
        panel.unmount();
    },

    'the panel: a name that arrives after the board draws its row': async () => {
        const known = new Map();
        let changed = () => {};
        const people = { host: () => null, personById: (id) => known.get(id) ?? null, onChange: (fn) => { changed = fn; return () => {}; } };
        const { panel, element } = await mounted({ people, answers: [{ stage: stage({ scene: 'results', cameras: [] }) }], boards: [{ rows: [{ place: 1, ids: ['a'], state: 'official', seconds: 60, pieces: null }] }] });
        assert.equal(element.findAll(byClass('compete-live-stage__result')).length, 0);
        known.set('a', { name: 'Ada' });
        changed();
        assert.equal(element.findAll(byClass('compete-live-stage__result'))[0].textContent, '1Ada00:01:00');
        panel.unmount();
    },

    'the results are one list for the phones and the hosts\' preview: names as text, no time where the board has none': () => {
        const person = (id) => ({ a: { name: '<b>Ada</b>' }, b: { name: 'Bo' }, c: { name: '' } })[id] ?? null;
        const rows = stageResults({ rows: [
            { place: 1, ids: ['a', 'b'], state: 'official', seconds: 59, pieces: null },
            { place: 2, ids: ['c'], state: 'official', seconds: 70, pieces: null },
            { place: 3, ids: ['b'], state: 'unfinished', seconds: null, pieces: 480 },
            { place: 4, ids: ['b'], state: 'official', seconds: null, pieces: 480 },
        ] }, person);
        assert.deepEqual(rows, [{ place: '1', who: '<b>Ada</b> + Bo', time: '00:00:59' }, { place: '4', who: 'Bo', time: '' }]);
        assert.deepEqual(stageResults(null, person), []);
        const doc = fakeDocument();
        const list = drawStageResults(doc, rows, { block: 'online-stage', empty: 'None yet' });
        assert.equal(list.children[0].textContent, '1<b>Ada</b> + Bo00:00:59');
        assert.equal(list.children[0].className, 'online-stage__result');
        assert.equal(drawStageResults(doc, [], { block: 'online-stage', empty: 'None yet' }).textContent, 'None yet');
    },

    'the panel: never on a device that only films; video down says so and keeps the slide': async () => {
        const camera = await mounted({ look: 'camera' });
        assert.equal(camera.panel.isShown(), false);
        assert.equal(camera.element.find(byClass('compete-live-stage')).hidden, true);
        camera.panel.unmount();

        const down = await mounted({ video: fakeVideo({ status: { inHall: false, unreachable: true } }), answers: [{ stage: stage({ scene: 'presentation', slide: SLIDE }) }] });
        const line = down.element.find(byClass('compete-live-stage__line'));
        assert.equal(line.hidden, false);
        assert.equal(line.textContent, 'stage_video_down');
        assert.equal(line.getAttribute('role'), 'status');
        assert.ok(down.element.find(byClass('compete-live-stage__slide')));
        down.panel.unmount();

        // A pair's phone that only follows (no part in the video: loungeStatus() videoRole false) never joins the hall -
        // the logo, no "Video can't be reached" (sandbox walk 2026-12-23: it stood there the whole evening)
        const follower = await mounted({ video: fakeVideo({ status: { inHall: false, unreachable: false, videoRole: false } }) });
        assert.equal(follower.panel.isShown(), true);
        const quiet = follower.element.find(byClass('compete-live-stage__line'));
        assert.ok(quiet.hidden === true || quiet.textContent === '', 'no line on a phone with no part in the video');
        assert.notEqual(quiet.textContent, 'stage_video_down');
        follower.panel.unmount();

        // The camera device on its way into the hall (a part in it, not joined yet) keeps today's rule
        const joining = await mounted({ video: fakeVideo({ status: { inHall: false, unreachable: false, videoRole: true } }) });
        assert.equal(joining.element.find(byClass('compete-live-stage__line')).textContent, 'stage_video_down');
        joining.panel.unmount();
    },

    'the panel: Off air hides it and tells the page\'s video that nobody of the stage is heard': async () => {
        const { panel, video, element } = await mounted({ answers: [{ stage: stage({ scene: null, live: false, speaker: null, cameras: [], quiet: ['h:anna'] }) }] });
        assert.equal(panel.isShown(), false);
        assert.equal(element.find(byClass('compete-live-stage')).hidden, true);
        assert.equal(video.last().live, false);
        panel.unmount();
    },

    'the layout Live: the hosts as tiles, the first puzzle cameras that fit (4 / 9) in the server\'s order, only those the hall has': () => {
        const wall = Array.from({ length: 12 }, (_, i) => ({ kind: 'participant', video: `p:${i}` }));
        const live = stage({ scene: 'live', cameras: [HOST, CO_HOST] });
        const phone = stageLayout({ stage: deepFreeze(live), video: IN_HALL, wall: deepFreeze(wall), puzzleSlots: LIVE_PUZZLES_PHONE });
        assert.deepEqual([phone.show, phone.scene, phone.main], [true, 'live', { kind: 'live' }]);
        assert.deepEqual(phone.tiles.map((tile) => tile.video), ['h:anna', 'h:ben'], 'every host on air is a tile');
        assert.deepEqual(phone.puzzles.map((tile) => tile.video), ['p:0', 'p:1', 'p:2', 'p:3'], 'a phone: 4');
        assert.deepEqual(phone.puzzles[0], { key: 'participant:p:0', video: 'p:0' });
        assert.deepEqual(phone.videos, { cameras: ['h:anna', 'h:ben'], screen: null }, 'the hosts\' cameras as ever, the puzzles apart');
        assert.equal(phone.line, null);

        const computer = stageLayout({ stage: live, video: IN_HALL, wall, puzzleSlots: LIVE_PUZZLES_COMPUTER });
        assert.deepEqual(computer.puzzles.map((tile) => tile.video), wall.slice(0, 9).map((ref) => ref.video), 'a computer: 9');
        assert.equal(LIVE_PUZZLES_PHONE, 4);
        assert.equal(LIVE_PUZZLES_COMPUTER, 9);

        // No picture for this viewer (`people` gave no video id), twice, not a participant, not in the hall: no place taken
        const odd = [{ kind: 'participant', video: null }, { kind: 'participant', video: 'p:1' }, { kind: 'participant', video: 'p:1' }, { kind: 'host', video: 'h:x' }, { kind: 'participant', video: 'p:gone' }, { kind: 'participant', video: 'p:2' }];
        const filtered = stageLayout({ stage: live, video: { ...IN_HALL, cameras: ['p:1', 'p:2', 'h:anna', 'h:ben'] }, wall: odd });
        assert.deepEqual(filtered.puzzles.map((tile) => tile.video), ['p:1', 'p:2']);

        // Off air or no host there: the puzzle cameras and the results go on, no host tile
        const off = stageLayout({ stage: stage({ scene: 'live', live: false, speaker: null, cameras: [] }), video: IN_HALL, wall });
        assert.deepEqual([off.show, off.main, off.tiles, off.puzzles.length], [true, { kind: 'live' }, [], 4]);

        // Video down: the results alone, with the line - no camera asked for
        const down = stageLayout({ stage: live, video: { inHall: false, unreachable: true }, wall });
        assert.deepEqual([down.main, down.tiles, down.puzzles, down.videos, down.line], [{ kind: 'live' }, [], [], { cameras: [], screen: null }, 'video_down']);
        const none = stageLayout({ stage: live, video: null, wall });
        assert.deepEqual([none.puzzles, none.line], [[], 'video_down']);

        // Every other scene ignores the wall: never a puzzle camera on the Host scene, a slide, the results or the break
        for (const scene of ['host', 'presentation', 'results', 'break']) {
            const other = stageLayout({ stage: stage({ scene, slide: SLIDE }), video: IN_HALL, wall, puzzleSlots: LIVE_PUZZLES_COMPUTER });
            assert.deepEqual(other.puzzles, [], scene);
        }

        assert.deepEqual(stageLayout({ stage: null, wall }).puzzles, []);
    },

    'the panel Live: hands the page\'s video exactly the puzzle cameras it shows, by `people`; a refusal, another scene or the panel gone - none': async () => {
        const ids = ['p1', 'p2', 'p3', 'p4', 'p5', 'p6'];
        const directory = {
            host: () => ({ name: 'Anna Host' }),
            // p5 is somebody this viewer may not watch: `people` gives them no video id
            personById: (id) => (ids.includes(id) ? { name: id.toUpperCase(), video: id === 'p5' ? null : `p:${id}` } : null),
            onChange: () => () => {},
        };
        const wall = ids.map((id) => ({ kind: 'participant', id }));
        const live = { stage: stage({ scene: 'live' }), wall };
        const board = { rows: [{ place: 1, ids: ['p6'], state: 'official', seconds: 600, pieces: null }] };
        const phone = await mounted({ people: directory, answers: [live], boards: [board] });
        const plan = phone.video.last();
        assert.deepEqual(plan.puzzles, ['p:p1', 'p:p2', 'p:p3', 'p:p4'], 'a phone: the first 4 it may watch');
        assert.equal(plan.puzzleContainer, phone.element.find(byClass('compete-live-stage__puzzles')), 'the panel\'s own puzzle box');
        assert.deepEqual(plan.cameras, ['h:anna']);
        assert.equal(phone.log.boards, 1, 'the results read once');
        assert.ok(phone.element.find(byClass('compete-live-stage__live-results')).textContent.includes('P6'));
        assert.equal(phone.element.find(byClass('compete-live-stage__puzzles')).getAttribute('aria-label'), 'stage_live_puzzles');
        phone.panel.unmount();

        const computer = await mounted({ people: directory, answers: [live], wide: true });
        assert.deepEqual(computer.video.last().puzzles, ['p:p1', 'p:p2', 'p:p3', 'p:p4', 'p:p6'], 'a computer: up to 9');
        computer.panel.unmount();

        // Somebody still solving: refused - no picture, no puzzle box, whatever the answer carries
        const solving = await mounted({ people: directory, answers: [{ stage: null, refused: 'still_solving', live: true, wall }] });
        assert.deepEqual([solving.video.last().puzzles, solving.video.last().puzzleContainer, solving.panel.isShown()], [[], null, false]);
        solving.panel.unmount();

        // The hosts go to another scene: the puzzle cameras go at once
        const changing = await mounted({ people: directory, answers: [live, { stage: stage({ scene: 'results', cameras: [] }), wall }] });
        assert.equal(changing.video.last().puzzles.length, 4);
        changing.panel.received({ type: STAGE_MESSAGE });
        await changing.timers.advance(MIN_BETWEEN_READS_MS + SPREAD_MS);
        assert.deepEqual([changing.video.last().puzzles, changing.video.last().puzzleContainer], [[], null], 'another scene: none');
        changing.panel.unmount();
        assert.deepEqual(changing.video.last(), {}, 'gone: the stage emptied');
    },

    'the panel Live: a board signal reads the wall and the board again (paced, no poll of its own), the newest finish is marked': async () => {
        const directory = {
            host: () => ({ name: 'Anna Host' }),
            personById: (id) => ({ name: id.toUpperCase(), video: `p:${id}` }),
            onChange: () => () => {},
        };
        const row = (place, id, seconds) => ({ place, ids: [id], state: 'official', seconds, pieces: null });
        const boards = [{ rows: [row(1, 'a', 600)] }, { rows: [row(1, 'a', 600), row(2, 'b', 700)] }];
        const { panel, element, log, timers, video } = await mounted({
            people: directory,
            answers: [{ stage: stage({ scene: 'live' }), wall: [{ kind: 'participant', id: 'b' }, { kind: 'participant', id: 'c' }] }, { stage: stage({ scene: 'live' }), wall: [{ kind: 'participant', id: 'c' }] }],
            boards,
        });
        assert.deepEqual(video.last().puzzles, ['p:b', 'p:c']);
        assert.equal(element.find(byClass('compete-live-stage__result--newest')), null, 'the first board is nobody\'s news');

        panel.received({ type: 'online.board' });
        await timers.advance(MIN_BETWEEN_READS_MS + SPREAD_MS);
        assert.equal(log.reads.length, 2, 'the stage read again: B finished');
        assert.equal(log.boards, 2, 'and the board');
        assert.deepEqual(video.last().puzzles, ['p:c'], 'who finished leaves the grid');
        const newest = element.find(byClass('compete-live-stage__result--newest'));
        assert.ok(newest && newest.textContent.includes('B'));
        assert.equal(newest.getAttribute('aria-current'), 'true');

        // The round's clock changed (it ended): the wall is read again, spread like a signal
        panel.update({ round: { id: 'r1', stopwatchStatus: 'running' } });
        panel.update({ round: { id: 'r1', stopwatchStatus: 'stopped', stoppedAtMs: 5 } });
        await timers.advance(MIN_BETWEEN_READS_MS + SPREAD_MS);
        assert.equal(log.reads.length, 3);

        // No poll of its own: after the last read nothing reads until the stage's POLL_MS, as in every scene
        const last = log.reads.at(-1);
        await timers.advance(last + POLL_MS - 1 - timers.now());
        assert.equal(log.reads.length, 3, 'nothing between the signals and the poll');
        await timers.advance(POLL_MS);
        assert.equal(log.reads.length, 4, 'one poll in the next POLL_MS, as ever');
        panel.unmount();
    },

    'the hosts\' page: its one solid button is the live sign\'s - "Go live" or "Unmute", never both': () => {
        const page = readFileSync(new URL('../templates/online_stage/page.html.twig', import.meta.url), 'utf8');
        const solid = [...page.matchAll(/class="btn btn-primary[^"]*" data-online-stage-target="(\w+)"/g)].map((match) => match[1]);
        assert.deepEqual(solid, ['start', 'unmute']);
        assert.match(page, /data-online-stage-target="unmute"[^>]* hidden>/);
        assert.match(page, /data-online-stage-target="back" data-action="online-stage#back" hidden/);
        assert.match(page, /data-online-stage-target="next" data-action="online-stage#next" hidden/);
    },

    'the panel Live: a device that only films (a paired camera) shows no stage and asks the page\'s video for no puzzle camera': async () => {
        const directory = {
            host: () => ({ name: 'Anna Host' }),
            personById: (id) => ({ name: id.toUpperCase(), video: `p:${id}` }),
            onChange: () => () => {},
        };
        const live = { stage: stage({ scene: 'live' }), wall: [{ kind: 'participant', id: 'b' }, { kind: 'participant', id: 'c' }] };
        const both = await mounted({ people: directory, answers: [live] });
        assert.deepEqual(both.video.last().puzzles, ['p:b', 'p:c'], 'a device that does both: the wall - no canary otherwise');
        both.panel.unmount();

        const camera = await mounted({ people: directory, answers: [live], look: 'camera' });
        assert.equal(camera.panel.isShown(), false);
        assert.deepEqual([camera.video.last().puzzles, camera.video.last().puzzleContainer], [[], null], 'filming only: no puzzle camera');

        // The other device stops answering and this one becomes both: the wall comes with the next drawing
        camera.device.look = 'both';
        camera.panel.update({});
        assert.deepEqual(camera.video.last().puzzles, ['p:b', 'p:c']);
        camera.device.look = 'camera';
        camera.panel.update({});
        assert.deepEqual(camera.video.last().puzzles, [], 'filming only again: none');
        camera.panel.unmount();
    },

    'the panel Live: a time limit running out reads the wall just after it (nothing in the state changes then), once': async () => {
        const directory = {
            host: () => ({ name: 'Anna Host' }),
            personById: (id) => ({ name: id.toUpperCase(), video: `p:${id}` }),
            onChange: () => () => {},
        };
        const { panel, log, timers, video } = await mounted({
            people: directory,
            answers: [{ stage: stage({ scene: 'live' }), wall: [{ kind: 'participant', id: 'b' }] }, { stage: stage({ scene: 'live' }), wall: [] }],
        });
        assert.deepEqual(video.last().puzzles, ['p:b']);
        // The harness's server clock: 1_000_000 + the fake timers' now - the limit ends in 10 s
        const endsAtMs = 1_000_000 + timers.now() + 10_000;
        const running = { round: { id: 'r1', stopwatchStatus: 'running', startedAtMs: endsAtMs - 3_600_000, endsAtMs } };
        panel.update(running);
        panel.update(running);
        assert.equal(log.reads.length, 1);

        await timers.advance(10_000 + END_READ_AFTER_MS - 1);
        assert.equal(log.reads.length, 1, 'nothing before the end');
        await timers.advance(1 + SPREAD_MS);
        assert.equal(log.reads.length, 2, 'read once just after the limit');
        assert.deepEqual(video.last().puzzles, [], 'the server says nobody solves: the wall goes');

        // Once: the same state again sets nothing new, and nothing more reads before the usual poll
        panel.update(running);
        await timers.advance(MIN_BETWEEN_READS_MS + SPREAD_MS);
        assert.equal(log.reads.length, 2);
        panel.unmount();

        // The rule: no limit, a stopped clock or a limit long past - nothing to wait for
        assert.equal(roundEndsAtMs({ round: { endsAtMs: 5000 } }, 1000), 5000);
        assert.equal(roundEndsAtMs({ round: { endsAtMs: null } }, 1000), null);
        assert.equal(roundEndsAtMs({ round: { endsAtMs: 5000, stoppedAtMs: 3000 } }, 1000), null);
        assert.equal(roundEndsAtMs({ round: { endsAtMs: 5000 } }, 5000 + END_READ_AFTER_MS), null);
        assert.equal(roundEndsAtMs(null, 1000), null);
    },

    'the panel Live: an update seen past the end before the end timer fired (a late timer, a throttled tab) still reads the wall': async () => {
        const directory = {
            host: () => ({ name: 'Anna Host' }),
            personById: (id) => ({ name: id.toUpperCase(), video: `p:${id}` }),
            onChange: () => () => {},
        };
        const { panel, context, log, timers, video } = await mounted({
            people: directory,
            answers: [{ stage: stage({ scene: 'live' }), wall: [{ kind: 'participant', id: 'b' }] }, { stage: stage({ scene: 'live' }), wall: [] }],
        });
        const endsAtMs = 1_000_000 + timers.now() + 10_000;
        const running = { round: { id: 'r1', stopwatchStatus: 'running', startedAtMs: endsAtMs - 3_600_000, endsAtMs } };
        panel.update(running);
        assert.equal(log.reads.length, 1);

        // The server clock is past the end + 1 s, but the timer has not fired yet - then a state arrives
        context.clock.serverNow = () => endsAtMs + END_READ_AFTER_MS + 5;
        panel.update(running);
        await timers.advance(MIN_BETWEEN_READS_MS + SPREAD_MS);
        assert.equal(log.reads.length, 2, 'the pending end read is not dropped');
        assert.deepEqual(video.last().puzzles, []);

        // Once: the dropped timer reads nothing more
        await timers.advance(10_000 + END_READ_AFTER_MS + MIN_BETWEEN_READS_MS + SPREAD_MS);
        assert.equal(log.reads.length, 2);
        panel.unmount();
    },

    'the results with extra time: the "Extra time" tag, and the four groups of the official ranking whatever order arrives': () => {
        const names = { a: 'Ann', b: 'Bob', c: 'Cid', d: 'Dee' };
        const person = (id) => ({ name: names[id] });
        const board = { rows: [
            { ids: ['c'], state: 'official', place: 3, seconds: null, pieces: 900 },
            { ids: ['b'], state: 'official', place: 2, seconds: 3700, inExtraTime: true },
            { ids: ['d'], state: 'just_now', place: 4, seconds: null, pieces: 990, inExtraTime: true },
            { ids: ['a'], state: 'official', place: 1, seconds: 3500 },
        ] };
        const rows = stageResults(board, person);
        assert.deepEqual(rows.map((row) => [row.place, row.who, row.extraTime === true]), [['1', 'Ann', false], ['2', 'Bob', true], ['3', 'Cid', false], ['4', 'Dee', true]]);
        const doc = fakeDocument();
        const drawn = drawStageResults(doc, rows, { block: 'x', empty: 'none', extraTime: 'Extra time' });
        assert.deepEqual(drawn.children.map((item) => item.find((node) => node.className === 'x__tag')?.textContent ?? null), [null, 'Extra time', null, 'Extra time']);
        assert.deepEqual(drawStageResults(doc, rows, { block: 'x', empty: 'none' }).children.map((item) => item.find((node) => node.className === 'x__tag')), [null, null, null, null], 'no word, no tag');
        assert.deepEqual(stageResults({ rows: [{ ids: ['a'], state: 'official', place: 1, seconds: 3500 }] }, person), [{ place: '1', who: 'Ann', time: formatClock(3500 * 1000) }], 'without extra time: as before');
    },

    'the results: the Results scene draws exactly as before, the newest mark only where asked for': () => {
        const doc = fakeDocument();
        const rows = [{ place: '1', who: 'Ann', time: '10:00' }, { place: '2', who: 'Bob', time: '11:00' }];
        const plain = drawStageResults(doc, rows, { block: 'x', empty: 'none' });
        assert.ok(plain.children.every((item) => item.className === 'x__result' && item.getAttribute('aria-current') === null));
        const marked = drawStageResults(doc, rows, { block: 'x', empty: 'none', newest: 'Bob' });
        assert.deepEqual(marked.children.map((item) => item.className), ['x__result', 'x__result x__result--newest']);
        assert.equal(newestRow(rows, null), null);
        assert.equal(newestRow(rows, new Map([['Ann', 0], ['Bob', 0]])), null, 'met on the first board');
        assert.equal(newestRow(rows, new Map([['Ann', 2], ['Bob', 3]])), 'Bob');
    },

    // Walk of E2 (2026-12-20): the read the page had before its Join still offered the invitation, so the camera the Join
    // turned on went off in the same second - the guest stood on the stage without a picture
    'a guest\'s invitation is its own window with the truth, over an open window; Join: the camera stays on over a read from before it, goes off once a read no longer lists them': async () => {
        const invited = { stage: stage(), me: { invite: 'inv-1', audience: 23 } };
        const joined = { stage: { status: 'joined' } };
        const on = { stage: stage({ guests: ['abc'] }), me: { invite: null } };
        const off = { stage: stage({ guests: [] }), me: { invite: null } };
        const setup = setUpPanel({ answers: [invited, joined, invited, on, off] });
        setup.context.participantId = 'abc';
        const camera = [];
        setup.context.api.loungeCamera = async ({ action }) => {
            camera.push(action);

            return { kind: 'ok', data: { done: true } };
        };
        // The result's window is open over the page (it opens after Done): the invitation is a window of its own above it
        setup.element.ownerDocument.querySelector = (selector) => (selector === 'dialog[open]' ? {} : null);
        const notices = [];
        setup.context.notify = (text) => notices.push(text);
        setup.context.tc = (key, count) => `${key}:${count}`;
        setup.context.t = (key, params = {}) => [key, ...Object.values(params)].join('|');
        setup.panel.mount(setup.element, setup.context);
        await setup.timers.advance(0);
        const prompt = setup.element.find((node) => node.className === 'compete-stage-prompt');
        assert.ok(prompt, 'the invitation\'s own window');
        assert.ok(prompt.open === true || prompt.getAttribute('open') !== null, 'shown');
        const join = prompt.find((node) => node.tagName === 'button' && node.textContent === 'stage_join');
        assert.ok(join, 'the invitation is offered in it');
        assert.ok(prompt.find((node) => node.textContent === 'stage_truth|stage_watching:23'), 'the truth: everybody watching sees and hears them, and how many');
        assert.deepEqual(notices, [], 'no floating message besides');

        join.fire('click');
        await setup.timers.advance(0);
        await setup.timers.advance(MIN_BETWEEN_READS_MS + SPREAD_MS);
        assert.deepEqual(camera, ['on'], 'a read from before the Join takes nothing back');

        await setup.timers.advance(POLL_MS);
        assert.deepEqual(camera, ['on'], 'listed on the stage: on');

        await setup.timers.advance(POLL_MS);
        assert.deepEqual(camera, ['on', 'off'], 'off the stage: the camera the stage turned on goes off');
        assert.ok(prompt.open !== true && prompt.getAttribute('open') === null, 'the window closed with the Join');
        assert.deepEqual(notices, []);
        setup.panel.unmount();
    },

    // Review of #1398: Android's Back calls close() on the last open window (native_overlay_controller.js) - never a
    // closed prompt with the place still held and no Join anywhere
    'Android\'s Back on the invitation (its `close`) is "Not now": the place is freed; the page\'s own close is not': async () => {
        const invited = { stage: stage(), me: { invite: 'inv-1', audience: 3 } };
        const setup = setUpPanel({ answers: [invited, { stage: { status: 'declined' } }] });
        setup.context.participantId = 'abc';
        setup.element.ownerDocument.querySelector = () => null;
        setup.panel.mount(setup.element, setup.context);
        await setup.timers.advance(0);
        const prompt = setup.element.find((node) => node.className === 'compete-stage-prompt');
        assert.ok(prompt.getAttribute('open') !== null, 'shown');
        const before = setup.log.urls.filter((url) => url.endsWith('/stage/answer')).length;
        prompt.fire('close');
        await setup.timers.advance(0);
        assert.equal(setup.log.urls.filter((url) => url.endsWith('/stage/answer')).length, before + 1, 'Back answered "Not now"');
        setup.panel.unmount();
    },

    // Review of #1398: two paired devices - the filming one shows no stage, but it is the one with the camera role
    'a guest with two devices: the filming one goes out for the stage (standing, nothing received), the other one shows the line': async () => {
        const standing = { stage: stage({ layout: 'call', guests: ['abc'], spotlight: [{ kind: 'participant', id: 'abc', video: 'p:own' }] }), me: { invite: null, audience: 2 } };
        const camera = setUpPanel({ answers: [standing], look: 'camera' });
        camera.context.participantId = 'abc';
        camera.panel.mount(camera.element, camera.context);
        await camera.timers.advance(0);
        assert.equal(camera.panel.isShown(), false, 'no stage on the filming device');
        assert.deepEqual([camera.video.last().standing, camera.video.last().cameras, camera.video.last().screen], [true, [], null], 'it publishes for the stage, receives none of it');
        camera.panel.unmount();

        const controls = setUpPanel({ answers: [standing], look: 'controls' });
        controls.context.participantId = 'abc';
        controls.context.tc = (key, count) => `${key}:${count}`;
        controls.panel.mount(controls.element, controls.context);
        await controls.timers.advance(0);
        const line = controls.element.find(byClass('compete-live-stage__guest'));
        assert.equal(line.hidden, false, 'the other device says they are on the stage');
        controls.panel.unmount();
    },

    'nobody else watches yet: the truth without "0 watching", and the guest line without a count': async () => {
        const invited = { stage: stage(), me: { invite: 'inv-1', audience: 0 } };
        const setup = setUpPanel({ answers: [invited, invited] });
        setup.context.participantId = 'abc';
        setup.element.ownerDocument.querySelector = () => null;
        setup.context.tc = (key, count) => `${key}:${count}`;
        setup.context.t = (key, params = {}) => [key, ...Object.values(params)].join('|');
        setup.panel.mount(setup.element, setup.context);
        await setup.timers.advance(0);
        const prompt = setup.element.find((node) => node.className === 'compete-stage-prompt');
        assert.ok(prompt.find((node) => node.textContent === 'stage_truth_alone'), 'the truth, no count');
        assert.equal(prompt.find((node) => String(node.textContent ?? '').includes('stage_watching')), null, 'never "0 watching"');
        setup.panel.unmount();
    },

    'a guest of a round without the box picture that is not over: "hears you", never "sees you" - asked, standing and muted': async () => {
        const texts = async (me, standing) => {
            const answer = { stage: stage(standing ? { layout: 'call', guests: ['abc'], spotlight: [{ kind: 'participant', id: 'abc', video: 'p:own', cameraOff: true }] } : {}), me: { ...me, cameraWaits: true } };
            const setup = setUpPanel({ answers: [answer, answer] });
            setup.context.participantId = 'abc';
            setup.context.tc = (key, count) => `${key}:${count}`;
            setup.context.t = (key, params = {}) => [key, ...Object.values(params)].join('|');
            setup.panel.mount(setup.element, setup.context);
            await setup.timers.advance(0);
            const line = setup.element.find((node) => /^stage_(truth|on_stage)/.test(String(node._text ?? '')))?._text ?? null;
            setup.panel.unmount();

            return line;
        };
        assert.equal(await texts({ invite: 'inv-1', audience: 3 }, false), 'stage_truth_heard|stage_watching:3');
        assert.equal(await texts({ invite: 'inv-1', audience: 0 }, false), 'stage_truth_heard_alone');
        assert.equal(await texts({ invite: null, audience: 0, muted: false }, true), 'stage_on_stage_heard');
        assert.equal(await texts({ invite: null, audience: 0, muted: true }, true), 'stage_on_stage_heard_muted');
    },

    // Walk of E2: a camera the guest had on before the Join is theirs - Leave the stage never turned it off before
    'a guest whose lounge camera was on before the Join: the stage neither turns it on nor off': async () => {
        const invited = { stage: stage(), me: { invite: 'inv-2' } };
        const joined = { stage: { status: 'joined', cameraWasOn: true } };
        const on = { stage: stage({ guests: ['abc'] }), me: { invite: null } };
        const left = { stage: { status: 'ended' } };
        const off = { stage: stage({ guests: [] }), me: { invite: null } };
        const setup = setUpPanel({ answers: [invited, joined, on, left, off] });
        setup.context.participantId = 'abc';
        const camera = [];
        setup.context.api.loungeCamera = async ({ action }) => {
            camera.push(action);

            return { kind: 'ok', data: { done: true } };
        };
        setup.panel.mount(setup.element, setup.context);
        await setup.timers.advance(0);
        setup.element.find((node) => node.tagName === 'button' && node.textContent === 'stage_join').fire('click');
        await setup.timers.advance(0);
        await setup.timers.advance(MIN_BETWEEN_READS_MS + SPREAD_MS);
        const leave = setup.element.find((node) => node.tagName === 'button' && node.textContent === 'stage_leave');
        assert.ok(leave, 'on the stage');
        leave.fire('click');
        await setup.timers.advance(0);
        await setup.timers.advance(MIN_BETWEEN_READS_MS + SPREAD_MS);
        await setup.timers.advance(POLL_MS);
        assert.deepEqual(camera, [], 'their own camera: untouched');
        setup.panel.unmount();
    },

    // 2026-12-24: muting to cough threw a guest off the stage - their own Mute keeps them on it (StageGuests), says so,
    // publishes the camera alone (`muted` to the video) and Unmute opens the voice again; Leave stays the way off
    'a guest on the stage mutes and unmutes themselves: still on it, the truth says nobody hears them': async () => {
        const heard = { stage: stage({ guests: ['abc'] }), me: { invite: null, muted: false } };
        const muted = { stage: stage({ guests: ['abc'] }), me: { invite: null, muted: true }, muted: ['p:abc'] };
        const setup = setUpPanel({ answers: [heard, muted, muted, heard] });
        setup.context.participantId = 'abc';
        const voice = [];
        setup.context.api.loungeVoice = async ({ action }) => {
            voice.push(action);

            return { kind: 'ok', data: { done: true, status: action === 'stop' ? 'off' : 'open' } };
        };
        setup.panel.mount(setup.element, setup.context);
        await setup.timers.advance(0);
        const words = () => setup.element.find((node) => String(node._text ?? '').startsWith('stage_on_stage'))?._text ?? null;
        const micButton = () => setup.element.find((node) => node.tagName === 'button' && ['stage_mute', 'stage_unmute'].includes(node.textContent));
        assert.equal(words(), 'stage_on_stage');
        assert.equal(micButton()?.textContent, 'stage_mute');
        assert.equal(setup.video.last().muted, false, 'heard: the microphone goes out');
        assert.ok(setup.element.find((node) => node.tagName === 'button' && node.textContent === 'stage_leave'), 'Leave stays beside it');

        micButton().fire('click');
        await setup.timers.advance(0);
        assert.deepEqual(voice, ['stop'], 'the lounge\'s own voice off - never "leave"');
        await setup.timers.advance(MIN_BETWEEN_READS_MS + SPREAD_MS);
        assert.equal(words(), 'stage_on_stage_muted', 'still on the stage, nobody hears them');
        assert.equal(micButton()?.textContent, 'stage_unmute');
        assert.equal(setup.video.last().standing, true, 'standing: the camera still goes out');
        assert.equal(setup.video.last().muted, true, 'muted: no microphone');

        micButton().fire('click');
        await setup.timers.advance(0);
        assert.deepEqual(voice, ['stop', 'open']);
        setup.panel.unmount();
    },

    'the panel lets go on unmount: the video\'s stage emptied, no timers, no reads, nothing drawn': async () => {
        const { panel, element, video, timers, log } = await mounted();
        panel.unmount();
        assert.deepEqual(video.last(), {});
        assert.equal(element.children.length, 0);
        assert.equal(timers.size(), 0);
        await timers.advance(POLL_MS * 2);
        assert.equal(log.reads.length, 1);
        panel.received({ type: STAGE_MESSAGE });
        panel.resumed();
    },

    'the host publisher: camera and microphone in one ask, muted by the page, the same tracks again after a new session': async () => {
        let session = fakeHostSession();
        const media = fakeMedia();
        const publisher = new HostPublisher({ media, session: () => session });
        assert.deepEqual(await publisher.start(), { ok: true });
        assert.equal(media.asked.length, 1, 'one ask for both');
        assert.deepEqual(session.published.map((one) => one.options.source), [SOURCE_CAMERA, SOURCE_MICROPHONE]);
        await publisher.setMuted(true);
        assert.equal(session.published[1].muted, true);

        // The connection dropped: a new session gets the same tracks, the microphone still muted
        const tracks = [publisher.track('camera'), publisher.track('microphone')];
        publisher.lost();
        session = fakeHostSession();
        await publisher.publish();
        assert.deepEqual(session.published.map((one) => one.track), tracks);
        assert.equal(session.published[1].muted, true);

        // Camera on while on: no second track
        assert.equal(await publisher.camera(true), true);
        assert.equal(media.asked.length, 1);
        // Off = muted for the others and dark here, never unpublished or left; on = the same track at once, no new ask
        await publisher.camera(false);
        assert.equal(tracks[0].stopped, false);
        assert.equal(tracks[0].enabled, false);
        assert.equal(session.published[0].muted, true);
        assert.deepEqual(session.unpublished, []);
        assert.equal(publisher.sending('camera'), false);
        assert.equal(publisher.cameraIsOn(), false);
        await publisher.camera(true);
        assert.deepEqual([media.asked.length, tracks[0].enabled, session.published[0].muted, publisher.sending('camera')], [1, true, false, true]);

        // Hidden from the stage: the preview keeps the camera, nobody gets it; shown again, the same track
        await publisher.hold(true);
        assert.deepEqual([tracks[0].enabled, session.published[0].muted, publisher.sending('camera'), publisher.cameraIsOn()], [true, true, false, true]);
        await publisher.hold(false);
        assert.deepEqual([session.published[0].muted, publisher.sending('camera')], [false, true]);

        // Off across a new session: the camera is not published until it is on again
        await publisher.camera(false);
        publisher.lost();
        session = fakeHostSession();
        await publisher.publish();
        assert.deepEqual(session.published.map((one) => one.options.source), [SOURCE_MICROPHONE]);
        await publisher.camera(true);
        assert.deepEqual(session.published.map((one) => one.options.source), [SOURCE_MICROPHONE, SOURCE_CAMERA]);
        publisher.close();
        assert.equal(tracks[0].stopped, true);
        assert.equal(tracks[1].stopped, true);

        // "Go back on air" with the camera off: the microphone alone is asked for
        const voiceOnly = fakeMedia();
        const back = new HostPublisher({ media: voiceOnly, session: () => fakeHostSession() });
        assert.deepEqual(await back.start({ muted: true, camera: false }), { ok: true });
        assert.deepEqual([voiceOnly.asked[0].video, back.has('camera'), back.cameraIsOn(), back.published('microphone')], [false, false, false, true]);

        // Started while the stage is off air: never open for a moment first
        const quiet = fakeHostSession();
        const open = [];
        const offAir = new HostPublisher({ media: fakeMedia(), session: () => ({ ...quiet, publish: (track, options) => { open.push([track.kind, track.enabled]); return quiet.publish(track, options); } }) });
        await offAir.start({ muted: true });
        assert.deepEqual(open, [['video', true], ['audio', false]]);
    },

    'the host publisher: published = a live track - an ended camera drops its publication and the next tap takes a new one; a platform mute is told': async () => {
        const session = fakeHostSession();
        const media = fakeMedia();
        const changes = [];
        const publisher = new HostPublisher({ media, session: () => session, onChange: (what) => changes.push(what) });
        await publisher.start();
        const camera = publisher.track('camera');

        // iOS holds the camera of a hidden page: still published, but nothing is sent - and the page hears of it
        camera.platformMute();
        assert.deepEqual([publisher.published('camera'), publisher.sending('camera'), publisher.cameraStoppedByPlatform(), changes], [false, false, true, ['camera_muted']]);
        camera.platformUnmute();
        assert.deepEqual([publisher.published('camera'), publisher.sending('camera'), publisher.cameraStoppedByPlatform()], [true, true, false]);

        // Unplugged / taken away: no publication left, "Camera on" - and its tap asks for a new camera (it never "turns off")
        camera.end();
        assert.deepEqual([publisher.published('camera'), publisher.cameraIsOn(), changes.at(-1)], [false, false, 'camera_ended']);
        assert.equal(await publisher.camera(!publisher.cameraIsOn()), true);
        assert.equal(media.asked.length, 2);
        assert.notEqual(publisher.track('camera'), camera);
        assert.deepEqual([publisher.cameraIsOn(), publisher.sending('camera'), session.published.at(-1).options.source], [true, true, SOURCE_CAMERA]);
    },

    'the host publisher, a tablet\'s hidden page: letCameraGo() leaves the microphone alone, cameraBack() takes a new camera only if still held': async () => {
        const session = fakeHostSession();
        const media = fakeMedia();
        const errors = [];
        const publisher = new HostPublisher({ media, session: () => session, onError: (key) => errors.push(key) });
        await publisher.start();
        const [camera, microphone] = [publisher.track('camera'), publisher.track('microphone')];
        const voice = () => [publisher.track('microphone') === microphone, microphone.stopped, session.published[1].muted, publisher.sending('microphone'), session.unpublished.includes(microphone)];
        const open = [true, false, false, true, false];

        // No black picture for the others while the platform holds the camera; the voice goes on
        camera.platformMute();
        await publisher.letCameraGo();
        assert.deepEqual([publisher.sending('camera'), session.published[0].muted, publisher.paused, voice()], [false, true, false, open]);
        // Given back while the page still is hidden: nothing goes out before the page is in front
        camera.platformUnmute();
        assert.equal(publisher.sending('camera'), false);

        await publisher.cameraBack();
        assert.deepEqual([publisher.sending('camera'), session.published[0].muted, publisher.track('camera') === camera, media.asked.length, voice()], [true, false, true, 1, open]);

        // Still held: a new camera, asked for alone
        camera.platformMute();
        await publisher.letCameraGo();
        await publisher.cameraBack();
        assert.deepEqual([media.asked.length, media.asked.at(-1).audio, camera.stopped, publisher.sending('camera'), voice()], [2, false, true, true, open]);

        // Not to be had, or the browser would ask without a tap: off as the bar shows it, its button takes a new one - the voice goes on
        for (const [fresh, fail, said] of [[true, 'NotAllowedError', ['camera_denied']], [false, null, []]]) {
            errors.length = 0;
            const held = publisher.track('camera');
            held.platformMute();
            await publisher.letCameraGo();
            publisher.media = fakeMedia(fail === null ? {} : { fail });
            await publisher.cameraBack({ fresh });
            assert.deepEqual([publisher.media.asked.length, held.stopped, publisher.cameraIsOn(), publisher.sending('camera'), errors, voice()], [fresh ? 1 : 0, true, false, false, said, open]);
            publisher.media = media;
            await publisher.camera(true);
            assert.equal(publisher.sending('camera'), true, 'the Camera button');
        }

        // The host stopped while the camera was asked for: it is let go at once
        publisher.track('camera').platformMute();
        await publisher.letCameraGo();
        const back = publisher.cameraBack();
        publisher.close();
        await back;
        assert.deepEqual([publisher.has('camera'), media.given.filter((track) => !track.stopped)], [false, []]);
    },

    'the host publisher away: pause() stops the microphone (not only mutes it), resume() takes a new one muted as it was and the camera only if still held': async () => {
        const session = fakeHostSession();
        const media = fakeMedia();
        const publisher = new HostPublisher({ media, session: () => session });
        await publisher.start({ muted: true });
        const [camera, microphone] = [publisher.track('camera'), publisher.track('microphone')];

        camera.platformMute();
        // In the hiding task itself: the microphone is dead before anything is awaited
        assert.equal(publisher.pause(), true);
        assert.deepEqual([microphone.stopped, publisher.published('microphone'), publisher.paused, publisher.has('microphone')], [true, false, true, true]);
        await flush();
        assert.deepEqual([session.unpublished.includes(microphone), session.published[0].muted], [true, true], 'the camera\'s publication held too');
        assert.equal(publisher.pause(), false, 'once');
        // iOS gives the camera back by itself while the page still is away: nothing goes out before resume()
        camera.platformUnmute();
        assert.deepEqual([publisher.sending('camera'), publisher.sending('microphone')], [false, false]);
        await publisher.publish();
        assert.equal(session.published.length, 2, 'a new session meanwhile publishes nothing');
        // Muting while away: the microphone comes back the way the host leaves it now
        await publisher.setMuted(false);

        // Back: iOS gave the camera back by itself - only the microphone is asked for, the camera's publication open again
        assert.deepEqual(await publisher.resume(), { ok: true });
        assert.deepEqual([media.asked.at(-1).video, publisher.paused, publisher.track('camera'), publisher.micMuted], [false, false, camera, false]);
        assert.notEqual(publisher.track('microphone'), microphone);
        assert.equal(session.published.at(-1).options.source, SOURCE_MICROPHONE);
        assert.equal(session.published.at(-1).muted, false);
        assert.deepEqual([session.published[0].muted, publisher.sending('camera')], [false, true]);

        // Still held: a new camera too, the old one let go
        publisher.track('camera').platformMute();
        await publisher.pause();
        assert.deepEqual(await publisher.resume({ freshCamera: true }), { ok: true });
        assert.deepEqual([media.asked.at(-1).video !== false, camera.stopped, session.unpublished.includes(camera), publisher.sending('camera')], [true, true, true, true]);

        // Refused without a tap: the page shows its button, nothing half-kept
        const refusing = new HostPublisher({ media: fakeMedia(), session: () => fakeHostSession() });
        await refusing.start();
        await refusing.pause();
        refusing.media = fakeMedia({ fail: 'NotAllowedError' });
        assert.deepEqual(await refusing.resume(), { ok: false, error: 'camera_denied' });
        assert.equal(refusing.paused, true);

        // Two at once (the recheck and a tap): one ask of the devices, one microphone - none left running
        const twice = new HostPublisher({ media: fakeMedia(), session: () => fakeHostSession() });
        await twice.start();
        twice.pause();
        const asked = twice.media.asked.length;
        const [first, second] = await Promise.all([twice.resume(), twice.resume()]);
        assert.deepEqual([first, second, twice.media.asked.length - asked, twice.paused], [{ ok: true }, { ok: true }, 1, false]);
        assert.deepEqual(twice.media.given.filter((track) => track.kind === 'audio' && !track.stopped), [twice.track('microphone')]);

        // The page went while the devices were asked: what they gave is stopped at once
        const gone = new HostPublisher({ media: fakeMedia(), session: () => fakeHostSession() });
        await gone.start();
        gone.pause();
        const resuming = gone.resume();
        gone.close();
        assert.deepEqual([(await resuming).ok, gone.has('microphone'), gone.media.given.filter((track) => !track.stopped)], [false, false, []]);
    },

    'the layout: a speaker with the camera off or coming back is their initials, never a picture; no tile of anybody without one': () => {
        const off = stageLayout({ stage: stage({ speaker: { ...HOST, cameraOff: true }, cameras: [{ ...HOST, cameraOff: true }, CO_HOST, { kind: 'host', video: 'h:cid', away: true }] }), video: IN_HALL });
        assert.deepEqual(off.main, { kind: 'person', video: 'h:anna', away: false });
        assert.deepEqual(off.tiles, [{ key: 'host:h:ben', video: 'h:ben' }]);
        assert.deepEqual(off.videos.cameras, ['h:ben'], 'nothing received for a host without a picture');
        const away = stageLayout({ stage: stage({ speaker: { ...HOST, away: true }, cameras: [{ ...HOST, away: true }] }), video: IN_HALL });
        assert.deepEqual([away.main, away.tiles, away.line], [{ kind: 'person', video: 'h:anna', away: true }, [], null]);
        // A blocked one stays hidden, picture or not
        assert.deepEqual(stageLayout({ stage: stage({ speaker: { ...HIDDEN, cameraOff: true } }), video: IN_HALL }).main, { kind: 'logo' });
        // Without live video the person is still there: no video is needed for initials
        assert.deepEqual(stageLayout({ stage: stage({ speaker: { ...HOST, cameraOff: true }, cameras: [] }), video: null }).main.kind, 'person');

        assert.deepEqual(['Anna Host', 'anna', '#LXTXPK', 'Žofie de la Cruz', '  ', null, '山田 太郎'].map(initialsOf), ['AH', 'AN', 'LX', 'ŽC', '', '', '山太']);
    },

    'the panel: the speaker without a picture is drawn by initials, "Back in a moment" while their page comes back': async () => {
        const off = await mounted({ answers: [{ stage: stage({ speaker: { ...HOST, cameraOff: true }, cameras: [{ ...HOST, cameraOff: true }] }) }] });
        assert.equal(off.element.find(byClass('compete-live-stage__initials')).textContent, 'AH');
        assert.equal(off.element.find(byClass('compete-live-stage__line')).hidden, true);
        assert.deepEqual(off.video.last().cameras, []);
        off.panel.unmount();

        const away = await mounted({ answers: [{ stage: stage({ speaker: { ...HOST, away: true }, cameras: [{ ...HOST, away: true }] }) }] });
        const line = away.element.find(byClass('compete-live-stage__line'));
        assert.deepEqual([line.hidden, line.textContent], [false, 'stage_host_away']);
        away.panel.unmount();
    },

    'the host publisher: a refused camera says why and keeps nothing; without a session nothing is published yet': async () => {
        assert.equal(cameraError({ name: 'NotAllowedError' }), 'camera_denied');
        assert.equal(cameraError({ name: 'NotFoundError' }), 'camera_missing');
        assert.equal(cameraError(new Error('x')), 'camera_failed');
        const refused = new HostPublisher({ media: fakeMedia({ fail: 'NotAllowedError' }), session: () => fakeHostSession() });
        assert.deepEqual(await refused.start(), { ok: false, error: 'camera_denied' });
        assert.equal(refused.has('camera'), false);

        let session = null;
        const waiting = new HostPublisher({ media: fakeMedia(), session: () => session });
        assert.deepEqual(await waiting.start(), { ok: true });
        assert.equal(waiting.published('camera'), false, 'before the room: the camera shows here only');
        session = fakeHostSession();
        await waiting.publish();
        assert.equal(waiting.published('camera'), true);
    },

    'the host publisher: a screen only where the browser shares one; the browser\'s own Stop sharing unpublishes it': async () => {
        assert.equal(new HostPublisher({ media: fakeMedia({ display: false }) }).canShare(), false, 'a phone');
        assert.equal(await new HostPublisher({ media: fakeMedia({ display: false }) }).share(), false);

        const session = fakeHostSession();
        const changes = [];
        const publisher = new HostPublisher({ media: fakeMedia(), session: () => session, onChange: (what) => changes.push(what) });
        assert.equal(await publisher.share(), true);
        const screen = session.published[0];
        assert.equal(screen.options.source, SOURCE_SCREEN_SHARE);
        assert.equal(screen.options.simulcastLayers, false, 'one full-size layer');

        screen.track.end();
        await flush();
        assert.deepEqual(session.unpublished, [screen.track]);
        assert.deepEqual(changes, ['screen_ended']);
        assert.equal(publisher.has('screen'), false);
    },

    'the hosts\' slide strip keeps each picture while its slide stays: a fresh URL never re-downloads, only order moves nodes': () => {
        const doc = fakeDocument();
        const list = doc.createElement('ol');
        let replaced = 0;
        const replace = list.replaceChildren.bind(list);
        list.replaceChildren = (...nodes) => { replaced++; replace(...nodes); };
        const drawn = [];
        const draw = (body, slide, index) => {
            drawn.push(`${slide.id}@${index}`);
            const words = doc.createElement('p');
            words.textContent = `${slide.id} ${index}`;
            body.replaceChildren(words);
        };
        const pictureOf = (id) => list.children.find((item) => item.dataset.slideId === id).children[0];

        patchSlideList(list, [{ id: 'a', url: 'a?sig=1' }, { id: 'b', url: 'b?sig=1' }], draw);
        const [itemA, itemB] = list.children;
        const [pictureA, pictureB] = [pictureOf('a'), pictureOf('b')];
        assert.deepEqual([pictureA.tagName, pictureA.src, pictureB.src, replaced], ['img', 'a?sig=1', 'b?sig=1', 1]);

        // The next poll: every URL signed again - the same nodes, the same src, nothing replaced; the rest drawn anew
        patchSlideList(list, [{ id: 'a', url: 'a?sig=2' }, { id: 'b', url: 'b?sig=2' }], draw);
        assert.deepEqual([list.children[0] === itemA, list.children[1] === itemB, pictureOf('a') === pictureA, pictureA.src, pictureB.src, replaced], [true, true, true, 'a?sig=1', 'b?sig=1', 1]);
        assert.equal(itemA.children[1].textContent, 'a 0');

        // Moved: the same nodes in the new order; a removed slide's item goes, a new one gets its own picture
        patchSlideList(list, [{ id: 'b', url: 'b?sig=3' }, { id: 'a', url: 'a?sig=3' }], draw);
        assert.deepEqual([list.children[0] === itemB, list.children[1] === itemA, pictureB.src, itemA.children[1].textContent, replaced], [true, true, 'b?sig=1', 'a 1', 2]);
        patchSlideList(list, [{ id: 'b', url: 'b?sig=4' }, { id: 'c', url: 'c?sig=4' }], draw);
        assert.deepEqual([list.children.length, list.children[0] === itemB, pictureOf('c').src, pictureA.parentNode === itemA && itemA.parentNode], [2, true, 'c?sig=4', null]);
    },
    'a slide picture takes its newest link only when its own fails: once per link, a few times in a row at most': () => {
        const doc = fakeDocument();
        const list = doc.createElement('ol');
        patchSlideList(list, [{ id: 'a', url: 'a?sig=1' }], () => {});
        const picture = list.children[0].children[0];

        // Loaded fine: new links are kept aside, never loaded
        picture.fire('load');
        patchSlideList(list, [{ id: 'a', url: 'a?sig=2' }], () => {});
        assert.deepEqual([picture.src, picture.dataset.freshSrc], ['a?sig=1', 'a?sig=2']);

        // Its link expired before it loaded (lazy, scrolled into view late): the newest one, once
        picture.fire('error');
        assert.equal(picture.src, 'a?sig=2');
        picture.fire('error');
        assert.equal(picture.src, 'a?sig=2', 'the same link is never asked twice');

        // A file really gone: one try per new link, MAX_RETRIES in a row, then it rests
        for (let sig = 3; sig < 10; sig++) {
            patchSlideList(list, [{ id: 'a', url: `a?sig=${sig}` }], () => {});
            picture.fire('error');
        }
        assert.equal(picture.src, `a?sig=${1 + MAX_RETRIES}`);

        // The preview's picture the same way
        const preview = slidePicture(doc, 'b?sig=1');
        keepFresh(preview, 'b?sig=2');
        assert.equal(preview.src, 'b?sig=1');
        preview.fire('error');
        assert.equal(preview.src, 'b?sig=2');
    },
    'the hosts\' preview redraws only what changed: the same slide keeps its picture, the same tiles are not moved': () => {
        const doc = fakeDocument();
        const box = doc.createElement('div');
        let built = 0;
        const slide = (url) => () => {
            built++;
            const img = doc.createElement('img');
            img.src = url;

            return [img];
        };

        assert.equal(patchMain(box, 'slide|a', slide('a?sig=1')), true);
        const picture = box.children[0];
        assert.equal(patchMain(box, 'slide|a', slide('a?sig=2')), false);
        assert.deepEqual([built, box.children[0] === picture, picture.src], [1, true, 'a?sig=1']);
        assert.equal(patchMain(box, 'slide|b', slide('b?sig=2')), true);
        assert.deepEqual([built, box.children[0].src], [2, 'b?sig=2']);

        const tiles = doc.createElement('div');
        const [one, two] = [doc.createElement('video'), doc.createElement('video')];
        assert.equal(patchChildren(tiles, [one, two]), true);
        assert.equal(patchChildren(tiles, [one, two]), false);
        assert.equal(patchChildren(tiles, [two, one]), true);
        assert.deepEqual([tiles.children[0] === two, tiles.children.length], [true, 2]);
    },
    'share screen: the picker, the beat, then the stage\'s share - a refused share takes the screen down at once': async () => {
        let steps = [];
        const publisher = (shares) => ({
            async share() { steps.push('picker'); return shares; },
            async stop(kind) { steps.push(`stop ${kind}`); },
        });
        const claim = (answer) => async () => { steps.push('share'); return answer; };
        const announce = async () => { steps.push('beat'); };

        // The beat first: presence says "screen" before the stage's one signal names it
        assert.equal(await shareScreen(publisher(true), claim(true), announce), 'shared');
        assert.deepEqual(steps, ['picker', 'beat', 'share']);

        steps = [];
        assert.equal(await shareScreen(publisher(true), claim(false), announce), 'refused');
        assert.deepEqual(steps, ['picker', 'beat', 'share', 'stop screen', 'beat']);

        // The picker cancelled: the stage is never asked
        steps = [];
        assert.equal(await shareScreen(publisher(false), claim(true), announce), 'not_shared');
        assert.deepEqual(steps, ['picker']);
    },
    'the stage\'s look (compete.scss): page tokens only, AA in light and dark, text wraps, no wider than its column': () => {
        const require = createRequire(import.meta.url);
        const css = require('sass').compile(new URL('../assets/styles/compete.scss', import.meta.url).pathname).css;
        const rules = [...css.matchAll(/([^{}]+)\{([^{}]*)\}/g)].map(([, selectors, body]) => ({ selectors: selectors.split(',').map((one) => one.trim()), body }));
        const rulesOf = (selector) => rules.filter((rule) => rule.selectors.includes(selector)).map((rule) => rule.body).join(';');
        const own = rules.filter((rule) => rule.selectors.some((one) => one.startsWith('.compete-live-stage')));
        assert.ok(own.length >= 15, 'the stage has its styles');

        for (const rule of own) {
            for (const [, property, value] of rule.body.matchAll(/(?:^|;)\s*(color|background|background-color|border-bottom):\s*([^;]+)/g)) {
                assert.ok(/var\(--compete-[a-z-]+\)/.test(value), `${rule.selectors.join(',')} ${property}: ${value}`);
            }
        }

        // `.compete-stage` is the page's own layout (camera beside the screens): a card style on it narrows every page
        const page = readFileSync(new URL('../templates/compete/page.html.twig', import.meta.url), 'utf8');
        assert.match(page, /class="compete-stage"/);
        assert.doesNotMatch(rulesOf('.compete-stage'), /max-width|box-shadow|padding/);

        // A shared screen: the hosts' cameras stand under it, every name is a pill as wide as the name
        const screenMain = rulesOf('.compete-live-stage[data-main=screen] .compete-live-stage__main');
        assert.match(screenMain, /aspect-ratio:\s*auto/);
        assert.match(rulesOf('.compete-live-stage__video .compete-video-tile-name'), /right:\s*auto/);
        // The lobby: above the clock
        assert.match(rulesOf(".compete[data-screen=waiting] .compete-main > [data-compete-panel=stage]"), /order:\s*-1/);

        const card = rulesOf('.compete-live-stage');
        assert.match(card, /overflow-wrap:\s*anywhere/, 'a long name wraps');
        assert.match(card, /max-width:\s*34rem/);
        assert.match(card, /width:\s*100%/);
        assert.match(card, /min-width:\s*0/);
        assert.match(rulesOf('.compete-live-stage__slide'), /object-fit:\s*contain/, 'a slide is never cut');
        assert.match(rulesOf('.compete-live-stage__who'), /min-width:\s*0/);
        assert.match(rulesOf('.compete-live-stage[hidden]'), /display:\s*none/);
        assert.match(rulesOf('.compete-live-stage__line[hidden]'), /display:\s*none/);
        assert.match(rulesOf('.compete-live-stage__heard[hidden]'), /display:\s*none/);

        const tokens = (body) => Object.fromEntries([...body.matchAll(/--compete-([a-z-]+):\s*(#[0-9a-f]{6}|#[0-9a-f]{3})\b/gi)].map(([, name, value]) => [name, value.length === 4 ? `#${[...value.slice(1)].map((c) => c + c).join('')}` : value]));
        const light = tokens(rules.find((rule) => rule.selectors.includes('.compete') && rule.body.includes('--compete-surface')).body);
        const dark = tokens(css.slice(css.indexOf('@media (prefers-color-scheme: dark)')).match(/\.compete\s*\{([^{}]*)/)[1]);
        const luminance = (hex) => {
            const [r, g, b] = [1, 3, 5].map((at) => parseInt(hex.slice(at, at + 2), 16) / 255).map((c) => (c <= 0.03928 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4));

            return 0.2126 * r + 0.7152 * g + 0.0722 * b;
        };
        const contrast = (a, b) => (Math.max(luminance(a), luminance(b)) + 0.05) / (Math.min(luminance(a), luminance(b)) + 0.05);
        const tokenOf = (selector, property) => rulesOf(selector).match(new RegExp(`(?:^|;)\\s*${property}:\\s*var\\(--compete-([a-z-]+)\\)`))?.[1];
        // What each text stands on: the card's surface, the main part's own background, the line's warning background
        const pairs = [
            ['.compete-live-stage__caption', '.compete-live-stage'],
            ['.compete-live-stage__heard-person', '.compete-live-stage__heard-person'],
            ['.compete-live-stage__line', '.compete-live-stage__line'],
            ['.compete-live-stage__words', '.compete-live-stage__main'],
            ['.compete-live-stage__title', '.compete-live-stage__main'],
            ['.compete-live-stage__empty', '.compete-live-stage__main'],
            ['.compete-live-stage', '.compete-live-stage'],
            // Live: the results beside the cameras, the newest finish marked
            ['.compete-live-stage__live-results', '.compete-live-stage__live-results'],
            ['.compete-live-stage__result--newest', '.compete-live-stage__result--newest'],
        ];

        // Live: wider than the other scenes, the boxes it hides really hidden, results beside the cameras on a computer
        assert.match(rulesOf('.compete-live-stage[data-scene=live]'), /max-width:\s*72rem/);
        assert.match(rulesOf('.compete-live-stage__live > .compete-live-stage__video[hidden]'), /display:\s*none/);
        assert.match(rulesOf('.compete-live-stage__puzzles[hidden]'), /display:\s*none/);
        assert.match(rulesOf('.compete-live-stage__puzzles .compete-video-tile-name'), /right:\s*auto/);

        for (const [textSelector, backgroundSelector] of pairs) {
            const text = tokenOf(textSelector, 'color');
            const background = tokenOf(backgroundSelector, 'background') ?? tokenOf(backgroundSelector, 'background-color');
            assert.ok(text && background, `${textSelector} on ${backgroundSelector}`);

            for (const [scheme, colours] of [['light', light], ['dark', dark]]) {
                assert.ok(colours[text] && colours[background], `${scheme}: --compete-${text} / --compete-${background}`);
                assert.ok(contrast(colours[text], colours[background]) >= 4.5, `${scheme}: ${textSelector} ${text} ${colours[text]} on ${background} ${colours[background]}`);
            }
        }
    },

    // Review of S (venue-parts.md §3 "As built: S"): the panel goes at the guest's round countdown (not in SCREENS), and
    // standing ended only on a draw - so the guest's puzzle camera kept mirroring into the spectators' meeting
    'a guest standing on the stage: the panel\'s unmount at their round\'s countdown takes them out of the public meeting': async () => {
        assert.equal(SCREENS.includes('countdown'), false, 'the panel is unmounted at the countdown');
        assert.equal(SCREENS.includes('running'), false);
        standingOnStage(false);
        const sessions = [];
        const hall = { async publish() { return {}; }, async unpublish() {}, async replaceTrack() { return {}; } };
        const doc = { querySelector: (selector) => (selector === '[data-compete-stage-url]' ? { getAttribute: () => '/api/compete/TOKEN/stage' } : null) };
        const request = async () => ({ ok: true, json: async () => ({ provider: 'realtimekit', token: 'stage-key', identity: 'p:abc', voices: ['*'] }) });
        const join = async () => {
            const session = { left: false, async leave() { this.left = true; }, onConnectionState: () => () => {}, async limitCamera() {}, async publish() { return {}; } };
            sessions.push(session);

            return session;
        };
        const room = joinPublicRoom({ role: 'guest', hall, doc, request, join, timers: fakeTimers() });
        const setup = setUpPanel({ answers: [{ stage: stage({ guests: ['abc'] }), me: { invite: null } }] });
        setup.context.participantId = 'abc';
        setup.panel.mount(setup.element, setup.context);
        await setup.timers.advance(0);
        await flush();
        assert.equal(sessions.length, 1, 'standing on the stage: in the public meeting');
        assert.equal(sessions[0].left, false);

        // panels.js: the round's countdown is no screen of the stage panel - unmounted
        setup.panel.unmount();
        await flush();
        assert.equal(sessions[0].left, true, 'out of the public meeting with the panel');
        room.leave();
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
