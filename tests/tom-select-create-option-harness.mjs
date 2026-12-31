// Builds the real Tom Select (the project's node_modules) in jsdom the way the brand and puzzle pickers do - `create`,
// the "Add as a new …" card (renderCreateOption) and realMatchesFirst() from assets/tom_select_create_option.js - types
// into it like a player and prints what the list shows and what got picked, as JSON. Driven by
// tests/TomSelectCreateOptionScriptTest.php over stdin.

import { readFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import { installCreateOptionLabels, realMatchesFirst, renderCreateOption } from '../assets/tom_select_create_option.js';
import { showListHelp } from '../assets/tom_select_list_help.js';
import { installPunctuationSearch } from '../assets/tom_select_punctuation.js';

const require = createRequire(import.meta.url);
const input = JSON.parse(readFileSync(0, 'utf8'));
const { JSDOM } = require('jsdom');

const dom = new JSDOM('<!doctype html><html><body><form><input type="text" id="field"></form></body></html>', { url: 'https://example.test/', pretendToBeVisual: true });

for (const name of ['window', 'document', 'navigator', 'HTMLElement', 'Element', 'Node', 'Event', 'KeyboardEvent', 'MouseEvent', 'FocusEvent', 'CustomEvent', 'getComputedStyle']) {
    const value = name === 'window' ? dom.window : (name === 'document' ? dom.window.document : dom.window[name]);
    Object.defineProperty(globalThis, name, { value: typeof value === 'function' && name === 'getComputedStyle' ? value.bind(dom.window) : value, configurable: true, writable: true });
}

const TomSelect = require('tom-select');
installPunctuationSearch(dom.window.document);
installCreateOptionLabels(dom.window.document);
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

async function scenario({ options, create = true, firstMatchFirst = true, typed, wait = true, keys = [], later = null, help = null, label = null, searchField = ['name'] }) {
    const element = dom.window.document.getElementById('field');
    element.value = '';
    delete element.dataset.listHelp;
    delete element.dataset.createLabel;
    element.removeAttribute('aria-describedby');

    if (help !== null) {
        element.dataset.listHelp = help;
        element.setAttribute('aria-describedby', 'field_help');
    }

    if (label !== null) {
        element.dataset.createLabel = label;
    }

    let tom;
    const settings = {
        create,
        persist: false,
        maxItems: 1,
        closeAfterSelect: true,
        createOnBlur: true,
        valueField: 'value',
        labelField: 'name',
        searchField,
        options,
        // Symfony UX Autocomplete's own for options with HTML (#createAutocompleteWithHtmlContents() in its controller.js)
        score: (search) => {
            const scoringFunction = tom?.getScoreFunction(search);

            return (item) => scoringFunction?.({ ...item, text: item.name });
        },
        render: {
            option: (item, escape) => `<div>${escape(item.name ?? item.value)}</div>`,
            item: (item, escape) => `<div>${escape(item.name ?? item.value)}</div>`,
            option_create: (data, escape) => renderCreateOption('Add as a new puzzle', data.input, escape),
        },
    };
    // As Symfony UX Autocomplete does right before it builds the picker
    element.dispatchEvent(new dom.window.CustomEvent('autocomplete:pre-connect', { bubbles: true, detail: { options: settings } }));
    tom = new TomSelect(element, settings);
    // ... and right after
    element.dispatchEvent(new dom.window.CustomEvent('autocomplete:connect', { bubbles: true, detail: { tomSelect: tom, options: settings } }));

    if (firstMatchFirst) {
        realMatchesFirst(tom);
        // A second call (a reconnect) changes nothing
        realMatchesFirst(tom);
    }

    showListHelp(tom);
    showListHelp(tom);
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
    const createLabel = tom.dropdown_content.querySelector('.create__label')?.textContent ?? null;
    const lastRowIsCreate = tom.dropdown_content.lastElementChild?.classList.contains('create') ?? false;

    for (const key of keys) {
        press(tom, key);
    }

    const value = tom.getValue();
    const result = {
        rows: shown,
        label: createLabel,
        lastRowIsCreate,
        // The lines under the rows, outside the list box, and what the field a screen reader stands in is described by
        help: Array.from(tom.dropdown.querySelectorAll(':scope > .ts-list-help[aria-hidden="true"]')).map((line) => line.textContent),
        describedBy: tom.control_input.getAttribute('aria-describedby'),
        // The card sticks to the bottom of the list (_tom-select.scss)
        sticky: tom.wrapper.classList.contains('ts-create-last'),
        value,
        picked: value === '' ? null : (tom.options[value]?.name ?? value),
    };

    tom.destroy();

    return result;
}

// The real person picker (multiscan_picker_controller.js on its own <select>, with suggestions in groups and a player
// search that answers after `searchTakes` ms) - the lend window of an organization's collection and the multiscan tray
async function personPicker({ groups, found, searchTakes, typed, keys = [], brands = false, collections = false, leave = false, chosen = null }) {
    const { Application } = await import('@hotwired/stimulus');
    const { default: PickerController } = await import('../assets/controllers/multiscan_picker_controller.js');
    const document = dom.window.document;
    globalThis.MutationObserver = dom.window.MutationObserver;
    globalThis.fetch = async () => {
        await pause(searchTakes);

        return { ok: true, json: async () => found };
    };

    const select = document.createElement('select');
    select.innerHTML = '<option value=""></option>' + (chosen === null ? '' : `<option value="${chosen.value}" selected data-data='{"logo":null}'>${chosen.text}</option>`) + Object.entries(groups).map(([label, people]) => `<optgroup label="${label}">${people.map((person) => `<option value="${person.value}" data-data='${JSON.stringify({ code: person.code ?? null })}'>${person.text}</option>`).join('')}</optgroup>`).join('');
    Object.assign(select.dataset, { controller: 'multiscan-picker', multiscanPickerModeValue: 'person', multiscanPickerSearchUrlValue: 'https://example.test/players', multiscanPickerCreateLabelValue: 'Somebody without an account', multiscanPickerNoResultsLabelValue: 'Nobody' });
    if (brands) {
        Object.assign(select.dataset, { multiscanPickerModeValue: 'brand', multiscanPickerOptionsUrlValue: 'https://example.test/brands', multiscanPickerCountValue: JSON.stringify({ message: '{1}%count% puzzle|[0,Inf[%count% puzzles', locale: 'en' }) });
    }

    if (collections) {
        select.dataset.multiscanPickerModeValue = 'collection';
    }

    document.body.append(select);

    const application = Application.start(document.documentElement);
    application.register('multiscan-picker', PickerController);
    await pause(20);

    const tom = select.tomselect;
    tom.focus();
    await pause(20);
    // Brands and people have the shared row (assets/pick_row.js); chosen, a person is a line of text
    const nameOf = collections ? '.text-truncate' : '.pick-row__name';
    const chosenName = brands ? '.pick-row__name' : '.text-truncate';
    const people = () => Array.from(tom.dropdown_content.querySelectorAll('[data-selectable]')).map((row) => (row.classList.contains('active') ? '*' : '')
        + (row.classList.contains('create') ? '+' + row.querySelector('.create__name').textContent : row.querySelector(nameOf).textContent));
    const beforeTyping = people();
    type(tom, typed);
    await pause(350);
    const whileSearching = people();
    await pause(searchTakes + 300);
    const rowsShown = people();
    const markup = Array.from(tom.dropdown_content.querySelectorAll('.option')).map((row) => row.innerHTML);
    keys.forEach((key) => press(tom, key));

    if (leave) {
        // What leaving the field does (createOnBlur) - jsdom fires no blur for a focus it never gave
        tom.createItem(null);
    }

    const value = select.value;

    const field = tom.control.querySelector('.item')?.innerHTML ?? null;

    // A re-render that moves the field: the controller goes off and on again, Tom Select is built anew
    select.remove();
    await pause(20);
    document.body.append(select);
    await pause(20);
    const afterMove = { rebuilt: select.tomselect !== tom, value: select.value, shown: select.tomselect.control.querySelector(`.item ${chosenName}`)?.textContent ?? null };
    application.stop();
    select.remove();

    return { beforeTyping, whileSearching, rows: rowsShown, markup, value, field, afterMove };
}

// How high the list may be (`fitToRoom()`) and where the row the arrows go to ends. jsdom lays nothing out: the boxes are given,
// rows of 75 px, the card of 64 px on the list's lower edge, a line of `under` px beneath the rows
async function room({ window: height, top, under = 0, field = 0, bar = 0, fieldsEnd = null, scanner = false, rows = 12, found = 75, resizedTo, downs = 0 }) {
    const { window } = dom;
    const document = window.document;
    const holder = document.createElement('div');
    holder.innerHTML = `<style>:root { --page-end: ${bar}px; } .create { position: sticky; } .ts-dropdown-content { padding-bottom: 5px; }</style><div class="modal-dialog${fieldsEnd === null || scanner ? '' : ' modal-dialog-scrollable'}"><div class="${scanner ? 'multiscan-sheet-body' : 'modal-body'}"><input type="text" id="room"></div></div>`;
    document.body.append(holder);
    let windowHeight = height;
    let reads = 0;
    Object.defineProperty(document.documentElement, 'clientHeight', { configurable: true, get: () => windowHeight });
    holder.querySelector('.modal-body, .multiscan-sheet-body').getBoundingClientRect = () => ({ bottom: fieldsEnd ?? 5000 });

    const tom = new TomSelect(holder.querySelector('#room'), {
        create: true,
        maxItems: 1,
        valueField: 'value',
        labelField: 'name',
        searchField: ['name'],
        options: Array.from({ length: rows }, (_, at) => ({ value: `c${at}`, name: `Cat ${at}` })),
        render: { option_create: (data, escape) => renderCreateOption('Add as a new puzzle', data.input, escape) },
    });
    realMatchesFirst(tom);

    tom.control.getBoundingClientRect = () => ({ top: field });
    const content = tom.dropdown_content;
    const heights = () => content.style.getPropertyValue('--ts-list-height');
    const listHeight = () => Number.parseFloat(heights()) || 200;
    Object.defineProperty(content, 'clientHeight', { get: listHeight });
    content.getBoundingClientRect = () => ({ top, bottom: top + listHeight() });
    tom.dropdown.getBoundingClientRect = () => {
        reads++;

        return { bottom: top + listHeight() + under };
    };
    Object.defineProperty(window.HTMLElement.prototype, 'offsetHeight', { configurable: true, get() { return this.classList.contains('create') ? 64 : (content.querySelector('.create') ? found : 75); } });

    tom.focus();
    await pause(20);
    const opened = heights();
    type(tom, 'cat');
    await pause(350);
    const typed = heights();
    const readsWhileTyping = reads;

    const rowBoxes = () => [...content.querySelectorAll('.option')].map((row, at) => {
        row.getBoundingClientRect = () => ({ top: top + 5 + at * 75 - content.scrollTop });

        return row;
    });
    const rowsThere = rowBoxes();
    const ends = [];

    for (let down = 1; down <= downs; down++) {
        press(tom, 'ArrowDown');
        ends.push(rowsThere[down].getBoundingClientRect().top + 75);
    }

    let resized = null;

    if (resizedTo !== undefined) {
        windowHeight = resizedTo;
        window.dispatchEvent(new window.Event('resize'));
        resized = heights();
        tom.close();
        windowHeight = height;
        window.dispatchEvent(new window.Event('resize'));
    }

    const closed = heights();
    tom.destroy();
    delete window.HTMLElement.prototype.offsetHeight;
    delete document.documentElement.clientHeight;
    holder.remove();

    return { opened, typed, reads: readsWhileTyping, ends, resized, closed };
}

const results = [];

for (const item of input.scenarios) {
    results.push(await (item.groups ? personPicker(item) : (item.window ? room(item) : scenario(item))));
}

process.stdout.write(JSON.stringify(results));
dom.window.close();
process.exit(0);
