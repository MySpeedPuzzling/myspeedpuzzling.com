// Runs the winner's card (assets/online/winner_panel.js, venue-parts.md §6) through its scenarios and prints
// {scenario: "ok" | error} as JSON - tests/OnlineWinnerPanelScriptTest.php asserts every one is "ok": nothing at all
// without a win, "You won! Choose your prize" with the prizes left as buttons, the turn of earlier winners, "A giveaway by
// {organisation}" filled (no % left), a choice posted once with the win's ids, `gone` and a lost connection said in its
// own line with the buttons kept, the organiser's preview never posting, typed text as text only, the paced reads (the
// `online.giveaway` signal, 20 s without a stream), drawn again only when the answer changed, the Apple sentence only
// when the texts carry it, the screens it stands on. Pure: fake document, fake timers.

import assert from 'node:assert/strict';
import { createWinnerPanel, GIVEAWAY_MESSAGE, SCREENS, winsOf } from '../assets/online/winner_panel.js';
import { MIN_BETWEEN_READS_MS, SPREAD_MS, WITHOUT_STREAM_MS } from '../assets/online/paced_reader.js';
import { fill } from '../assets/online/compete_flow.js';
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

const TEXTS = {
    winner_title: 'You won! Choose your prize',
    winner_title_chosen: 'You won!',
    winner_by: 'A giveaway by %organization%',
    winner_by_organisers: 'A giveaway by the organisers',
    winner_choose: 'Tap the prize you want:',
    winner_your_prize: 'Your prize: %prize%',
    winner_prize_gone: '%prize% (gone)',
    winner_waiting: { message: '1 winner drawn before you chooses first.|%count% winners drawn before you choose first.', locale: 'en' },
    winner_saving: 'Saving your choice…',
    winner_offline: 'Choosing needs the network. Check your connection and tap again.',
    winner_refused: 'That did not work. Look at the prizes again.',
    winner_refused_gone: 'Somebody took the last one a moment earlier. Choose another prize.',
    winner_preview: "This is the organiser's preview - nothing is chosen.",
    winner_apple: '',
};

const unfilled = (text) => {
    assert.doesNotMatch(String(text), /%\w+%/, `a placeholder left in "${text}"`);

    return text;
};

const WIN = '0190a000-0000-7000-8000-000000000a01';
const PRIZE_A = '0190a000-0000-7000-8000-000000000b01';
const PRIZE_B = '0190a000-0000-7000-8000-000000000b02';
const win = (extra = {}) => ({
    winnerId: WIN,
    giveawayId: '0190a000-0000-7000-8000-000000000c01',
    title: 'Spring <b>giveaway</b>',
    by: 'Puzzle Club',
    chosen: null,
    mayChoose: true,
    waitingFor: 0,
    prizes: [{ id: PRIZE_A, name: 'A 1000-piece puzzle', left: 1 }, { id: PRIZE_B, name: 'A mug', left: 0 }],
    ...extra,
});

function setUp({ answers = [], chooses = [], streamLive = true, preview = false, texts = TEXTS } = {}) {
    const timers = fakeTimers();
    const doc = fakeDocument();
    const element = fakeElement(doc, 'div');
    const stream = { live: streamLive };
    const reads = [];
    const posted = [];
    const queue = [...answers];
    const chooseQueue = [...chooses];
    const real = panelTexts(texts, () => ({}), { fill, choose: chooseTranslation });
    const panel = createWinnerPanel({ readerOptions: { now: timers.now, random: () => 0.5, timers } });
    const context = {
        api: {
            giveaways: async () => {
                reads.push(timers.now());
                const next = queue.length > 0 ? queue.shift() : { wins: [] };

                return next === null ? { kind: 'offline' } : { kind: 'ok', data: next };
            },
            chooseGiveawayPrize: async (body) => {
                posted.push(body);
                const next = chooseQueue.length > 0 ? chooseQueue.shift() : { chosen: true, wins: [] };

                return next === null ? { kind: 'offline' } : { kind: 'ok', data: next };
            },
        },
        t: (key, params) => unfilled(real.t(key, params)),
        tc: (key, count, params) => unfilled(real.tc(key, count, params)),
        participantId: 'p-own',
        preview,
        streamLive: () => stream.live,
    };

    return { panel, element, context, reads, posted, timers, stream };
}

const all = (node, found = []) => {
    found.push(node);
    node.children.forEach((child) => all(child, found));

    return found;
};
const byClass = (element, name) => all(element).filter((node) => node.className.split(' ').includes(name));
const one = (element, name) => byClass(element, name)[0] ?? null;

