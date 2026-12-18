// Runs the compete page's panel seam (assets/online/panels.js, venue-parts.md §0) through its scenarios and prints
// {scenario: "ok" | error} as JSON - tests/OnlinePanelsScriptTest.php asserts every one is "ok": screen gating, the
// order of mount / update / unmount, a throwing panel that stops nothing else, unmount on a screen change and when the
// page goes, and what register() refuses. Pure: fake elements ({hidden}), no DOM, no timers.

import assert from 'node:assert/strict';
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

const scenarios = {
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

    'an async panel that rejects is reported, and a report that throws breaks nothing': async () => {
        const log = [];
        const registry = createRegistry();
        const elements = new Map([['messages', { name: 'messages', hidden: true }], ['board', { name: 'board', hidden: true }]]);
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
        registry.register(panel('messages', ['waiting'], log, { rejects: { mount: true, update: true } }));
        registry.register(panel('board', ['waiting'], log, { throws: { update: true } }));

        assert.doesNotThrow(() => host.sync('waiting', { v: 1 }));
        await flush();

        assert.deepEqual(reports.sort(), ['board.update', 'messages.mount', 'messages.update']);
        assert.deepEqual(host.mounted(), ['messages', 'board']);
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
