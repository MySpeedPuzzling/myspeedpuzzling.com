// The end of a list (assets/controllers/show_more_controller.js, the real Stimulus in jsdom) for tests/ShowMoreScriptTest.php.
// Input on stdin: {tap: 'button'|'all'|'text'|null, keys, last, quiet}; prints the observed facts as JSON.

import { readFileSync } from 'node:fs';
import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';
import { createVirtualClock, installVirtualClock } from './harness-clock.mjs';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const input = JSON.parse(readFileSync(0, 'utf8'));
const stimulusUrl = pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href;

registerHooks({
    resolve(specifier, context, nextResolve) {
        return specifier === '@hotwired/stimulus' ? { url: stimulusUrl, format: 'module', shortCircuit: true } : nextResolve(specifier, context);
    },
});

const rows = (from, count) => Array.from({ length: count }, (_, i) => `<li id="row-${from + i}">row</li>`).join('');
const end = (count) => `<div data-controller="show-more" data-action="click->show-more#tapped:capture" data-show-more-list-value="#list > li"${input.quiet ? '' : ' data-show-more-came-value="More is shown" data-show-more-all-came-value="Everything is shown"'}>`
    + `<button id="button" data-show-more-target="button">Show 2 more</button><p>${input.counted === false ? '' : `<span id="text" data-show-more-count>${count}</span>`}<button id="all" data-show-more-target="button">Show all</button></p></div>`;
const dom = new JSDOM(`<!doctype html><html><body><ul id="list">${rows(1, 2)}</ul><div id="end">${end('2 of 6')}</div></body></html>`);
const { window } = dom;
for (const name of ['window', 'document', 'MutationObserver', 'Element', 'HTMLElement', 'Node', 'Event', 'CustomEvent', 'MouseEvent', 'KeyboardEvent']) {
    globalThis[name] = name === 'window' ? window : window[name];
}

const clock = createVirtualClock();
installVirtualClock(clock, [window]);

const { Application } = await import('@hotwired/stimulus');
const { default: ShowMore } = await import('../assets/controllers/show_more_controller.js');
const application = new Application(window.document.documentElement);
application.register('show-more', ShowMore);
await application.start();
const settle = (ms = 20) => clock.advance(ms);
await settle();
window.scrollTo = (options) => {
    window.scrollY = options.top;
};
window.scrollY = 700;

if (input.tap) {
    window.document.getElementById(input.tap).dispatchEvent(new window.MouseEvent('click', { bubbles: true, detail: input.keys ? 0 : 1 }));
}

// The answer: the new rows, and the end of the list drawn anew (a frame, a morph) or gone
window.document.getElementById('list').insertAdjacentHTML('beforeend', rows(3, 2));
window.scrollY = 200; // the emptied frame lost the place
window.document.getElementById('end').innerHTML = input.last ? '' : end('4 of 6');
await settle(150);

if (clock.errors.length > 0) {
    throw clock.errors[0];
}

process.stdout.write(JSON.stringify({
    focus: window.document.activeElement?.id ?? '',
    ring: window.document.activeElement?.getAttribute('data-show-more-first') ?? null,
    y: window.scrollY,
    said: window.document.querySelector('[role="status"]')?.textContent ?? null,
}));
process.exit(0);
