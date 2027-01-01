// Runs the lounge panel (assets/online/lounge_panel.js, venue-parts.md §4) through its scenarios and prints
// {scenario: "ok" | error} as JSON - tests/OnlineLoungePanelScriptTest.php asserts every one is "ok": a raised hand and
// its place, a host's mute reflected (the microphone closes at the next read), "Hear the talk", the chat drawn as text
// only (a line without a name is not drawn and its name asked for, hidden people, own / others' actions), a refusal that
// keeps the text, the pacing of both reads, resumed(), the non-modal <dialog> Android's Back closes, video down and
// letting go on unmount. Pure: a fake document and fake timers, no DOM, no waits.

import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import {
    loungeApplies,
    CAMERA_TOLD_KEY,
    changeReadDelayMs,
    cameraView,
    chatView,
    CHECK_MS,
    CHECK_SPREAD_MS,
    createLoungePanel,
    HIDDEN_KEY,
    MAX_TEXT,
    PAGE_TILES_NARROW,
    PAGE_TILES_WIDE,
    pageOf,
    sessionCameras,
    STALE_CAMERAS_MS,
    TALK_ATTRIBUTE,
    TALK_EVENT,
    tileSources,
    TILES_REFRESH_MS,
    voiceView,
    VOICES_COUNTED_FROM,
} from '../assets/online/lounge_panel.js';
import { flagOf } from '../assets/online/people.js';
import { createLoungeTalkPanel, hearUrl, VIDEO_CHECK_MS } from '../assets/online/lounge_talk_panel.js';
import { POLL_MS } from '../assets/online/stage_panel.js';
import { SETTINGS } from '../assets/online/round_settings.js';
import { panelTexts, registeredPanels } from '../assets/online/panels.js';
import { fill } from '../assets/online/compete_flow.js';
import { chooseTranslation } from '../assets/translation_choice.js';
import { CAMERAS_WITHOUT_STREAM_MS, CAMERAS_WITHOUT_STREAM_SPREAD_MS, CHANGE_READ_AFTER_MS, MIN_BETWEEN_READS_MS, SPREAD_MS, WITHOUT_STREAM_MS } from '../assets/online/paced_reader.js';

// The venue's reads without a live stream, with the harness' random 0.5
const PACE_WITHOUT_STREAM_MS = CAMERAS_WITHOUT_STREAM_MS + CAMERAS_WITHOUT_STREAM_SPREAD_MS / 2;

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
    for (let i = 0; i < 8; i++) {
        await Promise.resolve();
    }
}

