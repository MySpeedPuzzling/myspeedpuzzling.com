// The short things of Get ready and the lobby (assets/online/ready_todos.js, sound_check.js, timelapse_consent.js) and
// "Can't hear?" (hear_help.js) in jsdom, on the markup tests/OnlineReadyTodosScriptTest.php renders and sends on stdin.
// Prints {scenario: "ok" | error} as JSON.

import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createRequire } from 'node:module';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const html = JSON.parse(readFileSync(0, 'utf8'));

const { window } = new JSDOM('<!doctype html><html><body></body></html>', { url: 'https://example.test/en/compete/x' });
const { document } = window;
// jsdom has no <dialog> behaviour: show() / close() as the browsers do it
window.HTMLDialogElement.prototype.show = function show() { this.setAttribute('open', ''); };
window.HTMLDialogElement.prototype.close = function close() {
    if (this.hasAttribute('open')) {
        this.removeAttribute('open');
        this.dispatchEvent(new window.Event('close'));
    }
};
Object.defineProperty(window.HTMLDialogElement.prototype, 'open', { get() { return this.hasAttribute('open'); }, configurable: true });

const { openQuestion, ReadyTodos, todoPlan } = await import('../assets/online/ready_todos.js');
const { hearingHelp, TEST_NOTES, TEST_SOUND_MS, TestSound } = await import('../assets/online/sound_check.js');
const { NO_KEY, TimelapseConsent } = await import('../assets/online/timelapse_consent.js');
const { CallsConsent, CallsLine } = await import('../assets/online/calls_consent.js');
const { HearHelp, LINGER_MS } = await import('../assets/online/hear_help.js');
const { keepHostsAwake } = await import('../assets/online/hosts_awake.js');

// ---------- fakes

const settle = () => new Promise((resolve) => setImmediate(resolve));

function fakeTimers() {
    const timers = new Map();
    let next = 1;

    return {
        setTimer: (task, ms) => { timers.set(next, { task, ms }); return next++; },
        clearTimer: (id) => timers.delete(id),
        run() { for (const [id, { task }] of [...timers]) { timers.delete(id); task(); } },
        waits: () => [...timers.values()].map(({ ms }) => ms),
    };
}

function fakeContext() {
    const tones = [];
    const param = () => ({ setValueAtTime() {}, exponentialRampToValueAtTime() {} });

    return {
        tones,
        state: 'running',
        currentTime: 10,
        destination: {},
        createOscillator: () => {
            const tone = { at: null, stopped: 0, hz: null, frequency: { setValueAtTime: (hz) => { tone.hz = hz; } }, connect() {}, disconnect() {}, start: (at) => { tone.at = at; }, stop: () => { tone.stopped += 1; } };
            tones.push(tone);

            return tone;
        },
        createGain: () => ({ gain: param(), connect() {}, disconnect() {} }),
    };
}

function memoryStorage(values = {}) {
    const kept = new Map(Object.entries(values));

    return { getItem: (key) => kept.get(key) ?? null, setItem: (key, value) => kept.set(key, value), removeItem: (key) => kept.delete(key) };
}

const NOBODY = { camera: false, sound: false, emptyMat: false, timelapse: false };
const CAMERA_STATE = (on = false, offered = true) => ({ participant: { timelapse: on, timelapseOffered: offered }, round: { settings: { camera: 'required' } } });

/** The page with its rows: `see(screen, plan)` renders, `row(name)` is the row of the shown screen */
function page({ api = { timelapse: async ({ consent }) => ({ kind: 'ok', data: { timelapse: consent } }) }, state = CAMERA_STATE(), storage = memoryStorage(), help = { silent: 'iphone', volume: 'phone' }, photo = () => true } = {}) {
    document.body.innerHTML = `<div class="compete"><ol>${html.rows}</ol></div>`;
    const root = document.querySelector('.compete');
    const all = [...root.querySelectorAll('[data-compete-todo]')];
    const played = { count: 0, stopped: 0 };
    const it = { root, played, heard: null, mat: false, photos: 0, live: true, screen: 'checklist', plan: { ...NOBODY }, state };
    const sound = { play: () => { played.count += 1; }, stop: () => { played.stopped += 1; } };
    const consent = new TimelapseConsent({ api, storage, participantId: 'p1', refresh: () => {} });
    const todos = new ReadyTodos({
        root,
        sound,
        timelapse: consent,
        saveHeard: (heard) => { it.heard = heard; },
        takePhoto: () => {
            it.photos += 1;
            const taken = photo();
            it.mat ||= taken;

            return taken;
        },
        changed: () => it.see(),
        help,
    });
    it.see = (screen = it.screen, plan = it.plan) => {
        it.screen = screen;
        it.plan = plan;
        consent.update(it.state);
        todos.update({ screen, plan, heard: it.heard, emptyMat: it.mat, mayPhoto: it.live });
    };
    // The first copy is enough: every copy of a row is painted the same
    it.row = (name) => all.find((row) => row.dataset.competeTodo === name);
    it.tap = (name, act) => it.row(name).querySelector(`[data-todo-act="${act}"]`).click();
    it.open = () => all.slice(0, 5).filter((row) => !row.hidden && row.querySelector('[data-todo-part="body"]')?.hidden === false).map((row) => row.dataset.competeTodo);
    it.shown = () => all.slice(0, 5).filter((row) => !row.hidden).map((row) => row.dataset.competeTodo);
    it.step = () => [...it.row('sound').querySelectorAll('[data-sound-step]')].filter((step) => !step.hidden).map((step) => step.dataset.soundStep);
    // What a person reads in the row
    it.reads = (name) => {
        const copy = it.row(name).cloneNode(true);
        copy.querySelectorAll('[hidden]').forEach((node) => node.remove());

        return copy.textContent.replace(/\s+/g, ' ').trim();
    };

    return Object.assign(it, { todos, consent, storage });
}

