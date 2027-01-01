// The hosts' one live sign (docs/features/online-competitions/venue-parts.md §3 "As built: one live sign"): the pure rules
// (assets/online/live_sign.js), the one Stage tab (assets/online/stage_tab.js), the control room's sign (console_video.js)
// and the Stage page as the server rendered it (on stdin) with its real Stimulus controller in jsdom - the video room, the
// camera and the server's answers are this file's. Prints {scenario: "ok" | error} as JSON for
// tests/Controller/OnlineStage/OnlineLiveSignScriptTest.php. Without a page on stdin only the scenarios that need none run.

import assert from 'node:assert/strict';
import { fstatSync, readFileSync } from 'node:fs';
import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const { JSDOM, VirtualConsole } = require('jsdom');
const stimulusUrl = pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href;
// The video room (RealtimeKit behind it): a session whenever the scenario says so
const roomStub = 'data:text/javascript,export const REFUSED = ["unavailable", "sign_in", "forbidden"]; export class RoomLink { constructor(options) { this.options = options; this.asked = 0; this.tokenUrl = options.tokenUrl; globalThis.rooms.push(this); } connect() {} retryNow() { this.asked += 1; } close() { this.closed = true; } }; export class StageReader { hint() {} close() {} start() {} }; export const stageAct = async () => null; export const stageRefusal = () => null;';

registerHooks({
    resolve(specifier, context, nextResolve) {
        if (specifier === '@hotwired/stimulus') return { url: stimulusUrl, format: 'module', shortCircuit: true };
        if (/(^|\/)console_room\.js$/.test(specifier) && !/console_room/.test(context.parentURL ?? '')) return { url: roomStub, format: 'module', shortCircuit: true };

        return nextResolve(specifier, context);
    },
});

const { ASKING_SAYS_MS, HEARD_LEVEL, hearingOf, NOTHING_HEARD_MS, OwnVoice, roomSign, signLine, SNOOZE_MS, SpaceTalk, stageSign, STILL_LIVE_MS, TAP_MS } = await import('../assets/online/live_sign.js');
const { ASK_EVERY_MS, FOCUS_AGAIN_MS, focusUntilHeld, HERE_FOR_MS, StageDoor, StageTab, windowName } = await import('../assets/online/stage_tab.js');
const { ConsoleVideo } = await import('../assets/online/console_video.js');

const html = fstatSync(0).isFIFO() || fstatSync(0).isFile() || fstatSync(0).isSocket() ? readFileSync(0, 'utf8') : '';
const DAY = 'hall:e:2026-10-14';
const settle = () => new Promise((resolve) => setTimeout(resolve, 5));

// ---------------------------------------------------------------- the Stage page

/** A track as the browser gives it */
function track(window, kind) {
    const made = new window.EventTarget();

    return Object.assign(made, { kind, readyState: 'live', muted: false, enabled: true, label: '', getSettings: () => ({}), stop() { this.readyState = 'ended'; }, clone() { return this; } });
}

/**
 * The page loaded: `server` answers its reads and takes its acts. The page's clock is `clock.now` (Date.now), its once a
 * second drawing is `tick()`
 */
