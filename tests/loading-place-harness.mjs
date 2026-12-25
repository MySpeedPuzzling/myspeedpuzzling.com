// The places that load after the page (assets/controllers/loading_place_controller.js, the real Stimulus in jsdom) for
// tests/LoadingPlaceScriptTest.php: a frame with two parts, a frame that is filled already, a box a script fills. Prints
// what stands there after a failed load, after "Try again", and what was asked for again.

import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';
import { createVirtualClock, installVirtualClock } from './harness-clock.mjs';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const stimulusUrl = pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href;
const live = 'data:text/javascript,export const getComponent = async (element) => element.component;';

registerHooks({
    resolve(specifier, context, next) {
        if (specifier === '@hotwired/stimulus') return { url: stimulusUrl, format: 'module', shortCircuit: true };
        if (specifier === '@symfony/ux-live-component') return { url: live, format: 'module', shortCircuit: true };

        return next(specifier, context);
    },
});

const shapes = '<div class="ls" data-loading-place-target="shapes"><div class="ls-shapes">shapes</div><template><p class="ls-words">This did not load. <button class="ls-again" data-action="loading-place#retry">Try again</button></p></template></div>';
const dom = new JSDOM(`<!doctype html><html><body>
    <turbo-frame id="frame" src="/part" data-controller="loading-place"><section aria-busy="true"><h2>One</h2> ${shapes}</section> <h2>Two</h2> ${shapes}</turbo-frame>
    <turbo-frame id="filled" src="/filled" data-controller="loading-place"><p>Content</p></turbo-frame>
    <turbo-frame id="again" src="/bell" data-controller="loading-place"></turbo-frame>
    <div id="script" data-controller="loading-place">${shapes}</div>
    <div id="live" data-controller="live"><div id="place" data-controller="loading-place" data-loading-place-live-value="true" aria-busy="true">${shapes}</div></div>
</body></html>`);
const { window } = dom;
globalThis.window = window;
for (const name of ['document', 'MutationObserver', 'Element', 'HTMLElement', 'Node', 'Event', 'CustomEvent', 'KeyboardEvent', 'MouseEvent']) {
    globalThis[name] = window[name];
}

const $ = (id) => window.document.getElementById(id);
const settle = () => clock.advance(20);
const busy = () => window.document.querySelectorAll('[aria-busy="true"]').length;
const words = (id) => $(id).textContent.replace(/\s+/g, ' ').trim();

// The Live component: its first request is lost
const hooks = {};
let renders = 0;
$('live').component = {
    element: $('live'),
    backendRequest: { promise: Promise.reject(new Error('offline')) },
    on: (name, run) => { hooks[name] = run; },
    off: (name) => { delete hooks[name]; },
    render() { renders += 1; this.backendRequest = { promise: new Promise(() => {}) }; },
};

const clock = createVirtualClock();
installVirtualClock(clock, [window]);

const { Application } = await import('@hotwired/stimulus');
const { default: LoadingPlace } = await import('../assets/controllers/loading_place_controller.js');
const application = new Application(window.document.documentElement);
application.register('loading-place', LoadingPlace);
await application.start();
await settle();

const missing = (id) => {
    const event = new window.CustomEvent('turbo:frame-missing', { bubbles: true, cancelable: true });
    $(id).dispatchEvent(event);

    return event.defaultPrevented;
};
const asked = [];
new window.MutationObserver((list) => list.forEach(() => asked.push($('frame').getAttribute('src')))).observe($('frame'), { attributes: true, attributeFilter: ['src'] });
$('script').addEventListener('loading-place:again', () => asked.push('script'));

const out = { prevented: missing('frame'), filledPrevented: missing('filled') };
$('script').dispatchEvent(new window.CustomEvent('loading-place:failed'));
out.failed = { frame: words('frame'), alerts: $('frame').querySelectorAll('[role="alert"]').length, filled: words('filled'), script: words('script'), live: words('live'), busy: busy() };

// Stimulus sees the new buttons
await settle();
for (const id of ['frame', 'script', 'live']) {
    $(id).querySelector('.ls-again').click();
}
await settle();

out.again = { frame: words('frame'), script: words('script'), live: words('live'), asked, renders, busy: busy(), focus: window.document.activeElement.id };
hooks['render:started']();
hooks['render:finished']();
out.rendered = { words: words('live'), focus: window.document.activeElement.id };

// A frame its script fills and loads: the shapes come after the controller, the script takes `src` away after a failure
const again = $('again');
const state = () => [words('again'), again.getAttribute('src')];
let calls = 0;
again.addEventListener('loading-place:again', () => { calls += 1; });
again.innerHTML = shapes;
await settle();
missing('again');
again.removeAttribute('src');
out.taken = [state()];
again.dispatchEvent(new window.CustomEvent('loading-place:waiting'));
out.taken.push(state());
await settle();
missing('again');
await settle();
again.querySelector('.ls-again').click();
out.taken.push(state(), calls);
process.stdout.write(JSON.stringify(out));
process.exit(0);