const ALL = { camera: true, sound: true, emptyMat: true, timelapse: true };

// ---------- who sees the camera while puzzling (calls_consent.js)

const SINCE = 1_791_979_200_000;
const CALLS_STATE = ({ calls = 'second_screen', team = null, since = SINCE, entry = { id: 'e1' }, settings = {} } = {}) => ({
    participant: { timelapse: false, timelapseOffered: false },
    entry,
    team,
    round: { id: 'r1', settings: { camera: 'required', video: true, seeEachOther: true, ...(calls === null ? {} : { callsWhilePuzzling: calls, callsSinceMs: since }), ...settings } },
});

/** The page with the question and the line under the screen: `server` is what the people answer says */
function callsPage({ state = CALLS_STATE(), storage = memoryStorage(), fails = () => false } = {}) {
    const clock = { now: 1_000_000 };
    const sent = [];
    const timers = [];
    const it = { clock, sent, timers, state, fails, changes: 0, screen: 'checklist' };
    it.server = { callsAnswered: null, callsShown: null, currentAsOfMs: null, listeners: 0, onChange: () => { it.server.listeners += 1; return () => { it.server.listeners -= 1; }; }, changed: () => { it.changes += 1; } };
    document.body.innerHTML = `<div class="compete"><ol>${html.rows}</ol>${html.line}</div>`;
    const root = document.querySelector('.compete');
    it.calls = new CallsConsent({
        api: { events: async (body) => { sent.push(body); return it.fails() ? { kind: 'offline' } : { kind: 'ok', data: { acks: body.events.map(({ id }) => id), refused: [] } }; } },
        storage,
        participantId: 'p1',
        deviceId: 'd1',
        people: () => it.server,
        stamp: () => ({ clientMs: clock.now, perfMs: 1, offsetMs: 0, rttMs: 1 }),
        changed: () => it.see(),
        now: () => clock.now,
        timers: { set: (task, ms) => timers.push({ task, ms }), clear: () => {} },
    });
    it.todos = new ReadyTodos({ root, sound: { play() {}, stop() {} }, timelapse: new TimelapseConsent({ api: {}, participantId: 'p1' }), calls: it.calls, saveHeard: () => {}, takePhoto: () => false, changed: () => it.see() });
    it.line = new CallsLine({ root, calls: it.calls, changed: () => it.see() });
    it.see = (screen = it.screen) => {
        it.screen = screen;
        it.calls.update(it.state);
        it.todos.update({ screen, plan: { ...NOBODY, calls: screen === 'checklist' && it.calls.offered() }, heard: null, emptyMat: false, mayPhoto: false });
        it.line.update({ screen, team: (it.state.team ?? null) !== null, asked: it.todos.shows('calls') });
    };
    /** The server's answer about the people, read now */
    it.read = (answered, shown) => {
        Object.assign(it.server, { callsAnswered: answered, callsShown: shown, currentAsOfMs: clock.now });
        it.see();
    };
    it.reads = (selector) => {
        const node = root.querySelector(selector);

        if (node.hidden) {
            return null;
        }

        const copy = node.cloneNode(true);
        copy.querySelectorAll('[hidden]').forEach((one) => one.remove());

        return copy.textContent.replace(/\s+/g, ' ').trim();
    };
    it.row = () => it.reads('[data-compete-todo="calls"]');
    it.says = () => it.reads('[data-compete-calls]');
    it.tap = async (words) => {
        const button = [...root.querySelectorAll('button')].find((one) => one.closest('[hidden]') === null && it.textOf(one) === words);
        assert.ok(button, `no button "${words}"`);
        button.click();
        await settle();
    };
    it.textOf = (node) => [...node.childNodes].filter((one) => one.hidden !== true).map((one) => one.textContent).join('').trim();

    return it;
}

