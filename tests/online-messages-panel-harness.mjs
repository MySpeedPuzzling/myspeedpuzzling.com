// Runs the messages panel (assets/online/messages_panel.js, venue-parts.md §2) through its scenarios and prints
// {scenario: "ok" | error} as JSON - tests/OnlineMessagesPanelScriptTest.php asserts every one is "ok": a host's message
// over the top with a sound until OK, OK kept per device (a reload shows only what was not answered), a device that only
// films while another device of the entry has the sound stays quiet, typed text set as text, `after=` paging, the pacing
// (spread signal, 3 s apart, 20 s without a stream), the link to the hosts (where it shows, the moment and the round's
// time at the tap, the outbox kept through a lost connection, a refusal dropped). Pure: fake document, fake timers.

import assert from 'node:assert/strict';
import {
    answeredByOk,
    createMessagesPanel,
    FRESH_MS,
    HISTORY,
    MAX_TEXT,
    OK_KEY,
    OUTBOX_KEY,
    RETRY_MS,
    SINCE_KEY,
} from '../assets/online/messages_panel.js';
import { MIN_BETWEEN_READS_MS, SPREAD_MS, WITHOUT_STREAM_MS } from '../assets/online/paced_reader.js';
import { DEVICE_KEY, saveDeviceMode } from '../assets/online/compete_flow.js';
import { registeredPanels } from '../assets/online/panels.js';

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
    for (let i = 0; i < 10; i++) {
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
        className: '',
        type: '',
        value: '',
        _text: '',
        get textContent() {
            return this._text + this.children.map((child) => child.textContent).join('|');
        },
        set textContent(value) {
            this._text = String(value);
            this.children = [];
        },
        set innerHTML(value) {
            throw new Error('innerHTML used: ' + value);
        },
        open: false,
        // <dialog>: show() / close() - a close fires the element's `close` like the browser (also when Back closes it)
        show() {
            this.open = true;
        },
        close() {
            if (this.open) {
                this.open = false;
                listeners.close?.();
            }
        },
        dispatchEvent: () => true,
        setAttribute: (name, value) => { attributes[name] = String(value); },
        getAttribute: (name) => attributes[name] ?? null,
        addEventListener: (type, fn) => { listeners[type] = fn; },
        fire: (type) => listeners[type]?.(),
        click: () => listeners.click?.(),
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
    };

    return element;
}

