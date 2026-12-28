// The real pwa_lifecycle_controller.js with the real Stimulus in jsdom, for tests/UnsavedTypingTest.php: the page is left
// and the browser brings it back whole. Input: { html, steps: [[event, selector, detail?]], persisted, and for the look:
// cookie, isDark (the device), type (how the page was loaded), inFront (a tab that comes in front instead of Back) }. Prints how
// often the page was loaded again (jsdom reports a reload as a navigation it does not do).

import path from 'node:path';
import { createRequire, registerHooks } from 'node:module';
import { pathToFileURL } from 'node:url';
import { createVirtualClock, installVirtualClock } from './harness-clock.mjs';

const require = createRequire(import.meta.url);
const { JSDOM, VirtualConsole } = require('jsdom');
const stimulusUrl = pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href;
registerHooks({
    resolve: (specifier, context, next) => (specifier === '@hotwired/stimulus'
        ? { url: stimulusUrl, format: 'module', shortCircuit: true }
        : next(specifier, context)),
});

const input = JSON.parse(process.argv[2]);
let reloads = 0;
const virtualConsole = new VirtualConsole();
virtualConsole.on('jsdomError', (error) => {
    if (!/navigation/.test(error.message)) throw error;
    reloads++;
});
const { window } = new JSDOM(`<!DOCTYPE html><body data-controller="pwa-lifecycle">${input.html}</body>`, { url: 'https://example.test/', virtualConsole });
window.matchMedia = (question) => ({ matches: question.includes('color-scheme') && input.isDark === true });
window.document.cookie = input.cookie ?? '';
window.performance.getEntriesByType = () => [{ type: input.type ?? 'navigate' }];
Object.defineProperty(window.document, 'visibilityState', { value: 'visible' });

for (const name of ['window', 'document', 'navigator', 'MutationObserver', 'Element', 'HTMLElement', 'Node', 'Event', 'CustomEvent']) {
    Object.defineProperty(globalThis, name, { value: name === 'window' ? window : window[name], configurable: true, writable: true });
}

const clock = createVirtualClock();
installVirtualClock(clock, [window]);

const { Application } = await import('@hotwired/stimulus');
const { default: PwaLifecycle } = await import('../assets/controllers/pwa_lifecycle_controller.js');
const application = new Application();
application.register('pwa-lifecycle', PwaLifecycle);
await application.start();
await clock.advance(0);

for (const [name, selector, detail] of input.steps) {
    const target = window.document.querySelector(selector);
    name === 'remove' ? target.remove() : target.dispatchEvent(new window.CustomEvent(name, { bubbles: true, cancelable: true, detail }));
}

const back = new window.Event('pageshow');
Object.defineProperty(back, 'persisted', { value: input.persisted ?? true });
input.inFront ? window.document.dispatchEvent(new window.Event('visibilitychange')) : window.dispatchEvent(back);
process.stdout.write(String(reloads));
