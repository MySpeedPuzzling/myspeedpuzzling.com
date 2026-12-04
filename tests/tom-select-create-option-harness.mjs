// Builds the real Tom Select (the project's node_modules) in jsdom the way the brand and puzzle pickers do - `create`,
// the "Add as a new …" card (renderCreateOption) and realMatchesFirst() from assets/tom_select_create_option.js - types
// into it like a player and prints what the list shows and what got picked, as JSON. Driven by
// tests/TomSelectCreateOptionScriptTest.php over stdin.

import { readFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import { realMatchesFirst, renderCreateOption } from '../assets/tom_select_create_option.js';

const require = createRequire(import.meta.url);
const input = JSON.parse(readFileSync(0, 'utf8'));
const { JSDOM } = require('jsdom');

const dom = new JSDOM('<!doctype html><html><body><form><input type="text" id="field"></form></body></html>', { pretendToBeVisual: true });

for (const name of ['window', 'document', 'navigator', 'HTMLElement', 'Element', 'Node', 'Event', 'KeyboardEvent', 'MouseEvent', 'FocusEvent', 'CustomEvent', 'getComputedStyle']) {
    const value = name === 'window' ? dom.window : (name === 'document' ? dom.window.document : dom.window[name]);
    Object.defineProperty(globalThis, name, { value: typeof value === 'function' && name === 'getComputedStyle' ? value.bind(dom.window) : value, configurable: true, writable: true });
}

const TomSelect = require('tom-select');
const pause = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

const KEYS = { Enter: 13, ArrowDown: 40, ArrowUp: 38 };

function press(tom, key) {
    const event = new dom.window.KeyboardEvent('keydown', { key, bubbles: true, cancelable: true });
    Object.defineProperty(event, 'keyCode', { value: KEYS[key] });
    Object.defineProperty(event, 'which', { value: KEYS[key] });
    tom.control_input.dispatchEvent(event);
}

function type(tom, text) {
    tom.control_input.value = text;
    tom.control_input.dispatchEvent(new dom.window.Event('input', { bubbles: true }));
}

// What the list shows, top to bottom: "*" marks the highlighted row, "+" the "Add as a new …" card
function rows(tom) {
    return Array.from(tom.dropdown_content.querySelectorAll('[data-selectable]')).map((row) => (row.classList.contains('active') ? '*' : '')
        + (row.classList.contains('create') ? '+' + row.querySelector('.create__name')?.textContent : row.textContent.trim()));
}

async function scenario({ options, create = true, firstMatchFirst = true, typed, wait = true, keys = [], later = null }) {
    const element = dom.window.document.getElementById('field');
    element.value = '';

    const tom = new TomSelect(element, {
        create,
        persist: false,
        maxItems: 1,
        closeAfterSelect: true,
        createOnBlur: true,
        valueField: 'value',
        labelField: 'name',
        searchField: ['name'],
        options,
        render: {
            option: (item, escape) => `<div>${escape(item.name ?? item.value)}</div>`,
            item: (item, escape) => `<div>${escape(item.name ?? item.value)}</div>`,
            option_create: (data, escape) => renderCreateOption('Add as a new puzzle', data.input, escape),
        },
    });

    if (firstMatchFirst) {
        realMatchesFirst(tom);
        // A second call (a reconnect) changes nothing
        realMatchesFirst(tom);
    }

    tom.focus();
    type(tom, typed);

    if (wait) {
        await pause(350);
    }

    // The puzzle picker gets its brand's puzzles after a fetch: added, then the open list is built again
    if (later !== null) {
        tom.addOptions(later);
        tom.refreshOptions(tom.isOpen);
    }

    const shown = rows(tom);
    const lastRowIsCreate = tom.dropdown_content.lastElementChild?.classList.contains('create') ?? false;

    for (const key of keys) {
        press(tom, key);
    }

    const value = tom.getValue();
    const result = {
        rows: shown,
        lastRowIsCreate,
        // The card sticks to the bottom of the list (_tom-select.scss)
        sticky: tom.wrapper.classList.contains('ts-create-last'),
        value,
        picked: value === '' ? null : (tom.options[value]?.name ?? value),
    };

    tom.destroy();

    return result;
}

const results = [];

for (const item of input.scenarios) {
    results.push(await scenario(item));
}

process.stdout.write(JSON.stringify(results));
dom.window.close();