async function stagePage({ onAir = false, storage = {}, session = {}, mayNotHear = 0 } = {}) {
    const { window } = new JSDOM(html, { url: 'https://msp.test/en/online-competitions/e/stage', pretendToBeVisual: true, virtualConsole: new VirtualConsole() });
    const clock = { now: 1_800_000_000_000 };
    const realNow = Date.now;
    Date.now = () => clock.now;
    globalThis.rooms = [];

    for (const name of ['document', 'MutationObserver', 'Element', 'HTMLElement', 'HTMLInputElement', 'Node', 'Event', 'CustomEvent', 'KeyboardEvent', 'MouseEvent', 'getComputedStyle']) {
        globalThis[name] = window[name];
    }

    globalThis.window = window;
    Object.defineProperty(globalThis, 'sessionStorage', { configurable: true, value: window.sessionStorage });
    Object.defineProperty(globalThis, 'localStorage', { configurable: true, value: window.localStorage });
    Object.entries(storage).forEach(([key, value]) => window.localStorage.setItem(key, value));
    Object.entries(session).forEach(([key, value]) => window.sessionStorage.setItem(key, value));
    window.matchMedia = () => ({ matches: false, addEventListener() {}, removeEventListener() {} });
    window.HTMLMediaElement.prototype.play = async () => {};
    window.HTMLMediaElement.prototype.pause = () => {};
    window.HTMLElement.prototype.scrollIntoView = () => {};
    globalThis.MediaStream = window.MediaStream = class { constructor(tracks) { this.tracks = tracks; } getVideoTracks() { return this.tracks; } getAudioTracks() { return []; } getTracks() { return this.tracks; } };
    globalThis.EventSource = window.EventSource = class { addEventListener() {} removeEventListener() {} close() {} };
    const asked = [];
    const media = {
        async getUserMedia(constraints) {
            asked.push({ camera: Boolean(constraints.video), microphone: Boolean(constraints.audio) });
            const tracks = [...(constraints.video ? [track(window, 'video')] : []), ...(constraints.audio ? [track(window, 'audio')] : [])];

            return { getTracks: () => tracks, getVideoTracks: () => tracks.filter((one) => one.kind === 'video'), getAudioTracks: () => tracks.filter((one) => one.kind === 'audio') };
        },
        enumerateDevices: async () => [],
        addEventListener() {},
        removeEventListener() {},
    };
    Object.defineProperty(window.navigator, 'mediaDevices', { configurable: true, value: media });
    Object.defineProperty(globalThis, 'navigator', { configurable: true, value: window.navigator });

    const server = { onAir, live: onAir, sending: false, tokenUrl: '/token', version: 1, beats: [], acts: [], mayNotHear };
    const state = () => ({
        day: DAY,
        version: server.version,
        serverNowMs: clock.now,
        live: server.live,
        stage: { scene: 'host', layout: 'call', speaker: null, cameras: [], guests: [], slide: null },
        me: { onAir: server.onAir, video: 'h:me', sharing: false },
        hostsOnAir: server.onAir ? 1 : 0,
        mayNotHear: server.mayNotHear,
        slides: [],
        guests: [],
        voices: [],
        lounge: { open: false },
        counts: '',
        tokenUrl: server.tokenUrl,
        puzzle: null,
        wall: [],
        screenTaken: false,
    });
    globalThis.fetch = window.fetch = async (url, options = {}) => {
        const answer = (body) => ({ ok: true, status: 200, json: async () => body });

        if (options.method !== 'POST') {
            return answer(String(url).includes('/state') ? state() : { people: [] });
        }

        // The key of the public stage meeting: none here
        if (!String(url).endsWith('/act')) {
            return { ok: false, status: 404, json: async () => ({ error: 'off' }) };
        }

        const body = JSON.parse(options.body);

        if (['beat', 'away', 'left'].includes(body.act)) {
            server.beats.push(body);
            // As the server derives it (StageHostView): listed with the join, live only once the page has reported its
            // camera or microphone
            server.sending = (body.camera || body.microphone) === true;
            server.live = server.onAir && server.sending;

            // A report is answered with "ok" alone, never with the stage (OnlineStageActController)
            return answer({ ok: true });
        }

        server.acts.push(body.act);
        server.onAir = body.act === 'join' ? true : body.act === 'leave' ? false : server.onAir;
        // The report and the join count together, whichever came first (OnlineStageView)
        server.live = server.onAir && (server.live || server.sending);
        server.version += 1;

        return answer(state());
    };

    const { Application } = await import(stimulusUrl);
    const { default: Stage } = await import('../assets/controllers/online_stage_controller.js');
    const application = new Application(window.document.documentElement);
    application.handleError = (error) => { throw error; };
    await application.start();
    application.register('online-stage', Stage);
    await settle();
    const element = window.document.querySelector('[data-controller~="online-stage"]');
    const part = (name) => element.querySelector(`[data-online-stage-target="${name}"]`);
    const controller = application.getControllerForElementAndIdentifier(element, 'online-stage');
    const heard = { muted: null };

    const page = {
        window,
        clock,
        server,
        part,
        asked,
        controller,
        heard,
        sign: () => [part('sign').dataset.sign, part('signWord').textContent, part('signLine').textContent],
        solid: () => ['start', 'unmute'].filter((name) => !part(name).hidden),
        async tap(name) {
            part(name).click();
            await settle();
        },
        /** The video room is there: what is published goes out */
        async connect() {
            await globalThis.rooms.at(-1).options.onSession({
                identity: 'h:me',
                room: null,
                onParticipants: () => () => {},
                publish: async (published) => ({
                    isMuted: false,
                    async mute() { this.isMuted = true; if (published.kind === 'audio') heard.muted = true; },
                    async unmute() { this.isMuted = false; if (published.kind === 'audio') heard.muted = false; },
                }),
                unpublish: async () => {},
            });
            await settle();
        },
        tick(ms = 0) {
            clock.now += ms;
            controller.renderSign();
        },
        key(type, target = window.document.body, more = {}) {
            const event = new window.KeyboardEvent(type, { key: ' ', code: 'Space', bubbles: true, cancelable: true, ...more });
            target.dispatchEvent(event);

            return event.defaultPrevented;
        },
        async close() {
            application.stop();
            await settle();
            window.close();
            Date.now = realNow;
        },
    };

    return page;
}

async function withPage(options, scenario) {
    const page = await stagePage(options);

    try {
        await scenario(page);
    } finally {
        await page.close();
    }
}

async function liveHost(page, muted = false) {
    await page.tap('start');
    await page.connect();
    page.tick();

    if (muted) {
        await page.tap('mute');
    }
}

// ---------------------------------------------------------------- one browser with tabs

function browser() {
    const channels = new Set();
    const tabs = [];

    class BroadcastChannel {
        constructor(name) {
            this.name = name;
            this.onmessage = null;
            channels.add(this);
        }

        postMessage(data) {
            [...channels].filter((one) => one !== this && one.name === this.name).forEach((one) => one.onmessage?.({ data }));
        }

        close() {
            channels.delete(this);
        }
    }

    const tab = (href, name = '') => {
        const made = {
            name,
            closed: false,
            location: { href },
            loads: 0,
            focused: 0,
            focus() { this.focused += 1; },
            close() { this.closed = true; },
            BroadcastChannel,
            setInterval: () => 1,
            clearInterval() {},
            /** `reach` false: a browser that does not lead to a tab it was not asked to by its opener */
            reach: true,
            open(url, target) {
                const found = tabs.find((one) => !one.closed && one.name === target && this.reach);

                if (found !== undefined) {
                    if (url !== '') {
                        found.location.href = new URL(url, href).href;
                        found.loads += 1;
                    }

                    return found;
                }

                return tab(url === '' ? 'about:blank' : new URL(url, href).href, target);
            },
        };
        tabs.push(made);

        return made;
    };

    return { tab, tabs };
}

const STAGE_URL = 'https://msp.test/en/online-competitions/e/stage?round=r';
const CONTROL_URL = 'https://msp.test/en/online-rounds/r/control';

