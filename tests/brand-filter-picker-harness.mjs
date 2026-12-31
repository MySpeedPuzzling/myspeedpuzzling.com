// Runs assets/controllers/marketplace_brand_filter_controller.js (the brand and artist pickers of the filters) with the
// real Stimulus and Tom Select in jsdom, then restores the field the way the apps' page cache does
// (assets/native_page_cache.js takeWidgetsBack: the plain field, its built widget gone) and connects it again. Driven by
// tests/BrandFilterPickerScriptTest.php: {chosen, leftFirst} on stdin, JSON back. leftFirst: the page left the document
// before it was copied - its picker is taken down first, and Tom Select puts back the options it was built from.

import { readFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import { createVirtualClock, installVirtualClock } from './harness-clock.mjs';

const require = createRequire(import.meta.url);
const { chosen, leftFirst } = JSON.parse(readFileSync(0, 'utf8'));
const { JSDOM } = require('jsdom');

const dom = new JSDOM('<!doctype html><html><body><div id="box"><select data-controller="marketplace-brand-filter" data-marketplace-brand-filter-kind-value="brand" data-marketplace-brand-filter-count-value=\'{"message":"{1}%count% offer|[0,Inf[%count% offers","locale":"en"}\'>'
    + '<option value="">Search by name...</option><option value="Trefl" data-data=\'{"name":"Trefl","count":6,"logo":"/trefl.png"}\'>Trefl (6)</option><option value="Harbour Press" data-data=\'{"name":"Harbour Press","count":2,"logo":null}\'>Harbour Press (2)</option>'
    + '</select></div></body></html>', { url: 'https://example.test/', pretendToBeVisual: true });

for (const name of ['document', 'navigator', 'HTMLElement', 'Element', 'Node', 'Event', 'KeyboardEvent', 'MouseEvent', 'FocusEvent', 'CustomEvent', 'MutationObserver']) {
    Object.defineProperty(globalThis, name, { value: dom.window[name], configurable: true, writable: true });
}
globalThis.window = dom.window;
globalThis.getComputedStyle = dom.window.getComputedStyle.bind(dom.window);

const clock = createVirtualClock();
installVirtualClock(clock, [dom.window]);

const { Application } = await import('@hotwired/stimulus');
const { default: BrandFilterController } = await import('../assets/controllers/marketplace_brand_filter_controller.js');
const pause = () => clock.advance(20);
const box = dom.window.document.getElementById('box');
const state = () => {
    const select = box.querySelector('select');

    return {
        value: select.value,
        shown: box.querySelector('.ts-control .item')?.firstChild.textContent ?? null,
        placeholder: select.tomselect.settings.placeholder,
        offered: Object.keys(select.tomselect.options),
    };
};

const application = new Application(dom.window.document.documentElement);
await application.start();
application.register('marketplace-brand-filter', BrandFilterController);
await pause();
if (chosen !== null) {
    box.querySelector('select').tomselect.setValue(chosen);
}
const before = state();

// The copy: plain HTML, only what is chosen is carried over by its place in the list (Turbo's PageSnapshot.clone)
const source = box.querySelector('select');
if (leftFirst) {
    box.replaceChildren();
    await pause();
}
const copy = source.cloneNode(true);
copy.classList.remove('tomselected', 'ts-hidden-accessible');
[...copy.options].forEach((option) => { option.selected = false; });
[...source.selectedOptions].forEach((option) => { copy.options[option.index].selected = true; });
// What a script reading the field before the picker is built again meets (Live does)
const restored = { value: copy.value, first: copy.options[0].value };
box.replaceChildren(copy);
await pause();

const after = state();
const picker = box.querySelector('select').tomselect;
picker.refreshOptions(true);
const listed = [...picker.dropdown_content.querySelectorAll('.option')].map((row) => [
    row.querySelector('.pick-row--brand .pick-row__name')?.textContent, row.querySelector('.pick-row__facts')?.textContent.trim(), row.querySelector('img')?.getAttribute('src') ?? null,
]);

process.stdout.write(JSON.stringify({ before, restored, after, listed }));
process.exit(0);
