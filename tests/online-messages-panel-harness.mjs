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
import { FAILED_READ_RETRY_MS, MIN_BETWEEN_READS_MS, SPREAD_MS, WITHOUT_STREAM_MS } from '../assets/online/paced_reader.js';
import { DEVICE_KEY, fill, saveDeviceMode } from '../assets/online/compete_flow.js';
import { panelTexts, registeredPanels } from '../assets/online/panels.js';
import { chooseTranslation } from '../assets/translation_choice.js';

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
        // Recorded: what the panel focused (and how), what it scrolled into view
        focused: null,
        focus(options) {
            this.focused = options ?? {};
            doc.focusedElement = this;
        },
        scrolledInto: [],
        scrollIntoView(options) {
            this.scrolledInto.push(options ?? {});
        },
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
    // Plural texts as browser_translation() gives them - read through the real panelTexts() + fill() + chooseTranslation()
    messages_history: { message: '1 message from the hosts|%count% messages from the hosts', locale: 'en' },
    messages_chars_left: { message: '1 character left|%count% characters left', locale: 'en' },
    messages_more: { message: '+1 more|+%count% more', locale: 'en' },
};

// The texts as the controller makes them (compete_controller.js panelContext()) - and no %placeholder% ever left in one
const realTexts = panelTexts(TEXTS, () => ({}), { fill, choose: chooseTranslation });
const unfilled = (text) => {
    assert.doesNotMatch(String(text), /%\w+%/, `a placeholder left in "${text}"`);

    return text;
};
const historyLabel = (count) => (count === 1 ? '1 message from the hosts' : `${count} messages from the hosts`);

const ME = '0190a000-0000-7000-8000-00000000000a';
const ROUND = '0190a000-0000-7000-8000-0000000000r1'.replace('r1', '001');
const ROUND_2 = '0190a000-0000-7000-8000-000000000002';
const STARTED_AT = 1_800_000_000_000;
const message = (n, text = `Message ${n}`) => ({ id: `0190a000-0000-7000-8000-${String(100 + n).padStart(12, '0')}`, text, atMs: STARTED_AT + n * 1000 });
const running = (roundId = ROUND, extra = {}) => ({ round: { id: roundId, status: 'running', startedAtMs: STARTED_AT, stoppedAtMs: null }, serverNowMs: STARTED_AT + 60_000, ...extra });

function setUp({ storage = memoryStorage(), answers = [], streamLive = true, timers = fakeTimers(), preview = false, sends = [], nowMs = STARTED_AT + 754_321 } = {}) {
    // Changed by a scenario through scene.stream.live
    const stream = { live: streamLive };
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
            messages: async ({ after, nextAfter }) => {
                reads.push({ at: timers.now(), after, ...(nextAfter === undefined ? {} : { nextAfter }) });
                const next = queue.length > 0 ? queue.shift() : { roundId: ROUND, messages: [], more: false, mine: [] };

                return next === null ? { kind: 'offline' } : { kind: 'ok', data: next };
            },
            sendMessage: async (body) => {
                sent.push(body);
                const next = sendQueue.length > 0 ? sendQueue.shift() : { id: body.id, sent: true };

                return next === null ? { kind: 'offline' } : { kind: 'ok', data: next };
            },
        },
        clock: { serverNow: () => (typeof nowMs === 'function' ? nowMs() : nowMs) },
        t: (key, params) => unfilled(realTexts.t(key, params)),
        tc: (key, count, params) => unfilled(realTexts.tc(key, count, params)),
        participantId: ME,
        preview,
        streamLive: () => stream.live,
    };

    return { panel, element, context, reads, sent, timers, beeps, storage, doc, stream, queue };
}

const notice = (element) => element.children[0];
const shownTexts = (element) => notice(element).hidden ? [] : notice(element).children[1].children.map((line) => line._text);
const noticeButtons = (element) => notice(element).children[2].children;
const okButton = (element) => noticeButtons(element).find((node) => node._text === TEXTS.messages_ok);
const moreButton = (element) => noticeButtons(element).find((node) => node.className.includes('compete-messages__more')) ?? null;
// Every message the notice holds: "+N more" tapped first
const allShownTexts = (element) => {
    moreButton(element)?.click();

    return shownTexts(element);
};
const historyButton = (element, count) => element.children[1].children.find((node) => node._text === historyLabel(count));
const linkButton = (element) => element.children[1].children.find((node) => node._text === TEXTS.messages_link) ?? null;