const scenarios = {
    'the sign says what this page sends: not live, live, live but muted, no connection'() {
        const live = { started: true, listed: true, hidden: false, away: false, connected: true, microphone: true, muted: false };
        assert.equal(stageSign(live), 'live');
        assert.equal(stageSign({ ...live, muted: true }), 'muted');
        assert.equal(stageSign({ ...live, microphone: false }), 'muted', 'a camera alone: nobody hears them');
        assert.equal(stageSign({ ...live, connected: false }), 'lost');
        assert.equal(stageSign({ ...live, connected: false, wasConnected: false }), 'off', 'still connecting for the first time');
        for (const [fact, value] of [['started', false], ['listed', false], ['hidden', true], ['away', true]]) {
            assert.equal(stageSign({ ...live, [fact]: value }), 'off', fact);
        }

        assert.equal(roomSign('muted'), 'muted');
        assert.equal(roomSign('something new'), null, 'an unknown word claims nothing');
        assert.equal(roomSign(undefined), null);
    },

    'the line beside it: "Nobody hears you" at once when muted, "Say something" before how many may not hear'() {
        assert.equal(signLine({ sign: 'off' }), 'nobody_hears');
        assert.equal(signLine({ sign: 'off', askingForMs: ASKING_SAYS_MS - 1 }), 'nobody_hears', 'a known device opens faster');
        assert.equal(signLine({ sign: 'off', askingForMs: ASKING_SAYS_MS }), 'asking');
        assert.equal(signLine({ sign: 'lost' }), 'nobody_hears');
        assert.equal(signLine({ sign: 'muted', mayNotHear: 6 }), 'nobody_hears');
        assert.equal(signLine({ sign: 'live', voice: 'waiting', mayNotHear: 6 }), 'say_something');
        assert.equal(signLine({ sign: 'live', voice: 'nothing' }), 'nothing_heard');
        assert.equal(signLine({ sign: 'live', mayNotHear: 6 }), 'may_not_hear');
        assert.equal(signLine({ sign: 'live' }), null);
    },

    'the own voice: heard at the first word, "nothing" only from a microphone that is measured, "Still live?" after a silent minute, then not for ten'() {
        let now = 0;
        const voice = new OwnVoice({ now: () => now });
        const listen = (level, ms) => {
            for (const until = now + ms; now < until;) {
                now += 100;
                voice.feed(level);
            }
        };
        assert.equal(voice.state(), 'heard', 'nobody measures yet: nothing is claimed');
        listen(0, 1000);
        assert.equal(voice.state(), 'waiting');
        listen(0, NOTHING_HEARD_MS);
        assert.equal(voice.state(), 'nothing');
        now += 5000;
        assert.equal(voice.state(), 'heard', 'the meter stands (a hidden page): no "nothing"');
        listen(HEARD_LEVEL, 100);
        listen(0, NOTHING_HEARD_MS + 1000);
        assert.equal(voice.state(), 'heard', 'heard once is enough');
        voice.start();
        listen(0, NOTHING_HEARD_MS + 1000);
        assert.equal(voice.state(), 'heard', 'live again: never asked twice');
        voice.start();
        listen(0, 1000);
        assert.equal(voice.asks(), false);
        listen(0, STILL_LIVE_MS);
        assert.equal(voice.asks(), true);
        voice.stay();
        listen(0, SNOOZE_MS - 1000);
        assert.equal(voice.asks(), false);
        listen(0, 2000);
        assert.equal(voice.asks(), true);
        listen(1, 100);
        assert.equal(voice.asks(), false, 'a word');
        listen(0, STILL_LIVE_MS - 1000);
        voice.rest();
        listen(0, 2000);
        assert.equal(voice.asks(), false, 'muted in between: counted anew');
        // Hours without a level in between are not silence
        now += 3 * STILL_LIVE_MS;
        listen(0, 100);
        assert.equal(voice.asks(), false);
    },

    'who may not hear the hosts: by name, only pages here now, whoever turned the sound off apart'() {
        const at = (name, hosts, lastSeenMs) => ({ name, presence: { hosts, lastSeenMs } });
        assert.deepEqual(hearingOf([at('Mei', 'waiting', 99_000), at('Ann', 'silenced', 99_000), at('Bo', 'on', 99_000), at('Gone', 'waiting', 1_000), at('Old', null, 99_000), { name: 'Never', presence: null }], 100_000), { waiting: ['Mei'], silenced: ['Ann'] });
        assert.deepEqual(hearingOf(null, 0), { waiting: [], silenced: [] });
    },

    'one Stage tab: opened once, then only brought to the front - never a new address in it'() {
        const { tab, tabs } = browser();
        const control = tab(CONTROL_URL);
        let shown = 0;
        const door = new StageDoor({ win: control, day: DAY });
        assert.equal(door.open(STAGE_URL), 'opened');
        const stage = tabs[1];
        const side = new StageTab({ win: stage, day: DAY, onShow: () => { shown += 1; } });
        assert.equal(door.isOpen(), true, 'it says so as it opens');
        assert.equal(door.open(STAGE_URL), 'shown');
        assert.deepEqual([tabs.length, stage.loads, stage.focused > 0, shown], [2, 0, true, 1]);

        // The control room was loaded again: it holds no tab, and finds the one that answers by its name
        const again = tab(CONTROL_URL);
        const second = new StageDoor({ win: again, day: DAY });
        assert.equal(second.open(STAGE_URL), 'shown');
        assert.deepEqual([tabs.length, stage.loads, shown], [3, 0, 2]);

        // A browser that does not lead there: said in words, its empty tab closed, the live Stage never loaded again
        const other = tab(CONTROL_URL);
        other.reach = false;
        assert.equal(new StageDoor({ win: other, day: DAY }).open(STAGE_URL), 'elsewhere');
        assert.deepEqual([tabs.at(-1).location.href, tabs.at(-1).closed, stage.loads, stage.closed], ['about:blank', true, 0, false]);

        // The Stage was closed: the next tap opens it
        side.close();
        stage.closed = true;
        assert.equal(door.isOpen(), false);
        assert.equal(door.open(STAGE_URL), 'opened');
        assert.equal(tabs.at(-1).location.href, STAGE_URL);
    },

    'one Stage tab: another page in it is never replaced, a page that was the Stage itself is not led into, a blocked window says so'() {
        const { tab, tabs } = browser();
        const control = tab(CONTROL_URL, windowName(DAY));
        const door = new StageDoor({ win: control, day: DAY });
        assert.equal(control.name, '', 'this very tab was the Stage before');
        door.open(STAGE_URL);
        const held = tabs[1];
        held.location.href = 'https://msp.test/en/events';
        assert.equal(door.open(STAGE_URL), 'opened');
        assert.deepEqual([held.location.href, tabs.length, tabs[2].location.href], ['https://msp.test/en/events', 3, STAGE_URL]);

        const blocked = tab(CONTROL_URL);
        blocked.open = () => null;
        assert.equal(new StageDoor({ win: blocked, day: DAY }).open(STAGE_URL), 'blocked');
        // No channel in the browser: nothing is claimed about other tabs
        const old = tab(CONTROL_URL);
        old.BroadcastChannel = undefined;
        const plain = new StageDoor({ win: old, day: DAY });
        assert.equal(plain.knows, false);
        assert.equal(plain.open(STAGE_URL), 'shown', 'found by its name');
    },

    'one Stage tab: its sign changed = read now; silent for long = gone'() {
        const { tab } = browser();
        let now = 0;
        let changes = 0;
        const door = new StageDoor({ win: tab(CONTROL_URL), day: DAY, now: () => now, onChange: () => { changes += 1; } });
        const side = new StageTab({ win: tab(STAGE_URL), day: DAY, onShow() {} });
        assert.equal(changes, 1, 'a tab came');
        side.changed('live');
        side.changed('live');
        assert.equal(changes, 2, 'once for a change');
        side.changed('muted');
        assert.equal(changes, 3);
        side.channel.close();
        now += ASK_EVERY_MS;
        door.look();
        assert.equal(door.isOpen(), true, 'one missed answer is nothing');
        now += HERE_FOR_MS;
        door.look();
        assert.deepEqual([door.isOpen(), changes], [false, 4]);
    },

    'the focus of a tab that comes to the front: asked again where the browser drops the first one, never taken from another part'() {
        const page = { activeElement: 'body' };
        const timers = [];
        const win = { setTimeout: (run, ms) => timers.push([ms, run]) };
        const button = (drops) => ({ ownerDocument: page, hidden: false, asked: 0, focus() { this.asked++; if (this.asked > drops) page.activeElement = this; } });

        const heard = button(0);
        focusUntilHeld(heard, { win });
        assert.equal(page.activeElement, heard);
        assert.deepEqual(timers.map(([ms]) => ms), FOCUS_AGAIN_MS);
        timers[0][1]();
        assert.deepEqual([page.activeElement === heard, heard.asked], [true, 2], 'it may only look focused');
        // The host leaves the button: not brought back
        page.activeElement = 'body';
        timers.splice(0).slice(1).forEach(([, run]) => run());
        assert.deepEqual([page.activeElement, heard.asked], ['body', 2]);

        const dropped = button(1);
        focusUntilHeld(dropped, { win });
        assert.equal(page.activeElement, 'body');
        timers[0][1]();
        assert.equal(page.activeElement, dropped);
        timers.splice(0);
        page.activeElement = 'body';

        const late = button(1);
        focusUntilHeld(late, { win });
        page.activeElement = 'a field';
        timers.splice(0).forEach(([, run]) => run());
        assert.deepEqual([page.activeElement, late.asked], ['a field', 1], 'the host is somewhere else by now');
    },

    'the control room says the server\'s word and the one way on; before the first answer it claims nothing'() {
        const part = () => ({ dataset: {}, hidden: false, textContent: '?', classes: new Set(), classList: { toggle(name, on) { on ? this.owner.classes.add(name) : this.owner.classes.delete(name); } } });
        const room = new ConsoleVideo({ element: null, grid: null, config: {}, t: (key, params = {}) => [key, ...Object.values(params)].join(':'), tc: (key, count) => `${key}:${count}`, serverNow: () => 100_000, render() {}, participants: () => room.people ?? [] });
        room.panel = Object.fromEntries(['live', 'liveWord', 'liveLine', 'liveOpen', 'liveOpenWord', 'liveHelp', 'hearing', 'hearingCount', 'hearingWaiting', 'hearingSilenced'].map((name) => {
            const made = part();
            made.classList.owner = made;

            return [name, made];
        }));
        room.door = { knows: true, isOpen: () => true };
        const says = (sign, more = {}) => {
            room.stage = sign === undefined ? null : { sign, ...more };
            room.renderLive();

            return [room.panel.live.dataset.sign, room.panel.liveWord.textContent, room.panel.liveLine.textContent, room.panel.liveOpenWord.textContent, room.panel.liveHelp.textContent];
        };
        assert.deepEqual(says(undefined), ['unknown', '', '', 'video_live_open_off', 'video_live_help']);
        assert.deepEqual(says('off'), ['off', 'video_live_off', 'video_live_line_nobody', 'video_live_open_off', 'video_live_help']);
        assert.deepEqual(says('muted'), ['muted', 'video_live_muted', 'video_live_line_nobody', 'video_live_open_muted', 'video_live_help_muted']);
        // A phone or a tablet has no Space to press
        const { window: before } = globalThis;
        globalThis.window = { matchMedia: (query) => ({ matches: query === '(hover: none)' }) };
        assert.equal(says('muted').at(-1), 'video_live_help_muted_tap');
        globalThis.window = before;
        assert.deepEqual(says('live'), ['live', 'video_live_live', '', 'video_live_open_live', '']);
        // A tablet behind this page, or a host without a camera: heard, not seen
        assert.deepEqual(says('live', { cameraOff: true }).slice(0, 3), ['live', 'video_live_live', 'video_live_line_camera_off']);
        assert.equal(says('muted', { cameraOff: true })[2], 'video_live_line_nobody', 'that nobody hears them comes first');
        assert.deepEqual(says('away'), ['away', 'video_live_away', 'video_live_line_away', 'video_live_open_away', '']);
        // Live on the host's phone: no "Unmute" here that would unmute nothing
        room.door.isOpen = () => false;
        assert.deepEqual(says('muted').slice(2, 4), ['video_live_line_elsewhere', 'video_live_open_here']);
        assert.equal(room.panel.hearing.hidden, true, 'everybody hears');

        room.people = [{ name: 'Mei', presence: { hosts: 'waiting', lastSeenMs: 99_000 } }, { name: 'Ann', presence: { hosts: 'silenced', lastSeenMs: 99_000 } }];
        says('live');
        assert.deepEqual([room.panel.hearing.hidden, room.panel.hearingCount.textContent, room.panel.hearingWaiting.textContent, room.panel.hearingSilenced.textContent], [false, 'video_hearing_waiting:1', 'video_hearing_waiting_names:Mei', 'video_hearing_silenced_names:Ann']);
        says('off');
        assert.equal(room.panel.hearing.hidden, true, 'nobody to hear');
    },

    'the control room\'s tap: a blocked window leaves the link to the browser, a click with a key held stays the browser\'s'() {
        const room = new ConsoleVideo({ element: null, grid: null, config: {}, t: String, serverNow: () => 0, render() {} });
        room.panel = { liveElsewhere: { hidden: true } };
        const click = (went, more = {}) => {
            const event = { defaultPrevented: false, button: 0, currentTarget: { href: STAGE_URL }, preventDefault() { this.defaultPrevented = true; }, ...more };
            let opened = null;
            room.door = { open: (url) => { opened = url; return went; } };
            room.openStage(event);

            return [opened, event.defaultPrevented, room.panel.liveElsewhere.hidden];
        };
        assert.deepEqual(click('opened'), [STAGE_URL, true, true]);
        assert.deepEqual(click('elsewhere'), [STAGE_URL, true, false], 'said in words');
        assert.deepEqual(click('shown'), [STAGE_URL, true, true]);
        assert.deepEqual(click('blocked'), [STAGE_URL, false, true]);
        assert.deepEqual(click('opened', { metaKey: true }), [null, false, true]);
    },

    'Space: a repeat counts once and never scrolls, a modifier is a shortcut, losing the window closes the microphone'() {
        const calls = [];
        let can = true;
        const space = new SpaceTalk({ canTalk: () => can, hold: (open) => calls.push(open), keep: () => calls.push('keep'), now: () => 0 });
        const press = (more = {}) => {
            const event = { code: 'Space', key: ' ', target: null, prevented: false, preventDefault() { this.prevented = true; }, ...more };

            return event;
        };
        const down = press();
        space.down(down);
        const repeat = press({ repeat: true });
        space.down(repeat);
        assert.deepEqual([calls, down.prevented, repeat.prevented], [[true], true, true]);
        space.up(press());
        assert.deepEqual(calls, [true, false]);
        space.down(press({ metaKey: true }));
        space.down(press({ repeat: true }));
        space.down(press({ code: 'Enter', key: 'Enter' }));
        assert.equal(calls.length, 2);
        space.down(press());
        space.release();
        space.up(press());
        assert.deepEqual(calls, [true, false, true, false], 'the key-up after it does nothing');
        can = false;
        const free = press();
        space.down(free);
        assert.equal(free.prevented, false, 'not muted: Space scrolls the page as ever');
    },
};