function fakeDocument() {
    const listeners = new Map();
    const doc = {
        createElement: (tag) => fakeElement(doc, tag),
        addEventListener: (type, fn) => listeners.set(type, fn),
        removeEventListener: (type, fn) => {
            if (listeners.get(type) === fn) {
                listeners.delete(type);
            }
        },
        listeners,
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

const TEXTS = {
    messages_link: 'Message the hosts',
    messages_title: 'Message the hosts',
    messages_done: "I'm done - my time is %time%",
    messages_problem: 'I have a problem',
    messages_text_label: 'Or write to them',
    messages_send: 'Send',
    messages_cancel: 'Cancel',
    messages_sending: 'Sending…',
    messages_sent: 'Sent - the hosts will see it.',
    messages_waiting: 'No connection - your message is kept.',
    messages_refused_too_many: 'Many messages - yours goes in a minute.',
    messages_refused: 'This message could not be sent.',
    messages_seen: 'The hosts have seen your message.',
    messages_handled: 'The hosts have dealt with your message.',
    messages_notice_title: 'From the hosts',
    messages_ok: 'OK',
    messages_history_title: 'From the hosts',
};

const ME = '0190a000-0000-7000-8000-00000000000a';
const ROUND = '0190a000-0000-7000-8000-0000000000r1'.replace('r1', '001');
const ROUND_2 = '0190a000-0000-7000-8000-000000000002';
const STARTED_AT = 1_800_000_000_000;
const message = (n, text = `Message ${n}`) => ({ id: `0190a000-0000-7000-8000-${String(100 + n).padStart(12, '0')}`, text, atMs: STARTED_AT + n * 1000 });
const running = (roundId = ROUND, extra = {}) => ({ round: { id: roundId, status: 'running', startedAtMs: STARTED_AT, stoppedAtMs: null }, serverNowMs: STARTED_AT + 60_000, ...extra });

function setUp({ storage = memoryStorage(), answers = [], streamLive = true, timers = fakeTimers(), preview = false, sends = [], nowMs = STARTED_AT + 754_321 } = {}) {
    const doc = fakeDocument();
    const element = fakeElement(doc, 'div');
    const reads = [];
    const sent = [];
    const queue = [...answers];
    const sendQueue = [...sends];
    const beeps = { notices: 0, notice() { this.notices++; }, unlock() {} };
    let id = 0;
    const panel = createMessagesPanel({
        storage,
        beeps,
        timers,
        newId: () => `0190a000-0000-7000-8000-${String(900 + ++id).padStart(12, '0')}`,
        readerOptions: { now: timers.now, random: () => 0.5, timers },
    });
    const context = {
        api: {
            messages: async ({ after }) => {
                reads.push({ at: timers.now(), after });
                const next = queue.length > 0 ? queue.shift() : { roundId: ROUND, messages: [], more: false, mine: [] };

                return next === null ? { kind: 'offline' } : { kind: 'ok', data: next };
            },
            sendMessage: async (body) => {
                sent.push(body);
                const next = sendQueue.length > 0 ? sendQueue.shift() : { id: body.id, sent: true };

                return next === null ? { kind: 'offline' } : { kind: 'ok', data: next };
            },
        },
        clock: { serverNow: () => nowMs },
        t: (key, params = {}) => Object.entries(params).reduce((text, [k, v]) => text.replace(k, String(v)), TEXTS[key] ?? key),
        tc: (key, count) => `${key}:${count}`,
        participantId: ME,
        preview,
        streamLive: () => streamLive,
    };

    return { panel, element, context, reads, sent, timers, beeps, storage, doc };
}

const notice = (element) => element.children[0];
const shownTexts = (element) => notice(element).hidden ? [] : notice(element).children[1].children.map((line) => line._text);
const okButton = (element) => notice(element).children[2];
const linkButton = (element) => element.children[1].children.find((node) => node._text === TEXTS.messages_link) ?? null;

const scenarios = {
    'the panel is registered on every screen but a dead link': async () => {
        const panel = registeredPanels().list().find((candidate) => candidate.name === 'messages');
        assert.ok(panel);
        assert.ok(panel.screens.includes('running'));
        assert.ok(panel.screens.includes('waiting'));
        assert.ok(!panel.screens.includes('dead_link'));
    },

    "a host's message covers the top with a sound until OK, and OK is kept on the device": async () => {
        const storage = memoryStorage();
        const first = setUp({ storage, answers: [{ roundId: ROUND, messages: [message(1, 'Restart in 2 minutes')], more: false, mine: [] }] });
        first.panel.mount(first.element, first.context);
        first.panel.update(running(), { screen: 'running' });
        await first.timers.advance(0);

        assert.deepEqual(shownTexts(first.element), ['Restart in 2 minutes']);
        assert.equal(first.beeps.notices, 1);
        assert.equal(notice(first.element).getAttribute('role'), 'alertdialog');

        okButton(first.element).click();
        assert.equal(notice(first.element).hidden, true);
        assert.deepEqual(JSON.parse(storage.getItem(OK_KEY + ME)), [message(1).id]);

        // Read again after OK: the bar's "Messages from the hosts (N)" opens the last ones, newest first
        const again = first.element.children[1].children.find((node) => node._text === 'messages_history:1');
        assert.ok(again, 'the last messages can be read again');
        assert.equal(first.element.children[4].hidden, true);
        again.click();
        assert.equal(first.element.children[4].hidden, false);
        assert.deepEqual(first.element.children[4].children[1].children.map((item) => item._text), ['Restart in 2 minutes']);
        first.panel.unmount();

        // A reload: the answered one stays quiet, an unanswered one shows again
        const second = setUp({ storage, answers: [{ roundId: ROUND, messages: [message(1, 'Restart in 2 minutes'), message(2, 'Go!')], more: false, mine: [] }] });
        second.panel.mount(second.element, second.context);
        second.panel.update(running(), { screen: 'waiting' });
        await second.timers.advance(0);
        assert.deepEqual(shownTexts(second.element), ['Go!']);
        assert.equal(second.beeps.notices, 1);
    },

    'a device that only films stays quiet while another device of the entry has the sound': async () => {
        const storage = memoryStorage({ [DEVICE_KEY]: 'camera-device' });
        saveDeviceMode(storage, ME, 'camera');
        const paired = running(ROUND, { entry: { pairs: [['camera-device', 'done-device']], devices: [{ deviceId: 'camera-device', sound: false, camera: true }, { deviceId: 'done-device', sound: true }] } });
        const scene = setUp({ storage, answers: [{ roundId: ROUND, messages: [message(1)], more: false, mine: [] }] });
        scene.panel.mount(scene.element, scene.context);
        scene.panel.update(paired, { screen: 'running' });
        await scene.timers.advance(0);

        assert.deepEqual(shownTexts(scene.element), ['Message 1'], 'shown all the same');
        assert.equal(scene.beeps.notices, 0);
    },

    'typed text is set as text, never as markup': async () => {
        const payload = '<img src=x onerror=alert(1)>';
        const scene = setUp({ answers: [{ roundId: ROUND, messages: [message(1, payload)], more: false, mine: [] }] });
        scene.panel.mount(scene.element, scene.context);
        scene.panel.update(running(), { screen: 'running' });
        await scene.timers.advance(0);
        // The fake element throws on innerHTML - reaching here, with the text as it was typed, is the proof
        assert.deepEqual(shownTexts(scene.element), [payload]);
    },

    'after= pages by arrival, and another round starts over': async () => {
        const scene = setUp({
            answers: [
                { roundId: ROUND, messages: [message(1), message(2)], more: true, mine: [] },
                { roundId: ROUND, messages: [message(3)], more: false, mine: [] },
                { roundId: ROUND, messages: [message(4)], more: false, mine: [] },
                { roundId: ROUND_2, messages: [message(9, 'Round two')], more: false, mine: [] },
            ],
        });
        scene.panel.mount(scene.element, scene.context);
        scene.panel.update(running(), { screen: 'running' });
        await scene.timers.advance(0);
        await scene.timers.advance(MIN_BETWEEN_READS_MS);
        scene.panel.received({ type: 'online.message', roundId: ROUND });
        await scene.timers.advance(MIN_BETWEEN_READS_MS);

        assert.deepEqual(scene.reads.map((read) => read.after), [null, message(2).id, message(3).id]);
        assert.deepEqual(shownTexts(scene.element), ['Message 2', 'Message 3', 'Message 4'], `the last ${HISTORY} not answered`);
        okButton(scene.element).click();
        scene.element.children[1].children.find((node) => node._text === `messages_history:${HISTORY}`).click();
        assert.deepEqual(scene.element.children[4].children[1].children.map((item) => item._text), ['Message 4', 'Message 3', 'Message 2'], `only the last ${HISTORY}`);

        scene.panel.update(running(ROUND_2), { screen: 'waiting' });
        await scene.timers.advance(MIN_BETWEEN_READS_MS);
        assert.equal(scene.reads[3].after, null, 'a new round is read from its start');
        assert.deepEqual(shownTexts(scene.element), ['Round two']);
    },

    'signals are spread, never closer than 3 s, another round ignored, 20 s without a stream': async () => {
        const live = setUp();
        live.panel.mount(live.element, live.context);
        live.panel.update(running(), { screen: 'running' });
        await live.timers.advance(0);
        assert.deepEqual(live.reads.map((read) => read.at), [0]);

        live.panel.received({ type: 'online.message', roundId: ROUND_2 });
        live.panel.received({ type: 'online.board', roundId: ROUND });
        await live.timers.advance(10_000);
        assert.equal(live.reads.length, 1, 'not its signal');

        live.panel.received({ type: 'online.message', roundId: ROUND.toUpperCase() });
        await live.timers.advance(SPREAD_MS);
        assert.deepEqual(live.reads.map((read) => read.at), [0, 10_000 + SPREAD_MS / 2]);

        // A signal right after a read: spread, and never sooner than 3 s after the read before
        live.panel.received({ type: 'online.message', roundId: ROUND });
        await live.timers.advance(MIN_BETWEEN_READS_MS - SPREAD_MS / 2 - 1);
        assert.equal(live.reads.length, 2, 'not before 3 s');
        await live.timers.advance(1);
        assert.equal(live.reads.length, 3);
        assert.equal(live.reads[2].at - live.reads[1].at, MIN_BETWEEN_READS_MS);

        await live.timers.advance(WITHOUT_STREAM_MS * 3);
        assert.equal(live.reads.length, 3, 'a live stream: no polling');
        live.panel.unmount();

        const polling = setUp({ streamLive: false });
        polling.panel.mount(polling.element, polling.context);
        polling.panel.update(running(), { screen: 'waiting' });
        await polling.timers.advance(WITHOUT_STREAM_MS * 2);
        assert.deepEqual(polling.reads.map((read) => read.at), [0, WITHOUT_STREAM_MS, WITHOUT_STREAM_MS * 2]);
        polling.panel.unmount();
        await polling.timers.advance(WITHOUT_STREAM_MS * 2);
        assert.equal(polling.reads.length, 3, 'nothing after unmount');
    },

    "the link shows where a puzzler needs it, never in a preview, and keeps the tap's moment and time": async () => {
        const scene = setUp();
        scene.panel.mount(scene.element, scene.context);
        scene.panel.update(running(), { screen: 'waiting' });
        assert.equal(linkButton(scene.element), null, 'not before the round');
        scene.panel.update(running(), { screen: 'taken_over' });
        assert.ok(linkButton(scene.element), 'also after a takeover');
        scene.panel.update(running(), { screen: 'running' });
        linkButton(scene.element).click();

        const box = scene.element.children[3];
        assert.equal(box.tagName, 'dialog');
        assert.equal(box.open, true);
        const done = box.children.find((node) => node._text?.startsWith("I'm done"));
        assert.equal(done._text, "I'm done - my time is 00:12:34", 'the round time at the tap, as the clock shows it');
        const field = box.find((node) => node.tagName === 'textarea');
        assert.equal(field.getAttribute('maxlength'), String(MAX_TEXT));

        done.click();
        await scene.timers.advance(0);
        assert.deepEqual(scene.sent, [{ id: scene.sent[0].id, roundId: ROUND, kind: 'done', text: null, claimedMs: STARTED_AT + 754_321 }]);
        assert.equal(scene.element.children[2]._text, TEXTS.messages_sent);
        scene.panel.unmount();

        const preview = setUp({ preview: true });
        preview.panel.mount(preview.element, preview.context);
        preview.panel.update(running(), { screen: 'running' });
        assert.equal(linkButton(preview.element), null);
    },

    "Android's Back closes the sheet (a <dialog>) and keeps the typed text; a host's message stays until OK": async () => {
        const scene = setUp({ answers: [{ roundId: ROUND, messages: [message(1, 'Wait a minute')], more: false, mine: [] }] });
        scene.panel.mount(scene.element, scene.context);
        scene.panel.update(running(), { screen: 'running' });
        await scene.timers.advance(0);
        linkButton(scene.element).click();
        const box = scene.element.children[3];
        const field = box.find((node) => node.tagName === 'textarea');
        field.value = 'My table wobbles';
        field.fire('input');

        // A read while typing never draws the sheet anew under the finger
        scene.panel.received({ type: 'online.message', roundId: ROUND });
        await scene.timers.advance(MIN_BETWEEN_READS_MS);
        assert.equal(box.find((node) => node.tagName === 'textarea'), field);

        // native_overlay_controller.js closes `dialog[open]` on Back - the host's notice is no dialog, it stays
        assert.notEqual(notice(scene.element).tagName, 'dialog');
        box.close();
        assert.equal(box.open, false);
        assert.deepEqual(shownTexts(scene.element), ['Wait a minute'], 'the notice waits for OK');
        assert.ok(linkButton(scene.element), 'the link is back');
        assert.equal(scene.sent.length, 0, 'nothing sent by Back');

        linkButton(scene.element).click();
        assert.equal(box.open, true);
        assert.equal(box.find((node) => node.tagName === 'textarea').value, 'My table wobbles', 'the text is still there');

        // Cancel forgets it
        box.find((node) => node._text === TEXTS.messages_cancel).click();
        linkButton(scene.element).click();
        assert.equal(box.find((node) => node.tagName === 'textarea').value, '');
    },

    'a device opened mid-round: the old messages are only to read again, news alerts': async () => {
        const now = STARTED_AT + 3_600_000;
        const old = (n, text, agoMs) => ({ ...message(n, text), atMs: now - agoMs });
        const scene = setUp({
            answers: [
                { roundId: ROUND, messages: [old(1, 'Welcome', 3_000_000), old(2, 'Go!', 2_000_000), old(3, 'Half time', 900_000)], more: false, mine: [], serverNowMs: now },
                { roundId: ROUND, messages: [old(4, 'Ten minutes left', -5_000)], more: false, mine: [], serverNowMs: now + 6_000 },
            ],
        });
        scene.panel.mount(scene.element, scene.context);
        scene.panel.update(running(), { screen: 'running' });
        await scene.timers.advance(0);

        assert.deepEqual(shownTexts(scene.element), [], 'no replay of what happened before this device came');
        assert.equal(scene.beeps.notices, 0);
        assert.equal(JSON.parse(scene.storage.getItem(SINCE_KEY + ME)), now);
        assert.ok(scene.element.children[1].children.find((node) => node._text === `messages_history:${HISTORY}`), 'they can be read again');

        scene.panel.received({ type: 'online.message', roundId: ROUND });
        await scene.timers.advance(MIN_BETWEEN_READS_MS);
        assert.deepEqual(shownTexts(scene.element), ['Ten minutes left']);
        assert.equal(scene.beeps.notices, 1);
        scene.panel.unmount();

        // A message sent just before the device came is still news to it
        const fresh = setUp({ answers: [{ roundId: ROUND, messages: [old(1, 'Welcome', 3_000_000), old(2, 'Restart in 2 minutes', FRESH_MS - 1_000)], more: false, mine: [], serverNowMs: now }] });
        fresh.panel.mount(fresh.element, fresh.context);
        fresh.panel.update(running(), { screen: 'waiting' });
        await fresh.timers.advance(0);
        assert.deepEqual(shownTexts(fresh.element), ['Restart in 2 minutes']);
        assert.equal(fresh.beeps.notices, 1);
    },

    'OK answers every message up to the newest shown - five waiting, three on top, none after a reload': async () => {
        const storage = memoryStorage();
        const five = [1, 2, 3, 4, 5].map((n) => message(n));
        const scene = setUp({ storage, answers: [{ roundId: ROUND, messages: five, more: false, mine: [], serverNowMs: STARTED_AT + 6_000 }] });
        scene.panel.mount(scene.element, scene.context);
        scene.panel.update(running(), { screen: 'running' });
        await scene.timers.advance(0);
        assert.deepEqual(shownTexts(scene.element), ['Message 3', 'Message 4', 'Message 5'], `the newest ${HISTORY}`);

        okButton(scene.element).click();
        assert.equal(notice(scene.element).hidden, true);
        assert.deepEqual(JSON.parse(storage.getItem(OK_KEY + ME)), five.map((item) => item.id));
        scene.panel.unmount();

        const reload = setUp({ storage, answers: [{ roundId: ROUND, messages: five.slice(-HISTORY), more: false, mine: [], serverNowMs: STARTED_AT + 9_000 }] });
        reload.panel.mount(reload.element, reload.context);
        reload.panel.update(running(), { screen: 'running' });
        await reload.timers.advance(0);
        assert.deepEqual(shownTexts(reload.element), []);
        assert.equal(reload.beeps.notices, 0);

        // The rule alone: a message newer than the newest shown is not answered by it
        assert.deepEqual(answeredByOk([...five, message(6)], new Set([five[4].id, message(6).id]), null), five.slice(0, 4).map((item) => item.id));
    },

    'the server order is kept: a message committed later stays later whatever its arrival': async () => {
        const scene = setUp({
            answers: [
                { roundId: ROUND, messages: [message(5, 'First')], more: false, mine: [] },
                { roundId: ROUND, messages: [{ ...message(6, 'Second'), atMs: STARTED_AT + 1 }], more: false, mine: [] },
            ],
        });
        scene.panel.mount(scene.element, scene.context);
        scene.panel.update(running(), { screen: 'running' });
        await scene.timers.advance(0);
        scene.panel.received({ type: 'online.message', roundId: ROUND });
        await scene.timers.advance(MIN_BETWEEN_READS_MS);
        assert.deepEqual(scene.reads.map((read) => read.after), [null, message(5).id]);
        okButton(scene.element).click();
        scene.element.children[1].children.find((node) => node._text === 'messages_history:2').click();
        assert.deepEqual(scene.element.children[4].children[1].children.map((item) => item._text), ['Second', 'First'], 'newest first, by the server');
    },

    'a message waits in the outbox through a lost connection, a refusal is dropped': async () => {
        const storage = memoryStorage();
        const scene = setUp({ storage, sends: [null, { id: 'x', sent: true }, { id: 'y', sent: false, refused: 'too_long' }] });
        scene.panel.mount(scene.element, scene.context);
        scene.panel.update(running(), { screen: 'finished' });
        linkButton(scene.element).click();
        const box = scene.element.children[3];
        box.children.find((node) => node._text === TEXTS.messages_problem).click();
        await scene.timers.advance(0);

        assert.equal(scene.sent.length, 1);
        assert.equal(JSON.parse(storage.getItem(OUTBOX_KEY + ME)).length, 1, 'kept on the device');
        assert.equal(scene.element.children[2]._text, TEXTS.messages_waiting);

        await scene.timers.advance(RETRY_MS);
        assert.equal(scene.sent.length, 2);
        assert.equal(scene.sent[1].id, scene.sent[0].id, 'the same message - the server keeps it once');
        assert.deepEqual(JSON.parse(storage.getItem(OUTBOX_KEY + ME)), []);

        linkButton(scene.element).click();
        const text = scene.element.children[3].find((node) => node.tagName === 'textarea');
        text.value = 'x'.repeat(10);
        scene.element.children[3].find((node) => node._text === TEXTS.messages_send).click();
        await scene.timers.advance(0);
        assert.equal(scene.sent[2].kind, 'text');
        assert.deepEqual(JSON.parse(storage.getItem(OUTBOX_KEY + ME)), [], 'a refusal is not sent again');
        assert.equal(scene.element.children[2]._text, TEXTS.messages_refused);
        scene.panel.unmount();

        // Kept from an earlier page: sent once the page is back
        const kept = memoryStorage({ [OUTBOX_KEY + ME]: JSON.stringify([{ id: 'kept-1', roundId: ROUND, kind: 'problem', text: null, claimedMs: 1 }]) });
        const again = setUp({ storage: kept });
        again.panel.mount(again.element, again.context);
        await again.timers.advance(0);
        assert.deepEqual(again.sent.map((item) => item.id), ['kept-1']);
    },

    "the puzzler sees what the hosts did with their message": async () => {
        const scene = setUp({ answers: [{ roundId: ROUND, messages: [], more: false, mine: [{ id: 'm2', kind: 'done', claimedMs: 1, receivedMs: 2, read: true, handled: false }, { id: 'm1', kind: 'problem', claimedMs: 1, receivedMs: 1, read: true, handled: true }] }] });
        scene.panel.mount(scene.element, scene.context);
        scene.panel.update(running(), { screen: 'finished' });
        await scene.timers.advance(0);
        assert.equal(scene.element.children[2]._text, TEXTS.messages_seen, 'the newest one counts');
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