function fakeElement(doc, tag) {
    const listeners = {};
    const attributes = {};
    const element = {
        tagName: tag,
        ownerDocument: doc,
        children: [],
        hidden: false,
        disabled: false,
        open: false,
        shownModal: false,
        value: '',
        type: '',
        id: '',
        className: '',
        placeholder: '',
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
        getAttribute: (name) => attributes[name] ?? null,
        addEventListener: (type, fn) => { listeners[type] = fn; },
        click() {
            listeners.click?.();
        },
        // An event of another panel on this element ("Join the talk" of the result window: TALK_EVENT on the card)
        dispatchEvent(event) {
            listeners[event.type]?.(event);

            return true;
        },
        submit() {
            listeners.submit?.({ preventDefault: () => {} });
        },
        input(value) {
            this.value = value;
            listeners.input?.();
        },
        focus() {},
        show() {
            this.open = true;
        },
        showModal() {
            this.open = true;
            this.shownModal = true;
        },
        close() {
            this.open = false;
        },
        append(...nodes) {
            this.children.push(...nodes);
        },
        replaceChildren(...nodes) {
            this._text = '';
            this.children = [...nodes];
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
    };

    return element;
}

function fakeDocument() {
    const created = [];
    const doc = {
        created,
        createElement: (tag) => {
            created.push(tag);

            return fakeElement(doc, tag);
        },
        createTextNode: (text) => ({ textContent: String(text) }),
    };

    return doc;
}

function memoryStorage(values = {}) {
    const data = new Map(Object.entries(values));

    return {
        getItem: (key) => data.get(key) ?? null,
        setItem: (key, value) => data.set(key, String(value)),
        data,
    };
}

const ME = '0190a000-0000-7000-8000-00000000000a';
const ID = (n) => `0190a000-0000-7000-8000-${String(n).padStart(12, '0')}`;
const PAYLOAD = '<img src=x onerror=alert(1)>';

function directory(names, { state = 'ready' } = {}) {
    const listeners = new Set();
    const missed = [];
    const changes = { count: 0 };

    return {
        personById: (id) => (names[id] === undefined ? null : { id, name: names[id], video: `v-${id}` }),
        onChange: (fn) => {
            listeners.add(fn);

            return () => listeners.delete(fn);
        },
        missedId: (id) => missed.push(id),
        changed: () => { changes.count += 1; },
        state: () => state,
        listeners,
        missed,
        changes,
    };
}

function venue({
    voice = false, hand = null, refused = null, handsForced = false, voices = [], heard = ['h:*'], chat = 'open', open = true, video = true,
    cameras = [], seen = ['h:*'], camera = 'off', wall = [], cameraAsItWas = true, cameraAgain = false, changesAtMs = null, cameraDevice = null, cameraStaysOff = null, roundVideo = true,
    tables = [], tablesOpenable = true, table = null,
} = {}) {
    return {
        lounge: { open, opensAtMs: 0, closesAtMs: 1, changesAtMs, chat, handsForced, maxVoices: 12, voices, hands: [], heard, cameras, seen, tables, tablesOpenable, maxTables: 25, maxSeats: 8 },
        me: { id: ME, refused, voice, hand, video, camera, cameraAsItWas, cameraAgain, cameraDevice, cameraStaysOff, roundVideo, table },
        wall,
    };
}

// The cameras the room has (the runtime's loungeCameras(), already filtered by the session's list)
const roomCamera = (n, extra = {}) => ({ identity: `v-${ID(n)}`, kind: 'participant', id: ID(n), name: `P${n}`, country: 'cz', avatar: null, ...extra });
const cameraRef = (n, round = 'r1') => ({ kind: 'participant', id: ID(n), round, video: `v-${ID(n)}` });

function fakeVideo({ status = { inHall: true, unreachable: false, micOn: false, micError: null, hearing: 0, audioBlocked: false, publishing: false, canShowCamera: true }, cameras = [] } = {}) {
    const calls = [];
    // The whole plan - with the microphone's freshness (`speakAsOfMs`) and `onHallJoined`
    const plans = [];

    return {
        calls,
        plans,
        status,
        retried: 0,
        lounge(plan) {
            calls.push({ voices: plan.voices, hear: plan.hear, speak: plan.speak });
            plans.push(plan);
        },
        loungeStatus() {
            return this.status;
        },
        retryVideo() {
            this.retried++;
        },
        retryLoungeMicrophone() {},
        // The hosts while solving (lounge_talk_panel.js): what the stage plays on this page, whether it is on air, and the
        // person's own word about it (compete_video_page.js hostsWish(), told by a tap)
        stages: [],
        stage(plan) {
            this.stages.push(plan);
        },
        airs: [],
        stageAir(live) {
            this.airs.push(live);
        },
        wish: 'hear',
        hostsWish() {
            return this.wish;
        },
        told: null,
        onHosts(listener) {
            this.told = listener;

            return () => { this.told = null; };
        },
        tap(wish) {
            this.wish = wish;
            this.told?.();
        },
        justNow: null,
        voicesJustNow() {
            return this.justNow;
        },
        cameras,
        loungeCameras() {
            return this.cameras;
        },
        last() {
            return calls[calls.length - 1] ?? null;
        },
        lastPlan() {
            return plans[plans.length - 1] ?? null;
        },
    };
}

function setUpPanel({
    storage = memoryStorage(),
    venues = [venue()],
    chats = [{ messages: [], more: false, deleted: [], last: 0 }],
    names = { [ID(1)]: 'Anna', [ID(2)]: 'Ben' },
    people = directory(names),
    video = fakeVideo(),
    streamLive = true,
    voiceAnswers = [{ done: true }],
    sendAnswers = [{ done: true }],
    reportAnswers = [{ done: true }],
    blockAnswers = [{ done: true }],
    blockToken = null,
    cameraAnswers = [{ done: true, status: 'on' }],
    tableAnswers = [{ done: true, status: 'sitting' }],
    wide = false,
} = {}) {
    const timers = fakeTimers();
    const doc = fakeDocument();
    const element = fakeElement(doc, 'div');
    // The page puts the token of "Block" only for the link's own signed-in player
    element.dataset = blockToken === null ? {} : { competeLoungeBlockToken: blockToken };
    const log = { notices: [], venue: [], lounge: [], voice: [], send: [], deleted: [], reported: [], blocked: [], camera: [], cameraDevices: [], table: [] };
    const tableQueue = [...tableAnswers];
    const cameraQueue = [...cameraAnswers];
    const reportQueue = [...reportAnswers];
    const blockQueue = [...blockAnswers];
    const venueQueue = [...venues];
    const chatQueue = [...chats];
    const voiceQueue = [...voiceAnswers];
    const sendQueue = [...sendAnswers];
    const stream = { live: streamLive };
    const take = (queue) => (queue.length > 1 ? queue.shift() : queue[0]);
    const panel = createLoungePanel({ storage, readerOptions: { now: timers.now, random: () => 0.5, timers }, now: timers.now, tileTimers: timers, wide: () => wide });
    const context = {
        api: {
            venue: async () => {
                log.venue.push(timers.now());
                const next = take(venueQueue);

                if (next === 'hangs') {
                    return new Promise(() => {});
                }

                return next === 'offline' ? { kind: 'offline' } : { kind: 'ok', data: next };
            },
            lounge: async ({ after, table = null }) => {
                log.lounge.push({ at: timers.now(), after, table });

                return { kind: 'ok', data: take(chatQueue) };
            },
            loungeVoice: async ({ action }) => {
                log.voice.push(action);

                return { kind: 'ok', data: take(voiceQueue) };
            },
            loungeSend: async ({ id, text, tableId = null }) => {
                log.send.push({ id, text, tableId });

                return { kind: 'ok', data: take(sendQueue) };
            },
            loungeDelete: async ({ id }) => {
                log.deleted.push(id);

                return { kind: 'ok', data: { done: true } };
            },
            loungeReport: async ({ id }) => {
                log.reported.push(id);

                return { kind: 'ok', data: take(reportQueue) };
            },
            loungeBlock: async ({ id, csrfToken }) => {
                log.blocked.push({ id, csrfToken });

                return { kind: 'ok', data: take(blockQueue) };
            },
            loungeTable: async (body) => {
                log.table.push(body);

                return { kind: 'ok', data: take(tableQueue) };
            },
            loungeCamera: async ({ action, deviceId }) => {
                log.camera.push(action);
                log.cameraDevices.push(deviceId);
                const next = take(cameraQueue);

                return next === 'offline' ? { kind: 'offline' } : { kind: 'ok', data: next };
            },
        },
        t: (key) => key,
        tc: (key, count) => `${key}:${count}`,
        participantId: ME,
        device: () => ({ id: 'device-1', look: 'both', sound: true }),
        people: () => people,
        notify: (text, level) => log.notices.push([text, level]),
        streamLive: () => stream.live,
        camerasStream: () => ({ live: stream.live, silentAtMs: stream.silentAtMs, heardUntilMs: stream.live ? timers.now() : stream.heardUntilMs ?? null }),
        video: () => video,
    };

    return { panel, element, context, timers, log, people, video, storage, doc, stream };
}

const byClass = (name) => (node) => typeof node.className === 'string' && node.className.split(' ').includes(name);
const lines = (element) => element.find(byClass('compete-lounge__lines')).children.filter((node) => byClass('compete-lounge__line-item')(node));

async function mounted(options) {
    const setup = setUpPanel(options);
    setup.panel.mount(setup.element, setup.context);
    setup.panel.update({}, { screen: 'finished' });
    await setup.timers.advance(0);

    return setup;
}

// The hosts heard while solving: the panel reads the stage as a listener - `stages` are its answers, one per read
function talkPanel({ stages = [{ stage: null, refused: 'still_solving', live: true, voices: ['h:0a1b2c3d4e5f6071'] }] } = {}) {
    const timers = fakeTimers();
    const doc = fakeDocument();
    const element = fakeElement(doc, 'div');
    element.setAttribute('data-compete-stage-url', '/api/compete/t/stage');
    const log = { stage: [], urls: [], venue: [] };
    const queue = [...stages];
    const video = fakeVideo();
    const device = { look: 'both', sound: true };
    const fetch = async (url) => {
        log.stage.push(timers.now());
        log.urls.push(url);
        const data = queue.length > 1 ? queue.shift() : queue[0];

        return { ok: true, status: 200, json: async () => (typeof data === 'function' ? data() : data) };
    };
    const panel = createLoungeTalkPanel({ fetch, readerOptions: { now: timers.now, random: () => 0.5, timers } });
    const context = {
        api: {
            venue: async () => {
                log.venue.push(timers.now());

                return { kind: 'ok', data: venue() };
            },
        },
        streamLive: () => true,
        video: () => video,
        device: () => device,
        clock: { serverNow: () => timers.now() },
    };

    return { panel, element, context, timers, log, video, device };
}

// ---- scenarios

// F3: a table of the lounge as the venue lists it
const tableRef = (n, extra = {}) => ({ id: `t-${n}`, number: n, name: null, knock: false, seats: [], knocks: [], hosts: 0, closesAtMs: 9_999_999, countdownFromMs: null, ...extra });
const ownTable = (n, extra = {}) => ({ id: `t-${n}`, status: 'sitting', knocks: [], voices: ['h:*', `v-${ID(1)}`], cameras: ['h:*', `v-${ID(1)}`], seats: {}, moderator: false, ...extra });
const tablesPart = (element) => element.find(byClass('compete-lounge__tables'));
const button = (root, text) => root.find((node) => node.tagName === 'button' && node.textContent === text);

const tableScenarios = {
    'F3: the tables are listed with the opener\'s name as text, Table N without one, the seats, Knock first, a moderator and a full table': async () => {
        const { element } = await mounted({ venues: [venue({ tables: [
            tableRef(1, { name: PAYLOAD, seats: [ID(1), ID(2)], knock: true }),
            tableRef(2, { hosts: 1 }),
            tableRef(3, { seats: [1, 2, 3, 4, 5, 6, 7, 8].map(ID) }),
        ] })] });
        const part = tablesPart(element);
        assert.ok(part && !part.hidden, 'the tables part shows');
        const rows = part.find(byClass('compete-lounge__table-list')).children;
        assert.equal(rows.length, 3);
        assert.equal(rows[0].find(byClass('compete-lounge__table-name')).textContent, 'lounge_table_named', 'the name goes into a text, never HTML');
        assert.equal(rows[1].find(byClass('compete-lounge__table-name')).textContent, 'lounge_table_number');
        assert.match(rows[0].find(byClass('compete-lounge__table-facts')).textContent, /lounge_table_knock_first/);
        assert.match(rows[1].find(byClass('compete-lounge__table-facts')).textContent, /lounge_table_moderator/, '"A moderator is here" on the list too');
        assert.equal(button(rows[0], 'lounge_table_knock').disabled, false);
        assert.equal(button(rows[1], 'lounge_table_join').disabled, false);
        assert.equal(button(rows[2], 'lounge_table_full').disabled, true, 'eight seats taken: no Join');
        assert.equal(button(part, 'lounge_table_open').hidden, false, '"Open a table" while one may be opened');
    },

    'F3: "Open a table" sends the name and Knock first, the video goes to the table only after that tap, Leave brings it back to the hall': async () => {
        const sitting = venue({ tables: [tableRef(1, { seats: [ME] })], table: ownTable(1), tablesOpenable: false });
        const setup = await mounted({ venues: [venue(), sitting, sitting, venue()], tableAnswers: [{ done: true, status: 'sitting' }, { done: true, status: 'left' }] });
        const { element, log, video, timers } = setup;
        const part = tablesPart(element);
        button(part, 'lounge_table_open').click();
        const form = part.find(byClass('compete-lounge__table-new'));
        assert.equal(form.hidden, false);
        form.find((node) => node.id === 'compete-lounge-table-name').value = 'Coffee';
        form.find((node) => node.id === 'compete-lounge-table-knock').checked = true;
        form.submit();
        await timers.advance(0);
        assert.equal(log.table.length, 1);
        assert.equal(log.table[0].action, 'open');
        assert.equal(log.table[0].name, 'Coffee');
        assert.equal(log.table[0].knock, true);
        assert.match(log.table[0].tableId, /^[0-9a-f-]{36}$/, 'the page makes the table\'s id (a resend opens nothing twice)');
        // The venue lists the opener at a table of another id (the fake's t-1): no table this page tapped
        await timers.advance(PACE_WITHOUT_STREAM_MS);
        await timers.advance(PACE_WITHOUT_STREAM_MS);
        const own = part.find(byClass('compete-lounge__own-table'));
        assert.equal(own.hidden, false, 'one\'s own table shows');
        // A table the page did not open from this tap (another device sat down): the hall's video stays until "Sit down"
        assert.equal(video.lastPlan().table ?? null, null, 'no tap here yet: still the hall');
        button(own, 'lounge_table_sit_down').click();
        await timers.advance(0);
        assert.equal(video.lastPlan().table, 't-1', 'the video goes to the table');
        assert.deepEqual(video.lastPlan().voices, ['h:*', `v-${ID(1)}`], 'whom the server lists at the table');
        assert.equal(video.lastPlan().speak, false, 'the microphone stays off until tapped');
        button(own, 'lounge_table_mic').click();
        await timers.advance(0);
        assert.equal(video.lastPlan().speak, true, 'the table\'s own microphone');
        assert.equal(element.find(byClass('compete-lounge__tabs')).hidden, true, 'the hall\'s views step aside at a table');
        button(own, 'lounge_table_leave').click();
        await timers.advance(0);
        assert.equal(log.table[1].action, 'leave');
        assert.equal(video.lastPlan().table ?? null, null, 'back in the hall at once');
        assert.equal(video.lastPlan().speak, false);
    },

    'F3: on the way to the table\'s room the page says "Moving to", never "No video now"; a device without a part in the video has a chat': async () => {
        const sitting = venue({ tables: [tableRef(3, { seats: [ME] })], table: ownTable(3) });
        // The room is being joined: no session yet, the device has its part (walk of 2026-12-20: "No video now" all the way)
        const video = fakeVideo({ status: { inHall: false, videoRole: true, unreachable: false, micOn: false, micError: null, hearing: 0, audioBlocked: false } });
        const { element, timers } = await mounted({ video, venues: [sitting] });
        const own = tablesPart(element).find(byClass('compete-lounge__own-table'));
        button(own, 'lounge_table_sit_down').click();
        await timers.advance(0);
        assert.equal(video.lastPlan().table, 't-3');
        const note = () => own.find(byClass('compete-lounge__own-note')).textContent;
        assert.match(note(), /lounge_table_moving/);
        assert.doesNotMatch(note(), /lounge_table_video_down/);
        assert.equal(button(own, 'lounge_table_mic').hidden, false, 'the microphone can be readied on the way');

        // Joined: neither
        video.status = { ...video.status, inHall: true };
        own.find(byClass('compete-lounge__table-mic')).click();
        await timers.advance(0);
        assert.doesNotMatch(note(), /lounge_table_moving|lounge_table_video_down/);

        // A device without a part in the video (a second screen): the table is a chat there
        video.status = { ...video.status, inHall: false, videoRole: false };
        own.find(byClass('compete-lounge__table-mic')).click();
        await timers.advance(0);
        assert.match(note(), /lounge_table_video_down/);
        assert.equal(own.find(byClass('compete-lounge__table-mic')).hidden, true);
    },

    'F3: Join sits down at once - the video goes there; a refused table key goes back to the hall and says why': async () => {
        const sitting = venue({ tables: [tableRef(2, { seats: [ID(1), ME] })], table: ownTable(2) });
        const { element, log, video, timers } = await mounted({ venues: [venue({ tables: [tableRef(2, { seats: [ID(1)] })] }), sitting] });
        const part = tablesPart(element);
        button(part, 'lounge_table_join').click();
        await timers.advance(0);
        await timers.advance(PACE_WITHOUT_STREAM_MS);
        assert.deepEqual(log.table[0], { action: 'join', tableId: 't-2' });
        assert.equal(video.lastPlan().table, 't-2');
        video.lastPlan().onTableRefused('t-2');
        await timers.advance(0);
        assert.equal(video.lastPlan().table ?? null, null, '`not_at_table`: the hall again, no retry');
        assert.match(part.find(byClass('compete-lounge__tables-line')).textContent, /lounge_table_refused_not_at_table/);

        // Sat down again; the table closes (Call tables back): its room ends - the hall again, read at once, no "not at
        // this table" (walk of 2026-12-20: it stood after every close)
        button(part, 'lounge_table_sit_down').click();
        await timers.advance(0);
        assert.equal(video.lastPlan().table, 't-2');
        const reads = log.venue.length;
        video.lastPlan().onTableRefused('t-2', 'ended');
        await timers.advance(0);
        await timers.advance(0);
        assert.equal(video.lastPlan().table ?? null, null, 'the room ended: the hall again');
        assert.equal(part.find(byClass('compete-lounge__tables-line')).textContent, '', 'a close says nothing by itself');
        // A close ends the room of every seated page at one moment: their reads are spread like a signal's, never at once
        assert.equal(log.venue.length, reads, 'no read at once after a close');
        await timers.advance(SPREAD_MS + MIN_BETWEEN_READS_MS);
        assert.equal(log.venue.length, reads + 1, 'the venue is read within the spread - it tells why');
    },

    'F3: a knock waits; the people at the table see it with Let in / Not now': async () => {
        const knocking = venue({ tables: [tableRef(4, { knock: true, seats: [ID(1)], knocks: [ME] })], table: ownTable(4, { status: 'knocking', voices: [], cameras: [] }) });
        const first = await mounted({ venues: [venue({ tables: [tableRef(4, { knock: true, seats: [ID(1)] })] }), knocking], tableAnswers: [{ done: true, status: 'knocking' }] });
        button(tablesPart(first.element), 'lounge_table_knock').click();
        await first.timers.advance(0);
        await first.timers.advance(PACE_WITHOUT_STREAM_MS);
        const own = tablesPart(first.element).find(byClass('compete-lounge__own-table'));
        assert.match(own.find(byClass('compete-lounge__own-title')).textContent, /lounge_table_knocking/);
        assert.equal(button(own, 'lounge_table_cancel').hidden, false, 'the knock can be taken back');
        assert.equal(first.video.lastPlan().table ?? null, null, 'nobody at the table hears a knocker');

        const host = await mounted({ venues: [venue({ tables: [tableRef(4, { seats: [ME], knocks: [ID(2)] })], table: ownTable(4, { knocks: [ID(2)] }) })], tableAnswers: [{ done: true, letIn: true }] });
        const knocks = tablesPart(host.element).find(byClass('compete-lounge__knocks'));
        assert.equal(knocks.children.length, 1);
        assert.match(knocks.children[0].textContent, /lounge_table_would_join/);
        const readsBefore = host.log.venue.length;
        button(knocks.children[0], 'lounge_table_let_in').click();
        await host.timers.advance(0);
        assert.deepEqual(host.log.table[0], { action: 'answer', tableId: 't-4', knockerId: ID(2), letIn: true });
        await host.timers.advance(0);
        // The page's own act read at once - right after the mount's read, no spread, no 3 s gap (walk of 2026-12-20)
        assert.equal(host.log.venue.length, readsBefore + 1, 'the venue is read at once after the page\'s own act');
    },

    'F3: the table\'s chat reads only on its own signal, sends with the table, and a table without video is a chat': async () => {
        const sitting = venue({ video: false, tables: [tableRef(5, { seats: [ME] })], table: ownTable(5) });
        const { element, panel, log, timers } = await mounted({ venues: [sitting], chats: [{ messages: [], more: false, deleted: [], last: 0 }] });
        await timers.advance(0);
        const reads = () => log.lounge.filter((read) => read.table === 't-5').length;
        const before = reads();
        assert.ok(before >= 1, 'the table\'s chat is read when one sits down');
        panel.received({ type: 'online.table', table: 't-9' });
        await timers.advance(SPREAD_MS + MIN_BETWEEN_READS_MS);
        assert.equal(reads(), before, 'another table\'s signal reads nothing');
        panel.received({ type: 'online.table', table: 't-5' });
        await timers.advance(SPREAD_MS + MIN_BETWEEN_READS_MS);
        assert.equal(reads(), before + 1, 'its own signal reads once');
        const own = tablesPart(element).find(byClass('compete-lounge__own-table'));
        const form = own.find(byClass('compete-lounge__table-form'));
        form.find((node) => node.id === 'compete-lounge-table-text').value = 'Hi table';
        button(own, 'lounge_table_sit_down').click();
        form.submit();
        await timers.advance(0);
        assert.equal(log.send.at(-1).tableId, 't-5');
        assert.equal(log.send.at(-1).text, 'Hi table');
        assert.equal(button(own, 'lounge_table_mic').hidden, true, 'no video: no microphone, the chat stays');
        assert.match(own.find(byClass('compete-lounge__own-note')).textContent, /lounge_table_video_down/);
    },

    'F3: a host in the table\'s room says "A moderator is here" before the venue does; the countdown counts by itself; Get ready keeps the video in the hall': async () => {
        const sitting = venue({ tables: [tableRef(6, { seats: [ME], countdownFromMs: 0, closesAtMs: 30_000 })], table: ownTable(6) });
        const setup = setUpPanel({ venues: [sitting] });
        const { element, video, timers, context } = setup;
        // The harness' page clock is the server's: 0 at the start; texts show their values
        context.clock = { serverNow: () => timers.now() };
        context.t = (key, parameters) => (parameters === undefined ? key : `${key}${JSON.stringify(parameters)}`);
        setup.panel.mount(element, context);
        setup.panel.update({}, { screen: 'finished' });
        await timers.advance(0);
        const own = tablesPart(element).find(byClass('compete-lounge__own-table'));
        button(own, 'lounge_table_sit_down').click();
        await timers.advance(0);
        assert.equal(video.lastPlan().table, 't-6');
        assert.doesNotMatch(own.find(byClass('compete-lounge__own-note')).textContent, /lounge_table_moderator/, 'nobody visits yet');
        video.status = { ...video.status, tableModerators: 1 };
        setup.panel.update({}, { screen: 'finished' });
        await timers.advance(0);
        assert.match(own.find(byClass('compete-lounge__own-note')).textContent, /lounge_table_moderator/, 'the room has a host: said at once - never silent listening');
        // "Closes in N s" goes on every second without a venue read
        const note = () => own.find(byClass('compete-lounge__own-note')).textContent;
        const before = note().match(/lounge_table_closing\{"seconds":(\d+)\}/)?.[1];
        assert.ok(before !== undefined, note());
        await timers.advance(3000);
        assert.equal(Number(note().match(/lounge_table_closing\{"seconds":(\d+)\}/)?.[1]), Number(before) - 3, 'three seconds later, without a read');
        // Get ready between rounds: the round's camera goes out - the video stays in the hall, the table is a chat
        video.status = { ...video.status, roundCamera: true, tableModerators: 0 };
        setup.panel.update({}, { screen: 'checklist' });
        await timers.advance(0);
        assert.equal(video.lastPlan().table ?? null, null, 'the round\'s plan wins');
        assert.match(own.find(byClass('compete-lounge__own-note')).textContent, /lounge_table_video_down/);
    },

    'F3: someone who may not be in the lounge sees no tables': async () => {
        const { element } = await mounted({ venues: [venue({ refused: 'still_solving', tables: [tableRef(1)] })] });
        assert.equal(tablesPart(element).hidden, true);
    },
};

const scenarios = {
    ...tableScenarios,
    'the module registers the lounge panel on the screens after one\'s own round': () => {
        const lounge = registeredPanels().list().find((panel) => panel.name === 'lounge');
        assert.ok(lounge);
        assert.deepEqual([...lounge.screens].sort(), ['after', 'checklist', 'finished', 'not_entered', 'timeup', 'waiting', 'welcome']);
        const talk = registeredPanels().list().find((panel) => panel.name === 'lounge_talk');
        assert.ok(talk, 'and the hosts\' voices while solving');
        assert.deepEqual([...talk.screens], ['countdown', 'running']);
    },

    'beside "Get ready" the lounge stands only between two rounds, and says that voices come once the device is set up': async () => {
        const waiting = { round: { id: 'r2', startedAtMs: null, minutesLimit: 60 } };

        for (const screen of ['welcome', 'checklist']) {
            assert.equal(loungeApplies(screen, waiting), false, 'before the first round');
            assert.equal(loungeApplies(screen, { ...waiting, earlierRounds: true }), true, screen);
            assert.equal(loungeApplies(screen, { round: { ...waiting.round, startedAtMs: 1_000 }, earlierRounds: true }), false, 'the next one counts down, runs or is over');
        }

        assert.equal(loungeApplies('after', waiting), true, 'elsewhere as ever');
        assert.equal(loungeApplies('welcome', null), false);

        const { panel, element, video } = await mounted();
        video.loungeStatus = () => ({ inHall: false });
        const says = (text) => element.findAll((node) => node.textContent === text).length > 0;
        panel.update({ earlierRounds: true }, { screen: 'welcome' });
        assert.ok(says('lounge_video_setting_up'));
        panel.update({}, { screen: 'after' });
        assert.ok(says('lounge_video_away'));
    },

    // 2026-12-24: on the stage her phone had two microphone buttons (the stage's Mute and the lounge's) that could disagree
    'standing on the stage, the lounge\'s microphone, camera and Raise hand step aside for one line; leaving brings them back as they are': async () => {
        const video = fakeVideo();
        let standing = false;
        const listeners = new Set();
        video.standsOnStage = () => standing;
        video.onStageStanding = (listener) => {
            listeners.add(listener);

            return () => listeners.delete(listener);
        };
        const stand = (on) => {
            standing = on;
            listeners.forEach((listener) => listener(on));
        };
        // Not speaking in the lounge (the stage's voice is no lounge voice): "Join the talk" would be offered there
        const { panel, element } = await mounted({ video, venues: [venue({ camera: 'on' })] });
        const part = (name) => element.find(byClass(name));
        const says = (text) => element.findAll((node) => node.textContent === text).length > 0;
        assert.deepEqual([part('compete-lounge__mic').hidden, part('compete-lounge__camera').hidden], [false, false], 'in the lounge: its own controls');
        assert.equal(part('compete-lounge__mic').textContent, 'lounge_mic');
        assert.equal(part('compete-lounge').getAttribute('data-lounge-talk'), '1');

        // Joined the stage: told by the video page at once, no read needed
        stand(true);
        assert.equal(part('compete-lounge__mic').hidden, true, 'the stage\'s Mute is the one microphone control');
        assert.equal(part('compete-lounge__hand').hidden, true);
        assert.equal(part('compete-lounge__camera').hidden, true);
        assert.ok(says('lounge_on_stage'), 'one short line instead');
        assert.equal(part('compete-lounge__hear').hidden, false, '"Mute the talk" stays');
        assert.equal(part('compete-lounge__tabs').hidden, false, 'the views stay');
        assert.equal(part('compete-lounge').getAttribute('data-lounge-talk'), '', 'never "Join the talk" from the result window');

        // Left the stage: the lounge's controls in their real state
        stand(false);
        assert.deepEqual([part('compete-lounge__mic').hidden, part('compete-lounge__hand').hidden, part('compete-lounge__camera').hidden], [false, false, false]);
        assert.equal(part('compete-lounge__mic').textContent, 'lounge_mic');
        assert.equal(part('compete-lounge').getAttribute('data-lounge-talk'), '1');
        assert.equal(part('compete-lounge__camera').textContent, 'lounge_camera_off');
        assert.equal(says('lounge_on_stage'), false);
        panel.unmount();
        assert.equal(listeners.size, 0, 'unmounted: it lets go of the video page');
    },

    'the voice row follows the server: refused, speaking, in line, hands only, free': () => {
        assert.deepEqual(voiceView(venue({ refused: 'still_solving' })), { state: 'off', reason: 'still_solving' });
        assert.deepEqual(voiceView(venue({ voice: true })), { state: 'speaking' });
        assert.deepEqual(voiceView(venue({ hand: 3 })), { state: 'in_line', place: 3 });
        assert.deepEqual(voiceView(venue({ handsForced: true })), { state: 'forced' });
        assert.deepEqual(voiceView(venue()), { state: 'free' });
        assert.deepEqual(voiceView(null), { state: 'none' });
    },

    'a raised hand shows its place, and lowering it asks the server': async () => {
        const { panel, element, log, timers } = await mounted({
            venues: [venue({ handsForced: true }), venue({ handsForced: true, hand: 2 })],
        });
        const mic = element.find(byClass('compete-lounge__mic'));
        const hand = element.find(byClass('compete-lounge__hand'));
        assert.equal(mic.hidden, true, 'Hands only: no microphone button');
        assert.equal(hand.hidden, false);
        assert.equal(hand.textContent, 'lounge_hand');

        hand.click();
        await flush();
        await timers.advance(MIN_BETWEEN_READS_MS);
        assert.deepEqual(log.voice, ['hand']);
        assert.match(element.find(byClass('compete-lounge__line')).textContent, /lounge_in_line:2/);
        assert.equal(hand.textContent, 'lounge_hand_down');

        hand.click();
        await flush();
        assert.deepEqual(log.voice, ['hand', 'stop'], 'a raised hand is lowered by "stop"');
        panel.unmount();
    },

    'one sheet at a time: opening the chat closes an open "Message the hosts" sheet': async () => {
        const { panel, element } = await mounted({ venues: [venue()] });
        const sheet = { open: true, close() { this.open = false; } };
        element.ownerDocument.querySelectorAll = (selector) => (selector === 'dialog.compete-messages__box[open]' && sheet.open ? [sheet] : []);
        element.find(byClass('compete-lounge__open')).click();
        assert.equal(element.find(byClass('compete-lounge__box')).open, true, 'the chat is open');
        assert.equal(sheet.open, false, 'the hosts\' sheet went (its own close keeps the typed text)');
        panel.unmount();
    },

    'the microphones count only from 8 open; Microphone is outlined with a mic-off icon, solid only while on': async () => {
        const few = await mounted({ venues: [venue({ voices: [ID(1), ID(2)] })] });
        assert.equal(few.element.find(byClass('compete-lounge__line')).textContent, '', 'two open: nobody needs the count');
        const mic = few.element.find(byClass('compete-lounge__mic'));
        assert.ok(mic.className.split(' ').includes('btn-outline-primary'), mic.className);
        assert.ok(!mic.className.split(' ').includes('btn-primary'), 'never a solid "danger" button while off');
        assert.ok(mic.find(byClass('bi-mic-mute')), 'the mic-off icon');
        assert.equal(mic.textContent, 'lounge_mic');
        few.panel.unmount();

        const many = await mounted({ venues: [venue({ voices: Array.from({ length: VOICES_COUNTED_FROM }, (_, index) => ID(index + 1)) })] });
        assert.equal(many.element.find(byClass('compete-lounge__line')).textContent, `lounge_voices:${VOICES_COUNTED_FROM}`);
        many.panel.unmount();

        const talking = await mounted({ venues: [venue({ voice: true, voices: [ME], heard: ['h:*', 'p:' + ME] })] });
        const on = talking.element.find(byClass('compete-lounge__mic'));
        assert.ok(on.className.split(' ').includes('btn-primary'), 'solid while the microphone is on');
        assert.ok(on.find(byClass('bi-mic-fill')));
        assert.equal(on.textContent, 'lounge_mic_stop');
        talking.panel.unmount();
    },

    'the microphone opens only while the server lists it, and a host\'s mute closes it at the next read': async () => {
        const { panel, element, video, timers } = await mounted({
            venues: [venue({ voice: true, heard: ['h:*', 'p:' + ME] }), venue({ voice: false, heard: ['h:*'] })],
        });
        assert.deepEqual(video.last(), { voices: ['h:*', 'p:' + ME], hear: true, speak: true });
        assert.equal(element.find(byClass('compete-lounge__mic')).getAttribute('aria-pressed'), 'true');

        panel.received({ type: 'online.venue', roundId: 'r1' });
        await timers.advance(MIN_BETWEEN_READS_MS);
        assert.deepEqual(video.last(), { voices: ['h:*'], hear: true, speak: false }, 'muted by a host: the microphone closes');
        assert.equal(element.find(byClass('compete-lounge__mic')).getAttribute('aria-pressed'), 'false');
        panel.unmount();
    },

    '"Join the talk" (the result window): the card offers it only while the Microphone button would open the microphone': async () => {
        const offered = async (options) => {
            const setup = await mounted(options);
            const card = setup.element.find(byClass('compete-lounge'));
            const value = card.getAttribute(TALK_ATTRIBUTE);
            setup.panel.unmount();

            return value;
        };
        const down = { inHall: false, unreachable: true, micOn: false, micError: null, hearing: 0, audioBlocked: false };

        assert.equal(await offered({ venues: [venue()] }), '1', 'free: one tap opens it');
        assert.equal(await offered({ venues: [venue({ voice: true, voices: [ME], heard: ['h:*', 'p:' + ME] })] }), '', 'already speaking');
        assert.equal(await offered({ venues: [venue({ handsForced: true })] }), '', 'Hands only: a hand, no microphone');
        assert.equal(await offered({ venues: [venue({ hand: 2 })] }), '', 'in line');
        assert.equal(await offered({ venues: [venue({ refused: 'still_solving' })] }), '', 'still solving: never');
        assert.equal(await offered({ venues: [venue({ refused: 'taken_out' })] }), '', 'taken out');
        assert.equal(await offered({ venues: [venue({ refused: 'closed' })] }), '', 'closed');
        assert.equal(await offered({ venues: [venue({ video: false })] }), '', 'no video today: the chat only');
        assert.equal(await offered({ venues: [venue()], video: fakeVideo({ status: down }) }), '', 'the video can not be reached');
        assert.equal(await offered({ venues: [venue()], video: fakeVideo({ status: { ...down, unreachable: false, micError: 'NotAllowedError', inHall: true } }) }), '', 'the browser refused the microphone: Try again is in the lounge');
        assert.equal(await offered({ venues: ['offline'] }), '', 'nothing read yet');
    },

    '"Join the talk" opens the microphone - never closes it - and a tap while a request is on its way opens it right after': async () => {
        const free = await mounted({ venues: [venue({ cameraAsItWas: false })] });
        const card = free.element.find(byClass('compete-lounge'));
        card.dispatchEvent({ type: TALK_EVENT });
        await flush();
        assert.deepEqual(free.log.voice, ['open'], 'the same ask as the Microphone button');
        free.panel.unmount();

        const talking = await mounted({ venues: [venue({ voice: true, voices: [ME], heard: ['h:*', 'p:' + ME], cameraAsItWas: false })] });
        talking.element.find(byClass('compete-lounge')).dispatchEvent({ type: TALK_EVENT });
        await flush();
        assert.deepEqual(talking.log.voice, [], 'already on: never a "stop"');
        talking.panel.unmount();

        const refused = await mounted({ venues: [venue({ refused: 'still_solving', cameraAsItWas: false })] });
        refused.element.find(byClass('compete-lounge')).dispatchEvent({ type: TALK_EVENT });
        await flush();
        assert.deepEqual(refused.log.voice, [], 'the lounge decides at the tap: still solving asks nothing');
        refused.panel.unmount();

        // The person's camera request is on its way (busy) when the tap comes: the microphone follows it
        const busy = await mounted({ venues: [venue({ cameraAsItWas: false })] });
        busy.element.find(byClass('compete-lounge__camera')).click();
        busy.element.find(byClass('compete-lounge')).dispatchEvent({ type: TALK_EVENT });
        assert.deepEqual(busy.log.voice, [], 'not while the camera request is on its way');
        await flush();
        assert.deepEqual(busy.log.camera, ['on']);
        assert.deepEqual(busy.log.voice, ['open'], 'asked the moment it is over');
        busy.panel.unmount();
    },

    'who stays at their result while the next round is about to start: the microphone closes, the button is off and nothing says "you can speak"': async () => {
        const talking = () => venue({ voice: true, voices: [ME], heard: ['h:*', 'p:' + ME] });
        const { panel, element, video, timers } = await mounted({ venues: [talking(), venue({ heard: ['h:*'] })] });
        panel.update({ round: { id: 'r1' } }, { screen: 'finished' });
        const line = () => element.find(byClass('compete-lounge__line')).textContent;
        const mic = element.find(byClass('compete-lounge__mic'));
        assert.equal(line(), 'lounge_speaking');
        assert.equal(mic.textContent, 'lounge_mic_stop');

        // The clock of another round of theirs, "Start in 10 s" - the page itself stays where it is
        panel.received({ type: 'online.venue', roundId: 'r2', clock: true });
        await timers.advance(MIN_BETWEEN_READS_MS);
        assert.equal(video.last().speak, false);
        assert.notEqual(line(), 'lounge_speaking');
        assert.equal(mic.textContent, 'lounge_mic');
        assert.equal(mic.getAttribute('aria-pressed'), 'false');
        panel.unmount();
    },

    'the microphone stopped while the page was away a long while, the voice still open: shown off with why, and the Microphone tap opens it again without asking the server': async () => {
        const { panel, element, video, log } = await mounted({ venues: [venue({ voice: true, voices: [ME], heard: ['h:*', 'p:' + ME] })] });
        const line = () => element.find(byClass('compete-lounge__line')).textContent;
        const mic = element.find(byClass('compete-lounge__mic'));
        assert.equal(line(), 'lounge_speaking');
        let resumed = 0;
        video.resumeLoungeMicrophone = () => { resumed += 1; video.status = { ...video.status, micHeld: false, micOn: true }; };
        // compete_video_runtime.js pageAway(): held after a long while away
        video.status = { ...video.status, micHeld: true, micOn: false };
        panel.update({ round: { id: 'r1' } }, { screen: 'after' });
        assert.equal(line(), 'lounge_mic_held');
        assert.equal(mic.textContent, 'lounge_mic', 'off');
        assert.equal(mic.getAttribute('aria-pressed'), 'false');

        mic.click();
        await flush();
        assert.equal(resumed, 1, 'opened again inside the tap');
        assert.deepEqual(log.voice, [], 'the server still has the voice open: nothing asked of it');
        assert.equal(line(), 'lounge_speaking');
        assert.equal(mic.textContent, 'lounge_mic_stop');
        panel.unmount();
    },

    'the browser refused the microphone while the voice is open: only the failure with Try again, the button off, the place given back once; Try again asks for it anew': async () => {
        const talking = venue({ voice: true, voices: [ME], heard: ['h:*', 'p:' + ME] });
        // The tap opened the voice, the venue lists it, the browser refused (compete_video_runtime.js: hall.micError)
        const video = fakeVideo({ status: { inHall: true, unreachable: false, micOn: false, micError: 'NotAllowedError', hearing: 0, audioBlocked: false, publishing: false, canShowCamera: true } });
        let retriedMic = 0;
        video.retryLoungeMicrophone = () => { retriedMic += 1; video.status = { ...video.status, micError: null }; };
        const { panel, element, log, timers } = await mounted({ video, venues: [talking, venue()], voiceAnswers: [{ done: true }] });
        const line = () => element.find(byClass('compete-lounge__line')).textContent;
        const mic = element.find(byClass('compete-lounge__mic'));
        await flush();
        assert.equal(line().includes('lounge_speaking'), false, 'never "You can speak now" without a microphone');
        assert.equal(element.find(byClass('compete-lounge__video')).textContent, 'lounge_video_mic_refused');
        assert.equal(element.find(byClass('compete-lounge__retry')).hidden, false, 'Try again');
        assert.equal(mic.textContent, 'lounge_mic', 'the button does not look on');
        assert.equal(mic.getAttribute('aria-pressed'), 'false');
        assert.equal(mic.className.includes('btn-outline-primary'), true);
        assert.deepEqual(log.voice, ['stop'], 'the server gives the place back - nobody would hear it');

        // Drawn again and again (a stale answer still listing the voice, the page's own updates): never a second stop
        panel.update({ round: { id: 'r1' } }, { screen: 'after' });
        panel.update({ round: { id: 'r1' } }, { screen: 'finished' });
        await flush();
        assert.deepEqual(log.voice, ['stop'], 'once per refusal');
        await timers.advance(MIN_BETWEEN_READS_MS);
        assert.equal(line().includes('lounge_speaking'), false);
        assert.equal(element.find(byClass('compete-lounge__retry')).hidden, false, 'still refused: Try again stays');

        // Try again: the runtime forgets the refusal, the voice is asked for anew by the Microphone button's rule
        element.find(byClass('compete-lounge__retry')).click();
        await flush();
        assert.equal(retriedMic, 1);
        assert.deepEqual(log.voice, ['stop', 'open']);
        panel.unmount();
    },

    'Try again right after the place was given back, the cached answer still "speaking": the place is asked for anew, never "You can speak now" before the answer': async () => {
        const talking = venue({ voice: true, voices: [ME], heard: ['h:*', 'p:' + ME] });
        const video = fakeVideo({ status: { inHall: true, unreachable: false, micOn: false, micError: 'NotAllowedError', hearing: 0, audioBlocked: false, publishing: false, canShowCamera: true } });
        video.retryLoungeMicrophone = () => { video.status = { ...video.status, micError: null }; };
        // The server says "speaking" in every answer: the cached one before the stop, and the one after the new open
        const { panel, element, log, timers } = await mounted({ video, venues: [talking], voiceAnswers: [{ done: true }] });
        const line = () => element.find(byClass('compete-lounge__line')).textContent;
        await flush();
        assert.deepEqual(log.voice, ['stop']);
        // Before the next paced read: the cached answer still lists the voice
        element.find(byClass('compete-lounge__retry')).click();
        await flush();
        assert.deepEqual(log.voice, ['stop', 'open'], 'the place asked for anew although the old answer says speaking');
        assert.equal(line().includes('lounge_speaking'), false, 'not before an answer read after the open');
        assert.equal(video.lastPlan().speak, false, 'no microphone on the old answer');
        // A venue answer read after it lists the voice: now it is true
        await timers.advance(MIN_BETWEEN_READS_MS);
        await flush();
        assert.equal(line(), 'lounge_speaking');
        assert.equal(video.lastPlan().speak, true);
        panel.unmount();
    },

    'Try again while the stop is on its way: no microphone and no "You can speak now" meanwhile, the place asked for anew right after it': async () => {
        const talking = venue({ voice: true, voices: [ME], heard: ['h:*', 'p:' + ME] });
        const video = fakeVideo({ status: { inHall: true, unreachable: false, micOn: false, micError: 'NotAllowedError', hearing: 0, audioBlocked: false, publishing: false, canShowCamera: true } });
        video.retryLoungeMicrophone = () => { video.status = { ...video.status, micError: null }; };
        const setup = setUpPanel({ video, venues: [talking] });
        const answers = [];
        setup.context.api.loungeVoice = ({ action }) => {
            setup.log.voice.push(action);

            return new Promise((resolve) => answers.push(() => resolve({ kind: 'ok', data: { done: true } })));
        };
        setup.panel.mount(setup.element, setup.context);
        setup.panel.update({}, { screen: 'finished' });
        await setup.timers.advance(0);
        await flush();
        const line = () => setup.element.find(byClass('compete-lounge__line')).textContent;
        assert.deepEqual(setup.log.voice, ['stop'], 'the stop is on its way');
        setup.element.find(byClass('compete-lounge__retry')).click();
        await flush();
        assert.deepEqual(setup.log.voice, ['stop'], 'nothing else while it is on its way');
        assert.equal(line().includes('lounge_speaking'), false);
        assert.equal(video.lastPlan().speak, false, 'the browser is not asked for a voice being given back');
        answers.shift()();
        await flush();
        assert.deepEqual(setup.log.voice, ['stop', 'open'], 'asked for anew right after the stop');
        assert.equal(line().includes('lounge_speaking'), false, 'not before an answer read after the open');
        setup.panel.unmount();
    },

    'the place given back is asked for once: after the person turns the microphone off, a later refusal and Try again open nothing': async () => {
        const room = venue({ voice: true, voices: [ME], heard: ['h:*', 'p:' + ME] });
        const video = fakeVideo({ status: { inHall: true, unreachable: false, micOn: false, micError: 'NotAllowedError', hearing: 0, audioBlocked: false, publishing: false, canShowCamera: true } });
        video.retryLoungeMicrophone = () => { video.status = { ...video.status, micError: null }; };
        const { panel, element, log, timers } = await mounted({ video, venues: [room], voiceAnswers: [{ done: true }] });
        await flush();
        element.find(byClass('compete-lounge__retry')).click();
        await flush();
        assert.deepEqual(log.voice, ['stop', 'open']);
        await timers.advance(MIN_BETWEEN_READS_MS);
        await flush();
        // Their own Microphone off: the server closes the voice
        element.find(byClass('compete-lounge__mic')).click();
        await flush();
        assert.deepEqual(log.voice, ['stop', 'open', 'stop']);
        room.me.voice = false;
        room.lounge.voices = [];
        await timers.advance(MIN_BETWEEN_READS_MS);
        await flush();
        // Refused again while not speaking, then Try again: the browser is asked, no place
        video.status = { ...video.status, micError: 'NotAllowedError' };
        await timers.advance(MIN_BETWEEN_READS_MS);
        await flush();
        element.find(byClass('compete-lounge__retry')).click();
        await flush();
        assert.deepEqual(log.voice, ['stop', 'open', 'stop'], 'nothing owed any more');
        panel.unmount();
    },

    'Try again while the stop is on its way and the stop fails: no open (the voice is still open on the server)': async () => {
        const talking = venue({ voice: true, voices: [ME], heard: ['h:*', 'p:' + ME] });
        const video = fakeVideo({ status: { inHall: true, unreachable: false, micOn: false, micError: 'NotAllowedError', hearing: 0, audioBlocked: false, publishing: false, canShowCamera: true } });
        video.retryLoungeMicrophone = () => { video.status = { ...video.status, micError: null }; };
        const setup = setUpPanel({ video, venues: [talking] });
        const answers = [];
        setup.context.api.loungeVoice = ({ action }) => {
            setup.log.voice.push(action);

            return new Promise((resolve) => answers.push(() => resolve({ kind: 'offline' })));
        };
        setup.panel.mount(setup.element, setup.context);
        setup.panel.update({}, { screen: 'finished' });
        await setup.timers.advance(0);
        await flush();
        assert.deepEqual(setup.log.voice, ['stop']);
        setup.element.find(byClass('compete-lounge__retry')).click();
        await flush();
        answers.shift()();
        await flush();
        assert.deepEqual(setup.log.voice, ['stop'], 'the voice was never given back: nothing to ask for');
        assert.equal(video.lastPlan().speak, true, 'the browser is asked for the voice the server still has');
        setup.panel.unmount();
    },

    'a refused microphone while the camera request is on its way: the place goes back right after it, exactly once': async () => {
        const talking = venue({ voice: true, voices: [ME], heard: ['h:*', 'p:' + ME], cameraAsItWas: false });
        const video = fakeVideo();
        const setup = await mounted({ video, venues: [talking] });
        const { panel, element, log } = setup;
        let answerCamera = null;
        setup.context.api.loungeCamera = ({ action }) => {
            log.camera.push(action);

            return new Promise((resolve) => { answerCamera = () => resolve({ kind: 'ok', data: { done: true, status: 'on' } }); });
        };
        element.find(byClass('compete-lounge__camera')).click();
        // The browser refuses the microphone meanwhile (a denied permission answers within milliseconds)
        video.status = { ...video.status, micError: 'NotAllowedError' };
        panel.update({ round: { id: 'r1' } }, { screen: 'after' });
        await flush();
        assert.deepEqual(log.voice, [], 'not while the camera request is on its way');
        answerCamera();
        await flush();
        assert.deepEqual(log.voice, ['stop'], 'given back the moment it is over');
        panel.update({ round: { id: 'r1' } }, { screen: 'finished' });
        await flush();
        assert.deepEqual(log.voice, ['stop'], 'once');
        panel.unmount();
    },

    'a stop for a refused microphone that did not get through is sent again with a newer venue answer, never on every draw': async () => {
        const talking = venue({ voice: true, voices: [ME], heard: ['h:*', 'p:' + ME] });
        const video = fakeVideo({ status: { inHall: true, unreachable: false, micOn: false, micError: 'NotAllowedError', hearing: 0, audioBlocked: false, publishing: false, canShowCamera: true } });
        const setup = setUpPanel({ video, venues: [talking] });
        const answers = [{ kind: 'offline' }, { kind: 'ok', data: { done: true } }];
        setup.context.api.loungeVoice = async ({ action }) => {
            setup.log.voice.push(action);

            return answers.length > 1 ? answers.shift() : answers[0];
        };
        setup.panel.mount(setup.element, setup.context);
        setup.panel.update({}, { screen: 'finished' });
        await setup.timers.advance(0);
        await flush();
        assert.deepEqual(setup.log.voice, ['stop'], 'sent, did not get through');
        setup.panel.update({ round: { id: 'r1' } }, { screen: 'after' });
        setup.panel.update({ round: { id: 'r1' } }, { screen: 'finished' });
        await flush();
        assert.deepEqual(setup.log.voice, ['stop'], 'not again on a draw of the same answer');
        // The venue is read again (the stop asked for it): the answer still lists the voice - the stop goes again
        await setup.timers.advance(MIN_BETWEEN_READS_MS);
        await flush();
        assert.deepEqual(setup.log.voice, ['stop', 'stop']);
        await setup.timers.advance(MIN_BETWEEN_READS_MS);
        setup.panel.update({ round: { id: 'r1' } }, { screen: 'after' });
        await flush();
        assert.deepEqual(setup.log.voice, ['stop', 'stop'], 'answered done: handled for this refusal');
        setup.panel.unmount();
    },

    'a person refused (still solving) hears nothing, speaks never and gets no chat button': async () => {
        const { panel, element, video } = await mounted({ venues: [venue({ refused: 'still_solving', voice: true })] });
        assert.deepEqual(video.last(), { voices: ['h:*'], hear: false, speak: false });
        assert.equal(element.find(byClass('compete-lounge__voice')).hidden, true);
        assert.equal(element.find(byClass('compete-lounge__open')).hidden, true);
        assert.equal(element.find(byClass('compete-lounge__line')).textContent, 'lounge_refused_still_solving');
        panel.unmount();
    },

    'Done: the lounge opens without a reload - a change of the finish reads the venue again within the pace': async () => {
        const { panel, element, log, timers } = await mounted({ venues: [venue({ refused: 'still_solving' }), venue()] });
        assert.equal(element.find(byClass('compete-lounge__voice')).hidden, true, 'still solving: no voices yet');
        assert.equal(log.venue.length, 1);

        // The same state again: nothing to ask
        panel.update({}, { screen: 'finished' });
        await timers.advance(MIN_BETWEEN_READS_MS);
        assert.equal(log.venue.length, 1, 'no read without a change');

        // The finish stands (the state's taps of the run): asked again, spread and paced
        panel.update({ round: { id: 'r1', status: 'running' }, entry: { runTaps: [{ eventId: 'e1' }] } }, { screen: 'finished' });
        await timers.advance(MIN_BETWEEN_READS_MS);
        assert.equal(log.venue.length, 2, 'the venue is read again');
        assert.equal(element.find(byClass('compete-lounge__voice')).hidden, false, 'the lounge is open now');
        assert.equal(element.find(byClass('compete-lounge__mic')).hidden, false);
        panel.unmount();
    },

    'the server\'s online.venue signal reads the venue again (a host opens, a ban, somebody\'s finish)': async () => {
        const { panel, element, log, timers } = await mounted({ venues: [venue({ refused: 'closed' }), venue()] });
        assert.equal(element.find(byClass('compete-lounge__voice')).hidden, true);
        assert.equal(element.find(byClass('compete-lounge')).hidden, true, 'a closed lounge: no card saying "closed"');
        assert.equal(element.find(byClass('compete-lounge')).getAttribute('data-lounge-out'), 'closed', 'the result window reads why');        panel.received({ type: 'online.venue', roundId: 'r1' });
        await timers.advance(MIN_BETWEEN_READS_MS);
        assert.equal(log.venue.length, 2);
        assert.equal(element.find(byClass('compete-lounge__voice')).hidden, false);
        assert.equal(element.find(byClass('compete-lounge')).hidden, false, 'shown once it opens');
        assert.equal(element.find(byClass('compete-lounge')).getAttribute('data-lounge-out'), '', 'in: nothing in the way');        panel.unmount();

        // The lounge closes while its chat is open: the card stays with the lines read and why there is no Send box,
        // and goes once the person closes the chat
        const open = await mounted({ venues: [venue(), venue({ refused: 'closed' })] });
        open.element.find(byClass('compete-lounge__open')).click();
        open.panel.received({ type: 'online.venue', roundId: 'r1' });
        await open.timers.advance(MIN_BETWEEN_READS_MS);
        const card = open.element.find(byClass('compete-lounge'));
        assert.equal(card.hidden, false, 'the open chat keeps its card');
        assert.equal(open.element.find(byClass('compete-lounge__outside')).hidden, false, 'with the line why');
        assert.equal(open.element.find((node) => node.tagName === 'textarea').hidden, true, 'and no Send box');
        open.element.find(byClass('compete-lounge__box')).find((node) => node.tagName === 'button' && node._text === 'lounge_close').click();
        assert.equal(card.hidden, true, 'closed chat: the closed lounge\'s card goes');
        open.panel.unmount();
    },

    'every text is filled - no %placeholder% left (the page\'s real fill and plural choice)': async () => {
        const own = {
            lounge_voices: { message: '{0}No microphones open (of %max%)|{1}%count% of %max% microphones open|]1,Inf]%count% of %max% microphones open', locale: 'en' },
            lounge_in_line: { message: 'You are number %count% in line', locale: 'en' },
            lounge_chars_left: { message: '{1}%count% character left|]1,Inf]%count% characters left', locale: 'en' },
            lounge_block_confirm: 'Block %name%? They won\'t be told.',
        };
        const texts = panelTexts(own, () => ({}), { fill, choose: chooseTranslation });
        const chat = { messages: [{ id: 'm1', from: ID(1), host: false, account: true, text: 'Hi', atMs: 1, seq: 1 }], more: false, deleted: [], last: 1 };
        const eight = Array.from({ length: 8 }, (_, index) => ID(index + 1));
        const setup = setUpPanel({ venues: [venue({ voices: eight }), venue({ hand: 2, handsForced: true })], chats: [chat], blockToken: 'tok' });
        setup.context.t = texts.t;
        setup.context.tc = texts.tc;
        setup.panel.mount(setup.element, setup.context);
        setup.panel.update({}, { screen: 'finished' });
        await setup.timers.advance(0);
        const { panel, element, timers } = setup;
        assert.equal(element.find(byClass('compete-lounge__line')).textContent, '8 of 12 microphones open');

        panel.received({ type: 'online.venue', roundId: 'r1' });
        await timers.advance(MIN_BETWEEN_READS_MS);
        assert.equal(element.find(byClass('compete-lounge__line')).textContent, 'You are number 2 in line');

        element.find(byClass('compete-lounge__open')).click();
        element.find((node) => node.tagName === 'textarea').input('Hey');
        assert.equal(element.find(byClass('compete-lounge__count')).textContent, '497 characters left');

        lines(element)[0].find(byClass('compete-lounge__block')).click();
        await flush();
        assert.match(lines(element)[0].find(byClass('compete-lounge__block-ask')).textContent, /^Block Anna\? /);
        assert.doesNotMatch(element.textContent, /%[a-z]+%/, 'a placeholder is left');
        panel.unmount();
    },

    'no video for this person today (a simple-timer round): no microphone, no hand, a calm line, the chat open': async () => {
        const { panel, element, video } = await mounted({ venues: [venue({ video: false, roundVideo: false })] });
        assert.deepEqual(voiceView(venue({ video: false })), { state: 'chat_only' });
        assert.equal(element.find(byClass('compete-lounge__voice')).hidden, true, 'neither Microphone nor Raise hand');
        assert.equal(element.find(byClass('compete-lounge__line')).textContent, 'lounge_chat_only');
        assert.equal(element.find(byClass('compete-lounge__open')).hidden, false, 'the chat stays');
        assert.equal(video.last().speak, false);
        assert.equal(video.last().hear, false, 'nothing to hear without a room');
        panel.unmount();
    },

    'a round solved in advance: no camera button, the round by its name - also without video of their own, where the words are true': async () => {
        const ahead = await mounted({ venues: [venue({ cameraStaysOff: 'Heat 1', camera: 'off' })] });
        assert.equal(ahead.element.find(byClass('compete-lounge__camera')).hidden, true);
        assert.equal(ahead.element.find(byClass('compete-lounge__mic')).hidden, false, 'the microphone is theirs');
        assert.match(ahead.element.find(byClass('compete-lounge__camera-line')).textContent, /^lounge_camera_solved_ahead.*Heat 1|^lounge_camera_solved_ahead$/);
        assert.deepEqual(ahead.log.camera, []);

        const chatOnly = await mounted({ venues: [venue({ video: false, cameraStaysOff: 'Heat 1' })] });
        assert.equal(chatOnly.element.find(byClass('compete-lounge__line')).textContent, 'lounge_chat_only_here', 'the round has a video');
        assert.equal(chatOnly.element.find(byClass('compete-lounge__voice')).hidden, true);
        assert.match(chatOnly.element.find(byClass('compete-lounge__camera-line')).textContent, /^lounge_camera_solved_ahead/);

        const refused = await mounted({ cameraAnswers: [{ done: false, refused: 'solved_ahead' }] });
        refused.element.find(byClass('compete-lounge__camera')).click();
        await refused.timers.advance(0);
        assert.match(refused.element.find(byClass('compete-lounge__line')).textContent, /lounge_refused_solved_ahead/);
    },

    'their round without the box picture is not over: no camera button, the reason in its place': async () => {
        const waits = venue({ camera: 'off' });
        waits.me.cameraWaits = true;
        const { element, log, panel } = await mounted({ venues: [waits] });
        assert.equal(element.find(byClass('compete-lounge__camera')).hidden, true);
        assert.equal(element.find(byClass('compete-lounge__mic')).hidden, false, 'the microphone is theirs');
        assert.equal(element.find(byClass('compete-lounge__camera-line')).textContent, 'lounge_camera_waits');
        assert.equal(element.find(byClass('compete-lounge__tiles-empty')).textContent, '', 'one line, never "No cameras in the lounge yet" beside it');
        assert.equal(element.find(byClass('compete-lounge__tabs')).hidden, true, 'no views to choose from');
        assert.deepEqual(log.camera, []);
        panel.unmount();
    },

    'who talks in the lounge is named in one line, also whoever has no camera there; its place stays while a microphone is open': async () => {
        const video = fakeVideo();
        let told = null;
        let asked = null;
        video.onVoices = (listener, options) => {
            told = listener;
            asked = options;

            return () => { told = null; };
        };
        const { element, panel, timers } = await mounted({ video, names: { [ID(1)]: 'Anna', [ID(2)]: 'Ben', [ID(3)]: 'Cora' }, venues: [venue({ voices: [ID(1)] }), venue()] });
        const line = element.find(byClass('compete-lounge__talking'));
        const talk = (...lounge) => told({ stage: new Set(), lounge });
        assert.deepEqual(asked, { lounge: true });
        assert.deepEqual([line.hidden, line.textContent], [false, ''], 'the place is kept, nobody talks');
        talk({ identity: 'p:1', id: ID(1), name: 'name of the room' }, { identity: 'p:2', id: ID(2), name: '' });
        assert.equal(line.textContent, 'lounge_speaking_now Anna, Ben', 'the names this viewer may see');
        // Blocked by the viewer, or not known to them: never by the name the video carries
        talk({ identity: 'p:9', id: ID(9), name: 'Raw Name' }, { identity: 'p:8', id: null, name: 'Raw Name' });
        assert.equal(line.textContent, '', 'nobody named');
        talk({ identity: 'p:9', id: ID(9), name: 'Raw Name' }, { identity: 'p:1', id: ID(1), name: 'Raw Name' });
        assert.equal(line.textContent, 'lounge_speaking_now Anna');
        // One line: whole names as far as they fit, "+1" for the rest - whom a screen reader hears by name
        const names = element.find(byClass('compete-lounge__talking-names'));
        const more = element.find(byClass('compete-lounge__talking-more'));
        const rest = line.children.find((node) => node.className === 'visually-hidden');
        const said = () => [names.textContent, more.textContent, rest.textContent];
        let room = 27;
        Object.defineProperty(names, 'scrollWidth', { get: () => names.textContent.length });
        Object.defineProperty(names, 'clientWidth', { get: () => room });
        const three = [{ identity: 'p:1', id: ID(1), name: '' }, { identity: 'p:2', id: ID(2), name: '' }, { identity: 'p:3', id: ID(3), name: '' }];
        talk(...three);
        assert.deepEqual(said(), ['lounge_speaking_now Anna', '+2', ', Ben, Cora']);
        assert.equal(more.getAttribute('aria-hidden'), 'true');
        room = 30;
        talk(...three);
        assert.deepEqual(said(), ['lounge_speaking_now Anna, Ben', '+1', ', Cora']);
        room = 5;
        talk(three[0], three[1]);
        assert.deepEqual(said(), ['lounge_speaking_now Anna', '+1', ', Ben'], 'the first one always');
        room = 100;
        talk(...three);
        assert.deepEqual(said(), ['lounge_speaking_now Anna, Ben, Cora', '', '']);
        talk();
        assert.deepEqual([line.hidden, line.textContent], [false, '']);
        element.find(byClass('compete-lounge__hear')).click();
        assert.equal(line.hidden, true, 'the talk muted: no line');
        element.find(byClass('compete-lounge__hear')).click();
        panel.received({ type: 'online.venue', roundId: 'r1' });
        await timers.advance(MIN_BETWEEN_READS_MS);
        assert.equal(line.hidden, true, 'no microphone open: no empty place');
        panel.unmount();
        assert.equal(told, null);
    },

    'their round without the box picture is not over: a guest on the stage reads it too, and no "You" as if the lounge saw them': async () => {
        const track = { kind: 'video', readyState: 'live' };
        const video = Object.assign(fakeVideo(), { standsOnStage: () => true, onStageStanding: () => () => {}, ownLoungePicture: () => ({ track, mirrored: true }) });
        const ordinary = await mounted({ venues: [venue({ camera: 'off' })], video });
        assert.equal(ordinary.element.findAll(byClass('compete-lounge__tile')).length, 1);
        assert.equal(ordinary.element.find(byClass('compete-lounge__camera-line')).hidden, true);
        assert.equal(ordinary.element.find(byClass('compete-lounge__tabs')).hidden, false);
        ordinary.panel.unmount();

        const waits = venue({ camera: 'off' });
        waits.me.cameraWaits = true;
        const { element, panel } = await mounted({ venues: [waits], video });
        assert.equal(element.findAll(byClass('compete-lounge__tile')).length, 0);
        assert.equal(element.find(byClass('compete-lounge__camera-line')).hidden, false);
        assert.equal(element.find(byClass('compete-lounge__camera-line')).textContent, 'lounge_camera_waits');
        panel.unmount();
    },

    'let back in (a ban lifted): the next venue read that allows them joins the room again - no reload': async () => {
        const { panel, element, video, timers } = await mounted({ venues: [venue({ refused: 'taken_out' }), venue()] });
        assert.equal(element.find(byClass('compete-lounge__voice')).hidden, true);
        assert.equal(video.retried, 0);
        panel.received({ type: 'online.venue', roundId: 'r1' });
        await timers.advance(MIN_BETWEEN_READS_MS);
        assert.equal(video.retried, 1, 'the room is asked again');
        assert.equal(element.find(byClass('compete-lounge__voice')).hidden, false);
        assert.equal(video.last().hear, true, 'the voices play again');

        // Allowed again and again: nothing more to ask
        panel.received({ type: 'online.venue', roundId: 'r1' });
        await timers.advance(MIN_BETWEEN_READS_MS);
        assert.equal(video.retried, 1);
        panel.unmount();
    },

    'the lounge\'s speaker toggle is its own, kept on the device - the hosts while solving never ask it': async () => {
        const storage = memoryStorage();
        const KEY = SETTINGS.hearTalk.key;
        const { panel, element, video } = await mounted({ storage });
        assert.equal(video.last().hear, true, 'on in the lounge');
        assert.equal(storage.data.has(KEY), false);
        element.find(byClass('compete-lounge__hear')).click();
        assert.equal(storage.data.get(KEY), 'off');
        assert.equal(video.last().hear, false);
        panel.unmount();

        const again = await mounted({ storage });
        assert.equal(again.video.last().hear, false, 'kept on the device');
        again.element.find(byClass('compete-lounge__hear')).click();
        assert.equal(storage.data.get(KEY), 'on');
        again.panel.unmount();
    },

    'the hosts while solving: the stage\'s voices only - never the Lounge, never a microphone, on the device with the sound only': async () => {
        const voices = ['h:0a1b2c3d4e5f6071', 'p:' + ID(1)];
        const { panel, element, context, timers, log, video, device } = talkPanel({
            stages: [
                { stage: null, refused: 'still_solving', live: true, voices },
                { stage: null, refused: 'still_solving', live: false, voices: [] },
                { stage: null, refused: 'still_solving', live: true, voices },
            ],
        });
        panel.mount(element, context);
        await timers.advance(0);
        assert.deepEqual(log.stage, [], 'the countdown comes to every page at one moment: read within the spread');
        await timers.advance(SPREAD_MS);
        assert.deepEqual(video.stages.at(-1), { live: true, voices }, 'the stage on air: its hosts and its guest');
        assert.equal(video.airs.at(-1), true);
        assert.deepEqual(log.urls, [hearUrl('/api/compete/t/stage')], 'read as a listener (the audience counts them)');
        assert.equal(hearUrl('/a?b=1'), '/a?b=1&hear=1');
        assert.deepEqual(log.venue, [], 'the Lounge is never read');
        assert.deepEqual(video.calls, [], 'nor told anything: no Lounge voice, no microphone');

        // Counted as listening while it listens (the audience forgets a page after 45 s): read again within POLL_MS
        await timers.advance(POLL_MS + SPREAD_MS);
        assert.equal(log.stage.length, 2, 'read again without a signal');
        assert.deepEqual(video.stages.at(-1), { live: false, voices: [] }, 'the second answer: off air');
        assert.equal(video.airs.at(-1), false);
        panel.received({ type: 'online.stage' });
        await timers.advance(MIN_BETWEEN_READS_MS);
        assert.equal(video.stages.at(-1).live, true);

        assert.equal(log.stage.length, 3, 'the stage\'s signal reads again');
        panel.received({ type: 'online.venue', roundId: 'r1' });
        await timers.advance(MIN_BETWEEN_READS_MS);
        assert.equal(log.stage.length, 3, 'the Lounge\'s signal is not the stage\'s');

        // The other device of the entry has the sound: silent here
        device.sound = false;
        panel.update({}, { screen: 'running' });
        assert.deepEqual(video.stages.at(-1), { live: false, voices: [] });

        device.sound = true;
        panel.update({}, { screen: 'running' });
        assert.equal(video.stages.at(-1).live, true);
        panel.unmount();
        assert.deepEqual(video.stages.at(-1), {}, 'leaving the round: the stage panel takes over');
        assert.equal(video.told, null, 'and no tap reaches it any more');
    },

    'a host whose page died: read again at the moment the answer names, not only after POLL_MS': async () => {
        const voices = ['h:0a1b2c3d4e5f6071'];
        let goneAtMs = null;
        const { panel, element, context, timers, log, video } = talkPanel({ stages: [
            () => ({ stage: null, refused: 'still_solving', live: true, voices, changesAtMs: goneAtMs }),
            { stage: null, refused: 'still_solving', live: false, voices: [], changesAtMs: null },
        ] });
        goneAtMs = timers.now() + SPREAD_MS + 12_000;
        panel.mount(element, context);
        await timers.advance(SPREAD_MS);
        assert.equal(log.stage.length, 1);
        await timers.advance(12_000);
        assert.equal(log.stage.length, 1, 'not before');
        await timers.advance(CHANGE_READ_AFTER_MS + SPREAD_MS);
        assert.equal(log.stage.length, 2, 'and spread: every page of the round has the same moment');
        assert.ok(12_000 + CHANGE_READ_AFTER_MS + SPREAD_MS < POLL_MS);
        assert.equal(video.airs.at(-1), false);
        // Nobody live, nothing to wait for: the ordinary rhythm
        await timers.advance(POLL_MS - SPREAD_MS);
        assert.equal(log.stage.length, 2);
        panel.unmount();
    },

    'the countdown: the lobby\'s voices go on until the first answer, which may take them back': async () => {
        const voices = ['h:0a1b2c3d4e5f6071'];
        const { panel, element, context, timers, video } = talkPanel({ stages: [{ stage: null, live: false, voices: [] }] });
        video.justNow = voices;
        panel.mount(element, context);
        assert.deepEqual(video.stages, [{ live: true, voices }], 'at once, no gap');
        await timers.advance(SPREAD_MS);
        assert.deepEqual(video.stages.at(-1), { live: false, voices: [] });
        panel.unmount();
    },

    '"Sound off" stops the reads and the voices; "Sound on" reads at once': async () => {
        const { panel, element, context, timers, log, video } = talkPanel();
        panel.mount(element, context);
        await timers.advance(SPREAD_MS);
        video.tap('none');
        assert.deepEqual(video.stages.at(-1), { live: false, voices: [] });
        assert.equal(video.airs.at(-1), true, 'silent here, the hosts are live all the same');
        await timers.advance(WITHOUT_STREAM_MS * 3);
        panel.received({ type: 'online.stage' });
        panel.resumed();
        await timers.advance(WITHOUT_STREAM_MS);
        assert.equal(log.stage.length, 1, 'nothing is read for a page that plays nothing');
        video.tap('hear');
        await timers.advance(0);
        assert.equal(log.stage.length, 2);
        assert.equal(video.stages.at(-1).live, true);
        panel.unmount();
    },

    'silenced before a reload: nothing is read at all': async () => {
        const { panel, element, context, timers, log, video } = talkPanel();
        video.wish = 'none';
        panel.mount(element, context);
        await timers.advance(WITHOUT_STREAM_MS * 2);
        assert.deepEqual(log.stage, []);
        panel.unmount();
    },

    'a simple timer: the page only asks whether the hosts are live, uncounted, until "Hear the hosts"': async () => {
        const { panel, element, context, timers, log, video } = talkPanel();
        video.wish = 'ask';
        panel.mount(element, context);
        await timers.advance(SPREAD_MS);
        assert.deepEqual([log.urls, video.stages.at(-1), video.airs.at(-1)], [['/api/compete/t/stage'], { live: false, voices: [] }, true]);
        video.tap('hear');
        await timers.advance(0);
        assert.equal(log.urls.at(-1), hearUrl('/api/compete/t/stage'));
        assert.equal(video.stages.at(-1).live, true);
        panel.unmount();
    },

    'after a reload the page\'s video comes later than the panel: it waits for it, then plays': async () => {
        const { panel, element, context, timers, log, video } = talkPanel();
        let there = null;
        panel.mount(element, { ...context, video: () => there });
        await timers.advance(VIDEO_CHECK_MS * 3);
        assert.deepEqual(log.stage, []);
        there = video;
        await timers.advance(VIDEO_CHECK_MS + SPREAD_MS);
        assert.equal(log.stage.length, 1);
        assert.equal(video.stages.at(-1).live, true);
        panel.unmount();

        // Gone while it waited: nothing starts afterwards
        const left = talkPanel();
        left.panel.mount(left.element, { ...left.context, video: () => null });
        left.panel.unmount();
        await left.timers.advance(VIDEO_CHECK_MS * 3);
        assert.deepEqual(left.log.stage, []);
    },

    'the microphone waits for a venue read after the hall joined: the read\'s start goes with every plan, a join asks for a read': async () => {
        const { panel, timers, log, video } = await mounted({ venues: [venue({ voice: true })] });
        assert.equal(video.last().speak, true);
        assert.equal(video.lastPlan().speakAsOfMs, log.venue[0], 'as of the moment the read started');

        // The hall joined again (after a take out, a lost connection): the panel reads the venue again
        await timers.advance(MIN_BETWEEN_READS_MS);
        const reads = log.venue.length;
        video.lastPlan().onHallJoined();
        await timers.advance(MIN_BETWEEN_READS_MS);
        assert.equal(log.venue.length, reads + 1);
        assert.equal(video.lastPlan().speakAsOfMs, log.venue.at(-1), 'the new read\'s moment');
        panel.unmount();
        assert.equal(video.lastPlan().onHallJoined, null, 'nobody is asked after the panel went');
    },

    'chat lines are text only, a line without a name is not drawn and its name asked for': async () => {
        const chat = {
            messages: [
                { id: 'm1', from: ID(1), host: false, text: PAYLOAD, atMs: 1, seq: 1 },
                { id: 'm2', from: ID(9), host: false, text: 'Who am I?', atMs: 2, seq: 2 },
                { id: 'm3', from: null, host: true, text: 'Welcome all', atMs: 3, seq: 3 },
                { id: 'm4', from: ME, host: false, text: 'Mine', atMs: 4, seq: 4 },
            ],
            more: false,
            deleted: [],
            last: 4,
        };
        const { panel, element, people, doc } = await mounted({ chats: [chat] });
        const drawn = lines(element);
        assert.equal(drawn.length, 3, 'the line of somebody unknown (blocked, or not read yet) is left out');
        assert.equal(drawn[0].find(byClass('compete-lounge__words')).textContent, PAYLOAD, 'the typed text stays text');
        assert.ok(!doc.created.includes('img'), 'no element made from the text');
        assert.equal(drawn[0].find(byClass('compete-lounge__who')).textContent, 'Anna');
        assert.equal(drawn[1].find(byClass('compete-lounge__who')).textContent, 'lounge_host');
        assert.equal(drawn[2].find(byClass('compete-lounge__who')).textContent, 'lounge_you');
        assert.ok(people.missed.includes(ID(9)), 'the unknown name is asked for');

        // Own line: Delete; others': Report and Hide; the host's: nothing
        assert.ok(drawn[2].find(byClass('compete-lounge__delete')));
        assert.equal(drawn[2].find(byClass('compete-lounge__report')), null);
        assert.ok(drawn[0].find(byClass('compete-lounge__report')));
        assert.ok(drawn[0].find(byClass('compete-lounge__hide')));
        assert.equal(drawn[1].find(byClass('compete-lounge__report')), null);
        panel.unmount();
    },

    'hiding a person is kept on the device and leaves their lines out': async () => {
        const storage = memoryStorage();
        const chat = { messages: [{ id: 'm1', from: ID(1), host: false, text: 'Hi', atMs: 1, seq: 1 }, { id: 'm2', from: ID(2), host: false, text: 'Hey', atMs: 2, seq: 2 }], more: false, deleted: [], last: 2 };
        const { panel, element } = await mounted({ storage, chats: [chat] });
        lines(element)[0].find(byClass('compete-lounge__hide')).click();
        await flush();
        assert.deepEqual(lines(element).map((line) => line.find(byClass('compete-lounge__who')).textContent), ['Ben']);
        assert.deepEqual(JSON.parse(storage.data.get(HIDDEN_KEY)), [ID(1)]);
        panel.unmount();
    },

    'reporting and deleting ask the server': async () => {
        const chat = { messages: [{ id: 'm1', from: ID(1), host: false, text: 'Rude', atMs: 1, seq: 1 }, { id: 'm2', from: ME, host: false, text: 'Oops', atMs: 2, seq: 2 }], more: false, deleted: [], last: 2 };
        const { panel, element, log } = await mounted({ chats: [chat] });
        lines(element)[0].find(byClass('compete-lounge__report')).click();
        await flush();
        assert.deepEqual(log.reported, ['m1']);
        assert.equal(element.find(byClass('compete-lounge__said')).textContent, 'lounge_reported');
        lines(element)[1].find(byClass('compete-lounge__delete')).click();
        await flush();
        assert.deepEqual(log.deleted, ['m2']);
        assert.equal(lines(element).length, 1, 'the deleted line is gone at once');
        panel.unmount();
    },

    'a report said twice is "already reported", too many reports a day says so': async () => {
        const chat = { messages: [{ id: 'm1', from: ID(1), host: false, text: 'Rude', atMs: 1, seq: 1 }], more: false, deleted: [], last: 1 };
        const { panel, element } = await mounted({ chats: [chat], reportAnswers: [{ done: true, already: true }, { done: false, refused: 'too_many' }] });
        lines(element)[0].find(byClass('compete-lounge__report')).click();
        await flush();
        assert.equal(element.find(byClass('compete-lounge__said')).textContent, 'lounge_already_reported');
        lines(element)[0].find(byClass('compete-lounge__report')).click();
        await flush();
        assert.equal(element.find(byClass('compete-lounge__said')).textContent, 'lounge_refused_too_many');
        panel.unmount();
    },

    'Block: only for the link\'s signed-in player and a writer with an account, asked first, then their lines are gone': async () => {
        const chat = {
            messages: [
                { id: 'm1', from: ID(1), host: false, account: true, text: 'Rude', atMs: 1, seq: 1 },
                { id: 'm2', from: ID(2), host: false, account: false, text: 'A guest', atMs: 2, seq: 2 },
                { id: 'm3', from: ID(1), host: false, account: true, text: 'Ruder', atMs: 3, seq: 3 },
                { id: 'm4', from: ME, host: false, account: true, text: 'Mine', atMs: 4, seq: 4 },
            ],
            more: false,
            deleted: [],
            last: 4,
        };

        // A page without the token (a guest, somebody else's link): no Block anywhere
        const plain = await mounted({ chats: [chat] });
        assert.equal(lines(plain.element).some((line) => line.find(byClass('compete-lounge__block'))), false);
        plain.panel.unmount();

        const { panel, element, log, people } = await mounted({ chats: [chat], blockToken: 'tok' });
        let drawn = lines(element);
        assert.ok(drawn[0].find(byClass('compete-lounge__block')), 'a writer with an account: Block');
        assert.ok(drawn[0].find(byClass('compete-lounge__hide')), 'Hide stays beside it');
        assert.equal(drawn[1].find(byClass('compete-lounge__block')), null, 'a guest: no Block');
        assert.ok(drawn[1].find(byClass('compete-lounge__hide')), 'a guest: Hide this person');
        assert.equal(drawn[3].find(byClass('compete-lounge__block')), null, 'never one\'s own line');

        // Asked first, in the line; Cancel changes nothing
        drawn[0].find(byClass('compete-lounge__block')).click();
        await flush();
        assert.deepEqual(log.blocked, [], 'nothing is sent before the answer');
        let ask = lines(element)[0].find(byClass('compete-lounge__block-ask'));
        assert.ok(ask);
        assert.match(ask.textContent, /lounge_block_confirm/);
        ask.find(byClass('compete-lounge__block-no')).click();
        await flush();
        assert.equal(lines(element)[0].find(byClass('compete-lounge__block-ask')), null);
        assert.deepEqual(log.blocked, []);

        // Block: the server is asked with the line and the token; every line of the writer goes, people are read again
        lines(element)[0].find(byClass('compete-lounge__block')).click();
        await flush();
        ask = lines(element)[0].find(byClass('compete-lounge__block-ask'));
        ask.find(byClass('compete-lounge__block-yes')).click();
        await flush();
        assert.deepEqual(log.blocked, [{ id: 'm1', csrfToken: 'tok' }]);
        drawn = lines(element);
        assert.deepEqual(drawn.map((line) => line.find(byClass('compete-lounge__words')).textContent), ['A guest', 'Mine']);
        assert.equal(element.find(byClass('compete-lounge__said')).textContent, 'lounge_blocked lounge_block_undo');
        assert.equal(people.changes.count, 1, 'names, voices, hands and cameras follow the server\'s new answers');
        panel.unmount();
    },

    'Block refused (a guest, offline) says why and removes nothing': async () => {
        const chat = { messages: [{ id: 'm1', from: ID(1), host: false, account: true, text: 'Hi', atMs: 1, seq: 1 }], more: false, deleted: [], last: 1 };
        const { panel, element } = await mounted({ chats: [chat], blockToken: 'tok', blockAnswers: [{ done: false, refused: 'guest' }] });
        lines(element)[0].find(byClass('compete-lounge__block')).click();
        await flush();
        lines(element)[0].find(byClass('compete-lounge__block-yes')).click();
        await flush();
        assert.equal(element.find(byClass('compete-lounge__said')).textContent, 'lounge_refused_guest');
        assert.equal(lines(element).length, 1);
        panel.unmount();
    },

    'sending: at most 500 characters, a refusal keeps the text, a sent line clears it and reads the chat': async () => {
        const { panel, element, log, timers } = await mounted({ sendAnswers: [{ done: false, refused: 'too_soon' }, { done: true }] });
        const box = element.find((node) => node.tagName === 'dialog');
        const text = box.find((node) => node.tagName === 'textarea');
        const form = box.find((node) => node.tagName === 'form');
        assert.equal(text.maxLength, MAX_TEXT);

        text.input('Hello there');
        assert.equal(element.find(byClass('compete-lounge__count')).textContent, `lounge_chars_left:${MAX_TEXT - 11}`);
        form.submit();
        await flush();
        assert.equal(text.value, 'Hello there', 'too soon: the text stays');
        assert.equal(element.find(byClass('compete-lounge__said')).textContent, 'lounge_refused_too_soon');

        const readsBefore = log.lounge.length;
        form.submit();
        await flush();
        assert.equal(text.value, '');
        assert.equal(log.send.length, 2);
        assert.notEqual(log.send[0].id, log.send[1].id, 'a new line is a new id');
        await timers.advance(MIN_BETWEEN_READS_MS);
        assert.ok(log.lounge.length > readsBefore, 'the chat is read after a sent line');
        panel.unmount();
    },

    'taken out or banned while the chat is open: the Send box goes, the lines read stay, one calm line says why - let back in, it returns': async () => {
        const chat = { messages: [{ id: 'm1', from: ID(1), host: false, text: 'Hi all', atMs: 1, seq: 1 }], more: false, deleted: [], last: 1 };
        // What ApiLoungeController answers once LoungeAccess refuses: no lines, `last` 0
        const refusedRead = { messages: [], more: false, deleted: [], last: 0, refused: 'taken_out' };
        const { panel, element, log, timers } = await mounted({ chats: [chat, refusedRead], venues: [venue(), venue({ refused: 'taken_out' }), venue()] });
        const box = element.find((node) => node.tagName === 'dialog');
        const text = box.find((node) => node.tagName === 'textarea');
        const send = box.find((node) => node.tagName === 'button' && node.textContent === 'lounge_send');
        const outside = box.find(byClass('compete-lounge__outside'));
        const form = box.find((node) => node.tagName === 'form');
        assert.equal(text.hidden, false);
        assert.equal(send.hidden, false);
        assert.equal(outside.hidden, true, 'nothing to say while they may write');
        assert.equal(lines(element).length, 1);
        text.input('Still here?');

        // The hosts took them out (a ban says the same: taken_out) - the next venue read knows it, the chat read is empty
        panel.received({ type: 'online.venue', roundId: 'r1' });
        panel.received({ type: 'online.lounge', roundId: 'r1' });
        await timers.advance(MIN_BETWEEN_READS_MS);
        assert.equal(log.lounge.at(-1).after, 1);
        assert.equal(text.hidden, true, 'no box to type into');
        assert.equal(send.hidden, true, 'no Send');
        assert.equal(element.find(byClass('compete-lounge__count')).hidden, true);
        assert.equal(outside.hidden, false);
        assert.equal(outside.textContent, 'lounge_refused_taken_out', 'a calm line says why');
        assert.equal(lines(element).length, 1, 'the lines read so far stay');
        assert.equal(lines(element)[0].find(byClass('compete-lounge__words')).textContent, 'Hi all');
        const sent = log.send.length;
        form.submit();
        await flush();
        assert.equal(log.send.length, sent, 'nothing is sent that the server would refuse');
        panel.received({ type: 'online.lounge', roundId: 'r1' });
        await timers.advance(MIN_BETWEEN_READS_MS);
        assert.equal(log.lounge.at(-1).after, 1, 'the empty refused read forgets nothing');
        assert.equal(lines(element).length, 1);

        // Let back in: the box returns with what was typed
        panel.received({ type: 'online.venue', roundId: 'r1' });
        await timers.advance(MIN_BETWEEN_READS_MS);
        assert.equal(text.hidden, false);
        assert.equal(send.hidden, false);
        assert.equal(outside.hidden, true);
        assert.equal(text.value, 'Still here?');
        panel.unmount();
    },

    'a line refused because they may not be in (taken out, closed) reads the venue at once - the Send box goes without waiting for the next poll': async () => {
        const { panel, element, log, timers } = await mounted({
            streamLive: false,
            sendAnswers: [{ done: false, refused: 'taken_out' }],
            venues: [venue(), venue({ refused: 'taken_out' })],
        });
        const box = element.find((node) => node.tagName === 'dialog');
        const text = box.find((node) => node.tagName === 'textarea');
        const reads = log.venue.length;
        text.input('Hello?');
        box.find((node) => node.tagName === 'form').submit();
        await flush();
        assert.equal(element.find(byClass('compete-lounge__said')).textContent, 'lounge_refused_taken_out');
        await timers.advance(MIN_BETWEEN_READS_MS);
        assert.equal(log.venue.length, reads + 1, 'the venue is read again within the pace, not after 20 s');
        assert.equal(text.hidden, true);
        assert.equal(box.find(byClass('compete-lounge__outside')).textContent, 'lounge_refused_taken_out');
        panel.unmount();
    },

    'a closed chat cannot be written to': async () => {
        const { panel, element } = await mounted({ venues: [venue({ chat: 'closed' })] });
        const text = element.find((node) => node.tagName === 'textarea');
        assert.equal(text.disabled, true);
        panel.unmount();
    },

    'reads: at once, a signal spread over 0-2 s, never closer than 3 s, the chat after its last number': async () => {
        const chat1 = { messages: [{ id: 'm1', from: ID(1), host: false, text: 'Hi', atMs: 1, seq: 7 }], more: false, deleted: [], last: 7 };
        const chat2 = { messages: [], more: false, deleted: [], last: 7 };
        const { panel, log, timers } = await mounted({ chats: [chat1, chat2] });
        assert.deepEqual(log.venue, [0]);
        assert.deepEqual(log.lounge.map((read) => read.after), [null]);

        panel.received({ type: 'online.lounge', roundId: 'r1' });
        await timers.advance(MIN_BETWEEN_READS_MS);
        assert.deepEqual(log.lounge.map((read) => read.at), [0, MIN_BETWEEN_READS_MS], 'never closer than 3 s');
        assert.equal(log.lounge[1].after, 7, 'only lines after the last one');
        assert.deepEqual(log.venue, [0], 'a chat signal does not read the venue');

        panel.received({ type: 'online.venue', roundId: 'r1' });
        await timers.advance(1_000);
        assert.deepEqual(log.venue, [0, MIN_BETWEEN_READS_MS + 1_000], 'a signal is spread (here half of 2 s)');
        panel.received({ type: 'online.board', roundId: 'r1' });
        await timers.advance(10_000);
        assert.equal(log.venue.length, 2, 'other signals are not the lounge\'s');
        panel.unmount();
    },

    'without a live stream the chat is read every 20 s, the venue every 7-8 s - a solver must be gone before "Start in 10 s" is over': async () => {
        const { panel, log, timers } = await mounted({ streamLive: false });
        await timers.advance(3 * PACE_WITHOUT_STREAM_MS);
        assert.deepEqual(log.venue, [0, 1, 2, 3].map((n) => n * PACE_WITHOUT_STREAM_MS));
        assert.equal(log.lounge.length, 2);
        panel.unmount();

        // With the stream up nothing is read for nothing
        const quiet = await mounted();
        await quiet.timers.advance(60_000);
        assert.equal(quiet.log.venue.length, 1);
    },

    'one\'s own camera or microphone, let go by the server without a signal (their page silent a while): the button says so within half a minute': async () => {
        for (const own of [{ camera: 'on' }, { voice: true }]) {
            const { element, log, timers, video } = await mounted({ venues: [venue(own), venue({ camera: 'off' })] });
            const button = element.find(byClass(own.camera === 'on' ? 'compete-lounge__camera' : 'compete-lounge__mic'));
            assert.equal(button.getAttribute('aria-pressed'), 'true', 'on - no test otherwise');
            await timers.advance(CHECK_MS + CHECK_SPREAD_MS + SPREAD_MS + TILES_REFRESH_MS);
            assert.equal(log.venue.length, 2, 'asked again although nothing was signalled');
            assert.equal(button.getAttribute('aria-pressed'), 'false', 'the button and the server agree');
            assert.equal(video.lastPlan().showCamera, false);
            await timers.advance(60_000);
            assert.equal(log.venue.length, 2, 'nothing of one\'s own on: nothing to ask for');
        }
    },

    'resumed() reads both again': async () => {
        const { panel, log, timers } = await mounted();
        await timers.advance(MIN_BETWEEN_READS_MS);
        panel.resumed();
        await timers.advance(2_000);
        assert.equal(log.venue.length, 2);
        assert.equal(log.lounge.length, 2);
        panel.unmount();
    },

    'back after more than a few seconds (F2): no camera at once, until an answer read since then - a short absence hides nothing': async () => {
        const listed = () => venue({ cameras: [cameraRef(1)], seen: ['h:*', `v-${ID(1)}`] });
        const room = () => fakeVideo({ cameras: [roomCamera(1)] });
        const tiles = (setup) => setup.video.lastPlan().tiles.length;

        for (const next of ['offline', 'hangs']) {
            const setup = await mounted({ venues: [listed(), next], video: room() });
            await setup.timers.advance(20_000);
            assert.equal(tiles(setup), 1, 'no test otherwise');
            setup.panel.resumed({ sinceMs: setup.timers.now() - 6000, atOnce: true });
            assert.equal(tiles(setup), 0, `${next}: at once, without a tick`);
            assert.deepEqual(setup.video.lastPlan().cameras, ['h:*'], 'nobody who may be solving - the hosts are on the stage too');
            const reads = setup.log.venue.length;
            await setup.timers.advance(0);
            assert.equal(setup.log.venue.length, reads + 1, 'read at once, no spread');
            await setup.timers.advance(5000);
            assert.equal(tiles(setup), 0, `${next}: no answer, no trust`);
        }

        // The read under way when it came back is from before: not that one
        let release;
        const slow = await mounted({ venues: [listed()], video: room() });
        await slow.timers.advance(20_000);
        const api = slow.context.api.venue;
        slow.context.api.venue = () => new Promise((resolve) => { release = () => resolve(api()); });
        slow.panel.received({ type: 'online.venue' });
        await slow.timers.advance(2000);
        slow.panel.resumed({ sinceMs: slow.timers.now() - 6000 });
        slow.context.api.venue = api;
        release();
        await slow.timers.advance(0);
        assert.equal(tiles(slow), 0, 'begun before the page was back');
        await slow.timers.advance(MIN_BETWEEN_READS_MS + 2000);
        assert.equal(tiles(slow), 1, 'the read after it');

        const short = await mounted({ venues: [listed()], video: room() });
        await short.timers.advance(20_000);
        short.panel.resumed({ sinceMs: short.timers.now() - 3000, atOnce: true });
        assert.equal(tiles(short), 1);
        await short.timers.advance(5000);
        assert.equal(tiles(short), 1);
    },

    'a camera shown from another device of theirs is off here (F2): nothing goes out by itself after a takeover': async () => {
        const at = async (cameraDevice) => mounted({ video: fakeVideo({ status: { inHall: true, publishing: true, canShowCamera: true } }), venues: [venue({ camera: 'on', cameraAsItWas: false, cameraDevice })] });
        const text = ({ element }) => element.find(byClass('compete-lounge__camera')).textContent;
        const here = await at('device-1');
        assert.deepEqual([here.video.lastPlan().showCamera, text(here)], [true, 'lounge_camera_off']);

        const there = await at('the-phone');
        assert.deepEqual([there.video.lastPlan().showCamera, text(there)], [false, 'lounge_camera_on'], 'their own tap shows it from here');
        assert.deepEqual(there.log.camera, [], 'and it is not asked for either');
    },

    'a simple timer (A4): Camera first says who sees it, the browser asks only on "Turn on camera", a refusal sends nothing': async () => {
        const talking = { needed: true, live: false, error: null };
        const opens = [];
        let outcome = 'denied';
        const video = Object.assign(fakeVideo({ status: { inHall: true, unreachable: false, micOn: false, micError: null, hearing: 0, audioBlocked: false, publishing: false, canShowCamera: true } }), {
            talkingCamera: () => ({ ...talking }),
            openTalkingCamera: async () => {
                opens.push(outcome);
                talking.live = outcome === 'ok';

                return outcome;
            },
            stopped: 0,
            stopTalkingCamera() {
                this.stopped++;
                talking.live = false;
            },
        });
        const setup = await mounted({ video, venues: [venue({ camera: 'off', cameraAsItWas: true })], cameraAnswers: [{ done: true, status: 'on' }] });
        const part = (name) => setup.element.find(byClass(name));
        const note = () => part('compete-lounge__camera-line').textContent;
        assert.deepEqual(opens, [], '"Camera as it was" never opens it: nothing goes out by itself');
        assert.deepEqual(setup.log.camera, []);
        assert.equal(part('compete-lounge__camera-ask').hidden, true);

        part('compete-lounge__camera').click();
        await setup.timers.advance(0);
        assert.equal(part('compete-lounge__camera-ask').hidden, false, 'the line comes first');
        assert.equal(part('compete-lounge__camera').hidden, true);
        assert.deepEqual(opens, [], 'nothing asked by the tap on Camera');

        button(part('compete-lounge__camera-ask'), 'lounge_talking_camera_no').click();
        await setup.timers.advance(0);
        assert.equal(part('compete-lounge__camera-ask').hidden, true, '"Not now" closes the line');
        assert.deepEqual(opens, []);

        part('compete-lounge__camera').click();
        await setup.timers.advance(0);
        button(part('compete-lounge__camera-ask'), 'lounge_talking_camera_yes').click();
        await setup.timers.advance(0);
        assert.deepEqual(opens, ['denied']);
        assert.deepEqual(setup.log.camera, [], 'refused by the browser: the server is told nothing');
        assert.equal(note(), 'lounge_talking_camera_denied');

        outcome = 'ok';
        part('compete-lounge__camera').click();
        await setup.timers.advance(0);
        button(part('compete-lounge__camera-ask'), 'lounge_talking_camera_yes').click();
        await setup.timers.advance(0);
        assert.deepEqual(opens, ['denied', 'ok']);
        assert.deepEqual(setup.log.camera, ['on'], 'an open camera is shown');
    },

    'a simple timer (A4): shown before a reload but closed here = "Show my camera" again; off closes the lens at once': async () => {
        const talking = { needed: true, live: false, error: null };
        const video = Object.assign(fakeVideo(), {
            talkingCamera: () => ({ ...talking }),
            openTalkingCamera: async () => { talking.live = true; return 'ok'; },
            stopped: 0,
            stopTalkingCamera() {
                this.stopped++;
                talking.live = false;
            },
        });
        const setup = await mounted({ video, venues: [venue({ camera: 'on', cameraAsItWas: false, cameraDevice: 'device-1' })], cameraAnswers: [{ done: true, status: 'off' }] });
        const cameraButton = () => setup.element.find(byClass('compete-lounge__camera'));
        assert.equal(cameraButton().textContent, 'lounge_camera_on', 'no "Turn my camera off" over a closed lens');
        assert.equal(setup.element.find(byClass('compete-lounge__camera-line')).textContent, '');

        talking.live = true;
        setup.panel.update({}, { screen: 'finished' });
        await setup.timers.advance(0);
        assert.equal(cameraButton().textContent, 'lounge_camera_off');
        assert.equal(setup.element.find(byClass('compete-lounge__camera-line')).textContent, 'lounge_talking_camera_on', 'who sees it stays said');
        cameraButton().click();
        await setup.timers.advance(0);
        assert.equal(video.stopped, 1);
        assert.deepEqual(setup.log.camera, ['off']);
    },

    'a live stream gone silent (F2): the cameras go at that moment, and a read brings them back': async () => {
        const listed = () => venue({ cameras: [cameraRef(1)], seen: ['h:*', `v-${ID(1)}`] });
        const setup = await mounted({ venues: [listed(), 'hangs'], video: fakeVideo({ cameras: [roomCamera(1)] }) });
        await setup.timers.advance(20_000);
        Object.assign(setup.stream, { silentAtMs: setup.timers.now() + 8_400 });
        const reads = setup.log.venue.length;
        await setup.timers.advance(8_000);
        assert.equal(setup.video.lastPlan().tiles.length, 1);
        assert.equal(setup.log.venue.length, reads);
        // Open still, but its last byte came 50 s before
        Object.assign(setup.stream, { live: false, heardUntilMs: setup.stream.silentAtMs - 50_000 });
        await setup.timers.advance(1000);
        assert.equal(setup.video.lastPlan().tiles.length, 0);
        assert.equal(setup.log.venue.length, reads + 1);
    },

    'an answer too old lets nobody but the hosts be heard, the next one brings the voices back': async () => {
        const talking = () => venue({ voices: [ID(1)], heard: ['h:*', `v-${ID(1)}`] });
        const setup = await mounted({ venues: [talking(), 'offline', 'offline', 'offline', 'offline', talking()] });
        const heard = () => setup.video.lastPlan().voices;
        await setup.timers.advance(60_000);
        assert.deepEqual(heard(), ['h:*', `v-${ID(1)}`], 'no signal came: nothing to doubt');

        // The round of somebody in the list starts, and the reads for it fail
        setup.panel.received({ type: 'online.venue', roundId: 'r1', clock: true });
        await setup.timers.advance(13_000);
        assert.deepEqual(heard(), ['h:*', `v-${ID(1)}`]);
        await setup.timers.advance(2_000);
        assert.deepEqual(heard(), ['h:*']);
        await setup.timers.advance(60_000);
        assert.deepEqual(heard(), ['h:*', `v-${ID(1)}`]);
        setup.panel.unmount();
    },

    'without a live stream the talk has no gaps: nothing but a voice on the list, each fifth read fails': async () => {
        const talking = venue({ voices: [ID(1)], heard: ['h:*', `v-${ID(1)}`] });
        const setup = await mounted({ streamLive: false, venues: Array.from({ length: 40 }, (_, read) => (read % 5 === 4 ? 'offline' : talking)) });
        Object.assign(setup.stream, { heardUntilMs: setup.timers.now() - 60_000 });
        await setup.timers.advance(120_000);
        assert.ok(setup.log.venue.length > 14, 'it reads by itself');
        assert.deepEqual(setup.video.calls.filter(({ voices }) => voices !== null && voices.length === 1), [], 'never the hosts alone');
        setup.panel.unmount();
    },

    'the chat is a non-modal <dialog> (Android\'s Back closes it) and closing keeps the typed text': async () => {
        const { panel, element } = await mounted();
        const box = element.find((node) => node.tagName === 'dialog');
        element.find(byClass('compete-lounge__open')).click();
        assert.equal(box.open, true);
        assert.equal(box.shownModal, false, 'show(), never showModal() - native_overlay_controller closes dialog[open] on Back');
        const text = box.find((node) => node.tagName === 'textarea');
        text.input('half a sentence');
        box.close();
        assert.equal(text.value, 'half a sentence');
        panel.unmount();
        assert.equal(box.open, false, 'unmount closes it');
    },

    'video down: no voices, Try again asks the video again, the chat works on': async () => {
        const video = fakeVideo({ status: { inHall: false, unreachable: true, micOn: false, micError: null, hearing: 0, audioBlocked: false } });
        const chat = { messages: [{ id: 'm1', from: ID(1), host: false, text: 'Still here', atMs: 1, seq: 1 }], more: false, deleted: [], last: 1 };
        const { panel, element } = await mounted({ video, chats: [chat] });
        assert.equal(element.find(byClass('compete-lounge__mic')).disabled, true);
        assert.equal(element.find(byClass('compete-lounge__hand')).disabled, true);
        assert.equal(element.find(byClass('compete-lounge__video')).textContent, 'lounge_video_down');
        const retry = element.find(byClass('compete-lounge__retry'));
        assert.equal(retry.hidden, false);
        retry.click();
        assert.equal(video.retried, 1);
        assert.equal(lines(element).length, 1, 'the chat works on');
        panel.unmount();
    },

    'no video on this page: voices off, no Try again, the chat works': async () => {
        const setup = setUpPanel({ chats: [{ messages: [{ id: 'm1', from: ID(1), host: false, text: 'Hi', atMs: 1, seq: 1 }], more: false, deleted: [], last: 1 }] });
        setup.context.video = () => null;
        setup.panel.mount(setup.element, setup.context);
        await setup.timers.advance(0);
        assert.equal(setup.element.find(byClass('compete-lounge__video')).textContent, 'lounge_video_none');
        assert.equal(setup.element.find(byClass('compete-lounge__retry')).hidden, true);
        assert.equal(lines(setup.element).length, 1);
        setup.panel.unmount();
    },

    'unmount lets go: the microphone closes, nobody is played, no more reads': async () => {
        const { panel, video, log, timers } = await mounted({ venues: [venue({ voice: true, heard: ['h:*', 'p:' + ME] })] });
        panel.unmount();
        assert.deepEqual(video.last(), { voices: ['h:*', 'p:' + ME], hear: false, speak: false });
        const reads = log.venue.length + log.lounge.length;
        await timers.advance(5 * WITHOUT_STREAM_MS);
        assert.equal(log.venue.length + log.lounge.length, reads);
    },

    'cameras (F2): the Camera button asks the server, the camera goes out only as a read says - and only a read after the hall joined': async () => {
        const { panel, element, video, log, timers } = await mounted({
            venues: [venue(), venue({ camera: 'on', cameras: [cameraRef(10)], seen: ['h:*', ME] })],
        });
        const button = element.find(byClass('compete-lounge__camera'));
        assert.equal(button.hidden, false);
        assert.equal(button.textContent, 'lounge_camera_on');
        assert.equal(video.lastPlan().showCamera, false, 'nothing shown before the server says so');
        button.click();
        await timers.advance(0);
        assert.deepEqual(log.camera, ['on']);
        await timers.advance(MIN_BETWEEN_READS_MS);
        const plan = video.lastPlan();
        assert.equal(plan.showCamera, true, 'the read lists it');
        assert.equal(plan.cameraAsOfMs, log.venue[log.venue.length - 1], 'as of the start of that read (the runtime publishes only for a read after the join)');
        assert.equal(button.textContent, 'lounge_camera_off');
        assert.equal(button.getAttribute('aria-pressed'), 'true');
        panel.unmount();
        assert.equal(video.lastPlan().showCamera, false, 'unmount: the lounge camera goes');
        assert.equal(video.lastPlan().cameras, null, 'no camera filter left behind');
        assert.deepEqual(video.lastPlan().tiles, []);
    },

    'cameras (F2): turning it off asks `off` with the device\'s id - the server keeps the choice, nothing on the device': async () => {
        const { element, log, timers, storage } = await mounted({ venues: [venue({ camera: 'on' })], cameraAnswers: [{ done: true, status: 'off' }] });
        const before = new Map(storage.data);
        element.find(byClass('compete-lounge__camera')).click();
        await timers.advance(0);
        assert.deepEqual(log.camera, ['off']);
        assert.deepEqual(log.cameraDevices, ['device-1'], 'the server checks it is the camera device');
        assert.deepEqual(new Map(storage.data), before, 'no "off" of this device\'s own: a paired device would not know it');
    },

    'cameras (F2): a host\'s stop - no button, one calm line; a refusal says why; no video (simple timer) - no camera at all': async () => {
        const stopped = await mounted({ venues: [venue({ camera: 'stopped' })] });
        assert.equal(stopped.element.find(byClass('compete-lounge__camera')).hidden, true);
        assert.equal(stopped.element.find(byClass('compete-lounge__camera-line')).textContent, 'lounge_camera_stopped');

        const refused = await mounted({ cameraAnswers: [{ done: false, refused: 'hands_only' }] });
        refused.element.find(byClass('compete-lounge__camera')).click();
        await refused.timers.advance(0);
        assert.match(refused.element.find(byClass('compete-lounge__line')).textContent, /lounge_refused_hands_only/);
        assert.equal(refused.video.lastPlan().showCamera, false);

        // A device that does not hold the camera in the hall (the clock-only phone, not entered): no button to turn it on
        const holder = { inHall: true, unreachable: false, micOn: false, micError: null, hearing: 0, audioBlocked: false, publishing: false, canShowCamera: false };
        const clockOnly = await mounted({ video: fakeVideo({ status: holder }) });
        assert.equal(clockOnly.element.find(byClass('compete-lounge__camera')).hidden, true);
        const clockOnlyOn = await mounted({ video: fakeVideo({ status: holder }), venues: [venue({ camera: 'on' })] });
        assert.equal(clockOnlyOn.element.find(byClass('compete-lounge__camera')).hidden, true, 'on from the camera device: turned off there too (the server refuses this one)');

        const otherDevice = await mounted({ cameraAnswers: [{ done: false, refused: 'not_camera_device' }] });
        otherDevice.element.find(byClass('compete-lounge__camera')).click();
        await otherDevice.timers.advance(0);
        assert.match(otherDevice.element.find(byClass('compete-lounge__line')).textContent, /lounge_refused_not_camera_device/);

        const none = await mounted({ venues: [venue({ video: false })] });
        assert.equal(none.element.find(byClass('compete-lounge__camera')).hidden, true, 'chat only: no camera control');
        assert.equal(none.element.find(byClass('compete-lounge__cameras')).hidden, true, 'and no tiles');
        assert.equal(none.video.lastPlan().cameras, null);
        assert.equal(cameraView(venue({ video: false, camera: 'on' })), 'none');
        assert.equal(cameraView(venue({ refused: 'taken_out', camera: 'on' })), 'none', 'taken out: nothing of the camera');
    },

    'camera as it was (F2): the puzzle camera still goes out - asked once by itself, said once; never after the device said off': async () => {
        const status = { inHall: true, unreachable: false, micOn: false, micError: null, hearing: 0, audioBlocked: false, publishing: true };
        const first = await mounted({ video: fakeVideo({ status }), venues: [venue(), venue({ camera: 'on' })] });
        assert.deepEqual(first.log.camera, ['on'], 'asked once');
        await first.timers.advance(MIN_BETWEEN_READS_MS);
        assert.equal(first.element.find(byClass('compete-lounge__camera-line')).textContent, 'lounge_camera_as_it_was');
        // ... and over the page: the result's own window covers the lounge right then
        assert.deepEqual(first.log.notices, [['lounge_camera_as_it_was', 'info']]);
        assert.equal(first.storage.data.get(CAMERA_TOLD_KEY), '1');
        await first.timers.advance(5 * WITHOUT_STREAM_MS);
        assert.deepEqual(first.log.camera, ['on'], 'never again on this mount');

        const told = await mounted({ video: fakeVideo({ status }), storage: memoryStorage({ [CAMERA_TOLD_KEY]: '1' }), venues: [venue(), venue({ camera: 'on' })] });
        await told.timers.advance(MIN_BETWEEN_READS_MS);
        assert.deepEqual(told.log.camera, ['on']);
        assert.equal(told.element.find(byClass('compete-lounge__camera-line')).textContent, '', 'said once per device');
        assert.deepEqual(told.log.notices, []);

        // Their own last "off" (any device) or a host's Allow after a stop: the server says no (`me.cameraAsItWas`)
        const off = await mounted({ video: fakeVideo({ status }), storage: memoryStorage({ 'msp:compete:lounge-camera-off': '1' }), venues: [venue({ cameraAsItWas: false })] });
        assert.deepEqual(off.log.camera, [], 'the server keeps their off');
        const oldKey = await mounted({ video: fakeVideo({ status }), storage: memoryStorage({ 'msp:compete:lounge-camera-off': '1' }), venues: [venue(), venue({ camera: 'on' })] });
        assert.deepEqual(oldKey.log.camera, ['on'], 'a device\'s old "off" key counts for nothing: the server decides');

        const stopped = await mounted({ video: fakeVideo({ status }), venues: [venue({ camera: 'stopped' })] });
        assert.deepEqual(stopped.log.camera, [], 'never over a host\'s stop');

        const notPublishing = await mounted();
        assert.deepEqual(notPublishing.log.camera, [], 'no puzzle camera going out: nothing asked');

        // Waiting for their round (its preview camera going out): never asked by itself - their puzzle would be on it at GO
        const waiting = await mounted({ video: fakeVideo({ status }), venues: [venue({ cameraAsItWas: false })] });
        await waiting.timers.advance(5 * WITHOUT_STREAM_MS);
        assert.deepEqual(waiting.log.camera, [], 'not before their round ran');
    },

    'who solved a round in advance is told that the camera can be turned on again - never turned on for them': async () => {
        const status = { inHall: true, unreachable: false, micOn: false, micError: null, hearing: 0, audioBlocked: false, publishing: true, canShowCamera: true };
        const { element, log, timers, panel } = await mounted({
            video: fakeVideo({ status }),
            venues: [venue({ cameraStaysOff: 'Heat 1', cameraAsItWas: false }), venue({ cameraAsItWas: false, cameraAgain: true }), venue({ camera: 'on', cameraAsItWas: false }), venue({ cameraAsItWas: false, cameraAgain: true })],
        });
        const line = () => element.find(byClass('compete-lounge__camera-line')).textContent;
        const button = element.find(byClass('compete-lounge__camera'));
        assert.match(line(), /^lounge_camera_solved_ahead/);
        panel.received({ type: 'online.venue', roundId: 'r1' });
        await timers.advance(2 * MIN_BETWEEN_READS_MS);
        assert.deepEqual([line(), button.hidden, log.camera], ['lounge_camera_again', false, []]);

        button.click();
        await timers.advance(2 * MIN_BETWEEN_READS_MS);
        assert.deepEqual([line(), log.camera], ['', ['on']]);
        // Off by their own tap: they know
        button.click();
        await timers.advance(2 * MIN_BETWEEN_READS_MS);
        assert.deepEqual([line(), log.camera], ['', ['on', 'off']]);
    },

    'camera as it was (F2): a refused ask is not used up - asked once more when the server says it may anew, never on every read': async () => {
        const status = { inHall: true, unreachable: false, micOn: false, micError: null, hearing: 0, audioBlocked: false, publishing: true };
        const { log, panel, timers } = await mounted({
            video: fakeVideo({ status }),
            venues: [venue(), venue(), venue({ cameraAsItWas: false }), venue(), venue({ camera: 'on' })],
            cameraAnswers: [{ done: false, refused: 'still_solving' }, { done: true, status: 'on' }],
        });
        const read = async () => {
            panel.received({ type: 'online.venue', roundId: 'r1' });
            await timers.advance(2 * MIN_BETWEEN_READS_MS);
        };
        assert.deepEqual(log.camera, ['on'], 'asked and refused');
        await timers.advance(MIN_BETWEEN_READS_MS);
        assert.deepEqual([log.venue.length, log.camera], [2, ['on']], 'still offered: not asked on every read');
        await read();
        assert.deepEqual([log.venue.length, log.camera], [3, ['on']], 'taken back');
        await read();
        assert.deepEqual(log.camera, ['on', 'on'], 'given anew (their other round is done): asked again');
        await read();
        assert.deepEqual(log.camera, ['on', 'on'], 'done: never again');
    },

    'cameras (F2): the round starts while the lounge camera is on - the next read says off and the page stops publishing it at once': async () => {
        const { panel, video, timers, log } = await mounted({
            venues: [venue({ camera: 'on', seen: ['h:*', ME] }), venue({ camera: 'off', refused: 'still_solving', cameraAsItWas: false })],
        });
        assert.equal(video.lastPlan().showCamera, true, 'shown while the server listed it - no test otherwise');
        // The clock's start signals the lounge (RoundStopwatchLiveUpdates → LoungeSignal::venueChanged())
        panel.received({ type: 'online.venue', roundId: 'r1' });
        await timers.advance(MIN_BETWEEN_READS_MS);
        assert.equal(log.venue.length, 2, 'read again - no test otherwise');
        assert.equal(video.lastPlan().showCamera, false, 'still solving: not one more frame for the lounge');
    },

    'the clock alone changes the answer (a start comes near, the lounge opens): read at `changesAtMs`, spread, with the stream up': async () => {
        assert.equal(changeReadDelayMs(venue({ changesAtMs: 30_000 }), 10_000), 20_000 + CHANGE_READ_AFTER_MS);
        assert.equal(changeReadDelayMs(venue({ changesAtMs: 5_000 }), 10_000), CHANGE_READ_AFTER_MS, 'passed meanwhile: at once');
        assert.equal(changeReadDelayMs(venue(), 10_000), null);
        assert.equal(changeReadDelayMs(venue({ changesAtMs: 10_000 + 7 * 3600_000 }), 10_000), null, 'a later answer arms it');

        // Waiting for round 2 while round 1's start comes near: nothing is written then, so nothing signals it
        const { video, timers, log, panel } = await mounted({
            venues: [venue({ camera: 'on', seen: ['h:*', ME], changesAtMs: 15_000 }), venue({ camera: 'off', refused: 'still_solving', cameraAsItWas: false })],
        });
        assert.equal(log.venue.length, 1);
        await timers.advance(14_000);
        assert.equal(log.venue.length, 1, 'not before the moment');
        await timers.advance(1_000 + CHANGE_READ_AFTER_MS + 2_000);
        assert.equal(log.venue.length, 2, 'read at the moment, spread like a signal');
        assert.equal(video.lastPlan().showCamera, false);

        // Not open yet (the walk: the lounge opened late on the pages): read at its opening, then it is open
        const closed = await mounted({ venues: [venue({ open: false, refused: 'closed', changesAtMs: 30_000 }), venue()] });
        assert.equal(closed.element.find(byClass('compete-lounge__outside')).hidden, false, 'closed - no test otherwise');
        await closed.timers.advance(30_000 + CHANGE_READ_AFTER_MS + 2_000);
        assert.equal(closed.log.venue.length, 2, 'read at the opening');
        assert.equal(closed.element.find(byClass('compete-lounge__outside')).hidden, true, 'open now');

        // Unmounted: no read left armed
        const gone = await mounted({ venues: [venue({ changesAtMs: 30_000 })] });
        gone.panel.unmount();
        await gone.timers.advance(60_000);
        assert.equal(gone.log.venue.length, 1);
        assert.ok(panel);
    },

    'tiles (F2): the answer drives them - a camera it stops listing goes at once (tile and the session\'s list), "Participants see each other" on or off, `people` unchanged': async () => {
        for (const seeEachOther of [false, true]) {
            const wall = seeEachOther ? [cameraRef(3)] : [];
            const listed = venue({ cameras: [cameraRef(1), cameraRef(2)], seen: ['h:*', `v-${ID(1)}`, `v-${ID(2)}`], wall });
            // Ben (2) is solving now: the next answer leaves him out (a scheduled start, read at the signal or `changesAtMs`)
            const without = venue({ cameras: [cameraRef(1)], seen: ['h:*', `v-${ID(1)}`], wall });
            const names = { [ID(1)]: 'Anna', [ID(2)]: 'Ben', [ID(3)]: 'Cleo' };
            const people = directory(names);
            const setup = await mounted({ venues: [listed, without], people, video: fakeVideo({ cameras: [roomCamera(1), roomCamera(2), roomCamera(3)] }) });
            const shown = () => setup.video.lastPlan().tiles.map((tile) => tile.identity);
            assert.deepEqual(shown(), [`v-${ID(1)}`, `v-${ID(2)}`], `listed: both (see each other ${seeEachOther}) - no test otherwise`);
            assert.ok(setup.video.lastPlan().cameras.includes(`v-${ID(2)}`));

            setup.panel.received({ type: 'online.venue', roundId: 'r1' });
            await setup.timers.advance(MIN_BETWEEN_READS_MS);
            assert.equal(setup.log.venue.length, 2);
            // The room still has Ben's camera and `people` still names him with his video id: the answer alone decides
            assert.deepEqual(shown(), [`v-${ID(1)}`], `see each other ${seeEachOther}: his tile goes with the answer`);
            assert.ok(!setup.video.lastPlan().cameras.includes(`v-${ID(2)}`), 'and the session lets his camera go (setCameras())');
            assert.equal(people.changes.count, 0, 'without any read of the people');
        }
    },

    'tiles (F2): fail closed - a read asked for that fails or hangs (the signal of "Start in 10 s", `changesAtMs`) takes every tile and subscription off before GO; a good answer brings them back': async () => {
        const listed = (extra = {}) => venue({ cameras: [cameraRef(1), cameraRef(2)], seen: ['h:*', `v-${ID(1)}`, `v-${ID(2)}`], ...extra });
        const without = venue({ cameras: [cameraRef(1)], seen: ['h:*', `v-${ID(1)}`] });
        const room = () => fakeVideo({ cameras: [roomCamera(1), roomCamera(2)] });
        const shown = ({ video }) => video.lastPlan().tiles.map((tile) => tile.identity);
        assert.ok(STALE_CAMERAS_MS + TILES_REFRESH_MS < 10_000, 'before GO of "Start in 10 s"');

        for (const trouble of ['offline', 'hangs']) {
            const setup = await mounted({ venues: [listed(), trouble, trouble, trouble, without], video: room() });
            await setup.timers.advance(CHECK_MS - TILES_REFRESH_MS);
            assert.equal(shown(setup).length, 2, 'a quiet lounge with its stream: nothing to read, the tiles stay');

            setup.panel.received({ type: 'online.venue', roundId: 'r1' });
            await setup.timers.advance(STALE_CAMERAS_MS - 1);
            assert.ok(setup.log.venue.length > 1, 'read again - no test otherwise');
            assert.equal(shown(setup).length, 2, `${trouble}: a short trouble blinks nothing`);
            await setup.timers.advance(TILES_REFRESH_MS + 1);
            assert.deepEqual(shown(setup), [], `${trouble}: no tile`);
            assert.deepEqual(setup.video.lastPlan().cameras, ['h:*'], `${trouble}: no participant's subscription - never null (= unfiltered); the hosts are on the stage too`);
            assert.equal(setup.element.findAll(byClass('compete-lounge__tile')).length, 0);
            assert.equal(setup.element.find(byClass('compete-lounge__tiles-empty')).textContent, 'lounge_offline');

            if (trouble === 'offline') {
                await setup.timers.advance(30_000);
                assert.deepEqual(shown(setup), [`v-${ID(1)}`], 'the good answer: the tiles it lists are back');
                assert.ok(setup.video.lastPlan().cameras.includes(`v-${ID(1)}`));
                await setup.timers.advance(60_000);
                assert.deepEqual(shown(setup), [`v-${ID(1)}`], 'and stay');
            }
        }

        // The clock alone (`changesAtMs`), no signal
        const byClock = await mounted({ venues: [listed({ changesAtMs: 30_000 }), 'offline'], video: room() });
        await byClock.timers.advance(30_000);
        assert.equal(shown(byClock).length, 2);
        await byClock.timers.advance(CHANGE_READ_AFTER_MS + STALE_CAMERAS_MS + TILES_REFRESH_MS);
        assert.deepEqual([shown(byClock), byClock.video.lastPlan().cameras], [[], ['h:*']]);

        // Without the stream nothing says it is old. "Start in 10 s" pressed right after a read: the next one fails, hangs or
        // answers - every time the solver is gone before GO
        for (const next of ['offline', 'hangs', without]) {
            const polling = await mounted({ venues: [listed(), listed(), next], video: room(), streamLive: false });
            await polling.timers.advance(PACE_WITHOUT_STREAM_MS);
            assert.equal(polling.log.venue.length, 2);
            assert.equal(shown(polling).length, 2);
            await polling.timers.advance(PACE_WITHOUT_STREAM_MS - 1);
            assert.equal(shown(polling).length, 2, 'the gap between two reads blinks nothing');
            await polling.timers.advance(10_000 - PACE_WITHOUT_STREAM_MS);
            assert.ok(!shown(polling).includes(`v-${ID(2)}`), `${next === without ? 'answers' : next}: gone before GO`);
            assert.equal(shown(polling).length, next === without ? 1 : 0);
        }

        // The stream drops long after the last read: it would have told until then - nothing blinks
        const dropped = await mounted({ venues: [listed()], video: room() });
        await dropped.timers.advance(60_000);
        Object.assign(dropped.stream, { live: false, heardUntilMs: dropped.timers.now() });

        for (let at = 0; at < 20_000; at += 500) {
            await dropped.timers.advance(500);
            assert.equal(shown(dropped).length, 2, `${at} ms after the drop`);
        }

        assert.ok(dropped.log.venue.length > 2, 'and the reads go on by themselves');
    },

    'tiles (F2): a camera the answer lists shows at once by its video id - `people` names it (a lounge-only person: no video id there)': async () => {
        // The room's entry of a camera only the lounge's list lets through (live_session.js `listed`): no id, no name
        const listedOnly = { identity: `v-${ID(4)}`, kind: 'participant', id: null, name: '', country: null, avatar: null, listed: true };
        const people = directory({ [ID(4)]: 'Dana' });
        const setup = await mounted({
            venues: [venue({ cameras: [cameraRef(4)], seen: ['h:*', `v-${ID(4)}`] })],
            people,
            video: fakeVideo({ cameras: [listedOnly] }),
        });
        const tiles = setup.video.lastPlan().tiles;
        assert.deepEqual(tiles.map((tile) => tile.identity), [`v-${ID(4)}`], 'no wait for the people\'s next read');
        assert.ok(setup.element.findAll(byClass('compete-lounge__tile')).some((tile) => tile.textContent.includes('Dana')), 'named by `people`');
        assert.deepEqual(tileSources(venue({ cameras: [cameraRef(4)] }), 'everyone', [listedOnly]), [{ kind: 'participant', id: ID(4), identity: `v-${ID(4)}`, round: 'r1', name: '', country: null, avatar: null, speaking: false }], 'unnamed until `people` names them');
    },

    'tiles (F2): a picture that did not come (the runtime tried again) leaves the name alone in its tile, until it comes': async () => {
        const video = fakeVideo({ cameras: [roomCamera(1), roomCamera(2)] });
        const { element, timers } = await mounted({ venues: [venue({ cameras: [cameraRef(1), cameraRef(2)], seen: ['h:*', `v-${ID(1)}`, `v-${ID(2)}`] })], video });
        const classes = () => element.findAll(byClass('compete-lounge__tile')).map((tile) => tile.className.includes('is-without-picture'));
        assert.deepEqual(classes(), [false, false]);
        video.status = { ...video.status, withoutPicture: [`v-${ID(2)}`] };
        await timers.advance(TILES_REFRESH_MS);
        assert.deepEqual(classes(), [false, true]);
        assert.ok(element.findAll(byClass('compete-lounge__tile'))[1].textContent.includes('P2') || element.findAll(byClass('compete-lounge__tile-name'))[1].textContent !== '');
        video.status = { ...video.status, withoutPicture: [] };
        await timers.advance(TILES_REFRESH_MS);
        assert.deepEqual(classes(), [false, false]);
    },

    'tiles (F2): only the server\'s cameras the room has, never one\'s own; 4 a page on a phone, 16 on a computer; the session sees `seen` + the wall': async () => {
        const many = Array.from({ length: 20 }, (_, i) => i + 1);
        const answer = venue({ cameras: [...many.map((n) => cameraRef(n)), { kind: 'participant', id: ME, round: 'r1' }, cameraRef(99)], seen: ['h:*', ...many.map((n) => `v-${ID(n)}`)] });
        const room = [...many.map((n) => roomCamera(n)), roomCamera(50), { identity: `v-${ME}`, kind: 'participant', id: ME, name: 'Me' }];
        const phone = await mounted({ venues: [answer], video: fakeVideo({ cameras: room }) });
        const tiles = () => phone.video.lastPlan().tiles;
        assert.equal(tiles().length, PAGE_TILES_NARROW);
        assert.deepEqual(tiles().map((tile) => tile.identity), [1, 2, 3, 4].map((n) => `v-${ID(n)}`));
        assert.ok(tiles().every((tile) => tile.high === false), 'Everyone: all on the small layer until one is tapped');
        assert.deepEqual(phone.video.lastPlan().cameras, answer.lounge.seen, 'the session reports only these');
        assert.equal(phone.element.find(byClass('compete-lounge__page')).textContent, 'lounge_page');
        phone.element.find(byClass('compete-lounge__next')).click();
        assert.deepEqual(tiles().map((tile) => tile.identity), [5, 6, 7, 8].map((n) => `v-${ID(n)}`));
        phone.element.find(byClass('compete-lounge__previous')).click();
        assert.equal(tiles()[0].identity, `v-${ID(1)}`);
        // Tap = the spotlight (top layer), tap again = back
        phone.element.find(byClass('compete-lounge__tile-button')).click();
        assert.deepEqual(tiles().map((tile) => tile.high), [true, false, false, false]);
        phone.element.find(byClass('compete-lounge__tile-button')).click();
        assert.ok(tiles().every((tile) => tile.high === false));

        const computer = await mounted({ venues: [answer], video: fakeVideo({ cameras: room }), wide: true });
        assert.equal(computer.video.lastPlan().tiles.length, PAGE_TILES_WIDE);
        computer.element.find(byClass('compete-lounge__next')).click();
        const last = computer.video.lastPlan().tiles.map((tile) => tile.identity);
        assert.deepEqual(last, [17, 18, 19, 20].map((n) => `v-${ID(n)}`), 'no own camera, none the server did not list (50), none the room lacks (99)');

        // "Hide this person" on this device hides their tile too
        const hiddenOne = await mounted({ venues: [answer], video: fakeVideo({ cameras: room }), storage: memoryStorage({ [HIDDEN_KEY]: JSON.stringify([ID(1)]) }) });
        assert.equal(hiddenOne.video.lastPlan().tiles[0].identity, `v-${ID(2)}`);

        // A camera of somebody `people` does not name yet: their name is asked for, no tile before
        const unknown = await mounted({ venues: [venue({ cameras: [cameraRef(42)], seen: ['h:*', `v-${ID(42)}`] })], video: fakeVideo({ cameras: [roomCamera(42)] }) });
        assert.ok(unknown.people.missed.includes(ID(42)));

        // A camera the room starts to carry shows within the refresh, without a venue read
        const late = await mounted({ venues: [venue({ cameras: [cameraRef(1)], seen: ['h:*', `v-${ID(1)}`] })] });
        assert.deepEqual(late.video.lastPlan().tiles, []);
        assert.equal(late.element.find(byClass('compete-lounge__tiles-empty')).textContent, 'lounge_tiles_empty_everyone');
        late.video.cameras = [roomCamera(1)];
        const reads = late.log.venue.length;
        await late.timers.advance(TILES_REFRESH_MS);
        assert.deepEqual(late.video.lastPlan().tiles.map((tile) => tile.identity), [`v-${ID(1)}`]);
        assert.equal(late.log.venue.length, reads);
        late.panel.unmount();
        const plans = late.video.plans.length;
        await late.timers.advance(5 * TILES_REFRESH_MS);
        assert.equal(late.video.plans.length, plans, 'unmount stops the refresh');
    },

    'tiles: one\'s own camera going out is a tile "You" first - a mirror unless it faces away, never one of the runtime\'s tiles, no "No cameras" over it (camera rounds and the simple timer alike)': async () => {
        const before = globalThis.MediaStream;
        globalThis.MediaStream = class {
            constructor(tracks) {
                this.tracks = tracks;
            }
        };

        try {
            const front = { kind: 'video', readyState: 'live' };
            const back = { kind: 'video', readyState: 'live' };
            // The video page's ownLoungePicture() (compete_video_page.js): the track the lounge shows the others now
            const video = Object.assign(fakeVideo(), { picture: null, ownLoungePicture() { return this.picture; } });
            const answer = venue({ cameras: [{ kind: 'participant', id: ME, round: 'r1', video: `v-${ME}` }], seen: ['h:*'] });
            const setup = await mounted({ venues: [answer], video });
            const tiles = () => setup.element.findAll(byClass('compete-lounge__tile'));
            const empty = () => setup.element.find(byClass('compete-lounge__tiles-empty'));
            assert.equal(tiles().length, 0, 'nothing goes out yet');
            assert.equal(empty().hidden, false);

            video.picture = { track: front, mirrored: true };
            await setup.timers.advance(TILES_REFRESH_MS);
            assert.equal(tiles().length, 1);
            const own = tiles()[0];
            assert.ok(own.className.split(' ').includes('is-self'));
            assert.equal(own.find(byClass('compete-lounge__tile-name')).textContent, 'lounge_tile_you');
            assert.equal(own.find(byClass('compete-lounge__tile-button')).tagName, 'div', 'no button: no spotlight for oneself');
            const picture = () => own.find(byClass('compete-lounge__tile-video'));
            assert.deepEqual(picture().srcObject.tracks, [front], 'the very track that goes out');
            assert.equal(picture().muted, true);
            assert.ok(picture().className.split(' ').includes('is-mirrored'), 'a front camera is a mirror');
            assert.equal(empty().hidden, true, 'never "No cameras in the lounge yet" while one\'s own goes out');
            assert.deepEqual(video.lastPlan().tiles, [], 'never a tile of the runtime (it plays the others)');

            // Somebody else turns theirs on: one's own first, theirs after it - and only theirs for the runtime
            const otherVideo = Object.assign(fakeVideo({ cameras: [roomCamera(1)] }), { ownLoungePicture: () => ({ track: front, mirrored: true }) });
            const withOther = venue({ cameras: [cameraRef(1), { kind: 'participant', id: ME, round: 'r1', video: `v-${ME}` }], seen: ['h:*', `v-${ID(1)}`] });
            const both = await mounted({ venues: [withOther], video: otherVideo });
            assert.deepEqual(both.element.findAll(byClass('compete-lounge__tile')).map((tile) => tile.className.split(' ').includes('is-self')), [true, false]);
            assert.deepEqual(otherVideo.lastPlan().tiles.map((tile) => tile.identity), [`v-${ID(1)}`]);

            // A camera on the back (a puzzle camera): as it is, no mirror
            video.picture = { track: back, mirrored: false };
            await setup.timers.advance(TILES_REFRESH_MS);
            assert.deepEqual(picture().srcObject.tracks, [back]);
            assert.equal(picture().className.split(' ').includes('is-mirrored'), false);

            // Off: the tile goes, the track is let go, the line is back
            video.picture = null;
            await setup.timers.advance(TILES_REFRESH_MS);
            assert.equal(tiles().length, 0);
            assert.equal(picture().srcObject, null, 'nothing keeps the lens');
            assert.equal(empty().hidden, false);
        } finally {
            globalThis.MediaStream = before;
        }
    },

    'tiles (F2): Speaker = hosts then whoever may be heard; Puzzle wall only with a wall; the puzzle picture only of one\'s own round': async () => {
        const answer = venue({
            voices: [ID(2)],
            cameras: [cameraRef(1), cameraRef(2, 'r1'), cameraRef(3, 'r2')],
            seen: ['h:*', `v-${ID(1)}`, `v-${ID(2)}`, `v-${ID(3)}`],
            wall: [cameraRef(7)],
        });
        const host = { identity: 'm:host', kind: 'moderator', id: null, name: 'Host' };
        const setup = await mounted({ venues: [answer], names: { [ID(7)]: 'Wall' }, video: fakeVideo({ cameras: [roomCamera(1), roomCamera(2), roomCamera(3), roomCamera(7), host] }) });
        assert.deepEqual(setup.video.lastPlan().cameras, ['h:*', `v-${ID(1)}`, `v-${ID(2)}`, `v-${ID(3)}`, `v-${ID(7)}`], 'the wall\'s people by their video ids from people');
        const tab = (name) => setup.element.find((node) => node.getAttribute?.('data-lounge-tab') === name);
        tab('speaker').click();
        assert.deepEqual(setup.video.lastPlan().tiles.map((tile) => [tile.identity, tile.high]), [['m:host', true], [`v-${ID(2)}`, false]], 'the first one is the spotlight');
        assert.equal(tab('speaker').getAttribute('aria-pressed'), 'true');
        assert.equal(tab('wall').hidden, false);
        tab('wall').click();
        assert.deepEqual(setup.video.lastPlan().tiles.map((tile) => tile.identity), [`v-${ID(7)}`]);

        // The picture: the page's own round shows its puzzle - a tile of that round gets it, another round's never
        setup.panel.update({ round: { id: 'r1', puzzle: { name: 'P', brand: null, pieces: 500, imageUrl: '/img/p.jpg' } } }, { screen: 'finished' });
        tab('everyone').click();
        const pictures = setup.element.findAll(byClass('compete-lounge__tile-puzzle'));
        assert.deepEqual(pictures.map((picture) => picture.hidden), [false, false, true]);
        assert.equal(pictures[0].getAttribute('src'), '/img/p.jpg');
        setup.panel.update({ round: { id: 'r1', puzzle: { name: 'P', brand: null, pieces: 500, imageUrl: '/img/p.jpg' }, puzzleReveal: { held: 'image', atMs: null, atGo: true } } }, { screen: 'finished' });
        assert.ok(setup.element.findAll(byClass('compete-lounge__tile-puzzle')).every((picture) => picture.hidden), 'a picture still held back is never shown');

        const noWall = await mounted({ venues: [venue()] });
        assert.equal(noWall.element.find((node) => node.getAttribute?.('data-lounge-tab') === 'wall').hidden, true);
    },

    'the Puzzle wall: somebody who solved ahead (no video id in the answer) is drawn exactly as somebody whose camera is off': async () => {
        const draw = async ({ ref, cameras }) => {
            const setup = await mounted({ venues: [venue({ wall: [cameraRef(1), ref] })], names: { [ID(1)]: 'Ann', [ID(2)]: 'Bob' }, video: fakeVideo({ cameras: [roomCamera(1), ...cameras] }) });
            setup.element.find((node) => node.getAttribute?.('data-lounge-tab') === 'wall').click();

            return {
                tiles: setup.video.lastPlan().tiles.map((tile) => tile.identity),
                tab: setup.element.find((node) => node.getAttribute?.('data-lounge-tab') === 'wall').hidden,
                names: setup.element.findAll(byClass('compete-lounge__tile-name')).map((node) => node.textContent),
                empty: setup.element.find(byClass('compete-lounge__tiles-empty')).hidden,
                missed: setup.people.missed.length,
            };
        };
        const cameraOff = await draw({ ref: cameraRef(2), cameras: [] });
        const { video: _, ...unnamed } = cameraRef(2);
        assert.deepEqual(await draw({ ref: unnamed, cameras: [] }), cameraOff);
        // Their camera goes out all the same (an old page): the room has it under a number nobody is told
        assert.deepEqual(await draw({ ref: unnamed, cameras: [{ identity: '7731', kind: 'participant', id: null, name: '', country: null, avatar: null }] }), cameraOff);
        assert.deepEqual(cameraOff.tiles, [`v-${ID(1)}`]);
    },

    'tiles (F2) pure parts: pages, the session\'s list, flags, typed sources': () => {
        assert.deepEqual(pageOf([1, 2, 3, 4, 5], 7, 4), { items: [5], page: 1, pages: 2 });
        assert.deepEqual(pageOf([], 0, 4), { items: [], page: 0, pages: 1 });
        assert.equal(sessionCameras({ lounge: {} }, () => null), null, 'no list = no filter (outside the lounge)');
        assert.deepEqual(sessionCameras({ lounge: { seen: ['h:*'] }, wall: [cameraRef(1)] }, (id) => (id === ID(1) ? 'v1' : null)), ['h:*', 'v1']);
        assert.deepEqual(sessionCameras({ lounge: { seen: ['h:*'] }, wall: [cameraRef(1)] }, () => null), ['h:*'], 'somebody people does not give: nobody');
        assert.equal(flagOf('cz'), '\u{1F1E8}\u{1F1FF}');
        assert.equal(flagOf('<b>'), '');
        const sources = tileSources(venue({ cameras: [cameraRef(1)] }), 'everyone', [roomCamera(1)], ME);
        assert.deepEqual(sources.map((source) => [source.kind, source.id]), [['participant', ID(1)]]);
        assert.deepEqual(tileSources(null, 'everyone', [roomCamera(1)], ME), []);
    },

    'chatView: deleted lines go, order by number, hidden ones are left out': () => {
        const messages = new Map([
            ['b', { id: 'b', from: ID(2), host: false, text: 'second', seq: 2 }],
            ['a', { id: 'a', from: ID(1), host: false, text: 'first', seq: 1 }],
        ]);
        const person = (id) => ({ name: id === ID(1) ? 'Anna' : 'Ben' });
        assert.deepEqual(chatView(messages, { person, self: ME, hidden: new Set() }).lines.map((line) => line.text), ['first', 'second']);
        assert.deepEqual(chatView(messages, { person, self: ME, hidden: new Set([ID(1)]) }).lines.map((line) => line.text), ['second']);
    },

    'the lounge\'s look (compete.scss): page tokens only, AA in light and dark, typed text wraps, the dialog is no white box': () => {
        const require = createRequire(import.meta.url);
        const css = require('sass').compile(new URL('../assets/styles/compete.scss', import.meta.url).pathname).css;
        const rules = [...css.matchAll(/([^{}]+)\{([^{}]*)\}/g)].map(([, selectors, body]) => ({ selectors: selectors.split(',').map((one) => one.trim()), body }));
        const rulesOf = (selector) => rules.filter((rule) => rule.selectors.includes(selector)).map((rule) => rule.body).join(';');
        const lounge = rules.filter((rule) => rule.selectors.some((one) => one.startsWith('.compete-lounge')));
        assert.ok(lounge.length >= 10, 'the lounge has its styles');

        // Every colour is a page token: no fixed white, no Bootstrap grey - dark mode follows by itself
        for (const rule of lounge) {
            for (const [, property, value] of rule.body.matchAll(/(color|background|background-color|border-top):\s*([^;]+)/g)) {
                assert.ok(/var\(--compete-[a-z-]+\)|transparent/.test(value) || property === 'border-top', `${rule.selectors.join(',')} ${property}: ${value}`);
            }
        }

        assert.match(rulesOf('.compete-lounge'), /overflow-wrap:\s*anywhere/, 'a 500-character word wraps');
        assert.match(rulesOf('.compete-lounge'), /max-width:\s*34rem/, 'bounded like the messages box');
        assert.match(rulesOf('.compete-lounge__line-item'), /overflow-wrap:\s*anywhere/);
        const box = rulesOf('.compete-lounge__box');
        assert.match(box, /position:\s*static/, 'in the flow');
        assert.match(box, /width:\s*100%/, 'never wider than the card');
        assert.match(box, /background:\s*transparent/, 'not the browser\'s white dialog');
        assert.match(box, /color:\s*var\(--compete-text\)/);
        for (const heading of ['.compete-lounge__title', '.compete-lounge__box-title']) {
            assert.match(rulesOf(heading), /color:\s*var\(--compete-text\)/, `${heading}: not Bootstrap's heading grey`);
        }

        // The tokens the lounge uses pass AA on what they stand on, in both schemes
        // (one that names another token - `--compete-ok: var(--compete-go)` - has that one's colour of the same scheme)
        const tokens = (body) => {
            const own = Object.fromEntries([...body.matchAll(/--compete-([a-z-]+):\s*(#[0-9a-f]{6}|#[0-9a-f]{3})\b/gi)].map(([, name, value]) => [name, value.length === 4 ? `#${[...value.slice(1)].map((c) => c + c).join('')}` : value]));
            const named = [...body.matchAll(/--compete-([a-z-]+):\s*var\(--compete-([a-z-]+)\)/gi)].map(([, name, other]) => [name, own[other]]);

            return { ...own, ...Object.fromEntries(named) };
        };
        const light = tokens(rules.find((rule) => rule.selectors.includes('.compete') && rule.body.includes('--compete-surface')).body);
        const dark = tokens(css.slice(css.indexOf('@media (prefers-color-scheme: dark)')).match(/\.compete\s*\{([^{}]*)/)[1]);
        const luminance = (hex) => {
            const [r, g, b] = [1, 3, 5].map((at) => parseInt(hex.slice(at, at + 2), 16) / 255).map((c) => (c <= 0.03928 ? c / 12.92 : ((c + 0.055) / 1.055) ** 2.4));

            return 0.2126 * r + 0.7152 * g + 0.0722 * b;
        };
        const contrast = (a, b) => (Math.max(luminance(a), luminance(b)) + 0.05) / (Math.min(luminance(a), luminance(b)) + 0.05);
        for (const [scheme, colours] of [['light', light], ['dark', dark]]) {
            for (const [text, background] of [['text', 'surface'], ['muted', 'surface'], ['info', 'surface'], ['text', 'warn-bg'], ['info', 'warn-bg']]) {
                assert.ok(colours[text] && colours[background], `${scheme}: --compete-${text} / --compete-${background}`);
                assert.ok(contrast(colours[text], colours[background]) >= 4.5, `${scheme}: ${text} ${colours[text]} on ${background} ${colours[background]}`);
            }
        }

        // The quiet buttons (Report, Hide this person, Delete, Close, Cancel on the block question, Mute the talk) are
        // `.btn-link`: in light mode too a token that passes AA (the site's coral link is 2.8:1 on white), outside any
        // media query, and the lounge's own rule comes after the page's dark one, so it wins in both schemes
        const linkRule = '.compete-lounge .btn-link';
        const linkAt = css.lastIndexOf(`${linkRule} {`);
        assert.ok(linkAt > css.lastIndexOf('.compete .btn-link'), 'the lounge\'s link colour comes after the page\'s dark one');
        const before = css.slice(0, linkAt);
        assert.ok(linkAt > 0 && before.split('{').length === before.split('}').length, 'the lounge\'s link colour is in no media query: light mode has it');
        const link = rulesOf(linkRule);
        for (const property of ['color', '--cz-btn-color', '--cz-btn-hover-color', '--cz-btn-active-color']) {
            const value = link.match(new RegExp(`(?:^|;)\\s*${property}:\\s*var\\(--compete-([a-z-]+)\\)`))?.[1];
            assert.ok(value, `${linkRule} ${property} is a page token`);
            for (const [scheme, colours] of [['light', light], ['dark', dark]]) {
                for (const background of ['surface', 'warn-bg']) {
                    assert.ok(contrast(colours[value], colours[background]) >= 4.5, `${scheme}: ${property} ${value} ${colours[value]} on ${background} ${colours[background]}`);
                }
            }
        }

        // F2: the cameras - tiles in a grid of shrinkable columns (nothing wider than a 390 px phone), names under the
        // picture on the card, the pressed view and "Speaking" on page tokens that pass AA in both schemes
        assert.match(rulesOf('.compete-lounge__tiles'), /grid-template-columns:\s*repeat\(2,\s*minmax\(0,\s*1fr\)\)/, 'two shrinkable columns on a phone');
        assert.match(css, /@media \(min-width: 768px\)\s*\{\s*\.compete-lounge__tiles\s*\{\s*grid-template-columns:\s*repeat\(4,\s*minmax\(0,\s*1fr\)\)/, 'four on a computer');
        assert.match(rulesOf('.compete-lounge__tile'), /min-width:\s*0/);
        assert.match(rulesOf('.compete-lounge__tile-button'), /min-width:\s*0/);
        assert.match(rulesOf('.compete-lounge__tile-name'), /overflow-wrap:\s*anywhere/, 'a long name wraps');
        assert.match(rulesOf('.compete-lounge__tile.is-without-picture .compete-lounge__tile-video'), /visibility:\s*hidden/, 'no picture came: the name alone');
        assert.match(rulesOf('.compete-lounge__tile.is-without-picture .compete-lounge__tile-name'), /place-self:\s*center/);
        assert.match(rulesOf('.compete-lounge__tile.is-spotlight'), /grid-column:\s*1\s*\/\s*-1/);
        assert.match(rulesOf('.compete-lounge__tile-video'), /width:\s*100%/);
        assert.match(rulesOf('.compete-lounge__tabs'), /flex-wrap:\s*wrap/);
        assert.match(rulesOf('.compete-lounge__pager'), /flex-wrap:\s*wrap/);
        assert.match(rulesOf(".compete-lounge__tab[aria-pressed=true]"), /color:\s*var\(--compete-info\)/);
        for (const [scheme, colours] of [['light', light], ['dark', dark]]) {
            for (const [text, background] of [['info', 'info-bg'], ['ok', 'ok-bg'], ['text', 'surface'], ['muted', 'surface']]) {
                assert.ok(contrast(colours[text], colours[background]) >= 4.5, `${scheme}: ${text} ${colours[text]} on ${background} ${colours[background]}`);
            }
        }

        // The buttons the lounge uses lose the site's white in the dark (the page's sweep, #1044)
        const darkCss = css.slice(css.indexOf('@media (prefers-color-scheme: dark)'));
        for (const button of ['.compete .btn-outline-primary', '.compete .btn-outline-danger', '.compete .btn-outline-secondary']) {
            assert.ok([...darkCss.matchAll(/([^{}]+)\{([^{}]*)\}/g)].some(([, selectors, body]) => selectors.split(',').map((one) => one.trim()).includes(button) && /background-color:\s*transparent/.test(body)), button);
        }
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
