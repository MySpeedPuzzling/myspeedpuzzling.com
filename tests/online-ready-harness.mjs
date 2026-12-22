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
    <span data-online-ready-target="count">Checking</span><a data-online-ready-target="missing" hidden>Who is missing?</a><b data-online-ready-target="nobody" hidden>Nobody</b></p></div><div id="staying" data-online-staying='{"url":"/bring","token":"csrf-token","line":{"message":"%count% person at %round%|%count% people at %round%","locale":"en"},"called":"On their way","failed":"Try again"}' hidden><p><span data-online-staying-text></span></p><p data-online-staying-help>Nobody is missing</p><button data-online-staying-call>Bring everyone</button></div><p id="pairs" data-online-pairs-to-confirm='{"message":"{1}1 pair to confirm|[0,Inf[%count% pairs to confirm","locale":"en"}' hidden><a href="/venue">0</a></p></body></html>`, { url: 'https://msp.test/', pretendToBeVisual: true });
for (const name of ['window', 'document', 'MutationObserver', 'Element', 'HTMLElement', 'Node', 'Event', 'CustomEvent']) {
    globalThis[name] = name === 'window' ? window : window[name];
}

let tick = null;
let asked = 0;
let answer = { status: 200, ready: 146 };
globalThis.setInterval = (run) => { tick = run; return 1; };
globalThis.clearInterval = () => { tick = null; };
let brought = [];
let bringAnswer = { status: 200, called: true };
globalThis.fetch = async (url, options = {}) => {
    if (url === '/bring') {
        brought.push([options.method, String(options.body)]);

        return { ok: bringAnswer.status === 200, status: bringAnswer.status, json: async () => ({ called: bringAnswer.called }) };
    }

    asked += 1;

    if (answer === 'offline') {
        throw new TypeError('offline');
    }

    // `online`: whose page answered just now (the control room's "online") - nobody's presence when left out
    const participants = Array.from({ length: answer.entered ?? 150 }, (_, i) => ({
        readyAtMs: i < answer.ready ? 1000 : null,
        staysOn: i >= answer.ready && i < answer.ready + (answer.staying ?? 0) ? 'Solo' : null,
        ...(i < (answer.online ?? 0) ? { presence: { lastSeenMs: 2000 } } : {}),
    }));

    return { ok: answer.status === 200, status: answer.status, json: async () => ({ serverNowMs: 2000, participants, ...(answer.pairs === undefined ? {} : { partnersToConfirm: answer.pairs }), ...(answer.staying === undefined ? {} : { staying: { count: answer.staying, rounds: ['Solo'] } }) }) };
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
// Who still looks at the result of the round before: said below the buttons, and nobody of them is "missing"
const staying = window.document.getElementById('staying');
const line2 = () => ({ text: staying.hidden ? null : staying.querySelector('span').textContent, button: !staying.querySelector('button').hidden, missing: result.last?.missing });
const later = [];
const stepTimer = globalThis.setTimeout;
globalThis.setTimeout = (run, ms) => (ms >= 1000 ? later.push(run) : stepTimer(run, ms));
result.staying = {};
const stay = async (name, next) => {
    await step('last', next);
    result.staying[name] = line2();
};
await stay('two', { status: 200, ready: 1, entered: 3, staying: 2 });
await stay('one of two', { status: 200, ready: 1, entered: 3, staying: 1 });
bringAnswer = { status: 503 };
staying.querySelector('button').click();
await settle();
result.staying.failed = line2();
later.splice(0).forEach((run) => run());
bringAnswer = { status: 200, called: true };
staying.querySelector('button').click();
await settle();
result.staying.called = line2();
await stay('said until it was read', { status: 200, ready: 1, entered: 3, staying: 1 });
later.splice(0).forEach((run) => run());
await stay('nobody', { status: 200, ready: 1, entered: 3 });
result.staying.brought = brought;
delete result.last;
globalThis.setTimeout = stepTimer;
await step('refused', { status: 403 });
result.stillAsking = tick !== null;

// A round without the "I'm ready" step (ready-step.md): every page is ready by itself, so the line counts whose page is
// open now - never "ready", which would say 150 of 150 for pages closed long ago
const present = window.document.createElement('p');
present.innerHTML = '<span data-online-ready-target="count">Checking</span><a data-online-ready-target="missing" hidden>Who is missing?</a><b data-online-ready-target="nobody" hidden>Nobody</b>';
Object.assign(present.dataset, { controller: 'online-ready', onlineReadyUrlValue: '/live.json', onlineReadyTextValue: '%ready% of %entered% here', onlineReadyLostValue: 'Can\'t see', onlineReadyCountValue: 'present' });
answer = { status: 200, ready: 150, online: 140 };
window.document.getElementById('place').append(present);
await settle();
const seePresent = () => ({ text: [...present.querySelectorAll('span, b')].filter((part) => !part.hidden).map((part) => part.textContent).join(' + '), missing: !present.querySelector('a').hidden });
result.present = { opened: seePresent() };
answer = { status: 200, ready: 150, online: 150 };
tick?.();
await settle();
result.present.everybody = seePresent();
answer = { status: 200, ready: 0, online: 3, entered: 4 };
tick?.();
await settle();
result.present.neverReady = seePresent();

console.log(JSON.stringify(result));
process.exit(0);
