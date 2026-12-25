// jump_link_controller.js `glide` with the real Stimulus in jsdom, for tests/JumpLinkScriptTest.php: taps the links of a
// page one after another and prints for each: was the tap taken from the browser and Turbo, the address, the history's
// length, what Turbo's history was told and where it was scrolled without the glide.

import path from 'node:path';
import { createRequire, registerHooks } from 'node:module';
import { pathToFileURL } from 'node:url';
import { createVirtualClock, installVirtualClock } from './harness-clock.mjs';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const stimulusUrl = pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href;
const turboUrl = 'data:text/javascript,export const session = { history: { restorationIdentifier: "kept", replace: (url, id) => { globalThis.told = `${url.hash} ${id}`; } } };';
registerHooks({
    resolve: (specifier, context, next) => ({
        '@hotwired/stimulus': { url: stimulusUrl, format: 'module', shortCircuit: true },
        '@hotwired/turbo': { url: turboUrl, format: 'module', shortCircuit: true },
    })[specifier] ?? next(specifier, context),
});

const { window } = new JSDOM(`<!DOCTYPE html><body>
    <a id="own" href="#place" data-controller="jump-link" data-action="jump-link#glide"><b>word</b></a>
    <div data-controller="jump-link" data-action="click->jump-link#glide">
        <a id="held" href="#other">x</a> <a id="missing" href="#nowhere">x</a> <a id="away" href="/elsewhere">x</a>
    </div>
    <a id="instant" href="#place" data-controller="jump-link" data-action="jump-link#glide" data-jump-link-instant-param="true">x</a>
    <section id="place"></section><section id="other"></section></body>`, { url: 'https://example.test/page' });

for (const name of ['window', 'document', 'MutationObserver', 'Element', 'HTMLElement', 'Node', 'Event', 'CustomEvent', 'MouseEvent', 'KeyboardEvent']) {
    Object.defineProperty(globalThis, name, { value: name === 'window' ? window : window[name], configurable: true, writable: true });
}

window.Element.prototype.scrollIntoView = function () { globalThis.scrolled = `${this.id} ${window.document.documentElement.style.scrollBehavior}`; };

const clock = createVirtualClock();
installVirtualClock(clock, [window]);

const { Application } = await import('@hotwired/stimulus');
const { default: JumpLink } = await import('../assets/controllers/jump_link_controller.js');
const application = new Application();
application.register('jump-link', JumpLink);
await application.start();
await clock.advance(0);

const before = window.history.length;
const facts = {};

for (const [name, selector, init] of [['own', '#own b'], ['held', '#held'], ['missing', '#missing'], ['away', '#away'], ['newTab', '#own', { metaKey: true }], ['instant', '#instant']]) {
    globalThis.told = null;
    globalThis.scrolled = null;
    const click = new window.MouseEvent('click', { bubbles: true, cancelable: true, ...init });
    // jsdom would follow the link itself
    window.addEventListener('click', (event) => { facts[name] = [event.defaultPrevented]; event.preventDefault(); }, { once: true });
    window.document.querySelector(selector).dispatchEvent(click);
    facts[name].push(window.location.hash, window.history.length - before, globalThis.told, globalThis.scrolled);
}

process.stdout.write(JSON.stringify(facts));
