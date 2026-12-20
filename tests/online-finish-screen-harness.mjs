// What the compete page says of the own result (compete_controller.js paintFinish()) on its real markup
// (templates/compete/_screens_round.html.twig - the texts stay their translation keys): recorded, about to be recorded,
// decided by a person, and removed by a host. Prints {scenario: "ok" | error} as JSON - tests/OnlineFinishScreenScriptTest.php
// asserts every one is "ok".

import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { createRequire, registerHooks } from 'node:module';
import { pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const stimulusUrl = pathToFileURL(require.resolve('@hotwired/stimulus').replace(/stimulus(\.umd)?\.js$/, 'stimulus.js')).href;
registerHooks({
    resolve: (specifier, context, next) => (specifier === '@hotwired/stimulus'
        ? { url: stimulusUrl, format: 'module', shortCircuit: true }
        : next(specifier, context)),
});
// Node's own (a module without a type), never the page's
process.removeAllListeners('warning');
process.on('warning', () => {});
// Webpack's list of the panel modules
globalThis.require = { context: () => Object.assign(() => ({}), { keys: () => [] }) };

const { default: CompeteController } = await import('../assets/controllers/compete_controller.js');
const { deriveView } = await import('../assets/online/round_state.js');
const { emptyProgress } = await import('../assets/online/compete_flow.js');

const START = 1_700_000_000_000;
const TAP = { eventId: 'tap-1', momentMs: START + 113_000, deviceId: 'd1', lastMomentMs: START + 113_000 };
const twig = readFileSync(new URL('../templates/compete/_screens_round.html.twig', import.meta.url), 'utf8');

/**
 * The page as paintFinish() leaves it: what is seen on the screen, and what the window after Done gets
 */
function page({ entry, screen = 'finished', afterMs = 60_000, autoConfirm = true, ended = false, deviceId = 'd1', ready = true }) {
    const document = new JSDOM(`<!DOCTYPE html><body>${twig.replace(/\{#[\s\S]*?#\}/g, '')}</body>`).window.document;
    const named = (attribute) => {
        const found = new Map();
        document.querySelectorAll(`[${attribute}]`).forEach((element) => {
            const name = element.getAttribute(attribute);
            found.set(name, [...(found.get(name) ?? []), element]);
        });

        return found;
    };
    const serverNow = TAP.momentMs + afterMs;
    const state = {
        round: {
            id: 'r1', status: ended ? 'finished' : 'running', startedAtMs: START, stoppedAtMs: ended ? START + 600_000 : null, endsAtMs: ended ? START + 600_000 : null,
            limitMs: null, settings: { camera: 'none', autoConfirm },
        },
        entry: { review: 'pending', confirmedMomentMs: null, taps: 1, reportedPieces: null, finish: TAP, runTaps: [{ ...TAP, receivedAtMs: TAP.momentMs + 300, undone: false, continued: false, takenBackAtMs: null }], devices: [], pairs: [], ...entry },
    };
    const controller = Object.assign(Object.create(CompeteController.prototype), {
        state,
        // Only a phone that got ready can tap Finished; one that joined its pair/team afterwards never did
        progress: { ...emptyProgress(), ready },
        deviceId,
        painted: new Map(),
        shows: named('data-compete-show'),
        fields: named('data-compete-field'),
        clock: { serverNow: () => serverNow },
        t: (key, parameters = {}) => [key, ...Object.values(parameters)].join(' '),
        watchLateReport() {},
    });
    const view = { ...deriveView(state, serverNow), startedAtMs: START, limitMs: null, screen: ended ? 'ended' : 'running' };
    controller.paintFinish(screen, view, serverNow);

    const seen = (node) => [...node.childNodes].flatMap((child) => {
        if (child.nodeType === 3) {
            return [child.textContent];
        }

        return child.nodeType !== 1 || child.hidden ? [] : seen(child);
    });
    const text = seen(document.querySelector(`[data-compete-screen="${screen}"]`)).join(' ');

    return { keys: [...text.matchAll(/'([a-z_.]+)'\|trans/g)].map((match) => match[1]), text: text.replace(/\{\{.*?\}\}/g, '').replace(/\s+/g, ' ').trim(), result: controller.resultFacts };
}

const says = ({ keys }, key) => keys.includes(key);
const CONFIRMED = { review: 'confirmed', confirmedMomentMs: TAP.momentMs };

const scenarios = {
    'recorded: the time and "recorded"; being recorded: saved, no word of "no result"'() {
        const recorded = page({ entry: CONFIRMED });
        assert.ok(says(recorded, 'compete.finish.time_recorded'));
        assert.match(recorded.text, /1:53/);
        assert.equal(recorded.result.caption, 'recorded');

        const saved = page({ entry: {} });
        assert.ok(says(saved, 'online_devices.saved.time'));
        assert.equal(saved.result.caption, 'saved');

        for (const shown of [recorded, saved]) {
            assert.deepEqual(shown.keys.filter((key) => key.startsWith('online_devices.no_result')), []);
        }
    },

    'who joined a pair/team that has finished reads the result - no undo and no "keep puzzling" for a tap of others'() {
        const undo = /\bundo \d/;
        const offers = (shown) => [undo.test(shown.text), says(shown, 'compete.finish.keep_puzzling')];
        const joined = { entry: {}, deviceId: 'd2', ready: false };

        assert.deepEqual(offers(page({ entry: {}, afterMs: 5_000 })), [true, false]);
        assert.deepEqual(offers(page({ entry: {}, afterMs: 60_000 })), [false, true]);
        assert.deepEqual(offers(page({ ...joined, afterMs: 5_000 })), [false, false]);
        assert.deepEqual(offers(page({ ...joined, afterMs: 60_000 })), [false, false]);
        assert.match(page(joined).text, /1:53/);
        const whose = ({ keys }) => keys.filter((key) => ['online_devices.finish.elsewhere', 'online_devices.finish.by_team'].includes(key));
        assert.deepEqual(whose(page(joined)), ['online_devices.finish.by_team']);
        assert.deepEqual(whose(page({ entry: {}, deviceId: 'd2' })), ['online_devices.finish.elsewhere']);
    },

    'removed by a host: there is none, the tap is saved, whom to ask - nothing recorded or being verified, no window'() {
        for (const entry of [{ ...CONFIRMED, noResult: true }, { noResult: true }]) {
            for (const autoConfirm of [true, false]) {
                const removed = page({ entry, autoConfirm, afterMs: 600_000 });
                assert.deepEqual(removed.keys.filter((key) => !key.startsWith('compete.finish.keep_puzzling') && key !== 'compete.finish.round_clock'), [
                    'online_devices.no_result.title', 'online_devices.no_result.text', 'online_devices.decided.help',
                ]);
                assert.match(removed.text, /no_result_tap \S*1:53/);
                assert.ok(says(removed, 'compete.finish.keep_puzzling'), 'the clock runs: not complete - they may go on');
                assert.equal(removed.result, null);

                const after = page({ entry, autoConfirm, afterMs: 600_000, screen: 'after', ended: true });
                assert.deepEqual(after.keys.filter((key) => !['compete.timeup.after_title', 'compete.timeup.results_link'].includes(key)), ['online_devices.no_result.text', 'online_devices.decided.help']);
                assert.match(after.text, /no_result_tap \S*1:53/);
                assert.equal(after.result, null);
            }
        }
    },

    'the other device of a pairing: whose tap it was, only while there is a result'() {
        const other = (more) => page({ deviceId: 'd2', ...more });
        assert.ok(says(other({ entry: CONFIRMED }), 'online_devices.finish.elsewhere'));
        assert.ok(!says(page({ entry: CONFIRMED }), 'online_devices.finish.elsewhere'), 'their own tap');

        for (const entry of [{ ...CONFIRMED, noResult: true }, { noResult: true }]) {
            const removed = other({ entry, afterMs: 600_000 });
            assert.ok(says(removed, 'online_devices.no_result.title'));
            assert.ok(!says(removed, 'online_devices.finish.elsewhere'), 'no result: nothing is recorded anywhere');
        }

        assert.ok(says(other({ entry: { noResult: true }, afterMs: 5_000 }), 'online_devices.finish.elsewhere'), 'the time still shown with its undo');
    },

    'the undo first; a person\'s result over it is final'() {
        const undo = page({ entry: { noResult: true }, afterMs: 5_000 });
        assert.ok(!says(undo, 'online_devices.no_result.text'));
        assert.match(undo.text, /1:53/);
        assert.equal(undo.result.caption, 'undo');

        const decided = page({ entry: { ...CONFIRMED, decidedByPerson: { seconds: 160 } } });
        assert.ok(says(decided, 'online_devices.decided.time'));
        assert.match(decided.text, /2:40/);
        assert.ok(!says(decided, 'online_devices.no_result.text'));
    },
};

const results = {};

for (const [name, scenario] of Object.entries(scenarios)) {
    try {
        scenario();
        results[name] = 'ok';
    } catch (e) {
        results[name] = String(e?.stack ?? e);
    }
}

process.stdout.write(JSON.stringify(results));
process.exit(0);