// The page stays with a round that is over while "Pairs" is next (README §5.4 "After a round")
const staying = (extra = {}) => ({ round: { id: ROUND, status: 'ended', startedAtMs: STARTED_AT, stoppedAtMs: STARTED_AT + 600_000 }, nextRound: { id: ROUND_2, name: 'Pairs' }, serverNowMs: STARTED_AT + 700_000, ...extra });
const ofNext = (messages, extra = {}) => ({ roundId: ROUND, messages: [], more: false, mine: [], next: { roundId: ROUND_2, messages, more: false, mine: [], ...extra } });

const scenarios = {
    'between two rounds: a message of the next round shows with its name, each round keeps its own cursor': async () => {
        const scene = setUp({ answers: [{ roundId: ROUND, messages: [message(1, 'Well done')], more: false, mine: [], next: { roundId: ROUND_2, messages: [message(2, 'Back at four')], more: false, mine: [] } }] });
        scene.panel.mount(scene.element, scene.context);
        scene.panel.update(staying(), { screen: 'after' });
        await scene.timers.advance(0);
        assert.deepEqual(scene.reads.at(-1), { at: 0, after: null, nextAfter: null });
        assert.equal(notice(scene.element).children[0]._text, 'From the hosts · Pairs');
        assert.deepEqual(shownTexts(scene.element), ['Back at four']);
        assert.deepEqual(allShownTexts(scene.element), ['Back at four', 'Well done']);

        // Its own signal, and one of the round on the page - another round's is nobody's here
        scene.panel.received({ type: 'online.message', roundId: ROUND_2 });
        await scene.timers.advance(MIN_BETWEEN_READS_MS);
        assert.deepEqual([scene.reads.at(-1).after, scene.reads.at(-1).nextAfter], [message(1).id, message(2).id]);
        const reads = scene.reads.length;
        scene.panel.received({ type: 'online.message', roundId: '0190a000-0000-7000-8000-000000000003' });
        await scene.timers.advance(MIN_BETWEEN_READS_MS);
        assert.equal(scene.reads.length, reads);

        okButton(scene.element).click();
        historyButton(scene.element, 2).click();
        assert.deepEqual(scene.element.children[4].children[1].children.map((item) => item._text), ['Pairs: Back at four', 'Well done']);

        // The page goes on: there already, nothing alerts again, read on after the last one
        scene.panel.update({ round: { id: ROUND_2, status: 'waiting' } }, { screen: 'welcome' });
        assert.equal(notice(scene.element).hidden, true);
        assert.ok(historyButton(scene.element, 1));
        await scene.timers.advance(MIN_BETWEEN_READS_MS);
        assert.deepEqual([scene.reads.at(-1).after, scene.reads.at(-1).nextAfter], [message(2).id, undefined]);
        assert.equal(scene.beeps.notices, 1);
    },

    'the round ended while the page was open: what the next one said before is read too': async () => {
        const scene = setUp({ answers: [{ roundId: ROUND, messages: [message(1)], more: false, mine: [] }, ofNext([message(0, 'Pairs start at four')])] });
        scene.panel.mount(scene.element, scene.context);
        scene.panel.update(running(), { screen: 'running' });
        await scene.timers.advance(0);
        assert.deepEqual(scene.reads, [{ at: 0, after: null }], 'nothing of another round while it runs');
        okButton(scene.element).click();
        scene.panel.update(staying(), { screen: 'after' });
        await scene.timers.advance(MIN_BETWEEN_READS_MS);
        assert.deepEqual([scene.reads.at(-1).after, scene.reads.at(-1).nextAfter], [message(1).id, null]);
        assert.deepEqual(shownTexts(scene.element), ['Pairs start at four']);
    },

    'who writes after the next round\'s host answers that round, else the round on the page': async () => {
        const scene = setUp({ answers: [ofNext([message(2, 'Is everybody there?')]), ofNext([], { mine: [{ id: 'm1', receivedMs: STARTED_AT + 5, read: true, handled: false }] })] });
        scene.panel.mount(scene.element, scene.context);
        scene.panel.update(staying(), { screen: 'after' });
        linkButton(scene.element).click();
        assert.equal(scene.element.children[3].children[0]._text, 'Message the hosts');
        scene.element.children[3].children.find((node) => node._text === TEXTS.messages_problem).click();
        await scene.timers.advance(0);
        assert.equal(scene.sent[0].roundId, ROUND, 'the hosts of the next round said nothing yet');

        linkButton(scene.element).click();
        assert.equal(scene.element.children[3].children[0]._text, 'Message the hosts · Pairs');
        scene.element.children[3].children.find((node) => node._text === TEXTS.messages_problem).click();
        await scene.timers.advance(MIN_BETWEEN_READS_MS + SPREAD_MS);
        assert.equal(scene.sent[1].roundId, ROUND_2);
        assert.equal(scene.element.children[2]._text, TEXTS.messages_seen, 'what became of it is read of both rounds');
    },

    'the server is at the next round before the page: asked again as that round is read, nothing is missed': async () => {
        const scene = setUp({ answers: [ofNext([message(2)])] });
        scene.panel.mount(scene.element, scene.context);
        scene.panel.update(staying(), { screen: 'after' });
        await scene.timers.advance(0);
        scene.queue.push({ roundId: ROUND_2, messages: [], more: false, mine: [] }, { roundId: ROUND_2, messages: [message(3, 'Ten minutes')], more: false, mine: [] });
        scene.panel.received({ type: 'online.message', roundId: ROUND_2 });
        await scene.timers.advance(3 * MIN_BETWEEN_READS_MS);
        assert.deepEqual(scene.reads.at(-1), { at: scene.reads.at(-1).at, after: message(2).id });
        assert.equal(scene.reads.length, 3);
        assert.deepEqual(shownTexts(scene.element), ['Ten minutes']);
    },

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
        const again = historyButton(first.element, 1);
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
        assert.deepEqual(allShownTexts(scene.element), ['Message 4', 'Message 3', 'Message 2'], `the last ${HISTORY} not answered, newest first`);
        okButton(scene.element).click();
        historyButton(scene.element, HISTORY).click();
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

    "after a recorded finish no \"I'm done\" - the round still runs, the page holds the person's own time": async () => {
        const scene = setUp();
        scene.context.result = () => ({ seconds: 147, caption: 'saved' });
        scene.panel.mount(scene.element, scene.context);
        scene.panel.update(running(), { screen: 'finished' });
        linkButton(scene.element).click();
        const box = scene.element.children[3];
        assert.equal(box.open, true);
        assert.equal(box.children.find((node) => node._text?.startsWith("I'm done")), undefined, 'no second time report');
        assert.ok(box.children.find((node) => node._text === TEXTS.messages_problem), '"I have a problem" stays');
        assert.ok(box.find((node) => node.tagName === 'textarea'), 'and the text field');
        box.find((node) => node._text === TEXTS.messages_cancel).click();

        // Undone, or "Keep puzzling": back on `running` - the result painted before may still be there, the chip and
        // its time claim are exactly as before
        scene.panel.update(running(), { screen: 'running' });
        linkButton(scene.element).click();
        const done = box.children.find((node) => node._text?.startsWith("I'm done"));
        assert.equal(done?._text, "I'm done - my time is 00:12:34", 'after an undo: the chip with the time at the tap');
        done.click();
        await scene.timers.advance(0);
        assert.deepEqual(scene.sent, [{ id: scene.sent[0].id, roundId: ROUND, kind: 'done', text: null, claimedMs: STARTED_AT + 754_321 }]);
        scene.panel.unmount();
    },

    'one sheet at a time: opening "Message the hosts" closes the lounge\'s open chat': async () => {
        const scene = setUp();
        const chat = { open: true, close() { this.open = false; } };
        const asked = [];
        scene.doc.querySelectorAll = (selector) => {
            asked.push(selector);

            return selector === 'dialog.compete-lounge__box[open]' && chat.open ? [chat] : [];
        };
        scene.panel.mount(scene.element, scene.context);
        scene.panel.update(running(), { screen: 'running' });
        linkButton(scene.element).click();
        assert.equal(scene.element.children[3].open, true, 'the hosts\' sheet is open');
        assert.equal(chat.open, false, 'the chat went');
        assert.deepEqual(asked, ['dialog.compete-lounge__box[open]']);
        scene.panel.unmount();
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

    'somebody whose partner nobody confirmed reaches the hosts once their round runs - never as "I\'m done"': async () => {
        const at = STARTED_AT + 10_000;
        const timers = fakeTimers();
        const scene = setUp({ timers, nowMs: () => STARTED_AT + timers.now() });
        const state = (awaits, extra = {}) => ({ round: { id: ROUND, status: 'scheduled', startedAtMs: at, stoppedAtMs: null, awaits, ...extra } });
        scene.panel.mount(scene.element, scene.context);
        scene.panel.update(state('to_confirm'), { screen: 'not_entered' });
        assert.equal(linkButton(scene.element), null, 'before the start the page says all there is');
        await timers.advance(10_000);
        assert.ok(linkButton(scene.element), 'at the start itself');

        linkButton(scene.element).click();
        const box = scene.element.children[3];
        assert.equal(box.children.find((node) => node._text?.startsWith("I'm done")), undefined);
        // Drawn again while they write: the sheet stays
        scene.panel.update(state('to_confirm'), { screen: 'not_entered' });
        assert.equal(box.open, true);
        box.children.find((node) => node._text === TEXTS.messages_problem).click();
        await timers.advance(0);
        assert.deepEqual(scene.sent.map(({ roundId, kind, claimedMs }) => ({ roundId, kind, claimedMs })), [{ roundId: ROUND, kind: 'problem', claimedMs: at }]);

        // Really not in the round, without a partner, or over: no link
        for (const other of [state(undefined), state('nobody'), state('to_confirm', { stoppedAtMs: at })]) {
            scene.panel.update(other, { screen: 'not_entered' });
            assert.equal(linkButton(scene.element), null, JSON.stringify(other));
        }
        scene.panel.unmount();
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
        assert.ok(historyButton(scene.element, HISTORY), 'they can be read again');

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
        assert.deepEqual(allShownTexts(scene.element), ['Message 5', 'Message 4', 'Message 3'], `the newest ${HISTORY}`);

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
        historyButton(scene.element, 2).click();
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

    'the time in "I\'m done" is filled - no placeholder is ever left in a text': async () => {
        const scene = setUp({ answers: [{ roundId: ROUND, messages: [message(1), message(2)], more: false, mine: [] }] });
        scene.panel.mount(scene.element, scene.context);
        scene.panel.update(running(), { screen: 'running' });
        await scene.timers.advance(0);
        linkButton(scene.element).click();
        const box = scene.element.children[3];
        assert.ok(box.children.some((node) => node._text === "I'm done - my time is 00:12:34"));
        assert.equal(box.find((node) => node.className.includes('compete-messages__left'))._text, `${MAX_TEXT} characters left`);
        assert.ok(historyButton(scene.element, 2));
        assert.equal(moreButton(scene.element)._text, '+1 more');
        // The whole panel, every text in it
        assert.doesNotMatch(scene.element.textContent, /%/);
    },

    'a failed read is tried again (3 s, 6 s, 12 s… ≤ 20 s) with a live stream too - the missed message shows without a new signal': async () => {
        const scene = setUp({
            streamLive: true,
            answers: [
                { roundId: ROUND, messages: [], more: false, mine: [], serverNowMs: STARTED_AT },
                null,
                null,
                null,
                { roundId: ROUND, messages: [message(1, 'Pause - we restart in 5 minutes')], more: false, mine: [] },
            ],
        });
        scene.panel.mount(scene.element, scene.context);
        scene.panel.update(running(), { screen: 'running' });
        await scene.timers.advance(0);

        // The signal of the message: its read fails (the hall's Wi-Fi hiccups) - no second signal ever comes
        scene.panel.received({ type: 'online.message', roundId: ROUND });
        await scene.timers.advance(60_000);

        const spread = SPREAD_MS * 0.5;
        const signalAt = spread;
        const at = scene.reads.map((read) => read.at);
        assert.deepEqual(at.slice(0, 2), [0, MIN_BETWEEN_READS_MS], 'the signal, held to 3 s after the first read');
        assert.ok(signalAt <= at[1]);
        assert.deepEqual(
            at.slice(2, 5).map((value, i) => value - at[i + 1]),
            [FAILED_READ_RETRY_MS + spread, FAILED_READ_RETRY_MS * 2 + spread, FAILED_READ_RETRY_MS * 4 + spread],
            'again after 3 s, 6 s, 12 s (+ a spread)',
        );
        assert.deepEqual(shownTexts(scene.element), ['Pause - we restart in 5 minutes']);
        assert.equal(scene.beeps.notices, 1);
        assert.equal(scene.reads.length, 5, 'a read that worked: back to waiting for signals');
        at.slice(1).forEach((value, i) => assert.ok(value - at[i] >= MIN_BETWEEN_READS_MS, 'never closer than 3 s'));

        // Many failures: never more than 20 s apart (+ the spread), never closer than 3 s
        const down = setUp({ answers: [{ roundId: ROUND, messages: [], more: false, mine: [] }, ...Array(12).fill(null)] });
        down.panel.mount(down.element, down.context);
        down.panel.update(running(), { screen: 'running' });
        await down.timers.advance(0);
        down.panel.received({ type: 'online.message', roundId: ROUND });
        await down.timers.advance(200_000);
        const gaps = down.reads.map((read) => read.at).slice(1).map((value, i, list) => (i === 0 ? null : value - list[i - 1])).slice(1);
        assert.ok(gaps.length >= 8);
        gaps.forEach((gap) => assert.ok(gap >= MIN_BETWEEN_READS_MS && gap <= 20_000 + SPREAD_MS, `gap ${gap}`));
        assert.equal(gaps[gaps.length - 1], 20_000 + spread, 'capped at 20 s');
    },

    'the page shown again (or online again) reads what was sent meanwhile and sends the outbox': async () => {
        const storage = memoryStorage();
        const scene = setUp({
            storage,
            answers: [{ roundId: ROUND, messages: [], more: false, mine: [], serverNowMs: STARTED_AT }, { roundId: ROUND, messages: [message(1, 'Ten minutes left')], more: false, mine: [] }],
            sends: [null],
        });
        scene.panel.mount(scene.element, scene.context);
        scene.panel.update(running(), { screen: 'running' });
        await scene.timers.advance(0);
        linkButton(scene.element).click();
        scene.element.children[3].children.find((node) => node._text === TEXTS.messages_problem).click();
        await scene.timers.advance(0);
        assert.equal(JSON.parse(storage.getItem(OUTBOX_KEY + ME)).length, 1, 'kept while offline');

        // Hidden for a while: the signal was sent while the page slept - none arrives
        await scene.timers.advance(5_000);
        assert.equal(scene.reads.length, 1);
        scene.panel.resumed();
        assert.equal(scene.sent.length, 2, 'the outbox goes at once');
        await scene.timers.advance(SPREAD_MS);
        assert.equal(scene.reads.length, 2, 'read again (spread)');
        assert.deepEqual(shownTexts(scene.element), ['Ten minutes left']);
        assert.equal(JSON.parse(storage.getItem(OUTBOX_KEY + ME)).length, 0);

        // Pacing holds: a resume right after a read waits the 3 s
        scene.panel.resumed();
        await scene.timers.advance(MIN_BETWEEN_READS_MS + SPREAD_MS);
        assert.equal(scene.reads.length, 3);
        assert.equal(scene.reads[2].at - scene.reads[1].at, MIN_BETWEEN_READS_MS, 'held to 3 s after the last read');
    },

    'the stream open again after a read made without it: read once on the next tick': async () => {
        const scene = setUp({ streamLive: false, answers: [{ roundId: ROUND, messages: [], more: false, mine: [], serverNowMs: STARTED_AT }, { roundId: ROUND, messages: [message(1, 'Go!')], more: false, mine: [] }] });
        scene.panel.mount(scene.element, scene.context);
        scene.panel.update(running(), { screen: 'running' });
        await scene.timers.advance(0);
        scene.stream.live = true;
        await scene.timers.advance(WITHOUT_STREAM_MS);
        assert.equal(scene.reads.length, 2, 'the signals sent while it was down never come');
        assert.deepEqual(shownTexts(scene.element), ['Go!']);
        await scene.timers.advance(WITHOUT_STREAM_MS * 3);
        assert.equal(scene.reads.length, 2, 'then the stream again');
    },

    'the lobby keeps the hosts\' last message readable after its OK; other screens do not show it': async () => {
        const scene = setUp({ answers: [{ roundId: ROUND, messages: [message(1, 'Welcome'), message(2, 'Cameras on, please')], more: false, mine: [], serverNowMs: STARTED_AT }] });
        const waiting = { round: { id: ROUND, status: 'scheduled', startedAtMs: null, stoppedAtMs: null }, serverNowMs: STARTED_AT };
        scene.panel.mount(scene.element, scene.context);
        scene.panel.update(waiting, { screen: 'waiting' });
        await scene.timers.advance(0);

        const last = scene.element.children.find((node) => node.className.includes('compete-messages__last'));
        assert.notEqual(last, undefined);
        assert.equal(last.hidden, false);
        assert.equal(last.textContent, `${TEXTS.messages_notice_title}|Cameras on, please`);

        okButton(scene.element).click();
        assert.equal(notice(scene.element).hidden, true);
        assert.equal(last.hidden, false, 'still there to read after OK');

        scene.panel.update(running(), { screen: 'running' });
        assert.equal(last.hidden, true, 'only on the lobby');
    },

    'three messages: the newest in full, "+2 more" opens the others, OK answers all': async () => {
        const scene = setUp({ answers: [{ roundId: ROUND, messages: [message(1, 'Welcome'), message(2, 'Go!'), message(3, 'Half time')], more: false, mine: [], serverNowMs: STARTED_AT }] });
        scene.panel.mount(scene.element, scene.context);
        scene.panel.update(running(), { screen: 'running' });
        await scene.timers.advance(0);

        assert.deepEqual(shownTexts(scene.element), ['Half time']);
        const more = moreButton(scene.element);
        assert.equal(more.tagName, 'button');
        assert.equal(more._text, '+2 more');
        more.click();
        assert.deepEqual(shownTexts(scene.element), ['Half time', 'Go!', 'Welcome'], 'newest first - the newest never scrolled away');
        assert.equal(moreButton(scene.element), null);

        // A read or a state while somebody scrolls the texts: the same nodes, nothing jumps back
        const texts = notice(scene.element).children[1];
        scene.panel.update(running(), { screen: 'running' });
        scene.panel.received({ type: 'online.message', roundId: ROUND });
        await scene.timers.advance(MIN_BETWEEN_READS_MS);
        assert.equal(notice(scene.element).children[1], texts);

        okButton(scene.element).click();
        assert.equal(notice(scene.element).hidden, true);

        // The next one alone: no "+N more", and the notice starts folded again
        scene.queue.push({ roundId: ROUND, messages: [message(4, 'Ten minutes left'), message(5, 'Five minutes left')], more: false, mine: [] });
        scene.panel.received({ type: 'online.message', roundId: ROUND });
        await scene.timers.advance(MIN_BETWEEN_READS_MS);
        assert.deepEqual(shownTexts(scene.element), ['Five minutes left']);
        assert.equal(moreButton(scene.element)._text, '+1 more');

        // Opened, then another round empties the notice without OK: its next message starts folded
        moreButton(scene.element).click();
        scene.queue.push({ roundId: ROUND_2, messages: [message(7, 'Round two'), message(8, 'Round two, go')], more: false, mine: [] });
        scene.panel.update(running(ROUND_2), { screen: 'waiting' });
        await scene.timers.advance(0);
        assert.equal(notice(scene.element).hidden, true, 'a new round starts empty');
        await scene.timers.advance(MIN_BETWEEN_READS_MS + SPREAD_MS);
        assert.deepEqual(shownTexts(scene.element), ['Round two, go']);
        assert.equal(moreButton(scene.element)._text, '+1 more');
    },

    'the sheet is brought into view with its first choice focused - never the text field, once per opening': async () => {
        const scene = setUp();
        scene.panel.mount(scene.element, scene.context);
        scene.panel.update(running(), { screen: 'running' });
        await scene.timers.advance(0);
        linkButton(scene.element).click();
        const box = scene.element.children[3];

        assert.equal(scene.doc.focusedElement?._text, "I'm done - my time is 00:12:34");
        assert.deepEqual(scene.doc.focusedElement.focused, { preventScroll: true });
        assert.equal(box.scrolledInto.length, 1);
        assert.equal(box.scrolledInto[0].block, 'center', 'the notice may cover the top');
        assert.equal(box.scrolledInto[0].behavior, 'smooth');

        // Drawn again while open (a read, a state): no jump
        scene.panel.update(running(), { screen: 'running' });
        scene.panel.received({ type: 'online.message', roundId: ROUND });
        await scene.timers.advance(MIN_BETWEEN_READS_MS);
        assert.equal(box.scrolledInto.length, 1);

        // Finished: no "I'm done" - the first choice is "I have a problem"
        box.find((node) => node._text === TEXTS.messages_cancel).click();
        scene.panel.update(running(ROUND, { round: { id: ROUND, status: 'running', startedAtMs: STARTED_AT, stoppedAtMs: STARTED_AT + 1000 } }), { screen: 'timeup' });
        linkButton(scene.element).click();
        assert.notEqual(scene.doc.focusedElement?.tagName, 'textarea');
        assert.equal(box.scrolledInto.length, 2);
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