const pageScenarios = {
    async 'the page of a host who was live, loaded again: "Not live" - whatever the server\'s list still says - with "Go live again"'() {
        await withPage({ onAir: true }, async (page) => {
            assert.deepEqual(page.sign(), ['off', 'Not live', 'Nobody hears you']);
            assert.deepEqual(page.solid(), ['start']);
            assert.equal(page.part('start').textContent, 'Go live again');
            assert.equal(page.part('startOther').hidden, true);
            await page.connect();
            page.tick(60_000);
            assert.deepEqual(page.sign(), ['off', 'Not live', 'Nobody hears you'], 'the video room alone changes nothing');
            assert.deepEqual(page.server.beats, [], 'and nothing is told to the server');
        });
    },

    async '"Go live" to "Stop live": one sign, one solid button, the server hears of the mute at once'() {
        await withPage({}, async (page) => {
            assert.deepEqual([page.sign()[1], page.solid(), page.part('start').textContent, page.part('startOther').textContent], ['Not live', ['start'], 'Go live', 'Without camera']);
            await page.tap('start');
            assert.equal(page.sign()[0], 'off', 'the video is not there yet: nobody hears them');
            assert.deepEqual([page.server.acts, page.server.beats], [[], []], 'and the server counts nobody yet');
            await page.connect();
            assert.deepEqual(page.sign().slice(0, 2), ['live', 'Live']);
            assert.deepEqual([page.solid(), page.heard.muted, page.server.acts], [[], false, ['join']]);
            assert.equal(page.server.beats.at(-1).muted, false);

            await page.tap('mute');
            assert.deepEqual([page.sign(), page.solid(), page.heard.muted], [['muted', 'Live, but muted', 'Nobody hears you'], ['unmute'], true]);
            assert.equal(page.server.beats.at(-1).muted, true);

            await page.tap('unmute');
            assert.deepEqual([page.sign(), page.solid(), page.heard.muted], [['live', 'Live', ''], [], false]);

            page.controller.askLeave = async (kind) => kind === 'bar';
            await page.tap('leave');
            assert.deepEqual([page.sign()[0], page.solid(), page.part('start').textContent, page.part('startLine').textContent], ['off', ['start'], 'Go live', 'The competition goes on.']);
            assert.deepEqual([page.server.acts, page.server.beats.at(-1).act], [['join', 'leave'], 'left']);
        });
    },

    async '"Connecting…" from the tap to "Live": in the video but not yet listed is said too, the microphone opens with the report'() {
        await withPage({}, async (page) => {
            const link = () => page.part('connection').textContent;
            const room = globalThis.rooms.at(-1).options;
            room.onStatus('connecting');
            assert.equal(link(), 'Connecting to the video…');
            await page.tap('start');
            assert.deepEqual([page.sign()[0], link(), page.solid()], ['off', 'Connecting to the video…', []], 'no button left for a second tap');

            // The server's answer to the report is on its way: in the video, nobody hears the host yet
            const fetched = globalThis.fetch;
            let answered;
            const waits = new Promise((resolve) => { answered = resolve; });
            globalThis.fetch = page.window.fetch = async (url, options = {}) => {
                if (options.method === 'POST' && String(url).endsWith('/act')) {
                    await waits;
                }

                return fetched(url, options);
            };
            room.onStatus('connected');
            await page.connect();
            page.tick();
            assert.deepEqual([page.sign()[0], link(), page.heard.muted], ['off', 'Connecting to the video…', true]);

            answered();
            await settle();
            assert.deepEqual([page.sign()[0], link(), page.heard.muted], ['live', '', false], 'without a poll or a push');

            // Hidden is no way to "Live": nothing is said to be connecting
            await page.tap('hide');
            assert.deepEqual([page.sign()[0], link()], ['off', '']);
        });
    },

    async 'tapped twice before the page has its first answer: said at once, one camera, one join'() {
        await withPage({}, async (page) => {
            const { controller } = page;
            const link = () => page.part('connection').textContent;
            const fetched = globalThis.fetch;
            let answered;
            const waits = new Promise((resolve) => { answered = resolve; });
            globalThis.fetch = page.window.fetch = async (url, options = {}) => {
                await waits;

                return fetched(url, options);
            };
            controller.state = null;
            controller.linkStatus = null;
            page.part('start').click();
            assert.deepEqual([page.part('start').disabled, page.part('startOther').disabled, link()], [true, true, 'Connecting to the video…'], 'inside the tap');
            page.part('start').click();
            controller.start();
            controller.startOther();
            answered();
            await settle();
            assert.deepEqual([page.asked, page.server.acts], [[{ camera: true, microphone: true }], []]);
            await page.connect();
            assert.deepEqual([page.sign()[0], link(), page.server.acts], ['live', '', ['join']]);

            // Stopped: the button is there for the next time
            controller.askLeave = async () => true;
            await page.tap('leave');
            assert.deepEqual([page.solid(), page.part('start').disabled, link()], [['start'], false, '']);
        });
    },

    async 'the browser says no to the microphone: nothing goes on "Connecting…", the button is back'() {
        await withPage({}, async (page) => {
            globalThis.rooms.at(-1).options.onStatus('connected');
            page.window.navigator.mediaDevices.getUserMedia = async () => { throw Object.assign(new Error('no'), { name: 'NotAllowedError' }); };
            await page.tap('start');
            assert.deepEqual([page.solid(), page.part('start').disabled, page.part('connection').textContent], [['start'], false, '']);
        });
    },

    async 'a refused "Go live" does not go on "Connecting…"'() {
        await withPage({}, async (page) => {
            const room = globalThis.rooms.at(-1).options;
            room.onStatus('connected');
            await page.connect();
            page.controller.act = async () => false;
            await page.tap('start');
            page.tick();
            assert.equal(page.part('connection').textContent, '');
        });
    },

    async 'no video for this host: "Go live" says that it did not work, nothing stays open, and every tap asks again'() {
        await withPage({}, async (page) => {
            const link = globalThis.rooms.at(-1);
            const says = () => [page.part('connection').textContent, page.part('error').hidden ? '' : page.part('error').textContent];
            // The page was refused as it opened: only the words beside the sign
            link.options.onStatus('unavailable');
            await settle();
            assert.deepEqual([says(), page.solid()], [['Live video is switched off now', ''], ['start']]);

            for (let tap = 1; tap <= 2; tap++) {
                page.part('start').click();
                assert.equal(link.asked, tap, 'inside the tap');
                link.options.onStatus('connecting');
                await settle();
                assert.deepEqual([page.solid(), page.part('connection').textContent], [[], 'Connecting to the video…']);
                const camera = page.controller.publisher.track('camera');
                link.options.onStatus('unavailable');
                await settle();
                assert.deepEqual(says(), ['Live video is switched off now', 'That did not work. Try again.']);
                assert.deepEqual([page.solid(), page.part('bar').hidden, camera.readyState], [['start'], true, 'ended'], 'the button is back, the camera is off');
            }

            // Refused faster than the browser gives the camera
            page.part('start').click();
            link.options.onStatus('connecting');
            link.options.onStatus('unavailable');
            await settle();
            assert.deepEqual([page.solid(), says()[1]], [['start'], 'That did not work. Try again.']);
            assert.deepEqual([page.server.acts, page.server.beats], [[], []], 'the server never counted them');

            // Switched on again: the next tap is live
            page.part('start').click();
            // Inside the tap, as the real link says it (RoomLink.connect()): the refusal before is over
            link.options.onStatus('connecting');
            await settle();
            link.options.onStatus('connected');
            await page.connect();
            assert.deepEqual([page.sign()[0], page.server.acts, says()], ['live', ['join'], ['', '']]);
        });
    },

    async 'live, then the server gives no new key: nobody hears the host, so the page stops and offers "Go live again"'() {
        await withPage({}, async (page) => {
            await liveHost(page);
            const link = globalThis.rooms.at(-1);
            link.options.onLost();
            link.options.onStatus('forbidden');
            await settle();
            assert.deepEqual([page.solid(), page.part('start').textContent, page.part('error').textContent], [['start'], 'Go live again', 'You no longer manage this event']);
            assert.equal(page.server.beats.at(-1).act, 'left');
        });
    },

    async 'the video server cannot be reached: the wish waits, a tap on the bar asks at once, and the host is on the stage once it is there'() {
        await withPage({}, async (page) => {
            const link = globalThis.rooms.at(-1);
            await page.tap('start');
            link.options.onStatus('failed');
            await settle();
            assert.deepEqual([page.solid(), page.part('bar').hidden, page.server.acts], [[], false, []]);
            const asked = link.asked;
            await page.tap('hide');
            assert.deepEqual([link.asked, page.server.acts], [asked + 1, []], 'the bar\'s own "Go live": no join before the connection either');
            link.options.onStatus('connected');
            await page.connect();
            assert.deepEqual([page.sign()[0], page.server.acts], ['live', ['join']]);
        });
    },

    async 'a new key is asked for with the address the page heard last: the day may be at its next round'() {
        await withPage({}, async (page) => {
            const link = globalThis.rooms.at(-1);
            page.server.tokenUrl = '/token/second-round';
            await page.controller.read();
            assert.deepEqual([link.tokenUrl, globalThis.rooms.length], ['/token/second-round', 1], 'the same hall, not joined anew');
        });
    },

    async 'the tap on "Go live" also lets the browser play the other hosts - at once, before anything is waited for'() {
        await withPage({}, async (page) => {
            let started = 0;
            page.controller.sound.startAudio = async () => { started += 1; };
            page.part('start').click();
            assert.equal(started, 1, 'inside the tap');
            await settle();
            await page.connect();
            await page.tap('mute');
            await page.tap('unmute');
            assert.equal(started, 3);
        });
    },

    async 'without the camera: the same tap, remembered in this browser, the other one a tap away'() {
        await withPage({}, async (page) => {
            await page.tap('startOther');
            await page.connect();
            assert.deepEqual([page.asked, page.sign()[0]], [[{ camera: false, microphone: true }], 'live']);
            assert.equal(page.window.localStorage.getItem('msp:stage:camera'), 'off');
        });
        await withPage({ storage: { 'msp:stage:camera': 'off' } }, async (page) => {
            assert.deepEqual([page.part('startOther').textContent, page.part('startLine').textContent], ['With camera', 'Your camera stays off. Everybody sees your initials.']);
            await page.tap('start');
            assert.deepEqual(page.asked, [{ camera: false, microphone: true }]);
        });
    },

    async 'a tablet, the control room in front: the microphone goes on and the sign stays "Live", only the camera counts as off'() {
        await withPage({}, async (page) => {
            await liveHost(page);
            const doc = page.window.document;
            const camera = page.controller.publisher.track('camera');
            let shown = 'visible';
            Object.defineProperty(doc, 'visibilityState', { configurable: true, get: () => shown });
            const turn = async (state) => {
                shown = state;
                doc.dispatchEvent(new page.window.Event('visibilitychange'));
                await settle();
            };
            const said = () => { const { act, camera: seen, microphone, muted } = page.server.beats.at(-1); return [act, seen, microphone, muted]; };
            assert.deepEqual(said(), ['beat', true, true, false]);

            await turn('hidden');
            camera.muted = true;
            camera.dispatchEvent(new page.window.Event('mute'));
            await settle();
            assert.deepEqual(said(), ['beat', false, true, false], 'told at once, not with the next beat');
            assert.deepEqual([page.sign()[0], page.heard.muted, page.controller.publisher.paused], ['live', false, false]);

            // In front again, the camera given back by the platform
            camera.muted = false;
            await turn('visible');
            page.controller.awayWatch.clearTimer(page.controller.awayWatch.timer);
            await page.controller.awayWatch.cameraBack();
            await settle();
            assert.deepEqual([said(), page.sign()[0], page.solid()], [['beat', true, true, false], 'live', []]);
        });
    },

    async 'a tablet in front again, its camera ended but still there: the device menu calls it no unplug and asks for nothing; after the minute nobody does'() {
        await withPage({}, async (page) => {
            const { navigator, document: doc } = page.window;
            navigator.mediaDevices.enumerateDevices = async () => [{ kind: 'videoinput', deviceId: 'front', label: 'Front camera' }, { kind: 'audioinput', deviceId: 'mic', label: 'Microphone' }];
            await liveHost(page);
            const camera = page.controller.publisher.track('camera');
            Object.assign(camera, { label: 'Front camera', getSettings: () => ({ deviceId: 'front' }) });
            const { devices, awayWatch } = page.controller;
            const used = [];
            const use = devices.use.bind(devices);
            devices.use = (...pick) => { used.push(pick); return use(...pick); };
            let looked = 0;
            const recover = devices.recover.bind(devices);
            devices.recover = (...what) => { looked += 1; return recover(...what); };
            page.window.setTimeout = (task) => { queueMicrotask(task); return 0; };
            let shown = 'hidden';
            Object.defineProperty(doc, 'visibilityState', { configurable: true, get: () => shown });
            camera.stop();
            camera.dispatchEvent(new page.window.Event('ended'));
            await settle();
            assert.deepEqual([awayWatch.cameraGone, page.sign()[0]], [true, 'live']);

            shown = 'visible';
            doc.dispatchEvent(new page.window.Event('visibilitychange'));
            await settle();
            awayWatch.clearTimer(awayWatch.timer);
            page.clock.now += 10 * 60_000;
            await awayWatch.cameraBack();
            await settle();
            assert.ok(looked >= 2, 'on the return and when the camera was let go');
            assert.deepEqual([used, page.asked.length], [[], 1], 'only "Go live" ever asked');
            assert.deepEqual([page.sign()[0], page.heard.muted, page.controller.publisher.cameraIsOn()], ['live', false, false]);

            // The bar's Camera button brings it
            await page.tap('camera');
            assert.deepEqual([page.asked.length, page.controller.publisher.sending('camera')], [2, true]);
        });
    },

    async 'the connection goes: "No connection", the picture is the host\'s alone; back = live'() {
        await withPage({}, async (page) => {
            await liveHost(page);
            const link = globalThis.rooms.at(-1);
            link.options.onLost();
            assert.deepEqual(page.sign(), ['lost', 'No connection', 'Nobody hears you']);
            assert.equal(page.part('selfBox').classList.contains('is-gone'), true);
            assert.equal(page.part('previewBox').classList.contains('is-gone'), true, 'nor what "everybody sees"');
            assert.deepEqual(page.solid(), []);
            await page.connect();
            assert.equal(page.sign()[0], 'live');
            assert.equal(page.part('selfBox').classList.contains('is-gone'), false);
            assert.equal(page.part('previewBox').classList.contains('is-gone'), false);
        });
    },

    async 'how many may not hear: a number with what it means, never a name, gone once muted'() {
        await withPage({ mayNotHear: 6 }, async (page) => {
            assert.equal(page.part('hearing').hidden, true, 'not live: nobody to hear');
            await liveHost(page);
            assert.deepEqual([page.part('hearing').hidden, page.part('hearingCount').textContent], [false, '6 may not hear you']);
            await page.tap('mute');
            assert.equal(page.part('hearing').hidden, true);
        });
    },

    async 'hold Space to talk: open at once, closed when it goes up; the button stays in its place meanwhile'() {
        await withPage({}, async (page) => {
            await liveHost(page, true);
            const button = () => ['btn-primary', 'btn-outline-secondary'].filter((name) => page.part('unmute').classList.contains(name)).join();
            const hint = () => [page.part('holdSpace').hidden, page.part('holdSpace').textContent];
            assert.deepEqual([hint(), button()], [[false, 'or hold Space to talk'], 'btn-primary']);
            page.part('signWord').parentElement.getBoundingClientRect = () => ({ width: 240 });
            assert.equal(page.key('keydown'), true, 'the page does not scroll');
            assert.equal(page.key('keydown', page.window.document.body, { repeat: true }), true);
            await settle();
            assert.deepEqual([page.sign(), page.heard.muted, page.solid()], [['live', 'Live', ''], false, ['unmute']]);
            assert.deepEqual([hint(), button()], [[false, 'Everybody hears you while you hold Space'], 'btn-outline-secondary'], 'the hint is followed, the button does not ask for a tap');
            assert.equal(page.part('signWord').parentElement.style.minWidth, '240px', 'the button keeps its place');
            page.clock.now += 5000;
            page.key('keyup');
            await settle();
            assert.deepEqual([page.sign()[0], page.heard.muted, hint()[1], button(), page.part('signWord').parentElement.style.minWidth], ['muted', true, 'or hold Space to talk', 'btn-primary', '']);

            // The window loses the focus while the key is down: no key-up will come
            page.key('keydown');
            page.window.dispatchEvent(new page.window.Event('blur'));
            await settle();
            assert.deepEqual([page.sign()[0], page.heard.muted], ['muted', true]);
        });
    },

    async 'Space stays what it is while typing and on a control reached by the keyboard; a button clicked with the mouse does not take it'() {
        await withPage({}, async (page) => {
            await liveHost(page, true);
            const text = page.window.document.querySelector('#online-messages-text');
            assert.notEqual(text, null);
            assert.equal(page.key('keydown', text), false);
            const button = page.part('unmute');
            const matches = button.matches.bind(button);
            button.matches = (selector) => (selector === ':focus-visible' ? true : matches(selector));
            button.focus();
            assert.equal(page.key('keydown', button), false, 'reached by Tab: an ordinary click');
            assert.equal(page.sign()[0], 'muted');
            button.matches = (selector) => (selector === ':focus-visible' ? false : matches(selector));
            assert.equal(page.key('keydown', button), true);
            page.clock.now += 50;
            page.key('keyup', button);
            assert.equal(page.sign()[0], 'muted', 'held for a moment only: muted again');
        });
    },

    async 'brought to the front by the control room: "Unmute" has the focus, a tap of Space opens for good, a hold only while it lasts'() {
        await withPage({}, async (page) => {
            await liveHost(page, true);
            page.controller.broughtUp();
            const button = page.part('unmute');
            assert.equal(page.window.document.activeElement, button);
            page.key('keydown', button);
            page.clock.now += TAP_MS + 1;
            page.key('keyup', button);
            await settle();
            assert.deepEqual([page.sign()[0], page.heard.muted], ['muted', true], 'held and let go');
            page.key('keydown', button);
            page.clock.now += TAP_MS - 1;
            assert.equal(page.key('keyup', button), true, 'no second click from the button itself');
            await settle();
            assert.deepEqual([page.sign()[0], page.heard.muted, page.solid()], ['live', false, []]);
        });
        await withPage({}, async (page) => {
            page.controller.broughtUp();
            assert.equal(page.window.document.activeElement, page.part('start'), 'not live: "Go live" has it');
        });
    },

    async '"Say something" until the first sound, "Still live?" after a silent minute, "Stay live" sends it away'() {
        await withPage({}, async (page) => {
            await liveHost(page);
            const listen = (level, ms) => {
                for (const until = page.clock.now + ms; page.clock.now < until;) {
                    page.clock.now += 100;
                    page.controller.heardLevel(level);
                }

                page.tick();
            };
            listen(0, 500);
            assert.equal(page.sign()[2], 'Say something');
            assert.equal(page.part('chooseMic').hidden, true);
            listen(0, NOTHING_HEARD_MS);
            assert.equal(page.sign()[2], 'We can\'t hear you yet. Is the right microphone chosen?');
            assert.equal(page.part('chooseMic').hidden, false, 'with the way to choose it');
            assert.deepEqual(page.solid(), [], 'a hint, no button that asks');
            let opened = 0;
            page.part('micDevices').addEventListener('click', () => { opened += 1; });
            page.part('chooseMic').click();
            assert.equal(opened, 1, 'the bar\'s own menu');
            listen(1, 200);
            assert.equal(page.sign()[2], '');
            assert.equal(page.part('chooseMic').hidden, true);
            assert.notEqual(sessionStorage.getItem('msp:stage:heard'), null, 'heard once: never again in this tab, also after a reload');
            assert.equal(page.part('still').hidden, true);
            listen(0, STILL_LIVE_MS);
            assert.equal(page.part('still').hidden, false);
            [...page.part('still').querySelectorAll('button')].at(-1).click();
            assert.equal(page.part('still').hidden, true);
            listen(0, STILL_LIVE_MS);
            assert.equal(page.part('still').hidden, true, 'not again so soon');
            assert.equal(page.sign()[0], 'live', 'nobody was muted by it');
        });
    },
};

const results = {};

for (const [name, scenario] of Object.entries(html === '' ? scenarios : { ...scenarios, ...pageScenarios })) {
    try {
        await scenario();
        results[name] = 'ok';
    } catch (error) {
        results[name] = String(error?.stack ?? error);
    }
}

process.stdout.write(JSON.stringify(results), () => process.exit(0));
