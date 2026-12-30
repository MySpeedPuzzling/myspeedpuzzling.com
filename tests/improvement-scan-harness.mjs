// "Scan it" with the real controller in jsdom, for tests/ImprovementScanScriptTest.php: what the answer changes on the page
// moves while the scanner's window still covers it, and a slow answer does not keep the window open. Bootstrap's window,
// Turbo and the clock are stood in for. Prints {scenario: "ok" | error}.

import assert from 'node:assert/strict';
import { createRequire, registerHooks } from 'node:module';
import { fileURLToPath, pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const stimulusUrl = pathToFileURL(fileURLToPath(new URL('../node_modules/@hotwired/stimulus/dist/stimulus.js', import.meta.url))).href;
const standIns = {
    bootstrap: 'export const Modal = globalThis.theModal;',
    '@hotwired/turbo': 'export const renderStreamMessage = (html) => globalThis.happened.push(`page:${html}`);',
};
registerHooks({
    resolve(specifier, context, nextResolve) {
        if (specifier === '@hotwired/stimulus') {
            return { url: stimulusUrl, format: 'module', shortCircuit: true };
        }

        return specifier in standIns
            ? { url: `data:text/javascript,${encodeURIComponent(standIns[specifier])}`, format: 'module', shortCircuit: true }
            : nextResolve(specifier, context);
    },
});

const { window } = new JSDOM(`<div data-controller="improvement-scan" data-improvement-scan-url-value="/scan/__PUZZLE__" data-improvement-scan-token-value="t"
        data-action="barcode-scanner:scanned->improvement-scan#scanned">
    <button data-action="improvement-scan#open" data-puzzle-id="p1" data-puzzle-name="Lake"></button>
    <div id="window" data-improvement-scan-target="modal"><p data-improvement-scan-target="puzzleName"></p></div></div>`, { url: 'https://msp.test/', pretendToBeVisual: true });

for (const name of ['document', 'window', 'Event', 'CustomEvent', 'KeyboardEvent', 'MouseEvent', 'EventTarget', 'Node', 'Element', 'HTMLElement', 'MutationObserver']) {
    globalThis[name] = window[name] ?? window;
}

globalThis.happened = [];
const shown = { hide: () => happened.push('window closes'), show: () => happened.push('window opens') };
globalThis.theModal = { getInstance: () => shown, getOrCreateInstance: () => shown };

// The clock stands still until a scenario lets the time pass
let timers = [];
const realTimeout = globalThis.setTimeout;
const settle = () => new Promise((resolve) => realTimeout(resolve, 0));
const { Application } = await import('@hotwired/stimulus');
const { default: ImprovementScan } = await import('../assets/controllers/improvement_scan_controller.js');
Application.start(document.documentElement).register('improvement-scan', ImprovementScan);
await settle();
globalThis.setTimeout = window.setTimeout = (callback) => timers.push(callback);

let answer;
const sent = [];
globalThis.fetch = (url, options) => {
    sent.push(`${url} ${options.body}`);

    return new Promise((resolve, reject) => { answer = { resolve, reject }; });
};
const stream = (html) => ({ headers: { get: () => 'text/vnd.turbo-stream.html' }, text: async () => html });

const tap = () => document.querySelector('button').click();
const read = async () => {
    document.querySelector('#window').dispatchEvent(new CustomEvent('barcode-scanner:scanned', { detail: { code: '4005556147090' }, bubbles: true }));
    await settle();
};
const scan = async () => {
    tap();
    happened.length = 0;
    timers = [];
    await read();
};

const scenarios = {
    'the page changes under the window, then the window closes': async () => {
        await scan();
        assert.deepEqual(sent, ['/scan/p1 ean=4005556147090&_token=t']);
        assert.deepEqual(happened, [], 'nothing before the answer');
        answer.resolve(stream('thanks'));
        await settle();
        assert.deepEqual(happened, ['page:thanks', 'window closes']);
    },
    'a slow answer does not keep the window open, and nothing is sent twice meanwhile': async () => {
        await scan();
        const before = sent.length;
        await read();
        assert.equal(sent.length, before, 'the same window reads again');
        timers.forEach((callback) => callback());
        await settle();
        assert.deepEqual(happened, ['window closes']);
        tap();
        await read();
        assert.deepEqual(happened, ['window closes'], 'no window for a second scan');
        assert.equal(sent.length, before);
        answer.resolve(stream('thanks'));
        await settle();
        assert.deepEqual(happened, ['window closes', 'page:thanks'], 'the answer still arrives');
    },
    'a lost connection closes the window and the next scan is sent': async () => {
        await scan();
        const before = sent.length;
        answer.reject(new Error('offline'));
        await settle();
        assert.deepEqual(happened, ['window closes']);
        await scan();
        assert.equal(sent.length, before + 1);
        answer.resolve(stream('thanks'));
        await settle();
    },
};

const results = {};
for (const [name, scenario] of Object.entries(scenarios)) {
    try {
        await scenario();
        results[name] = 'ok';
    } catch (error) {
        results[name] = String(error.message ?? error);
    }
}
console.log(JSON.stringify(results));
process.exit(0);
