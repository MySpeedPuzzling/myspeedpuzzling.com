// Runs the compete page's panel seam (assets/online/panels.js, venue-parts.md §0) through its scenarios and prints
// {scenario: "ok" | error} as JSON - tests/OnlinePanelsScriptTest.php asserts every one is "ok": screen gating, the
// order of mount / update / unmount, a throwing panel that stops nothing else, unmount on a screen change and when the
// page goes, and what register() refuses. Pure: fake elements ({hidden}), no DOM, no timers.

import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import {
    createPanelHost,
    createRegistry,
    PANEL_TEXTS_ATTRIBUTE,
    panelTexts,
    readPanelTexts,
    registeredPanels,
    SCREENS,
} from '../assets/online/panels.js';
import { fill } from '../assets/online/compete_flow.js';
import { chooseTranslation } from '../assets/translation_choice.js';
import examplePanel from './fixtures/compete-panels/example_panel.js';

const CONTEXT = Object.freeze({ marker: 'context' });

/**
 * A panel that writes every call into `log` as "<name>.<call>[:<state.v>:<screen>]"; `throws` = {mount|update|unmount:
 * true} makes that call throw, `rejects` makes it return a rejected promise.
 */
function panel(name, screens, log, { throws = {}, rejects = {} } = {}) {
    const run = (call, entry) => {
        log.push(entry);

        if (throws[call]) {
            throw new Error(`${name} ${call} broke`);
        }

        return rejects[call] ? Promise.reject(new Error(`${name} ${call} rejected`)) : undefined;
    };

    return {
        name,
        screens,
        mount(element, context) {
            assert.equal(context, CONTEXT);
            assert.equal(element.name, name);

            return run('mount', `${name}.mount`);
        },
        update(state, { screen }) {
            return run('update', `${name}.update:${state?.v ?? '-'}:${screen}`);
        },
        unmount() {
            return run('unmount', `${name}.unmount`);
        },
    };
}

function setUp(names, { missing = [] } = {}) {
    const registry = createRegistry();
    const elements = new Map(names.filter((name) => !missing.includes(name)).map((name) => [name, { name, hidden: true }]));
    const reports = [];
    const host = createPanelHost({
        registry,
        element: (name) => elements.get(name) ?? null,
        context: () => CONTEXT,
        report: (error, where) => reports.push(`${where.panel}.${where.phase}: ${error.message}`),
    });

    return { registry, elements, reports, host };
}

const flush = () => new Promise((resolve) => setImmediate(resolve));

/**
 * A panel whose mount() returns a promise the scenario settles (`mounts`: one {resolve, reject} per call) - as a part's
 * panel that loads its heavy parts with import() inside mount()
 */
function asyncPanel(name, screens, log) {
    const mounts = [];
    const base = panel(name, screens, log);

    return {
        mounts,
        panel: {
            ...base,
            mount(element, context) {
                base.mount(element, context);

                return new Promise((resolve, reject) => mounts.push({ resolve, reject }));
            },
            received(data) {
                log.push(`${name}.received:${data.type}`);
            },
        },
    };
}