const scenarios = {
    'nothing at all without a win - and only on the calm screens': async () => {
        const scene = setUp();
        scene.panel.mount(scene.element, scene.context);
        await scene.timers.advance(0);
        assert.equal(scene.reads.length, 1, 'read at once');
        assert.equal(scene.element.children.length, 0);
        for (const screen of ['countdown', 'running', 'timeup', 'practice', 'dead_link']) {
            assert.ok(!SCREENS.includes(screen), `never on ${screen}`);
        }
        for (const screen of ['welcome', 'waiting', 'finished', 'after', 'no_round']) {
            assert.ok(SCREENS.includes(screen), screen);
        }
        assert.ok(registeredPanels().list().some((panel) => panel.name === 'winner'), 'registered by its module');
        scene.panel.unmount();
    },

    'a win: the card, the giveaway by its organisation, the prizes left as buttons, typed text as text': async () => {
        const scene = setUp({ answers: [{ wins: [win()] }] });
        scene.panel.mount(scene.element, scene.context);
        await scene.timers.advance(0);
        assert.equal(one(scene.element, 'compete-winner__title')._text, 'You won! Choose your prize');
        assert.equal(one(scene.element, 'compete-winner__giveaway')._text, 'Spring <b>giveaway</b>', 'as text, never markup');
        assert.equal(one(scene.element, 'compete-winner__by')._text, 'A giveaway by Puzzle Club');
        const buttons = byClass(scene.element, 'compete-winner__prize');
        assert.deepEqual(buttons.map((button) => button._text), ['A 1000-piece puzzle', 'A mug (gone)']);
        assert.deepEqual(buttons.map((button) => button.disabled === true), [false, true]);
        assert.equal(one(scene.element, 'compete-winner__apple'), null, 'no Apple sentence outside the iOS app');
        scene.panel.unmount();
        assert.equal(scene.element.children.length, 0);
    },

    'without an organisation: "A giveaway by the organisers"; the Apple sentence when the texts carry it': async () => {
        const scene = setUp({ answers: [{ wins: [win({ by: null })] }], texts: { ...TEXTS, winner_apple: 'Apple is not a sponsor of this giveaway.' } });
        scene.panel.mount(scene.element, scene.context);
        await scene.timers.advance(0);
        assert.equal(one(scene.element, 'compete-winner__by')._text, 'A giveaway by the organisers');
        assert.equal(one(scene.element, 'compete-winner__apple')._text, 'Apple is not a sponsor of this giveaway.');
        scene.panel.unmount();
    },

    'earlier winners choose first: no buttons, how many wait, in plural': async () => {
        for (const [count, line] of [[1, '1 winner drawn before you chooses first.'], [3, '3 winners drawn before you choose first.']]) {
            const scene = setUp({ answers: [{ wins: [win({ mayChoose: false, waitingFor: count })] }] });
            scene.panel.mount(scene.element, scene.context);
            await scene.timers.advance(0);
            assert.equal(byClass(scene.element, 'compete-winner__prize').length, 0);
            assert.equal(one(scene.element, 'compete-winner__wait')._text, line);
            scene.panel.unmount();
        }
    },

    'a tap chooses once with the win\'s ids; the answer\'s wins are shown': async () => {
        const chosen = win({ chosen: 'A 1000-piece puzzle', mayChoose: false, prizes: [] });
        const scene = setUp({ answers: [{ wins: [win()] }], chooses: [{ chosen: true, wins: [chosen] }] });
        scene.panel.mount(scene.element, scene.context);
        await scene.timers.advance(0);
        const button = byClass(scene.element, 'compete-winner__prize')[0];
        button.click();
        button.click();
        await scene.timers.advance(0);
        assert.deepEqual(scene.posted, [{ winnerId: WIN, prizeId: PRIZE_A }], 'one request, never two');
        assert.equal(one(scene.element, 'compete-winner__title')._text, 'You won!');
        assert.equal(one(scene.element, 'compete-winner__chosen')._text, 'Your prize: A 1000-piece puzzle');
        assert.equal(byClass(scene.element, 'compete-winner__prize').length, 0);
        scene.panel.unmount();
    },

    'the last piece taken a moment earlier: said in its own line, the rest offered': async () => {
        const after = win({ prizes: [{ id: PRIZE_A, name: 'A 1000-piece puzzle', left: 0 }, { id: PRIZE_B, name: 'A mug', left: 2 }] });
        const scene = setUp({ answers: [{ wins: [win()] }], chooses: [{ chosen: false, refused: 'gone', wins: [after] }] });
        scene.panel.mount(scene.element, scene.context);
        await scene.timers.advance(0);
        byClass(scene.element, 'compete-winner__prize')[0].click();
        await scene.timers.advance(0);
        assert.equal(one(scene.element, 'compete-winner__note')._text, 'Somebody took the last one a moment earlier. Choose another prize.');
        assert.equal(one(scene.element, 'compete-winner__note').getAttribute('role'), 'status');
        assert.deepEqual(byClass(scene.element, 'compete-winner__prize').map((button) => [button._text, button.disabled === true]), [['A 1000-piece puzzle (gone)', true], ['A mug', false]]);
        scene.panel.unmount();
    },

    'told "gone", then a host chose for them: "Your prize" alone, the stale note is not shown with it': async () => {
        const after = win({ prizes: [{ id: PRIZE_A, name: 'A 1000-piece puzzle', left: 0 }, { id: PRIZE_B, name: 'A mug', left: 2 }] });
        const hostChose = win({ chosen: 'A mug', mayChoose: false, prizes: [] });
        const scene = setUp({ answers: [{ wins: [win()] }, { wins: [hostChose] }], chooses: [{ chosen: false, refused: 'gone', wins: [after] }] });
        scene.panel.mount(scene.element, scene.context);
        await scene.timers.advance(0);
        byClass(scene.element, 'compete-winner__prize')[0].click();
        await scene.timers.advance(0);
        assert.equal(byClass(scene.element, 'compete-winner__note').length, 1, 'told first');
        scene.panel.received({ type: GIVEAWAY_MESSAGE });
        await scene.timers.advance(MIN_BETWEEN_READS_MS + SPREAD_MS);
        assert.equal(one(scene.element, 'compete-winner__chosen')._text, 'Your prize: A mug');
        assert.deepEqual(byClass(scene.element, 'compete-winner__note'), [], 'no "Somebody took the last one" beside the prize');
        scene.panel.unmount();
    },

    'no network: "Choosing needs the network", the buttons stay for another tap': async () => {
        const scene = setUp({ answers: [{ wins: [win()] }], chooses: [null, { chosen: true, wins: [] }] });
        scene.panel.mount(scene.element, scene.context);
        await scene.timers.advance(0);
        byClass(scene.element, 'compete-winner__prize')[0].click();
        await scene.timers.advance(0);
        assert.equal(one(scene.element, 'compete-winner__note')._text, TEXTS.winner_offline);
        const again = byClass(scene.element, 'compete-winner__prize')[0];
        assert.notEqual(again.disabled, true);
        again.click();
        await scene.timers.advance(0);
        assert.equal(scene.posted.length, 2);
        scene.panel.unmount();
    },

    'the organiser\'s preview never chooses': async () => {
        const scene = setUp({ answers: [{ wins: [win()] }], preview: true });
        scene.panel.mount(scene.element, scene.context);
        await scene.timers.advance(0);
        byClass(scene.element, 'compete-winner__prize')[0].click();
        await scene.timers.advance(0);
        assert.equal(scene.posted.length, 0);
        assert.equal(one(scene.element, 'compete-winner__note')._text, TEXTS.winner_preview);
        scene.panel.unmount();
    },

    'reads: the signal spread and paced, 20 s without a stream, nothing after unmount; the same answer draws nothing': async () => {
        const scene = setUp({ answers: [{ wins: [win()] }, { wins: [win()] }, { wins: [win()] }], streamLive: true });
        scene.panel.mount(scene.element, scene.context);
        await scene.timers.advance(0);
        const card = scene.element.children[0];
        scene.panel.received({ type: 'online.message' });
        scene.panel.received({ type: 'something.else' });
        await scene.timers.advance(MIN_BETWEEN_READS_MS + SPREAD_MS);
        assert.equal(scene.reads.length, 1, 'only its own signal reads');
        scene.panel.received({ type: GIVEAWAY_MESSAGE, roundId: 'r' });
        await scene.timers.advance(MIN_BETWEEN_READS_MS + SPREAD_MS);
        assert.equal(scene.reads.length, 2);
        assert.equal(scene.element.children[0], card, 'the same wins: not drawn again (no blink)');
        scene.stream.live = false;
        await scene.timers.advance(WITHOUT_STREAM_MS + SPREAD_MS);
        assert.ok(scene.reads.length >= 3, 'every 20 s without a stream');
        scene.panel.unmount();
        const before = scene.reads.length;
        await scene.timers.advance(WITHOUT_STREAM_MS * 3);
        assert.equal(scene.reads.length, before);
    },

    'winsOf() drops what is not a win': async () => {
        assert.deepEqual(winsOf(null), []);
        assert.deepEqual(winsOf({ wins: [{ title: 'no id' }, null, 'x'] }), []);
        assert.equal(winsOf({ wins: [win({ waitingFor: -2, prizes: [{ id: 1 }, { id: 'p', name: 'Ok', left: 'x' }] })] })[0].prizes.length, 1);
        assert.equal(winsOf({ wins: [win({ waitingFor: -2 })] })[0].waitingFor, 0);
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
