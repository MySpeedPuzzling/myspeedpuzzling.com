// Runs the real partner_finder_controller.js (with the real @hotwired/stimulus) in jsdom on the page the server rendered, for
// tests/PartnerFinderFilterScriptTest.php. The page's HTML comes on stdin; what is seen after every step is printed.

import { readFileSync } from 'node:fs';
import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';
import { createVirtualClock, installVirtualClock } from './harness-clock.mjs';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const stimulusUrl = pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href;

registerHooks({
    resolve(specifier, context, nextResolve) {
        return specifier === '@hotwired/stimulus' ? { url: stimulusUrl, format: 'module', shortCircuit: true } : nextResolve(specifier, context);
    },
});

const { window } = new JSDOM(readFileSync(0, 'utf8'), { url: 'https://example.test/en/events/one/partners', pretendToBeVisual: true });

for (const name of ['window', 'document', 'MutationObserver', 'Element', 'HTMLElement', 'Node', 'Event', 'CustomEvent', 'KeyboardEvent', 'MouseEvent']) {
    globalThis[name] = name === 'window' ? window : window[name];
}

const clock = createVirtualClock();
installVirtualClock(clock, [window]);

const { Application } = await import(stimulusUrl);
const { default: PartnerFinder } = await import('../assets/controllers/partner_finder_controller.js');
const application = new Application(window.document.documentElement);
application.register('partner-finder', PartnerFinder);
await application.start();

const settle = () => clock.advance(20);
const all = (selector) => [...document.querySelectorAll(selector)];
const words = (element) => element.textContent.trim().replace(/\s+/g, ' ');
const press = async (selector) => {
    document.querySelector(selector).click();
    await settle();
};

const seen = () => ({
    rows: all('.pf-list .pf-listing').filter((row) => !row.hidden).map((row) => row.dataset.order),
    count: words(document.querySelector('.filter-count')),
    kind: words(document.querySelector('.seg-switch [aria-pressed="true"]')),
    pills: all('.filter-bar > .filter-pill--chosen').map(words),
    nothing: document.querySelector('[data-partner-finder-target="noMatch"]').hidden ? null : words(document.querySelector('[data-nothing-found]')),
});

const steps = {};
await settle();
steps.start = seen();

await press('[data-kind="pair"]');
steps.pair = seen();

const from = async (code) => {
    const country = document.querySelector('[data-partner-finder-target="country"]');
    country.value = code;
    country.dispatchEvent(new window.Event('change', { bubbles: true }));
    await settle();
};

await from('gb');
steps.pairFromBritain = seen();

await from('de');
steps.pairFromGermany = seen();

await press('.filter-row-end .filter-clear');
steps.cleared = seen();

await press('[data-partner-finder-target="strength"][value="sky"]');
steps.sky = seen();

await press('.filter-bar .filter-pill-remove');
steps.skyTakenAway = seen();

await press('[data-sort="fastest"]');
steps.fastest = { order: words(document.querySelector('.filter-sort-words')), rows: seen().rows };

console.log(JSON.stringify(steps));
process.exit(0);