const scenarios = {
    'a panel with applies() stays away while the state has nothing for it': () => {
        const log = [];
        const { registry, elements, host, reports } = setUp(['lounge', 'broken']);
        registry.register({ ...panel('lounge', ['welcome'], log), applies: (screen, state) => state.earlierRounds === true });
        registry.register({ ...panel('broken', ['welcome'], log), applies: () => { throw new Error('asked'); } });

        host.sync('welcome', { v: 1 });
        host.sync('welcome', { v: 1 });
        assert.deepEqual(log, []);
        assert.deepEqual(reports, ['broken.applies: asked'], 'a question that breaks is a no, told once');

        host.sync('welcome', { v: 2, earlierRounds: true });
        assert.deepEqual(log, ['lounge.mount', 'lounge.update:2:welcome']);
        assert.equal(elements.get('lounge').hidden, false);

        host.sync('welcome', { v: 3 });
        assert.equal(log.at(-1), 'lounge.unmount');
        assert.equal(elements.get('lounge').hidden, true);
        assert.throws(() => registry.register({ ...panel('other', ['welcome'], log), applies: true }), /applies that is not a function/);
    },

    'a panel shows only on the screens it names': () => {
        const log = [];
        const { registry, elements, host } = setUp(['board']);
        registry.register(panel('board', ['waiting', 'running'], log));
        const state = { v: 1 };

        for (const screen of ['welcome', 'checklist', 'practice', 'after']) {
            host.sync(screen, state);
        }

        assert.deepEqual(log, []);
        assert.equal(elements.get('board').hidden, true);
        assert.deepEqual(host.mounted(), []);

        host.sync('waiting', state);
        assert.deepEqual(log, ['board.mount', 'board.update:1:waiting']);
        assert.equal(elements.get('board').hidden, false);
        assert.deepEqual(host.mounted(), ['board']);
    },

    'a panel without its mount element on the page never mounts': () => {
        const log = [];
        const { registry, host, reports } = setUp(['stage', 'lounge'], { missing: ['lounge'] });
        registry.register(panel('stage', ['waiting'], log));
        registry.register(panel('lounge', ['waiting'], log));

        host.sync('waiting', { v: 1 });

        assert.deepEqual(log, ['stage.mount', 'stage.update:1:waiting']);
        assert.deepEqual(reports, []);
    },

    'mount, then update with the state, then updates on change only, then unmount': () => {
        const log = [];
        const { registry, elements, host } = setUp(['result']);
        registry.register(panel('result', ['running', 'finished', 'after'], log));
        const first = { v: 1 };
        const second = { v: 2 };

        host.sync('running', first);
        // The same frame again: nothing
        host.sync('running', first);
        host.sync('running', first);
        // A new state
        host.sync('running', second);
        // Another screen that allows it: an update with the screen, never a second mount
        host.sync('finished', second);
        host.sync('after', second);
        host.sync('after', second);
        // A screen that does not allow it
        host.sync('no_round', second);
        host.sync('no_round', { v: 3 });

        assert.deepEqual(log, [
            'result.mount',
            'result.update:1:running',
            'result.update:2:running',
            'result.update:2:finished',
            'result.update:2:after',
            'result.unmount',
        ]);
        assert.equal(elements.get('result').hidden, true);

        // Allowed again: a fresh mount with the state of then
        host.sync('running', { v: 4 });
        assert.deepEqual(log.slice(6), ['result.mount', 'result.update:4:running']);
        assert.equal(elements.get('result').hidden, false);
    },

    'on a screen change the leaving panels unmount before the coming ones mount, in the order they registered': () => {
        const log = [];
        const { registry, elements, host } = setUp(['stage', 'board', 'lounge']);
        registry.register(panel('stage', ['waiting'], log));
        registry.register(panel('board', ['waiting', 'running'], log));
        registry.register(panel('lounge', ['running'], log));
        const state = { v: 1 };

        host.sync('waiting', state);
        assert.deepEqual(log, ['stage.mount', 'stage.update:1:waiting', 'board.mount', 'board.update:1:waiting']);

        log.length = 0;
        host.sync('running', state);
        assert.deepEqual(log, ['stage.unmount', 'board.update:1:running', 'lounge.mount', 'lounge.update:1:running']);
        assert.deepEqual([elements.get('stage').hidden, elements.get('board').hidden, elements.get('lounge').hidden], [true, false, false]);
    },

    'a panel whose mount throws is reported once, stays hidden and stops nothing else': () => {
        const log = [];
        const { registry, elements, reports, host } = setUp(['stage', 'board']);
        registry.register(panel('stage', ['running', 'finished'], log, { throws: { mount: true } }));
        registry.register(panel('board', ['running', 'finished'], log));

        host.sync('running', { v: 1 });
        // render() draws 20 frames a second: no retry on every frame, no report on every frame
        host.sync('running', { v: 2 });
        host.sync('finished', { v: 2 });

        assert.deepEqual(reports, ['stage.mount: stage mount broke']);
        assert.equal(elements.get('stage').hidden, true);
        assert.equal(elements.get('board').hidden, false);
        assert.deepEqual(log, ['stage.mount', 'board.mount', 'board.update:1:running', 'board.update:2:running', 'board.update:2:finished']);
        assert.deepEqual(host.mounted(), ['board']);

        // Let go by the screen and allowed again: tried once more
        host.sync('after', { v: 2 });
        host.sync('running', { v: 2 });
        assert.deepEqual(reports, ['stage.mount: stage mount broke', 'stage.mount: stage mount broke']);
    },

    'a panel whose update or unmount throws is reported, the others still get theirs': () => {
        const log = [];
        const { registry, elements, reports, host } = setUp(['stage', 'board', 'lounge']);
        registry.register(panel('stage', ['running'], log, { throws: { update: true, unmount: true } }));
        registry.register(panel('board', ['running'], log));
        registry.register(panel('lounge', ['running'], log, { throws: { unmount: true } }));

        host.sync('running', { v: 1 });
        host.sync('running', { v: 2 });
        // Still mounted after a broken update: it is shown and gets the next state
        assert.deepEqual(host.mounted(), ['stage', 'board', 'lounge']);
        assert.deepEqual(log.filter((entry) => entry.startsWith('board.')), ['board.mount', 'board.update:1:running', 'board.update:2:running']);

        host.sync('after', { v: 2 });
        assert.deepEqual(reports, [
            'stage.update: stage update broke',
            'stage.update: stage update broke',
            'stage.unmount: stage unmount broke',
            'lounge.unmount: lounge unmount broke',
        ]);
        assert.ok(log.includes('board.unmount'));
        assert.deepEqual(host.mounted(), []);
        assert.deepEqual([...elements.values()].map((element) => element.hidden), [true, true, true]);
    },

    'a mount that rejects leaves the panel down and hidden, a rejected update is reported, a throwing report breaks nothing': async () => {
        const log = [];
        const registry = createRegistry();
        const elements = new Map(['messages', 'board', 'lounge'].map((name) => [name, { name, hidden: true }]));
        const reports = [];
        const host = createPanelHost({
            registry,
            element: (name) => elements.get(name),
            context: () => CONTEXT,
            report: (error, where) => {
                reports.push(`${where.panel}.${where.phase}`);
                throw new Error('the report broke too');
            },
        });
        registry.register(panel('messages', ['waiting', 'countdown'], log, { rejects: { mount: true } }));
        registry.register(panel('board', ['waiting', 'countdown'], log, { throws: { update: true } }));
        registry.register(panel('lounge', ['waiting', 'countdown'], log, { rejects: { update: true } }));

        assert.doesNotThrow(() => host.sync('waiting', { v: 1 }));
        await flush();

        assert.deepEqual(reports.sort(), ['board.update', 'lounge.update', 'messages.mount']);
        assert.deepEqual(host.mounted(), ['board', 'lounge']);
        assert.equal(elements.get('messages').hidden, true);

        // Down until the screen lets it go: no update, no second mount, no report on the next frames
        host.sync('waiting', { v: 2 });
        host.sync('countdown', { v: 2 });
        await flush();
        assert.deepEqual(log.filter((entry) => entry.startsWith('messages.')), ['messages.mount']);
        assert.equal(elements.get('messages').hidden, true);
        assert.equal(reports.filter((entry) => entry === 'messages.mount').length, 1);
    },

    'an async mount: hidden and without updates until it resolves, then one update with the newest state and screen': async () => {
        const log = [];
        const { registry, elements, host } = setUp(['board']);
        const { panel: board, mounts } = asyncPanel('board', ['waiting', 'countdown', 'running'], log);
        registry.register(board);

        const newest = { v: 3 };
        host.sync('waiting', { v: 1 });
        host.sync('waiting', { v: 2 });
        host.sync('countdown', newest);
        await flush();

        assert.deepEqual(log, ['board.mount']);
        assert.equal(elements.get('board').hidden, true);
        assert.deepEqual(host.mounted(), []);

        mounts[0].resolve();
        await flush();
        assert.deepEqual(log, ['board.mount', 'board.update:3:countdown']);
        assert.equal(elements.get('board').hidden, false);
        assert.deepEqual(host.mounted(), ['board']);

        // From here on as any mounted panel: the same state and screen again is nothing
        host.sync('countdown', newest);
        host.sync('running', newest);
        assert.deepEqual(log.slice(2), ['board.update:3:running']);
        assert.equal(mounts.length, 1);
    },

    'an async mount that rejects: reported, never shown or updated, down until the screen lets it go and allows it again': async () => {
        const log = [];
        const { registry, elements, reports, host } = setUp(['board']);
        const { panel: board, mounts } = asyncPanel('board', ['waiting', 'countdown'], log);
        registry.register(board);

        host.sync('waiting', { v: 1 });
        mounts[0].reject(new Error('the chunk did not load'));
        await flush();

        assert.deepEqual(reports, ['board.mount: the chunk did not load']);
        assert.deepEqual(host.mounted(), []);
        assert.equal(elements.get('board').hidden, true);

        host.sync('waiting', { v: 2 });
        host.sync('countdown', { v: 2 });
        host.received({ type: 'online.board' });
        await flush();
        assert.deepEqual(log, ['board.mount']);

        // Let go and allowed again: tried once more
        host.sync('after', { v: 2 });
        host.sync('waiting', { v: 2 });
        assert.equal(mounts.length, 2);
        mounts[1].resolve();
        await flush();
        assert.deepEqual(log, ['board.mount', 'board.mount', 'board.update:2:waiting']);
        assert.equal(elements.get('board').hidden, false);
    },

    'an async mount the screen lets go of meanwhile is unmounted when it resolves, never shown, and one mount() at a time': async () => {
        const log = [];
        const { registry, elements, host } = setUp(['lounge']);
        const { panel: lounge, mounts } = asyncPanel('lounge', ['after'], log);
        registry.register(lounge);

        // Allowed, let go before the mount resolved
        host.sync('after', { v: 1 });
        host.sync('no_round', { v: 1 });
        mounts[0].resolve();
        await flush();
        assert.deepEqual(log, ['lounge.mount', 'lounge.unmount']);
        assert.equal(elements.get('lounge').hidden, true);
        assert.deepEqual(host.mounted(), []);

        // Back and forth while it mounts: the one mount() in flight is kept, no second one, the newest state after it
        log.length = 0;
        host.sync('after', { v: 2 });
        host.sync('no_round', { v: 2 });
        host.sync('after', { v: 3 });
        host.sync('no_round', { v: 3 });
        host.sync('after', { v: 4 });
        assert.equal(mounts.length, 2);
        mounts[1].resolve();
        await flush();
        assert.deepEqual(log, ['lounge.mount', 'lounge.update:4:after']);
        assert.equal(elements.get('lounge').hidden, false);

        // The page goes while a mount is in flight: cleaned up when it resolves
        host.sync('no_round', { v: 4 });
        host.sync('after', { v: 5 });
        host.close();
        mounts[2].resolve();
        await flush();
        assert.deepEqual(log.slice(2), ['lounge.unmount', 'lounge.mount', 'lounge.unmount']);
        assert.equal(elements.get('lounge').hidden, true);
    },

    'stream messages never reach a panel still mounting': async () => {
        const log = [];
        const { registry, host } = setUp(['stage']);
        const { panel: stage, mounts } = asyncPanel('stage', ['waiting'], log);
        registry.register(stage);

        host.sync('waiting', { v: 1 });
        host.received({ type: 'online.venue' });
        mounts[0].resolve();
        await flush();
        host.received({ type: 'online.board' });

        assert.deepEqual(log, ['stage.mount', 'stage.update:1:waiting', 'stage.received:online.board']);
    },

    'saved(): the server took the page\'s own events - every mounted panel that has it, never one that throws': () => {
        const log = [];
        const reports = [];
        const registry = createRegistry();
        registry.register({ ...panel('stage', ['finished'], log), saved: () => { log.push('stage.saved'); throw new Error('saved broke'); } });
        registry.register({ ...panel('lounge', ['finished'], log), saved: () => log.push('lounge.saved') });
        registry.register({ ...panel('lobby', ['waiting'], log), saved: () => log.push('lobby.saved') });
        registry.register(panel('board', ['finished'], log));
        const host = createPanelHost({ registry, element: (name) => ({ name, hidden: true }), context: () => CONTEXT, report: (error, { panel: name, phase }) => reports.push(`${name}.${phase}: ${error.message}`) });
        host.sync('finished', { v: 1 });
        log.length = 0;
        assert.doesNotThrow(() => host.saved());
        assert.deepEqual(log, ['stage.saved', 'lounge.saved']);
        assert.deepEqual(reports, ['stage.saved: saved broke']);
        assert.throws(() => registry.register({ ...panel('winner', ['after'], log), saved: 'yes' }), /saved/);
        host.close();
        log.length = 0;
        host.saved();
        assert.deepEqual(log, []);

        // The controller: on every answer that took events, never on a failed one
        const source = readFileSync(new URL('../assets/controllers/compete_controller.js', import.meta.url), 'utf8');
        const from = source.indexOf('    noteAnswer(name, answer) {');
        assert.match(source.slice(from, source.indexOf('\n    }\n', from)), /if \(name === 'events' && answer\?\.kind === 'ok'\) \{\s*this\.panels\?\.saved\(\);/);
    },

    'a panel registered late is mounted on the next frame': () => {
        const log = [];
        const { registry, host } = setUp(['lounge']);

        host.sync('after', { v: 1 });
        registry.register(panel('lounge', ['after'], log));
        host.sync('after', { v: 1 });

        assert.deepEqual(log, ['lounge.mount', 'lounge.update:1:after']);
    },

    'stream messages reach the mounted panels that take them, a throwing one stops nothing': () => {
        const log = [];
        const { registry, reports, host } = setUp(['stage', 'board', 'lounge']);
        const listening = (name, screens, { throws = false } = {}) => ({
            ...panel(name, screens, log),
            received(data) {
                log.push(`${name}.received:${data.type}`);

                if (throws) {
                    throw new Error(`${name} received broke`);
                }
            },
        });
        registry.register(listening('stage', ['running'], { throws: true }));
        // No received(): never asked
        registry.register(panel('board', ['running'], log));
        // Not mounted on this screen: never asked
        registry.register(listening('lounge', ['after']));

        host.sync('running', { v: 1 });
        log.length = 0;
        assert.doesNotThrow(() => host.received({ type: 'online.venue' }));

        assert.deepEqual(log, ['stage.received:online.venue']);
        assert.deepEqual(reports, ['stage.received: stage received broke']);
        assert.throws(() => registry.register({ ...panel('messages', ['after'], log), received: 'yes' }), /received/);

        host.close();
        log.length = 0;
        host.received({ type: 'online.board' });
        assert.deepEqual(log, []);
    },

    'the page back (resumed) reaches the mounted panels that take it - not one mounting, not after close(), a throw stops nothing': async () => {
        const log = [];
        const told = [];
        const { registry, reports, host } = setUp(['stage', 'board', 'lounge', 'messages']);
        const resuming = (name, screens, { throws = false } = {}) => ({
            ...panel(name, screens, log),
            resumed(away) {
                log.push(`${name}.resumed`);
                told.push(away);

                if (throws) {
                    throw new Error(`${name} resumed broke`);
                }
            },
        });
        registry.register(resuming('stage', ['running'], { throws: true }));
        // No resumed(): never asked
        registry.register(panel('board', ['running'], log));
        // Not mounted on this screen: never asked
        registry.register(resuming('lounge', ['after']));
        const { panel: messages, mounts } = asyncPanel('messages', ['running'], log);
        registry.register({ ...messages, resumed: () => log.push('messages.resumed') });

        host.sync('running', { v: 1 });
        log.length = 0;
        assert.doesNotThrow(() => host.resumed({ sinceMs: 5, atOnce: true }));
        assert.deepEqual(told, [{ sinceMs: 5, atOnce: true }]);
        assert.deepEqual(log, ['stage.resumed'], 'the one still mounting reads anyway when its mount() resolves');
        assert.deepEqual(reports, ['stage.resumed: stage resumed broke']);

        mounts[0].resolve();
        await flush();
        log.length = 0;
        host.resumed();
        assert.deepEqual(log, ['stage.resumed', 'messages.resumed']);
        assert.throws(() => registry.register({ ...panel('winner', ['after'], log), resumed: 'yes' }), /resumed/);

        host.close();
        log.length = 0;
        host.resumed();
        assert.deepEqual(log, []);
    },

    'the controller tells the panels the page is back: shown again, online again, the stream open again after a drop': () => {
        const source = readFileSync(new URL('../assets/controllers/compete_controller.js', import.meta.url), 'utf8');
        const body = (start) => {
            const from = source.indexOf(start);
            assert.ok(from >= 0, start);

            return source.slice(from, source.indexOf('\n    }\n', from));
        };
        const visible = body('    visibilityChanged() {');
        assert.ok(visible.indexOf('this.backFrom(') > visible.indexOf("=== 'hidden'"), 'visibilityChanged(): when shown again');
        assert.match(visible.slice(visible.indexOf('return;')), /this\.backFrom\(hiddenSinceMs, \{ atOnce: true \}\)/, 'not when hidden');
        assert.match(body('    cameOnline() {'), /this\.backFrom\(this\.offlineSince\)/);
        assert.match(body('    afterClockJump(deltaMs) {'), /this\.backFrom\(/);
        assert.match(body('    startStream() {'), /onOpenAgain: \(sinceMs\) => this\.backFrom\(sinceMs\)/);
        assert.match(body('    backFrom(sinceMs, { atOnce = false } = {}) {'), /this\.panels\?\.resumed\(\{ sinceMs, atOnce \}\);\s*this\.people\?\.away\(sinceMs, \{ atOnce \}\);/);
    },

    'a panel module registers itself and reads its own texts before the page\'s, as the controller builds them': () => {
        // As the page renders it: the panel's partial (tests/fixtures/compete-panels/_example_texts.html.twig) in English
        const own = { example_waiting: 'Waiting for the organiser', example_minutes: { message: 'Time limit: 1 minute|Time limit: %count% minutes', locale: 'en' } };
        const page = { go: 'GO!', example_waiting: 'the page\'s text loses to the panel\'s own' };
        const element = {
            hidden: true,
            textContent: '',
            getAttribute: (name) => (name === PANEL_TEXTS_ATTRIBUTE ? JSON.stringify(own) : null),
        };
        const contexts = [];
        const reports = [];
        const host = createPanelHost({
            element: (name) => (name === 'example' ? element : null),
            // compete_controller.js panelContext()
            context: (name, mountElement) => {
                contexts.push(name);

                return panelTexts(readPanelTexts(mountElement), () => page, { fill, choose: chooseTranslation });
            },
            report: (error, where) => reports.push(`${where.panel}.${where.phase}: ${error.message}`),
        });

        assert.ok(registeredPanels().list().includes(examplePanel));
        host.sync('welcome', { round: { minutesLimit: 3 } });
        assert.equal(element.hidden, true);

        host.sync('waiting', { round: { minutesLimit: 3 } });
        assert.equal(element.textContent, 'Waiting for the organiser · Time limit: 3 minutes');
        host.sync('countdown', { round: { minutesLimit: 1 } });
        assert.equal(element.textContent, 'Waiting for the organiser · Time limit: 1 minute · GO!');
        assert.equal(element.hidden, false);
        assert.deepEqual(contexts, ['example']);

        host.sync('running', { round: { minutesLimit: 1 } });
        assert.equal(element.textContent, '');
        assert.equal(element.hidden, true);
        assert.deepEqual(reports, []);
        host.close();
    },

    'a panel\'s texts: none, broken or missing read as nothing, a missing text shows its key or the count': () => {
        const at = (json) => ({ getAttribute: () => json });

        assert.deepEqual(readPanelTexts(at(null)), {});
        assert.deepEqual(readPanelTexts(at('')), {});
        assert.deepEqual(readPanelTexts(at('{broken')), {});
        assert.deepEqual(readPanelTexts(at('["a list"]')), {});
        assert.deepEqual(readPanelTexts(null), {});
        assert.deepEqual(readPanelTexts(at('{"hello":"Hi %name%"}')), { hello: 'Hi %name%' });

        const { t, tc } = panelTexts({ hello: 'Hi %name%' }, () => ({ bye: 'Bye' }), { fill, choose: chooseTranslation });
        assert.equal(t('hello', { name: 'Ann' }), 'Hi Ann');
        assert.equal(t('bye'), 'Bye');
        assert.equal(t('nowhere'), 'nowhere');
        assert.equal(tc('nowhere', 4, { count: 4 }), '4');
    },

    'close() unmounts every mounted panel and nothing mounts after it': () => {
        const log = [];
        const { registry, elements, host } = setUp(['stage', 'board']);
        registry.register(panel('stage', ['waiting'], log));
        registry.register(panel('board', ['running'], log));

        host.sync('waiting', { v: 1 });
        host.close();
        host.close();
        host.sync('running', { v: 2 });

        assert.deepEqual(log, ['stage.mount', 'stage.update:1:waiting', 'stage.unmount']);
        assert.equal(elements.get('stage').hidden, true);
        assert.equal(elements.get('board').hidden, true);
    },

    'register() refuses what the host could not run': () => {
        const registry = createRegistry();
        const noop = () => {};
        const valid = { name: 'board', screens: ['running'], mount: noop, update: noop, unmount: noop };

        assert.throws(() => registry.register(null), /object/);
        assert.throws(() => registry.register({ ...valid, name: 'Board!' }), /name/);
        assert.throws(() => registry.register({ ...valid, screens: [] }), /screens/);
        assert.throws(() => registry.register({ ...valid, screens: ['lobby'] }), /unknown screen: lobby/);
        assert.throws(() => registry.register({ ...valid, update: undefined }), /update\(\)/);

        registry.register(valid);
        assert.throws(() => registry.register({ ...valid }), /registered already/);
        assert.deepEqual(registry.list().map((entry) => entry.name), ['board']);

        // Every screen of compete_flow.js screenFor() and the practice may be named
        assert.doesNotThrow(() => registry.register({ ...valid, name: 'everywhere', screens: [...SCREENS] }));
    },
};

const results = {};

for (const [name, run] of Object.entries(scenarios)) {
    try {
        await run();
        results[name] = 'ok';
    } catch (error) {
        results[name] = String(error?.stack ?? error);
    }
}

process.stdout.write(JSON.stringify(results));
