// Types into the artist picker (assets/controllers/artist_picker_controller.js) with the real Stimulus and Tom Select in jsdom, for
// tests/ArtistPickerScriptTest.php. Prints what the list shows ("*" the marked row, "+" the card) and what Enter took, for
// each {typed, create} given on stdin. Faked: fetch (the artists found).

import { readFileSync } from 'node:fs';
import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const stimulusUrl = pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href;

registerHooks({
    resolve: (specifier, context, next) => (specifier === '@hotwired/stimulus' ? { url: stimulusUrl, format: 'module', shortCircuit: true } : next(specifier, context)),
});

const { window } = new JSDOM('<!doctype html><html lang="en"><body></body></html>', { url: 'https://example.test/', pretendToBeVisual: true });

for (const name of ['window', 'document', 'navigator', 'MutationObserver', 'Element', 'HTMLElement', 'HTMLSelectElement', 'Node', 'Event', 'CustomEvent', 'KeyboardEvent', 'FocusEvent', 'Option', 'getComputedStyle']) {
    const value = name === 'window' ? window : window[name];
    Object.defineProperty(globalThis, name, { value: name === 'getComputedStyle' ? value.bind(window) : value, configurable: true, writable: true });
}
window.document.hasFocus = () => true;

const ARTISTS = [{ id: 'a1', name: 'Mara Inkwell', count: 12, otherNames: [] }, { id: 'a2', name: 'Maren Fold', count: 3, otherNames: [] }];
globalThis.fetch = window.fetch = async () => ({ ok: true, status: 200, json: async () => ({ artists: structuredClone(ARTISTS) }) });

const { Application } = await import('@hotwired/stimulus');
const application = Application.start(document.documentElement);
application.register('artist-picker', (await import('../assets/controllers/artist_picker_controller.js')).default);

const until = async (done) => {
    for (const start = Date.now(); !done() && Date.now() - start < 5000;) {
        await new Promise((resolve) => { setTimeout(resolve, 5); });
    }
};
const results = [];

for (const { typed, create } of JSON.parse(readFileSync(0, 'utf8'))) {
    document.body.innerHTML = `<div data-controller="artist-picker" data-artist-picker-url-value="/artists" data-artist-picker-create-value="${create}" data-artist-picker-texts-value='{"create":"Add as a new artist","noResults":"Nobody"}'><select multiple data-artist-picker-target="select"></select></div>`;
    const select = document.querySelector('select');
    await until(() => select.tomselect !== undefined);
    const picker = select.tomselect;
    picker.focus();
    await until(() => picker.options.a1 !== undefined);
    picker.control_input.value = typed;
    picker.control_input.dispatchEvent(new window.Event('input', { bubbles: true }));
    // The answer of the server is there and the list built with it
    await until(() => picker.loadedSearches[typed] && picker.loading === 0 && !picker.refreshTimeout);
    const rows = [...picker.dropdown_content.querySelectorAll('[data-selectable]')].map((row) => `${row.classList.contains('active') ? '*' : ''}${row.classList.contains('create') ? `+${row.querySelector('.create__label').textContent}: ${row.querySelector('.create__name').textContent}` : row.querySelector('.pick-row__name').textContent}`);
    const nobody = picker.dropdown_content.querySelector('.no-results')?.textContent ?? null;
    const event = new window.KeyboardEvent('keydown', { key: 'Enter', bubbles: true, cancelable: true });
    Object.defineProperty(event, 'keyCode', { value: 13 });
    picker.control_input.dispatchEvent(event);
    results.push({ rows, nobody, taken: [...picker.items] });
}

process.stdout.write(JSON.stringify(results), () => process.exit(0));
