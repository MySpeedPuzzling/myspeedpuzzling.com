// Runs assets/controllers/player_search_autocomplete_controller.js with the real Stimulus and Tom Select in jsdom, on a field
// that Symfony UX Autocomplete would build: it hands its settings over in `autocomplete:pre-connect`. Types one word after another
// into it; `answers` = what the server says to each. Driven by tests/PlayerSearchPickerScriptTest.php over stdin.

import { readFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import { createVirtualClock, installVirtualClock } from './harness-clock.mjs';

const require = createRequire(import.meta.url);
const { answers, typed, slow, town } = JSON.parse(readFileSync(0, 'utf8'));
const { JSDOM } = require('jsdom');

const dom = new JSDOM(`<!doctype html><html><body><div data-controller="player-search-autocomplete" data-player-search-autocomplete-url-value="/players"${town ? '' : ' data-player-search-autocomplete-town-value="false"'}><input id="field"></div></body></html>`, { url: 'https://example.test/', pretendToBeVisual: true });

for (const name of ['document', 'navigator', 'HTMLElement', 'Element', 'Node', 'Event', 'KeyboardEvent', 'MouseEvent', 'FocusEvent', 'CustomEvent', 'MutationObserver']) {
    Object.defineProperty(globalThis, name, { value: dom.window[name], configurable: true, writable: true });
}
globalThis.window = dom.window;
globalThis.getComputedStyle = dom.window.getComputedStyle.bind(dom.window);

const clock = createVirtualClock();
installVirtualClock(clock, [dom.window]);

const asked = [];
globalThis.fetch = async (url) => {
    const query = new URL(url, 'https://example.test').searchParams.get('query');
    asked.push(query);
    await new Promise((resolve) => setTimeout(resolve, query === slow ? 2000 : 10));

    return { json: async () => answers[query] ?? [] };
};

const { Application } = await import('@hotwired/stimulus');
const { default: PlayerSearchController } = await import('../assets/controllers/player_search_autocomplete_controller.js');
const TomSelect = require('tom-select');

const application = new Application(dom.window.document.documentElement);
await application.start();
application.register('player-search-autocomplete', PlayerSearchController);
await clock.advance(20);

const field = dom.window.document.getElementById('field');
const options = { valueField: 'value', labelField: 'text', searchField: ['text'], loadThrottle: 100, refreshThrottle: 0 };
field.dispatchEvent(new dom.window.CustomEvent('autocomplete:pre-connect', { bubbles: true, detail: { options } }));
const tom = new TomSelect(field, options);
tom.focus();

const lists = [];
for (const word of typed) {
    tom.control_input.value = word;
    tom.control_input.dispatchEvent(new dom.window.Event('input', { bubbles: true }));
    await clock.advance(400);
    lists.push([...tom.dropdown_content.querySelectorAll('.option')].map((row) => [...row.querySelectorAll('.pick-row__name, .pick-row__facts > span, [data-player-words]')].map((part) => part.textContent.trim())));
}
await clock.advance(3000);
const last = [...tom.dropdown_content.querySelectorAll('.option')].map((row) => row.dataset.value);
tom.addItem(last[0]);

process.stdout.write(JSON.stringify({ lists, last, asked, chosen: tom.control.querySelector('.item').textContent }));
process.exit(0);
