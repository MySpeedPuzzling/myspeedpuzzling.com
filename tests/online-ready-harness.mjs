// "146 of 150 ready" on the Round Stopwatch (assets/controllers/online_ready_controller.js, the real Stimulus in jsdom, the
// timer stepped by hand) for tests/OnlineReadyScriptTest.php. Prints the line after every step as JSON.

import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const stimulusUrl = pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href;

registerHooks({
    resolve(specifier, context, nextResolve) {
        return specifier === '@hotwired/stimulus' ? { url: stimulusUrl, format: 'module', shortCircuit: true } : nextResolve(specifier, context);
    },
});

const { window } = new JSDOM(`<!doctype html><html><body><div id="place"><p id="line" data-controller="online-ready" data-online-ready-url-value="/live.json" data-online-ready-text-value="%ready% of %entered% ready" data-online-ready-lost-value="Can't see">
    <span data-online-ready-target="count">Checking</span><a data-online-ready-target="missing" hidden>Who is missing?</a><b data-online-ready-target="nobody" hidden>Nobody</b></p></div><p id="pairs" data-online-pairs-to-confirm='{"message":"{1}1 pair to confirm|[0,Inf[%count% pairs to confirm","locale":"en"}' hidden><a href="/venue">0</a></p></body></html>`, { url: 'https://msp.test/', pretendToBeVisual: true });
for (const name of ['window', 'document', 'MutationObserver', 'Element', 'HTMLElement', 'Node', 'Event', 'CustomEvent']) {
    globalThis[name] = name === 'window' ? window : window[name];
}

let tick = null;
let asked = 0;
let answer = { status: 200, ready: 146 };
globalThis.setInterval = (run) => { tick = run; return 1; };
globalThis.clearInterval = () => { tick = null; };
globalThis.fetch = async () => {
    asked += 1;

    if (answer === 'offline') {
        throw new TypeError('offline');
    }

    const participants = Array.from({ length: answer.entered ?? 150 }, (_, i) => ({ readyAtMs: i < answer.ready ? 1000 : null }));

    return { ok: answer.status === 200, status: answer.status, json: async () => ({ serverNowMs: 2000, participants, ...(answer.pairs === undefined ? {} : { partnersToConfirm: answer.pairs }) }) };
};

const { Application } = await import('@hotwired/stimulus');
const { default: OnlineReadyController } = await import('../assets/controllers/online_ready_controller.js');
const settle = () => new Promise((resolve) => setTimeout(resolve, 5));
const application = Application.start(window.document.documentElement);
const line = window.document.getElementById('line');
const result = {};
const see = (step) => {
    const shown = [...line.querySelectorAll('span, b')].filter((part) => !part.hidden);
    result[step] = { text: shown.map((part) => part.textContent).join(' + '), missing: !line.querySelector('a').hidden, asked };
};
const step = async (name, next) => {
    answer = next;
    tick?.();
    await settle();
    see(name);
};

see('firstPaint');
application.register('online-ready', OnlineReadyController);
await settle();
see('opened');
await step('everybody', { status: 200, ready: 150 });
await step('offline', 'offline');
await step('serverError', { status: 500 });
await step('back', { status: 200, ready: 147 });
await step('nobodyEntered', { status: 200, ready: 0, entered: 0 });
await step('somebodyEntered', { status: 200, ready: 0, entered: 2 });
// The round started: the stopwatch hides the line's place
window.document.getElementById('place').hidden = true;
await step('started', { status: 200, ready: 148 });
window.document.getElementById('place').hidden = false;
// Pairs nobody confirmed: below the buttons, outside this element
const pairs = window.document.getElementById('pairs');
result.pairs = {};
for (const [name, next] of Object.entries({ three: { status: 200, ready: 1, pairs: 3 }, offline: 'offline', one: { status: 200, ready: 1, pairs: 1 }, none: { status: 200, ready: 1, pairs: 0 }, soloRound: { status: 200, ready: 1 } })) {
    await step(`pairs ${name}`, next);
    delete result[`pairs ${name}`];
    result.pairs[name] = pairs.hidden ? null : pairs.textContent;
}
await step('refused', { status: 403 });
result.stillAsking = tick !== null;

console.log(JSON.stringify(result));
process.exit(0);