const QUESTION = 'May other puzzlers see your camera while you puzzle?';
const EXPLAINED = 'Hosts and other puzzlers see your camera, also while you puzzle. They see whoever is next to you too. Hosts can show it big to everybody.';
const HOSTS_ONLY = 'Only the hosts see your camera while you puzzle';
const SHOWN = 'Hosts and other puzzlers see your camera';
const HIDE = 'Show it only to the hosts';
const answersOf = (sent) => sent.map(({ deviceId, events: [event] }) => [deviceId, event.type, event.roundId, event.data]);

// ---------- scenarios

const scenarios = {
    'which rows a screen has': async () => {
        const base = { screen: 'checklist', camera: true, asksReady: true, hearsHosts: true, detection: false, timelapse: true };
        const rows = (change) => Object.entries(todoPlan({ ...base, ...change })).filter(([, on]) => on).map(([name]) => name).join(' ');

        assert.equal(rows({}), 'camera sound emptyMat timelapse');
        assert.equal(rows({ detection: true }), 'camera sound emptyMat', 'its hands test is the fourth thing');
        assert.equal(rows({ screen: 'waiting' }), 'sound', 'whoever went on without an answer');
        assert.equal(rows({ screen: 'waiting', detection: true }), 'sound timelapse');
        assert.equal(rows({ screen: 'waiting', asksReady: false }), 'camera sound emptyMat timelapse');
        assert.equal(rows({ camera: false }), '', 'a simple timer has nothing on Get ready');
        assert.equal(rows({ camera: false, screen: 'waiting' }), 'sound');
        assert.equal(rows({ hearsHosts: false }), 'camera emptyMat timelapse', 'nobody to hear, nothing to ask');
        assert.equal(rows({ timelapse: false }), 'camera sound emptyMat');
        assert.equal(rows({ calls: true }), 'camera calls sound emptyMat timelapse', 'who sees the camera, right after the camera');
        assert.equal(rows({ calls: true, screen: 'waiting' }), 'sound', 'asked once: then only the line says it');
        assert.equal(rows({ calls: true, screen: 'waiting', asksReady: false }), 'camera calls sound emptyMat timelapse', 'a round without the step asks there');

        for (const screen of ['countdown', 'running', 'finished', 'practice', 'welcome']) {
            assert.equal(rows({ screen, asksReady: false }), '', screen);
        }
    },

    'who says no sees the others too: said under both answers, only once it is known that somebody is seen in this round': async () => {
        const EITHER_WAY = 'Either way you see everybody who said yes, on a second device.';
        const it = callsPage();
        it.see();
        assert.ok(it.row().includes(QUESTION) && !it.row().includes(EITHER_WAY), 'not read yet');
        it.read(false, false);
        assert.ok(it.row().indexOf(EITHER_WAY) > it.row().indexOf('Only the hosts'));
        // Without the box picture nobody is seen
        it.server.camerasAfterRound = true;
        it.see();
        assert.ok(!it.row().includes(EITHER_WAY));
        // ... the same where the line opens the question
        it.server.camerasAfterRound = false;
        it.read(true, false);
        it.see('running');
        await it.tap('Show it to other puzzlers');
        assert.ok(it.says().includes(EITHER_WAY));
    },

    'the open one: the first without an answer, the tapped one, none once folded': async () => {
        const answered = { sound: true, emptyMat: false, timelapse: false };
        assert.equal(openQuestion({ plan: ALL, answered, chosen: null }), 'emptyMat');
        assert.equal(openQuestion({ plan: ALL, answered, chosen: 'sound' }), 'sound');
        assert.equal(openQuestion({ plan: ALL, answered, chosen: '' }), null);
        assert.equal(openQuestion({ plan: { ...ALL, sound: false }, answered, chosen: 'sound' }), 'emptyMat', 'a row that went');
        assert.equal(openQuestion({ plan: ALL, answered: { sound: true, emptyMat: true, timelapse: true }, chosen: null }), null);
    },

    'Get ready, one after the other: every answer folds its line and opens the next': async () => {
        const it = page();
        it.see('checklist', ALL);
        assert.deepEqual(it.shown(), ['camera', 'sound', 'emptyMat', 'timelapse']);
        assert.deepEqual(it.open(), ['sound']);
        assert.equal(it.reads('sound'), 'Can you hear us? This is how you will hear the hosts. Play a test sound');
        assert.equal(it.reads('emptyMat'), 'Photo of your empty mat optional');
        assert.equal(it.reads('timelapse'), 'A time-lapse of your puzzle?');

        it.tap('sound', 'play');
        assert.equal(it.played.count, 1);
        assert.deepEqual(it.step(), ['playing']);
        it.todos.played();
        assert.deepEqual(it.step(), ['question']);
        assert.equal(document.activeElement.dataset.todoAct, 'heard', 'a keyboard goes on with the answer');
        it.tap('sound', 'heard');
        assert.equal(it.heard, true);
        assert.equal(it.reads('sound'), 'You can hear us Play again');
        assert.equal(it.row('sound').dataset.level, 'ok');

        assert.deepEqual(it.open(), ['emptyMat']);
        assert.equal(it.reads('emptyMat'), 'Photo of your empty mat optional It helps the organiser check that your puzzle is complete. Take the photo');
        it.tap('emptyMat', 'photo');
        assert.equal(it.photos, 1);
        assert.equal(it.reads('emptyMat'), 'Photo of your empty mat New photo');

        assert.deepEqual(it.open(), ['timelapse']);
        assert.match(it.reads('timelapse'), /We delete the pictures after 7 days, the video after 30\. Yes, make one No thanks$/);
        it.tap('timelapse', 'timelapse-yes');
        await settle();
        it.see();
        assert.equal(it.reads('timelapse'), 'Time-lapse: yes Change');
        assert.deepEqual(it.open(), []);
    },

    '"I hear nothing": what to try for this device, and the sound again': async () => {
        const it = page();
        it.see('checklist', ALL);
        it.tap('sound', 'play');
        it.todos.played();
        it.tap('sound', 'nothing');
        assert.equal(it.heard, false, 'kept as an answer of its own, not as none');
        assert.deepEqual(it.step(), ['help']);
        assert.match(it.reads('sound'), /Try this: Turn silent mode off: the switch or the Action button above the volume buttons, or the bell in Control Center\. Turn the volume up with the buttons on the side\. Bluetooth headphones connected\? Then the sound is there\. Try again$/);
        it.tap('sound', 'play');
        it.todos.played();
        assert.deepEqual(it.step(), ['question']);
        assert.equal(it.row('sound').dataset.level, 'info');
    },

    'an answer is changed: the sound plays at once, the photo and the time-lapse open again': async () => {
        const it = page({ state: CAMERA_STATE(true) });
        it.heard = true;
        it.mat = true;
        it.see('checklist', ALL);
        assert.deepEqual(it.open(), []);
        it.tap('sound', 'again');
        assert.equal(it.played.count, 1);
        assert.deepEqual([it.open(), it.step()], [['sound'], ['playing']]);
        it.tap('emptyMat', 'again');
        assert.deepEqual(it.open(), ['emptyMat'], 'one at a time');
        it.tap('emptyMat', 'open');
        assert.deepEqual(it.open(), [], 'folded again');
        assert.equal(it.reads('emptyMat'), 'Photo of your empty mat New photo', 'the photo before stands');
        it.tap('timelapse', 'again');
        it.tap('timelapse', 'timelapse-no');
        await settle();
        it.see();
        assert.equal(it.reads('timelapse'), 'Time-lapse: no Change');
    },

    'the photo: no button without a live camera, and no tick when the camera gave no picture': async () => {
        const it = page({ photo: () => false });
        it.heard = true;
        it.live = false;
        it.see('checklist', ALL);
        assert.equal(it.row('emptyMat').querySelector('[data-todo-act="photo"]').hidden, true);
        it.live = true;
        it.see();
        it.tap('emptyMat', 'photo');
        assert.deepEqual(it.open(), ['emptyMat']);
    },

    'the lobby: only what is open, and the line of what was answered there until the screen changes': async () => {
        const it = page();
        it.mat = true;
        it.row('camera').dataset.level = 'ok';
        it.see('waiting', ALL);
        assert.deepEqual(it.shown(), ['sound', 'timelapse']);
        it.tap('sound', 'play');
        it.todos.played();
        it.tap('sound', 'heard');
        assert.deepEqual(it.shown(), ['sound', 'timelapse']);
        it.see('countdown', NOBODY);
        assert.deepEqual(it.shown(), []);
        it.see('waiting', ALL);
        assert.deepEqual(it.shown(), ['timelapse']);
    },

    'leaving the screen stops the test sound': async () => {
        const it = page();
        it.see('checklist', ALL);
        it.tap('sound', 'play');
        const before = it.played.stopped;
        it.see('countdown', NOBODY);
        assert.equal(it.played.stopped, before + 1);
        it.todos.played();
        it.see('checklist', ALL);
        assert.deepEqual(it.step(), ['intro']);
    },

    'the test sound goes the way of a host\'s voice: the context it is handed, resumed in the tap, and it can be cut off': async () => {
        const context = fakeContext();
        const timers = fakeTimers();
        let asked = 0;
        let done = 0;
        const sound = new TestSound({ context: () => { asked += 1; return context; }, done: () => { done += 1; }, ...timers });
        sound.play();
        assert.equal(asked, 1);
        assert.deepEqual(context.tones.map(({ hz }) => hz), TEST_NOTES.map(({ frequency }) => frequency));
        assert.deepEqual(timers.waits(), [TEST_SOUND_MS]);
        assert.ok(TEST_NOTES.at(-1).offsetMs < TEST_SOUND_MS);
        sound.stop();
        timers.run();
        assert.equal(done, 0);
        // Its own end and the cut
        assert.deepEqual(context.tones.map(({ stopped }) => stopped), TEST_NOTES.map(() => 2));

        // A browser without any audio still asks: "I hear nothing" is the true answer
        const none = new TestSound({ context: () => null, done: () => { done += 1; }, ...timers });
        none.play();
        timers.run();
        assert.equal(done, 1);

        // Never the beeps' way, which plays through an iPhone's silent mode (puzzler_away.js AudioSessionHold)
        const source = readFileSync(new URL('../assets/online/sound_check.js', import.meta.url), 'utf8').replace(/\/\*[\s\S]*?\*\//g, '');
        assert.doesNotMatch(source, /audioSession|new Beeps|loudNow/);
        const controller = readFileSync(new URL('../assets/controllers/compete_controller.js', import.meta.url), 'utf8');
        const maker = controller.slice(controller.indexOf('    testSound(done) {'), controller.indexOf('    testSound(done) {') + 500);
        assert.match(maker, /this\.voiceContext \?\?= createVoiceContext\(window\);\s+unlockVoiceContext\(this\.voiceContext\);\s+return this\.voiceContext;/);
    },

    'what to try, by device: silent mode first on an iPhone, with its name where it is not sure, never on Android or a computer': async () => {
        const IPHONE = 'Mozilla/5.0 (iPhone; CPU iPhone OS 19_1 like Mac OS X) AppleWebKit/605.1.15 Mobile/15E148';
        const MAC = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 Version/19.0 Safari/605.1.15';
        assert.deepEqual(hearingHelp({ userAgent: IPHONE, maxTouchPoints: 5 }), { silent: 'iphone', volume: 'phone' });
        assert.deepEqual(hearingHelp({ userAgent: MAC, maxTouchPoints: 5 }), { silent: 'maybe', volume: 'phone' }, 'an iPad calls itself a Mac');
        assert.deepEqual(hearingHelp({ userAgent: MAC, maxTouchPoints: 0 }), { silent: 'none', volume: 'computer' });
        assert.deepEqual(hearingHelp({ userAgent: 'Mozilla/5.0 (Linux; Android 16; Pixel 9) Mobile Safari/537.36', maxTouchPoints: 5 }), { silent: 'none', volume: 'phone' });
        assert.deepEqual(hearingHelp({ userAgent: 'Mozilla/5.0 (Windows NT 10.0; Win64; x64)', maxTouchPoints: 10 }), { silent: 'none', volume: 'computer' });

        for (const [silent, words] of [['maybe', /^Can you hear us\? Try this: On an iPhone, turn silent mode off/], ['none', /^Can you hear us\? Try this: Turn the volume up on the computer/]]) {
            const it = page({ help: { silent, volume: silent === 'none' ? 'computer' : 'phone' } });
            it.see('checklist', ALL);
            it.tap('sound', 'nothing');
            assert.match(it.reads('sound'), words);
        }
    },

    'the time-lapse: nothing chosen in advance; "No thanks" sends nothing and stays said on this device': async () => {
        const asked = [];
        const storage = memoryStorage();
        const api = { timelapse: async ({ consent }) => { asked.push(consent); return { kind: 'ok', data: { timelapse: consent } }; } };
        const consent = new TimelapseConsent({ api, storage, participantId: 'p1' });
        consent.update(CAMERA_STATE());
        assert.equal(consent.answer(), null);
        assert.equal(await consent.ask(false), true);
        assert.deepEqual([asked, consent.answer()], [[], 'no']);
        assert.equal(new TimelapseConsent({ api, storage, participantId: 'p1' }).answer(), 'no', 'the next round does not ask again');
        assert.equal(new TimelapseConsent({ api, storage, participantId: 'p2' }).answer(), null, 'somebody else\'s link does');

        assert.equal(await consent.ask(true), true);
        assert.deepEqual([asked, consent.answer(), storage.getItem(`${NO_KEY}p1`)], [[true], 'yes', null]);
        // A state fetched before the answer does not turn it back, one that agrees takes over
        consent.update(CAMERA_STATE(false));
        assert.equal(consent.answer(), 'yes');
        consent.update(CAMERA_STATE(true));
        consent.update(CAMERA_STATE(false));
        assert.equal(consent.on(), false);
    },

    'the time-lapse: not saved, or the photos not agreed to - said in the row, and it stays unanswered': async () => {
        for (const [answer, words] of [[{ kind: 'network' }, /That did not save/], [{ kind: 'ok', data: { timelapse: false } }, /You withdrew your consent/]]) {
            const it = page({ api: { timelapse: async () => answer } });
            it.heard = true;
            it.mat = true;
            it.see('checklist', ALL);
            it.tap('timelapse', 'timelapse-yes');
            assert.equal(it.row('timelapse').querySelector('[data-todo-act="timelapse-no"]').disabled, true, 'while it is on its way');
            await settle();
            it.see();
            assert.deepEqual(it.open(), ['timelapse']);
            assert.match(it.reads('timelapse'), words);
            assert.equal(it.consent.answer(), null);
        }
    },

    'the time-lapse is not asked in a preview, without a camera, or where the server does not offer it': async () => {
        const make = (state, preview = false) => {
            const consent = new TimelapseConsent({ api: {}, participantId: 'p1', preview });
            consent.update(state);

            return consent.offered();
        };
        assert.equal(make(CAMERA_STATE()), true);
        assert.equal(make(CAMERA_STATE(), true), false);
        assert.equal(make(CAMERA_STATE(false, false)), false);
        assert.equal(make({ ...CAMERA_STATE(), round: { settings: { camera: 'none' } } }), false);
    },

    '"Can\'t hear?": there while a host speaks and a moment after, its sheet closes with the screen': async () => {
        const it = helpPage();
        it.help.update('waiting', false);
        assert.equal(it.root.dataset.cantHear, '0');
        it.help.update('waiting', true);
        assert.equal(it.root.dataset.cantHear, '1');
        it.now += LINGER_MS - 1;
        it.help.update('waiting', false);
        assert.equal(it.root.dataset.cantHear, '1', 'a pause between two sentences');
        it.now += 1;
        it.help.update('waiting', false);
        assert.equal(it.root.dataset.cantHear, '0');

        it.opener.click();
        assert.equal(it.dialog.open, true);
        assert.equal(it.backdrop.hidden, false);
        assert.equal(it.behind.inert, true, 'the page behind is quiet');
        it.help.update('countdown', false);
        assert.deepEqual([it.dialog.open, it.backdrop.hidden, it.behind.inert], [false, true, false]);
        assert.ok(it.stopped > 0);
    },

    '"Can\'t hear?" while puzzling: at the top, never over Finished, and the page under it stays alive': async () => {
        const it = helpPage();
        it.help.update('running', true);
        it.opener.getBoundingClientRect = () => ({ top: 220, bottom: 264, left: 260, right: 380, height: 44 });
        it.finish.getBoundingClientRect = () => ({ top: 424, bottom: 632, left: 18, right: 372, height: 208 });
        it.opener.click();
        assert.deepEqual([it.dialog.dataset.place, it.dialog.style.maxHeight, it.dialog.style.getPropertyValue('--compete-hear-room')], ['top', '416px', '']);
        assert.deepEqual([it.backdrop.hidden, it.behind.inert ?? false], [true, false]);
        it.dialog.querySelector('[data-hear-close]').click();

        // The clock stays in sight too
        it.clock.getBoundingClientRect = () => ({ top: 300, bottom: 380, left: 60, right: 300, height: 80 });
        it.opener.click();
        assert.equal(it.dialog.style.maxHeight, '292px');
        it.dialog.querySelector('[data-hear-close]').click();

        // A phone on its side: Finished stands beside the picture
        it.finish.getBoundingClientRect = () => ({ top: 150, bottom: 300, left: 400, right: 800, height: 150 });
        it.opener.click();
        assert.deepEqual([it.dialog.style.maxHeight, it.dialog.style.getPropertyValue('--compete-hear-room')], ['', '392px']);
        document.dispatchEvent(new window.KeyboardEvent('keydown', { key: 'Escape' }));
        assert.equal(it.dialog.open, false);
        assert.equal(document.activeElement, it.opener);
        it.help.closeHelp();
        // A phone on its side: Finished lower as well as beside - its side counts, or the help's buttons were cut away
        it.opener.getBoundingClientRect = () => ({ top: 103, bottom: 147, left: 8, right: 148, height: 44 });
        it.finish.getBoundingClientRect = () => ({ top: 210, bottom: 296, left: 283, right: 651, height: 86 });
        it.opener.click();
        assert.deepEqual([it.dialog.style.maxHeight, it.dialog.style.getPropertyValue('--compete-hear-room')], ['', '275px']);
    },

    '"Can\'t hear?": the test sound asks for the same answer as Get ready': async () => {
        const it = helpPage();
        const steps = () => [...new Set([...it.dialog.querySelectorAll('[data-sound-step]')].filter((step) => !step.hidden).map((step) => step.dataset.soundStep))];
        it.help.update('waiting', true);
        it.opener.click();
        assert.deepEqual(steps(), ['help']);
        it.dialog.querySelector('[data-hear-play]').click();
        assert.deepEqual([it.played, steps()], [1, ['playing']]);
        it.help.played();
        assert.deepEqual(steps(), ['question']);
        it.dialog.querySelector('[data-hear-answer="no"]').click();
        assert.deepEqual([it.answers, steps(), it.dialog.open], [[false], ['help'], true]);
        // Nobody was told, so nothing is promised: the same tips and "Try again"
        const play = () => [...it.dialog.querySelectorAll('[data-hear-play] span')].filter((words) => !words.hidden).map((words) => words.textContent);
        assert.deepEqual(play(), ['Try again']);
        it.dialog.querySelector('[data-hear-play]').click();
        it.help.played();
        it.dialog.querySelector('[data-hear-answer="yes"]').click();
        assert.deepEqual([it.answers, it.dialog.open], [[false, true], false]);
        it.opener.click();
        assert.deepEqual(play(), ['Play a test sound'], 'opened later: from the beginning');
    },

    'the hosts\' pages keep the screen on: asked for at once, again with a tap until granted, let go with the page': async () => {
        const target = new window.EventTarget();
        const calls = [];
        const lock = { state: 'denied', attach: () => calls.push('attach'), request: () => calls.push('request'), release: () => calls.push('release'), detach: () => calls.push('detach') };
        const letSleep = keepHostsAwake({ target, lock });
        assert.deepEqual(calls, ['attach', 'request']);
        target.dispatchEvent(new window.Event('pointerup'));
        lock.state = 'active';
        target.dispatchEvent(new window.Event('pointerup'));
        assert.deepEqual(calls, ['attach', 'request', 'request']);
        letSleep();
        lock.state = 'idle';
        target.dispatchEvent(new window.Event('keydown'));
        assert.deepEqual(calls.slice(3), ['release', 'detach']);
    },
};

function helpPage() {
    document.body.innerHTML = `<main id="behind"></main><div class="compete"><div data-compete-screen="running">${html.row}<div class="compete-clock"></div><button class="compete-finish"></button></div>${html.help}</div>`;
    const root = document.querySelector('.compete');
    const it = { root, now: 1_000, played: 0, stopped: 0, answers: [], behind: document.getElementById('behind') };
    it.dialog = root.querySelector('[data-hear-help]');
    it.backdrop = root.querySelector('[data-hear-backdrop]');
    it.opener = root.querySelector('[data-hear-open]');
    it.clock = root.querySelector('.compete-clock');
    it.finish = root.querySelector('.compete-finish');
    it.help = new HearHelp({
        root,
        sound: { play: () => { it.played += 1; }, stop: () => { it.stopped += 1; } },
        saveHeard: (heard) => it.answers.push(heard),
        help: { silent: 'none', volume: 'phone' },
        now: () => it.now,
    });

    return it;
}

Object.assign(scenarios, {
    'the question about other puzzlers: only in a round that shows cameras while people puzzle, only to who takes part': async () => {
        // Live video off: the phone only listens to the hosts (compete_video_basics.js onlyListens()) and shows no camera
        const listens = CALLS_STATE({ settings: { video: false, hall: true } });

        for (const state of [CALLS_STATE({ calls: null }), CALLS_STATE({ entry: null }), listens]) {
            const it = callsPage({ state });
            it.see();
            assert.deepEqual([it.row(), it.says()], [null, null]);
            assert.equal(it.server.listeners, 0, 'nothing is read for it');
        }

        const it = callsPage();
        it.see();
        assert.ok(it.row().startsWith(`${QUESTION} ${EXPLAINED} Yes, show it Only the hosts You can change your answer at any time.`), it.row());
        assert.equal(it.says(), null, 'never both');
        it.see('waiting');
        assert.equal(it.says(), `${HOSTS_ONLY} Show it to other puzzlers`, 'not answered is a no: asked once, then only the line');
        it.see('running');
        assert.equal(it.says(), `${HOSTS_ONLY} Show it to other puzzlers`);
        it.see('finished');
        assert.equal(it.says(), null, 'seen as in every round');
        it.state = CALLS_STATE({ calls: null });
        it.see('running');
        assert.deepEqual([it.says(), it.server.listeners], [null, 0], 'turned off in the middle of the round');
    },

    'a yes and taking it back: said only when the server has it, one tap to less': async () => {
        const it = callsPage();
        it.see();
        it.fails = () => true;
        await it.tap('Yes, show it');
        assert.ok(it.row().includes('That did not save.'), it.row());
        assert.ok(it.row().startsWith(QUESTION), 'still asked');
        it.see('running');
        assert.ok(it.says().startsWith(HOSTS_ONLY), it.says());
        it.see('checklist');

        it.fails = () => false;
        it.sent.length = 0;
        await it.tap('Yes, show it');
        assert.deepEqual(answersOf(it.sent), [['d1', 'consent.given', 'r1', { puzzlers: true, since: SINCE }]]);
        assert.equal(it.row(), `${SHOWN} ${HIDE}`);
        it.see('running');
        assert.equal(it.says(), `${SHOWN} ${HIDE}`);

        // The server's shared answer may still be from before it
        it.clock.now += 1000;
        it.read(false, false);
        assert.equal(it.says(), `${SHOWN} ${HIDE}`);
        it.timers.at(-1).task();
        assert.equal(it.changes, 1, 'asked again once it can know');
        it.clock.now += 4000;
        it.read(true, true);
        assert.equal(it.says(), `${SHOWN} ${HIDE}`);

        it.fails = () => true;
        await it.tap(HIDE);
        assert.ok(it.says().startsWith(SHOWN) && it.says().includes('That did not save.'), 'never "only the hosts" before it is so');
        it.fails = () => false;
        await it.tap(HIDE);
        assert.equal(it.says(), `${HOSTS_ONLY} Show it to other puzzlers`);
        assert.equal(answersOf(it.sent).at(-1)[3].puzzlers, false);
    },

    'a no after a yes that does not reach the server: both places go on saying that others see the camera': async () => {
        const it = callsPage();
        it.read(true, true);
        it.fails = () => true;

        for (const [screen, says] of [['checklist', it.row], ['waiting', it.says], ['running', it.says], ['second_screen', it.says]]) {
            it.see(screen);
            await it.tap(HIDE);
            assert.equal(says(), `${SHOWN} ${HIDE} That did not save. Check your connection and try again.`, screen);
        }

        it.see('checklist');
        it.fails = () => false;
        await it.tap(HIDE);
        assert.equal(it.row(), `${HOSTS_ONLY} The Broadcast doesn't show it either Show it to other puzzlers`);
    },

    'a no becomes a yes only after its words were read': async () => {
        const it = callsPage();
        it.see();
        await it.tap('Only the hosts');
        assert.equal(it.row(), `${HOSTS_ONLY} The Broadcast doesn't show it either Show it to other puzzlers`, 'the event is broadcast here');
        it.sent.length = 0;
        await it.tap('Show it to other puzzlers');
        assert.ok(it.row().includes(EXPLAINED), it.row());

        it.see('running');
        await it.tap('Show it to other puzzlers');
        assert.ok(it.says().startsWith(`${HOSTS_ONLY} ${QUESTION} ${EXPLAINED}`), it.says());
        assert.equal(it.sent.length, 0, 'nothing sent yet');
        await it.tap('Only the hosts');
        assert.equal(it.says(), `${HOSTS_ONLY} Show it to other puzzlers`, 'closed again');
        await it.tap('Show it to other puzzlers');
        it.fails = () => true;
        await it.tap('Yes, show it');
        assert.equal(it.says().split('That did not save.').length, 2, 'said once, under the answers');
        assert.ok(it.says().endsWith('try again. You can change your answer at any time.'), it.says());
        it.fails = () => false;
        await it.tap('Yes, show it');
        assert.equal(it.says(), `${SHOWN} ${HIDE}`);
    },

    'another device, another evening, another pair: the server says it, and what was kept never counts for another question': async () => {
        const storage = memoryStorage();
        const it = callsPage({ storage });
        it.see();
        await it.tap('Yes, show it');

        const again = callsPage({ storage });
        again.see();
        assert.equal(again.row(), `${SHOWN} ${HIDE}`, 'a reload does not ask again while the names load');
        again.read(true, false);
        assert.ok(again.row().startsWith(HOSTS_ONLY), 'taken back on the second screen');

        for (const state of [CALLS_STATE({ since: SINCE + 60_000 }), CALLS_STATE({ team: { id: 't1' } })]) {
            const other = callsPage({ storage, state });
            other.see();
            assert.ok(other.row().startsWith(QUESTION), other.row());
        }
    },

    'a pair or team: the own people see it either way, and a yes that changes nothing says only who sees it': async () => {
        const it = callsPage({ state: CALLS_STATE({ team: { id: 't1' } }) });
        it.see();
        assert.ok(it.row().includes('Yes, show it Only the hosts and my team You can change your answer at any time.'), it.row());
        await it.tap('Yes, show it');
        it.see('running');
        it.clock.now += 5000;
        it.read(true, false);
        assert.equal(it.says(), 'Only the hosts and your team see your camera while you puzzle', 'no button that does nothing, and not why');
        it.see('checklist');
        assert.ok(!it.row().includes('Show it to other puzzlers'), it.row());
    },

    'who joins a pair after it said yes reads before the start that others see them, with the way out': async () => {
        const it = callsPage({ state: CALLS_STATE({ team: { id: 't1' } }) });
        it.read(true, true);
        assert.equal(it.row(), `${SHOWN} ${HIDE} and my team`);
        it.see('waiting');
        assert.equal(it.says(), `${SHOWN} ${HIDE} and my team`);
    },
});

const results = {};

for (const [name, scenario] of Object.entries(scenarios)) {
    try {
        await scenario();
        results[name] = 'ok';
    } catch (error) {
        results[name] = String(error?.stack ?? error).slice(0, 900);
    }
}

process.stdout.write(JSON.stringify(results));
process.exit(0);
