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
    partners_by_organiser: '%round%: the organiser put you together with %names%',
    partners_not_confirmed: '%round%: with %names% - was not confirmed',
    partners_asked: '%round%: you asked to play with %names%. Your team stays as it is until the organiser answers.',
    partners_team_name: 'Your team is called %name%.',
};
const line = (state, names = '', roundId = 'pairs', round = 'Pairs') => ({ roundId, round, state, names });

function setUp({ first = [], answers = [], live = true, random = () => 0.5 } = {}) {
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
    let refreshes = 0;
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
        refresh: () => { refreshes += 1; },
    };

    return {
        panel: createPartnersPanel({ readerOptions: { now: timers.now, random, timers } }),
        element, context, timers,
        reads: () => reads,
        refreshes: () => refreshes,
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

    'what changed here changes the page too: the state is asked for once, never for the same answer': async () => {
        const scene = setUp({ first: [line('to_confirm', 'Sam')], answers: [[line('to_confirm', 'Sam')], [line('with', 'Sam Double')], [line('with', 'Sam Double')]] });
        scene.panel.mount(scene.element, scene.context);
        await scene.timers.advance(0);
        assert.equal(scene.refreshes(), 0, 'what came with the page is what the state says');

        for (let i = 0; i < 3; i++) {
            scene.panel.received({ type: PEOPLE_MESSAGE });
            await scene.timers.advance(MIN_BETWEEN_READS_MS + SPREAD_MS);
        }

        assert.equal(scene.refreshes(), 1);
        scene.panel.unmount();
    },

    'a round that begins takes "in with" and "no partner" away, "will confirm" stays until it is over - and a reset brings them back': async () => {
        const said = [line('to_confirm', 'Sam'), line('with', 'Cleo', 'trios', 'Trios'), line('nobody', '', 'teams', 'Teams')];
        const waiting = 'Pairs: with Sam - the organiser will confirm';
        const scene = setUp({ first: said, answers: [said] });
        scene.panel.mount(scene.element, scene.context);
        scene.panel.update({ round: { id: 'solo', startedAtMs: null } });
        await scene.timers.advance(MIN_BETWEEN_READS_MS);
        const before = scene.reads();

        // Other rounds of the event: scheduled in ten seconds, the pairs' with a time limit of a minute
        const at = scene.timers.now() + 10_000;
        scene.panel.received({ roundId: 'PAIRS', status: 'scheduled', startedAtMs: at, minutesLimit: 1 });
        scene.panel.received({ roundId: 'trios', status: 'scheduled', startedAtMs: at });
        await scene.timers.advance(9_000);
        assert.equal(scene.texts().length, 3);
        await scene.timers.advance(1_000);
        assert.deepEqual(scene.texts(), [waiting, 'Teams: no partner yet.'], 'a host may still say yes');
        // The round on the page, known from its state
        scene.panel.update({ round: { id: 'teams', startedAtMs: scene.timers.now() - 1 } });
        assert.deepEqual(scene.texts(), [waiting]);
        await scene.timers.advance(59_999);
        assert.deepEqual(scene.texts(), [waiting]);
        await scene.timers.advance(1);
        assert.deepEqual(scene.texts(), ['Pairs: with Sam - was not confirmed'], 'over: the line stays and says how it ended');
        assert.equal(scene.reads(), before, 'nobody asks the server for it');
        assert.equal(scene.refreshes(), 0, 'the page is about another round');

        scene.panel.received({ roundId: 'pairs', status: null, startedAtMs: null });
        await scene.timers.advance(MIN_BETWEEN_READS_MS + SPREAD_MS);
        assert.deepEqual(scene.texts(), [waiting]);
        assert.equal(scene.reads(), before + 1);
        scene.panel.unmount();
    },

    'the round the page waits in ends unanswered, by its limit or by a host: the page asks once what comes next': async () => {
        const scene = setUp({ first: [line('to_confirm', 'Sam')], answers: [[line('to_confirm', 'Sam')]] });
        scene.panel.mount(scene.element, scene.context);
        scene.panel.update({ round: { id: 'pairs', startedAtMs: 0, minutesLimit: 1 } });
        await scene.timers.advance(59_999);
        assert.equal(scene.refreshes(), 0);
        await scene.timers.advance(1);
        assert.equal(scene.refreshes(), 1);
        scene.panel.update({ round: { id: 'pairs', startedAtMs: 0, minutesLimit: 1 } });
        scene.panel.received({ roundId: 'pairs', startedAtMs: 0, minutesLimit: 1, stoppedAtMs: 60_000 });
        assert.equal(scene.refreshes(), 1);
        assert.deepEqual(scene.texts(), ['Pairs: with Sam - was not confirmed']);
        // The page's own words say it too, but not whom they had named
        scene.panel.update({ round: { id: 'pairs', startedAtMs: 0, minutesLimit: 1, notConfirmed: true } });
        assert.deepEqual(scene.texts(), ['Pairs: with Sam - was not confirmed']);
        scene.panel.unmount();

        const stopped = setUp({ first: [line('to_confirm', 'Sam')], answers: [[line('to_confirm', 'Sam')]] });
        stopped.panel.mount(stopped.element, stopped.context);
        stopped.panel.update({ round: { id: 'pairs', startedAtMs: 0, minutesLimit: 60 } });
        await stopped.timers.advance(5_000);
        stopped.panel.received({ roundId: 'pairs', startedAtMs: 0, minutesLimit: 60, stoppedAtMs: 5_000 });
        assert.deepEqual([stopped.texts(), stopped.refreshes()], [['Pairs: with Sam - was not confirmed'], 1]);
        stopped.panel.unmount();
    },

    'who plays already and asked for somebody else: "will confirm" goes with the start, the organiser\'s pair is said until then': async () => {
        const said = [line('to_confirm', 'Jana'), line('by_organiser', 'Nora', 'teams', 'Teams'), line('not_confirmed', 'Ivo', 'trios', 'Trios')];
        const ended = 'Trios: with Ivo - was not confirmed';
        const scene = setUp({ first: said, answers: [said] });
        scene.panel.mount(scene.element, scene.context);
        scene.panel.update({ round: { id: 'pairs', startedAtMs: null }, entry: { id: 'e' } });
        assert.deepEqual(scene.texts(), ['Pairs: with Jana - the organiser will confirm', 'Teams: the organiser put you together with Nora', ended]);
        scene.panel.update({ round: { id: 'teams', startedAtMs: null }, entry: { id: 'e' } });
        assert.ok(scene.texts().includes('Teams: the organiser put you together with Nora'), 'on its own round too: they typed somebody else');
        scene.panel.received({ roundId: 'teams', status: 'running', startedAtMs: scene.timers.now() });
        scene.panel.update({ round: { id: 'pairs', startedAtMs: scene.timers.now(), minutesLimit: 1 }, entry: { id: 'e' } });
        assert.deepEqual(scene.texts(), [ended]);
        await scene.timers.advance(60_000);
        assert.deepEqual([scene.texts(), scene.refreshes()], [[ended], 0], 'they played: nothing was left unconfirmed');
        scene.panel.unmount();
    },

    'who is in a pair on the page and asked for somebody else reads one question that waits, not a second partner': async () => {
        const said = [line('to_confirm', 'Jana')];
        const scene = setUp({ first: said, answers: [said] });
        const asked = 'Pairs: you asked to play with Jana. Your team stays as it is until the organiser answers.';
        const plain = 'Pairs: with Jana - the organiser will confirm';
        scene.panel.mount(scene.element, scene.context);
        const round = { id: 'pairs', startedAtMs: null };
        scene.panel.update({ round, entry: { id: 'e' }, team: { name: 'Gus and Hilda', members: ['Gus', 'Hilda'] } });
        assert.deepEqual(scene.texts(), [asked]);
        // A pair of one so far: nobody stands in the team box beside them
        scene.panel.update({ round, entry: { id: 'e' }, team: { name: 'Gus', members: ['Gus'] } });
        assert.deepEqual(scene.texts(), [plain]);
        // In the round with nobody, and while the page is about another round: no second partner stands there
        scene.panel.update({ round, entry: { id: 'e' }, team: null });
        assert.deepEqual(scene.texts(), [plain]);
        scene.panel.update({ round: { id: 'solo', startedAtMs: null }, entry: { id: 'e' }, team: null });
        assert.deepEqual(scene.texts(), [plain]);
        scene.panel.unmount();
    },

    'who typed another team name reads which one the team has, on its own round too': async () => {
        const said = [{ ...line('with', 'Arthur'), teamName: 'The <b>Corner' }, line('with', 'Cleo', 'teams', 'Teams')];
        const scene = setUp({ first: said, answers: [said] });
        scene.panel.mount(scene.element, scene.context);
        assert.deepEqual(scene.texts(), ['Pairs: you are in with Arthur', 'Your team is called The <b>Corner.', 'Teams: you are in with Cleo']);
        scene.panel.update({ round: { id: 'pairs', startedAtMs: null }, entry: { id: 'e' }, team: { name: 'The <b>Corner', members: [] } });
        assert.deepEqual(scene.texts(), ['Your team is called The <b>Corner.', 'Teams: you are in with Cleo']);
        scene.panel.update({ round: { id: 'pairs', startedAtMs: scene.timers.now() }, entry: { id: 'e' } });
        assert.deepEqual(scene.texts(), ['Teams: you are in with Cleo'], 'gone with the start');
        scene.panel.unmount();
    },

    'the page back after a pause shows no line again before the answer, and knows of a reset it missed': async () => {
        const scene = setUp({ first: [line('nobody')], answers: [[line('nobody')]] });
        scene.panel.mount(scene.element, scene.context);
        await scene.timers.advance(MIN_BETWEEN_READS_MS);
        scene.panel.received({ roundId: 'pairs', status: 'running', startedAtMs: scene.timers.now() });
        assert.deepEqual(scene.texts(), []);

        scene.panel.resumed();
        scene.panel.update({ round: { id: 'solo', startedAtMs: null } });
        assert.deepEqual(scene.texts(), [], 'no blink');
        await scene.timers.advance(MIN_BETWEEN_READS_MS + SPREAD_MS);
        assert.deepEqual(scene.texts(), ['Pairs: no partner yet.'], 'the server says it is to come again');
        scene.panel.unmount();
    },

    'a rush of check-ins: signals are merged to a read every three seconds, and a hall spreads its reads': async () => {
        const answer = [line('to_confirm', 'Sam')];
        const scene = setUp({ first: answer, answers: [answer] });
        scene.panel.mount(scene.element, scene.context);
        await scene.timers.advance(MIN_BETWEEN_READS_MS);
        const before = scene.reads();

        // Ten signals a second for half a minute
        for (let i = 0; i < 300; i++) {
            scene.panel.received({ type: PEOPLE_MESSAGE });
            await scene.timers.advance(100);
        }

        assert.ok(scene.reads() - before <= 30_000 / MIN_BETWEEN_READS_MS, `${scene.reads() - before} reads`);
        assert.equal(scene.draws(), 1);
        scene.panel.unmount();

        // One signal, 150 pages: nobody asks at once, everybody within the spread
        const hall = Array.from({ length: 150 }, (_, i) => setUp({ first: answer, answers: [answer], random: () => i / 150 }));

        for (const page of hall) {
            page.panel.mount(page.element, page.context);
            await page.timers.advance(MIN_BETWEEN_READS_MS);
            page.panel.received({ type: PEOPLE_MESSAGE });
        }

        const readAfter = async (ms) => {
            await Promise.all(hall.map((page) => page.timers.advance(ms)));

            return hall.filter((page) => page.reads() === 2).length;
        };
        const half = await readAfter(SPREAD_MS / 2);
        assert.ok(half > 60 && half < 90, `${half} of 150 after half the spread`);
        assert.equal(await readAfter(SPREAD_MS / 2), 150);
        hall.forEach((page) => page.panel.unmount());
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
