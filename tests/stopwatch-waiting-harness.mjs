// Runs the real Stimulus controller of a stopwatch that waits for its start (assets/controllers/stopwatch_waiting_controller.js, with
// the real @hotwired/stimulus) in jsdom for tests/StopwatchWaitingScriptTest.php: which addresses it asks for, and when. Time is
// virtual (tests/harness-clock.mjs), Turbo's visit() only notes the address. The scenarios' names come on stdin as a JSON list.
//
// By hand: echo '["news"]' | node tests/stopwatch-waiting-harness.mjs

import { readFileSync } from 'node:fs';
import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';
import { createVirtualClock, installVirtualClock } from './harness-clock.mjs';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const stimulusUrl = pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href;
const turboUrl = 'data:text/javascript,export const visit = (url, options) => globalThis.visited.push([url, options.action]);';

registerHooks({
    resolve(specifier, context, nextResolve) {
        if (specifier === '@hotwired/stimulus') {
            return { url: stimulusUrl, format: 'module', shortCircuit: true };
        }

        if (specifier === '@hotwired/turbo') {
            return { url: turboUrl, format: 'module', shortCircuit: true };
        }

        return nextResolve(specifier, context);
    },
});

const dom = new JSDOM('<!doctype html><html><body></body></html>', { url: 'https://example.test/en/stopwatch/one', pretendToBeVisual: true });
const { window } = dom;

for (const name of ['window', 'document', 'MutationObserver', 'Element', 'HTMLElement', 'Node', 'Event', 'CustomEvent', 'KeyboardEvent', 'MouseEvent']) {
    globalThis[name] = name === 'window' ? window : window[name];
}

let locks = 0;
const lock = () => {
    locks++;
    const sentinel = new window.EventTarget();
    sentinel.released = false;
    sentinel.release = async () => {
        if (!sentinel.released) {
            sentinel.released = true;
            locks--;
            sentinel.dispatchEvent(new window.Event('release'));
        }
    };

    return Promise.resolve(sentinel);
};
Object.defineProperty(globalThis, 'navigator', { value: { wakeLock: { request: lock } }, configurable: true });

const clock = createVirtualClock();
installVirtualClock(clock, [window]);

const { Application } = await import(stimulusUrl);
const { default: StopwatchWaitingController } = await import('../assets/controllers/stopwatch_waiting_controller.js');

const application = Application.start(window.document.documentElement);
application.register('stopwatch-waiting', StopwatchWaitingController);

let visibility = 'visible';
Object.defineProperty(window.document, 'visibilityState', { get: () => visibility, configurable: true });

async function mount(joined) {
    clock.reset();
    globalThis.visited = [];
    document.body.innerHTML = `
        <div data-controller="stopwatch-waiting" data-stopwatch-waiting-id-value="one" data-stopwatch-waiting-joined-value="${joined}" data-stopwatch-waiting-url-value="/en/stopwatch/__STOPWATCH_ID__">
            <div data-stopwatch-waiting-target="wakeLock"><input type="checkbox" data-stopwatch-waiting-target="wakeLockCheckbox" data-action="stopwatch-waiting#toggleWakeLock"></div>
        </div>`;
    await clock.advance(0);
}

const tell = (detail) => document.dispatchEvent(new CustomEvent('mercure:message', { detail }));
const away = async (milliseconds) => {
    visibility = 'hidden';
    document.dispatchEvent(new Event('visibilitychange'));
    await clock.advance(milliseconds);
    visibility = 'visible';
    document.dispatchEvent(new Event('visibilitychange'));
    await clock.advance(0);
};

const scenarios = {
    async news() {
        await mount(true);
        tell({ type: 'stopwatch', stopwatchId: 'two', goesOnAs: null });
        tell({ type: 'import', stopwatchId: 'one' });
        tell('<turbo-stream></turbo-stream>');
        const others = visited.length;
        tell({ type: 'stopwatch', stopwatchId: 'one', goesOnAs: null });
        tell({ type: 'stopwatch', stopwatchId: 'one', goesOnAs: 'three' });

        return { others, visited };
    },

    async slept() {
        await mount(true);
        await away(2000);
        const glance = visited.length;
        await away(60000);
        document.dispatchEvent(new CustomEvent('msp:shown-again'));

        return { glance, visited };
    },

    // Before "Join" there is nothing to miss
    async notJoined() {
        await mount(false);
        await away(60000);
        document.dispatchEvent(new CustomEvent('msp:shown-again'));

        return { visited };
    },

    async screen() {
        await mount(true);
        const box = document.querySelector('input');
        const on = [box.checked, locks];
        box.click();
        await clock.advance(0);
        const off = [box.checked, locks];
        box.click();
        await clock.advance(0);
        const again = [box.checked, locks];
        document.body.innerHTML = '';
        await clock.advance(0);
        tell({ type: 'stopwatch', stopwatchId: 'one', goesOnAs: null });

        return { on, off, again, left: locks, visited };
    },
};

const answers = [];

for (const name of JSON.parse(readFileSync(0, 'utf8'))) {
    try {
        const facts = await scenarios[name]();
        if (clock.errors.length > 0) {
            throw clock.errors[0];
        }
        answers.push(facts);
    } catch (error) {
        answers.push({ crashed: `${error?.stack ?? error}` });
    }
}

process.stdout.write(JSON.stringify(answers));
process.exit(0);
