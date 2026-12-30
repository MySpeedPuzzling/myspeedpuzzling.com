// Runs the real Stimulus controller of the apps' look (assets/controllers/native_appearance_controller.js) in jsdom for
// tests/NativeAppearanceScriptTest.php. The bridge library is the shell's business: a stand-in BridgeComponent records
// what would be sent.
//
// By hand: node tests/native-appearance-harness.mjs

import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');

const stimulusUrl = pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href;
const bridgeStub = 'data:text/javascript,' + encodeURIComponent(`
    import { Controller } from '${stimulusUrl}';
    export class BridgeComponent extends Controller {
        send(event, data) { (globalThis.__sent ||= []).push({ component: this.constructor.component, event, data }); }
    }
`);

registerHooks({
    resolve(specifier, context, nextResolve) {
        const url = { '@hotwired/stimulus': stimulusUrl, '@hotwired/hotwire-native-bridge': bridgeStub }[specifier];

        return url ? { url, format: 'module', shortCircuit: true } : nextResolve(specifier, context);
    },
});

const { window } = new JSDOM('<!doctype html><html><body></body></html>', { url: 'https://example.test/en/puzzle' });

for (const name of ['document', 'MutationObserver', 'Element', 'HTMLElement', 'Node', 'Event', 'CustomEvent']) {
    globalThis[name] = window[name];
}
globalThis.window = window;
// jsdom has no Navigation API: what the browser reports when a page rewrites its address
window.navigation = new window.EventTarget();
const rewrite = (address) => {
    window.history.replaceState(null, '', address);
    window.navigation.dispatchEvent(new window.Event('currententrychange'));
};

// The word is said again a moment later: the clock is the test's
const later = new Map();
const { setTimeout: soon, clearTimeout: forget } = globalThis;
globalThis.setTimeout = (run, ms, ...rest) => (ms >= 500 ? (later.set(`later ${later.size}`, { run, ms }), `later ${later.size - 1}`) : soon(run, ms, ...rest));
globalThis.clearTimeout = (id) => (later.has(id) ? later.set(id, null) : forget(id));

const { Application } = await import(stimulusUrl);
const { default: Appearance } = await import('../assets/controllers/native_appearance_controller.js');
const { chosenAppearance } = await import('../assets/native_appearance.js');

Application.start(document.documentElement).register('native-appearance', Appearance);

const settle = () => new Promise((resolve) => setTimeout(resolve, 20));
const element = (page) => `<div hidden data-controller="native-appearance" data-native-appearance-page-value="${page}"></div>`;

// A page, then the choice, then the same page as a kept copy: put back as it was drawn before the choice
document.body.innerHTML = element('');
await settle();
const copy = document.body.innerHTML;
document.body.innerHTML = '';
await settle();
document.cookie = 'msp_look=dark';
document.body.innerHTML = copy;
await settle();
// A page that never turns, and the same element refreshed in place
document.body.innerHTML = element('light');
await settle();
document.querySelector('[data-controller]').dataset.nativeAppearancePageValue = '';
await settle();

const sent = [...globalThis.__sent];
// Turbo writes the same address again; Compare adds its choice; the next page's address comes while this page still stands
const heard = (act) => {
    const before = globalThis.__sent.length;
    act();

    return globalThis.__sent.length - before;
};
const rewritten = { same: heard(() => rewrite('/en/puzzle')), other: heard(() => rewrite('/en/puzzle?kind=pairs')), nextPage: heard(() => rewrite('/en/events')) };
rewrite('/en/puzzle?kind=pairs');
const waiting = [...later.values()].filter(Boolean).sort((a, b) => a.ms - b.ms);
const again = waiting.map(({ ms, run }) => ({ after: ms, said: heard(run) }));
rewritten.muchLater = heard(() => rewrite('/en/puzzle?q=cat'));

process.stdout.write(JSON.stringify({
    sent,
    again,
    rewritten,
    last: globalThis.__sent.at(-1),
    words: Object.fromEntries(['', 'msp_look=light', 'a=b; msp_look=dark; c=d', 'msp_look=auto', 'msp_look=Dark', 'my_msp_look=dark', 'msp_look='].map((cookies) => [cookies, chosenAppearance(cookies)])),
}));
process.exit(0);
