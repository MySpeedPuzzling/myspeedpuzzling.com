// A Live component's request that never comes back (assets/live_lost_request.js) with the real Stimulus and the real live
// library in jsdom, for tests/LiveLostRequestScriptTest.php. Every fetch waits until the scenario answers or cuts it off;
// a turn of the event loop is enough for the library, nothing waits for real time. Prints the observed facts as JSON.

import { createRequire, registerHooks } from 'node:module';
import { fileURLToPath, pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const stimulusUrl = pathToFileURL(fileURLToPath(new URL('../node_modules/@hotwired/stimulus/dist/stimulus.js', import.meta.url))).href;
registerHooks({
    resolve(specifier, context, nextResolve) {
        return specifier === '@hotwired/stimulus' ? { url: stimulusUrl, format: 'module', shortCircuit: true } : nextResolve(specifier, context);
    },
});

const live = (id, name = 'Search', more = '') => `<div id="${id}" data-controller="live" data-live-name-value="${name}" ${more}`
    + `data-live-url-value="/_components/${name}" data-live-props-value='{"search":"","@checksum":"c"}'><p>${id}</p></div>`;
const dom = new JSDOM(`<!DOCTYPE html><html><body>${live('list')}${live('own')}${live('poll', 'Recap', 'data-poll="delay(99999999)|check" ')}`
    + `${live('scan', 'MultiscanTray')}${live('left')}`
    + '<div id="toast-container" data-lost-view="View lost" data-lost-action="Action lost"></div>'
    + '<template id="floating-message-template"><div data-kind="trouble"><span data-floating-message-text></span></div></template>'
    + '</body></html>', { url: 'https://msp.test/en/puzzle', pretendToBeVisual: true });
const w = dom.window;
for (const key of Object.getOwnPropertyNames(w)) {
    if (!(key in globalThis)) {
        try {
            globalThis[key] = w[key];
        } catch {
            // read-only in node
        }
    }
}
for (const key of ['Event', 'CustomEvent', 'EventTarget', 'DOMException', 'Node', 'Element', 'HTMLElement', 'MutationObserver']) {
    globalThis[key] = w[key];
}
for (const key of ['addEventListener', 'removeEventListener', 'dispatchEvent', 'requestAnimationFrame', 'cancelAnimationFrame', 'getComputedStyle']) {
    globalThis[key] = w[key].bind(w);
}
class NoIntersectionObserver {
    observe() {}
    unobserve() {}
    disconnect() {}
}
w.IntersectionObserver = NoIntersectionObserver;
globalThis.IntersectionObserver = NoIntersectionObserver;
globalThis.window = w;
globalThis.document = w.document;

// The browser reports a lost fetch as an unhandled rejection too (the library's own second promise)
process.on('unhandledRejection', () => {});

const requests = [];
globalThis.fetch = (url, options) => new Promise((resolve, reject) => {
    const body = options.body ? JSON.parse(options.body.get('data')) : { updated: {} };
    requests.push({ url, updated: body.updated, cutOff: () => reject(new TypeError('Failed to fetch')), answer: resolve });
});

if (process.argv[2] !== 'without') {
    const { installLiveLostRequest } = await import('../assets/live_lost_request.js');
    installLiveLostRequest(w.document);
}

const { Application } = await import('../node_modules/@hotwired/stimulus/dist/stimulus.js');
const library = await import('../vendor/symfony/ux-live-component/assets/dist/live_controller.js');
Application.start().register('live', library.default);

const turn = async () => {
    for (let i = 0; i < 5; i += 1) {
        await new Promise((resolve) => setImmediate(resolve));
    }
};
await turn();

const element = (id) => w.document.getElementById(id);
const component = (id) => library.getComponent(element(id));
const messages = () => [...w.document.querySelectorAll('#toast-container [data-floating-message-text]')].map((message) => message.textContent);
const forget = () => w.document.getElementById('toast-container').replaceChildren();
const sent = (from) => requests.slice(from).map(({ url, updated }) => [url.replace('/_components/', ''), updated]);
const type = async (part, text) => {
    part.set('search', text);
    part.render();
    await turn();
};
const lose = async () => {
    requests.at(-1).cutOff();
    await turn();
};
const out = {};

// Typed, cut off, typed on twice without a connection, then the answer comes
const list = await component('list');
await type(list, 'cat');
out.asking = element('list').getAttribute('aria-busy');
await lose();
out.view = { busy: element('list').getAttribute('aria-busy'), typed: list.getData('search'), messages: messages(), window: w.document.getElementById('live-component-error') !== null };
let from = requests.length;
await type(list, 'cats');
out.typedOn = sent(from);

if (process.argv[2] === 'without') {
    process.stdout.write(JSON.stringify(out));
    process.exit(0);
}

await lose();
await type(list, 'cats!');
await lose();
out.oneMessage = messages();
forget();

// A cut-off action is not sent again, not even with the next request
from = requests.length;
list.action('save', { id: 7 }, 0);
await new Promise((resolve) => setTimeout(resolve, 1));
await turn();
await lose();
out.action = { sent: sent(from), messages: messages() };
from = requests.length;
await type(list, 'dog');
out.afterAction = sent(from);
requests.at(-1).answer(new Response(live('list').replace('<p>list', '<p>dogs'), { status: 200, headers: { 'Content-Type': 'application/vnd.live-component+html' } }));
await turn();
out.answered = { text: element('list').textContent, busy: element('list').getAttribute('aria-busy') };
forget();

// What was typed while the lost one was on its way goes out by itself, once
from = requests.length;
await type(list, 'a');
await type(list, 'ab');
await lose();
out.queued = sent(from);
await lose();
forget();

// A part with words of its own
const own = await component('own');
own.on('response:error', (response, controls) => {
    controls.displayError = false;
});
await type(own, 'x');
await lose();
out.own = messages();

// Nobody asked: a render without a change, a poll. A tap on the polling part does speak
const poll = await component('poll');
poll.render();
await turn();
await lose();
poll.action('check', {}, 0);
await new Promise((resolve) => setTimeout(resolve, 1));
await turn();
await lose();
out.byItself = { messages: messages(), busy: element('poll').getAttribute('aria-busy') };
poll.action('close', {}, 0);
await new Promise((resolve) => setTimeout(resolve, 1));
await turn();
await lose();
out.tapOnPolling = messages();
forget();

// Asks again by itself after an error: left as the library has it
const scan = await component('scan');
let heard = 0;
scan.on('response:error', () => {
    heard += 1;
});
await type(scan, 'x');
await lose();
out.scan = { heard, busy: element('scan').getAttribute('aria-busy'), messages: messages() };

// The page is on its way out, by a visit of Turbo or by a new load
const left = await component('left');
await type(left, 'x');
w.document.documentElement.setAttribute('aria-busy', 'true');
await lose();
w.document.documentElement.removeAttribute('aria-busy');
await type(left, 'y');
w.dispatchEvent(new w.Event('beforeunload'));
await lose();
out.leaving = messages();
w.dispatchEvent(new w.Event('pageshow'));
await type(left, 'z');
await lose();
out.stayed = messages();
forget();

// The part itself is gone
await type(left, 'q');
element('left').remove();
await turn();
await lose();
out.gone = messages();

process.stdout.write(JSON.stringify(out));
process.exit(0);
