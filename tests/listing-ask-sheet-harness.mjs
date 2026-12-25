// The offers of the sell/swap request sheet (assets/controllers/listing_ask_sheet_controller.js, the real Stimulus in jsdom)
// for tests/ListingAskSheetScriptTest.php. Prints the facts as JSON.

import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const stimulus = pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href;

registerHooks({
    resolve: (specifier, context, nextResolve) => (specifier === '@hotwired/stimulus'
        ? { url: stimulus, format: 'module', shortCircuit: true }
        : nextResolve(specifier, context)),
});

const group = (seller) => `<div data-listing-ask-sheet-target="group"><div data-listing-ask-sheet-target="row" data-swap="1"></div>
    ${Array.from({ length: 12 }, (_, offer) => `<input type="checkbox" id="${seller}-${offer}" name="offers[${seller}][]" data-action="listing-ask-sheet#offerChanged">`).join('')}
    <div role="status"><div id="${seller}-full" data-listing-ask-sheet-target="full" hidden>Up to 10</div></div></div>`;
const { window } = new JSDOM(`<!doctype html><body><form data-controller="listing-ask-sheet" data-listing-ask-sheet-send-text-value="{}">${group('anna')}${group('ben')}<button data-listing-ask-sheet-target="submit"></button></form></body>`);
for (const name of ['window', 'document', 'MutationObserver', 'Element', 'HTMLElement', 'Node', 'Event', 'CustomEvent', 'KeyboardEvent', 'MouseEvent']) {
    globalThis[name] = name === 'window' ? window : window[name];
}
let shown = 0;
window.Element.prototype.scrollIntoView = () => { shown += 1; };

const { Application } = await import(stimulus);
const { default: ListingAskSheetController } = await import('../assets/controllers/listing_ask_sheet_controller.js');
const application = new Application(document.documentElement);
application.register('listing-ask-sheet', ListingAskSheetController);
await application.start();

const tick = (id) => document.getElementById(id).click();
const facts = () => ({
    ticked: document.querySelectorAll('input[name="offers[anna][]"]:checked').length,
    said: ['anna', 'ben'].filter((seller) => !document.getElementById(`${seller}-full`).hidden),
    shown,
});

const out = {};
for (let offer = 0; offer < 10; offer++) tick(`anna-${offer}`);
out.ten = facts();
tick('anna-10');
out.eleventh = facts();
tick('ben-0');
out.anotherSeller = facts();
tick('anna-0');
out.oneTakenOut = facts();
tick('anna-10');
out.tenAgain = facts();

process.stdout.write(JSON.stringify(out));
process.exit(0);
