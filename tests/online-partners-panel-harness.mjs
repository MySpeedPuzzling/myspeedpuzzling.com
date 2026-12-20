// Runs the partners' lines of the compete page (assets/online/partners_panel.js, venue-parts.md §9) through its scenarios
// and prints {scenario: "ok" | error} as JSON - tests/OnlinePartnersPanelScriptTest.php asserts every one is "ok".
// Pure: fake element, fake timers.

import assert from 'node:assert/strict';
import { createPartnersPanel, partnersOf, SCREENS } from '../assets/online/partners_panel.js';
import { PEOPLE_MESSAGE } from '../assets/online/people.js';
import { MIN_BETWEEN_READS_MS, SPREAD_MS, WITHOUT_STREAM_MS } from '../assets/online/paced_reader.js';
import { fill } from '../assets/online/compete_flow.js';
import { registeredPanels } from '../assets/online/panels.js';

async function flush() {
    for (let i = 0; i < 10; i++) {
        await Promise.resolve();
    }
}

function fakeTimers() {
    let now = 0;
    let next = 1;
    const tasks = new Map();

    return {
        now: () => now,
        set: (task, ms) => {
            tasks.set(next, { at: now + Math.max(0, ms), task });

            return next++;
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

const TEXTS = {
    partners_with: '%round%: you are in with %names%',
    partners_to_confirm: '%round%: with %names% - the organiser will confirm',
    partners_nobody: '%round%: no partner yet.',
};
const line = (state, names = '', roundId = 'pairs', round = 'Pairs') => ({ roundId, round, state, names });

function setUp({ first = [], answers = [], live = true } = {}) {
    const timers = fakeTimers();
    const attributes = { 'data-compete-partners': JSON.stringify(first) };
    const stream = { live };
    let draws = 0;
    const doc = { createElement: () => ({ textContent: '', className: '', setAttribute() {}, set innerHTML(value) { throw new Error(`innerHTML ${value}`); } }) };
    const element = {
        ownerDocument: doc,
        children: [],
        getAttribute: (name) => attributes[name] ?? null,
        setAttribute: (name, value) => { attributes[name] = value; },
        replaceChildren(...nodes) { draws += 1; this.children = nodes; },
    };
    let reads = 0;
    const context = {
        api: {
            partners: async () => {
                reads += 1;
                const answer = answers.length > 1 ? answers.shift() : answers[0];

                return answer === undefined || answer === null ? { kind: 'offline' } : { kind: 'ok', data: { partners: answer } };
            },
        },
        t: (key, params) => fill(TEXTS[key], params),
        streamLive: () => stream.live,
    };

    return {
        panel: createPartnersPanel({ readerOptions: { now: timers.now, random: () => 0.5, timers } }),
        element, context, timers,
        reads: () => reads,
        draws: () => draws,
        texts: () => element.children.map((node) => node.textContent),
    };
}

const scenarios = {
    'the lines stand there at once, and the same answer draws nothing again': async () => {
        const first = [line('to_confirm', 'Sam <b>Double')];
        const scene = setUp({ first, answers: [first] });
        scene.panel.mount(scene.element, scene.context);
        assert.deepEqual(scene.texts(), ['Pairs: with Sam <b>Double - the organiser will confirm']);
        scene.panel.update({ round: { id: 'solo' } });
        await scene.timers.advance(0);
        assert.equal(scene.reads(), 1);
        assert.equal(scene.draws(), 1, 'no blink');
        scene.panel.unmount();
        assert.equal(scene.element.children.length, 0);
    },

    'a host answered: the line changes by itself, with a yes and with a no': async () => {
        for (const [answer, text] of [[line('with', 'Sam Double'), 'Pairs: you are in with Sam Double'], [line('nobody'), 'Pairs: no partner yet.']]) {
            const scene = setUp({ first: [line('to_confirm', 'Sam')], answers: [[line('to_confirm', 'Sam')], [answer]] });
            scene.panel.mount(scene.element, scene.context);
            await scene.timers.advance(0);
            scene.panel.received({ type: 'online.board' });
            scene.panel.received({ type: PEOPLE_MESSAGE });
            await scene.timers.advance(MIN_BETWEEN_READS_MS + SPREAD_MS);
            assert.equal(scene.reads(), 2, 'one signal, one read');
            assert.deepEqual(scene.texts(), [text]);
            scene.panel.unmount();
        }
    },

    'the round on the page shows its pair itself - never that it waits': async () => {
        const first = [line('with', 'Ben'), line('to_confirm', 'Wren'), line('with', 'Cleo', 'teams', 'Teams')];
        const scene = setUp({ first, answers: [first] });
        scene.panel.mount(scene.element, scene.context);
        scene.panel.update({ round: { id: 'pairs' } });
        assert.deepEqual(scene.texts(), ['Pairs: with Wren - the organiser will confirm', 'Teams: you are in with Cleo']);
        scene.panel.update({ round: null });
        assert.equal(scene.texts().length, 3);
        scene.panel.unmount();
    },

    'no stream: every 20 s; a failed read keeps the lines; another screen keeps the newest': async () => {
        const scene = setUp({ first: [line('to_confirm', 'Sam')], answers: [null, [line('with', 'Sam Double')]], live: false });
        scene.panel.mount(scene.element, scene.context);
        await scene.timers.advance(0);
        assert.deepEqual(scene.texts(), ['Pairs: with Sam - the organiser will confirm']);
        await scene.timers.advance(WITHOUT_STREAM_MS);
        assert.deepEqual(scene.texts(), ['Pairs: you are in with Sam Double']);
        scene.panel.unmount();
        scene.panel.mount(scene.element, scene.context);
        assert.deepEqual(scene.texts(), ['Pairs: you are in with Sam Double'], 'not what came with the page');
        scene.panel.unmount();
    },

    'only between rounds, registered, and anything unknown is dropped': async () => {
        for (const screen of ['countdown', 'running', 'timeup', 'practice', 'dead_link']) {
            assert.ok(!SCREENS.includes(screen), screen);
        }
        for (const screen of ['welcome', 'waiting', 'not_entered']) {
            assert.ok(SCREENS.includes(screen), screen);
        }
        assert.ok(registeredPanels().list().some((panel) => panel.name === 'partners'));
        assert.deepEqual(partnersOf([null, { state: 'with' }, line('constructor'), line('nobody')]), [line('nobody')]);
        assert.deepEqual(partnersOf('x'), []);
    },
};

const results = {};

for (const [name, run] of Object.entries(scenarios)) {
    try {
        await run();
        results[name] = 'ok';
    } catch (error) {
        results[name] = String(error?.message ?? error);
    }
}

process.stdout.write(JSON.stringify(results));
