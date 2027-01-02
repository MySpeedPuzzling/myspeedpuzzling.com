// Runs the real script of a big collection's page, whose rows are not all in it (assets/far_rows.js with the real
// collection_filter_controller.js and collection_selection_controller.js and @hotwired/stimulus) in jsdom for
// tests/FarRowsScriptTest.php. The server is played here: the list as data and rows by their puzzles, as
// Controller\CollectionListDataController and CollectionListRowsController answer (CollectionListAnswersTest pins those).
// jsdom lays nothing out: a list of rows under each other is laid out here (LAYOUT), 500 px below the page's upper edge.
//
// By hand: echo '["more"]' | node tests/far-rows-harness.mjs

import { readFileSync } from 'node:fs';
import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const stimulusUrl = pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href;
const stubs = {
    '@hotwired/turbo': 'export const session = { restorationIdentifier: "visit-1", navigator: { currentVisit: { action: "advance" } } };',
    'tom-select': `export default class TomSelect {
        constructor(select) { this.select = select; this.options = Object.fromEntries([...select.options].map((option) => [option.value, option])); }
        clear() { this.select.value = ''; }
        setValue(value) { this.select.value = value; }
        on() {} blur() {} destroy() {}
    }`,
};

registerHooks({
    resolve(specifier, context, nextResolve) {
        if (specifier === '@hotwired/stimulus') return { url: stimulusUrl, format: 'module', shortCircuit: true };
        if (stubs[specifier]) return { url: `data:text/javascript,${encodeURIComponent(stubs[specifier])}`, format: 'module', shortCircuit: true };

        return nextResolve(specifier, context);
    },
});

const dom = new JSDOM('<!doctype html><html><body></body></html>', { url: 'https://example.test/en/collection/1', pretendToBeVisual: true });
const { window } = dom;

for (const name of ['window', 'document', 'MutationObserver', 'Element', 'HTMLElement', 'HTMLInputElement', 'Node', 'NodeFilter', 'Event', 'CustomEvent', 'KeyboardEvent', 'MouseEvent', 'localStorage', 'sessionStorage', 'location']) {
    globalThis[name] = name === 'window' ? window : window[name];
}

globalThis.CSS = window.CSS = { escape: (text) => String(text).replace(/[^\w-]/g, (letter) => `\\${letter}`) };
globalThis.IntersectionObserver = window.IntersectionObserver = class {
    observe() {}
    unobserve() {}
    disconnect() {}
};
// What it says is measured in a real browser: tests/far-rows-browser.mjs
globalThis.ResizeObserver = window.ResizeObserver = globalThis.IntersectionObserver;

// ---- The layout ----
// Every row is `height(number)` px high, an empty place what its style says; `screen` px of it can be seen. By default the screen is so
// high that a whole page of rows is on it
// `answer`: what the media query says while it is not yet what the styles do
const LAYOUT = { height: () => 100, screen: 20000, columns: 1, answer: null, y: 0, scripted: 0, hand: 0 };
const isLaid = (element) => element.parentElement?.getAttribute('data-collection-filter-target') === 'rows';
// jsdom's dataset is slow, and every row is asked many times
const known = new WeakMap();
const nameOf = (child) => {
    if (!known.has(child)) known.set(child, child.dataset.emptyPlace !== undefined ? 'room' : child.dataset.boxId !== undefined ? 'box' : Number(child.dataset.puzzleId.slice(-12)));
    return known.get(child);
};
const heightOf = (child) => (nameOf(child) === 'room' ? parseFloat(child.style.height) : LAYOUT.height(nameOf(child)));
const placesOf = (rows) => {
    const places = new Map();
    let [top, column, high] = [0, 0, 0];
    [...rows.children].forEach((child) => {
        const isRow = nameOf(child) !== 'room';
        if (!isRow && column > 0) { top += high; column = 0; high = 0; }
        const height = heightOf(child);
        places.set(child, [top, height]);
        high = Math.max(high, height);
        column = isRow ? (column + 1) % LAYOUT.columns : 0;
        if (column === 0) { top += high; high = 0; }
    });

    return { places, height: top + (column > 0 ? high : 0) };
};
window.Element.prototype.getBoundingClientRect = function () {
    if (this.dataset?.collectionFilterTarget === 'rows') {
        const { height } = placesOf(this);
        return this.hidden ? { top: 0, bottom: 0, height: 0 } : { top: 500 - LAYOUT.y, bottom: 500 - LAYOUT.y + height, height };
    }
    if (isLaid(this)) {
        const [top, height] = placesOf(this.parentElement).places.get(this);
        return { top: 500 - LAYOUT.y + top, bottom: 500 - LAYOUT.y + top + height, height };
    }
    const rows = document.querySelector('[data-collection-filter-target="rows"]');
    return { top: 0, bottom: rows === null || this.hidden ? 0 : rows.getBoundingClientRect().bottom + 80, height: 0 };
};
Object.defineProperty(window, 'scrollY', { get: () => LAYOUT.y });
Object.defineProperty(window, 'innerHeight', { get: () => LAYOUT.screen });
const twoInALine = Object.defineProperty(new window.EventTarget(), 'matches', { get: () => (LAYOUT.answer ?? LAYOUT.columns) === 2 });
// How many listen to it now
const hearing = new Set();
for (const [name, change] of [['addEventListener', 'add'], ['removeEventListener', 'delete']]) {
    const own = twoInALine[name];
    twoInALine[name] = (type, listener) => { hearing[change](listener); own.call(twoInALine, type, listener); };
}
window.matchMedia = () => twoInALine;
const scrollToPixel = (y) => { LAYOUT.y = Math.max(0, y); window.dispatchEvent(new window.Event('scroll')); };
// Counted: a page that is moved by a script while a finger's fling runs stops on an iPhone
window.scrollBy = ({ top }) => { if (Date.now() - LAYOUT.hand < 155) LAYOUT.scripted++; scrollToPixel(LAYOUT.y + top); };

// Nothing may break unseen
window.addEventListener('error', ({ error }) => { console.error(error); process.exitCode = 1; });

const { Application } = await import(stimulusUrl);
const { default: FilterController } = await import('../assets/controllers/collection_filter_controller.js');
const { default: SelectionController } = await import('../assets/controllers/collection_selection_controller.js');
const { putBack, takeOff } = await import('../assets/taken_off.js');
const { setData } = await import('../assets/row_data.js');

for (const word of ['failed', 'waiting']) document.addEventListener(`loading-place:${word}`, (event) => { event.target.dataset.said = word; }, true);

const application = Application.start(document.documentElement);
application.register('collection-filter', FilterController);
application.register('collection-selection', SelectionController);

const pause = (time) => new Promise((resolve) => setTimeout(resolve, time));
let onTheWay = 0;
// Until every answer has come and what follows from it is done - never a fixed time, a busy machine takes longer
const settle = async () => {
    for (let quiet = 0; quiet < 3; quiet = onTheWay === 0 ? quiet + 1 : 0) await pause(5);
};

// ---- The server ----

const idOf = (number) => `01a00000-0000-7000-8000-${String(number).padStart(12, '0')}`;
const numberOf = (id) => Number(id.slice(-12));
const loanOf = (number) => idOf(number).replace('01a', '01c');
const keyOf = ({ number, loan = false }) => (loan ? loanOf(number) : idOf(number));
const BRANDS = ['Trefl', 'Ravensburger'];
let puzzles;
let box;
// 'solved' = the page "Solved puzzles": other names of the rows, and no comments. 'unsolved' = "Unsolved puzzles": a borrowed row is
// called by its loan (`loan`), its puzzle may be on the list once more
let kindOfList = 'collection';
let asked;
let answers;

function makeList(total, withBox = false) {
    puzzles = Array.from({ length: total }, (_, index) => ({ number: index + 1, name: `puzzle ${String(total - index).padStart(4, '0')}`, pieces: index % 2 === 0 ? 500 : 1000, brand: index % 2, solved: index % 3 === 0 ? 1 : 0 }));
    // Its puzzles stand far from each other
    box = withBox ? { id: '01b00000-0000-7000-8000-000000000001', name: 'big box', puzzles: [idOf(2), idOf(120)] } : null;
    asked = [];
    answers = { data: () => 200, rows: () => 200 };
}

const data = () => ({
    v: 1,
    ids: puzzles.map(({ number }) => idOf(number)),
    names: puzzles.map(() => null),
    search: puzzles.map(({ name }) => `${name}\n`),
    pieces: puzzles.map(({ pieces }) => pieces),
    brands: BRANDS.map((brand) => [brand, brand.toLowerCase()]),
    brand: puzzles.map(({ brand }) => brand),
    eans: puzzles.map(() => ''),
    artists: [],
    by: puzzles.map(() => 0),
    solved: puzzles.map(({ solved }) => solved).join(''),
    // The owner's own: only of the rows that have one, by their place
    ...(puzzles.some(({ comment }) => comment) ? { comments: Object.fromEntries(puzzles.flatMap(({ comment }, at) => (comment ? [[at, comment]] : []))), people: {} } : {}),
    ...(puzzles.some(({ loan }) => loan) ? { rowKeys: Object.fromEntries(puzzles.flatMap((puzzle, at) => (puzzle.loan ? [[at, keyOf(puzzle)]] : []))) } : {}),
    boxes: box === null ? [] : [[box.id, box.name, `${box.name}\n`, box.puzzles.map((id) => puzzles.findIndex(({ number }) => number === numberOf(id)))]],
});

const row = ({ number, name, pieces, brand, solved, mark = '', comment = null, people = null, loan = false }) => `<div class="col-12" id="library-${kindOfList}-${keyOf({ number, loan })}"${loan ? ` data-row-key="${loanOf(number)}"` : ''}${people === null ? '' : ` data-people="${people}"`} data-collection-filter-target="item" data-puzzle-id="${idOf(number)}" data-pieces-count="${pieces}" data-search="${name}\n${BRANDS[brand].toLowerCase()}\n" data-manufacturer="${BRANDS[brand]}" data-brand="${BRANDS[brand].toLowerCase()}" data-solved="${solved}" data-name="${name}" data-ean=""${comment === null ? '' : ` data-comment="${comment}" data-people=""`}><input type="checkbox" value="${idOf(number)}" data-collection-selection-target="checkbox" data-action="click->collection-selection#toggle"><a href="#" class="puzzle-row-name">${name}</a><span class="puzzle-row-mark puzzle-mark-${idOf(number)}">${mark}</span><ul data-lines="0 ${number % 2 + 1}"></ul></div>`;
const boxCard = () => `<div class="collection-box" data-collection-filter-target="box" data-box-id="${box.id}" data-name="${box.name}" data-search="${box.name}\n" data-box-puzzles='${JSON.stringify(box.puzzles)}'><button type="button" class="opens" data-action="collection-filter#toggleBox">Show one by one</button></div>`;
// Two answers number the same lines in another way, and write a token in another way
const menuLines = (lines) => `<template id="row-menu-lines" data-close="Close">${lines.map((line) => `<li><form><input type="hidden" name="_token" value="${Math.random()}">${line}</form></li>`).join('')}</template>`;

const HTML = { status: 200, redirected: false, ok: true };
globalThis.fetch = window.fetch = async (address, { signal }) => {
    const url = new URL(address, 'https://example.test');
    const kind = url.pathname.endsWith('/data.json') ? 'data' : 'rows';
    const ids = (url.searchParams.get('ids') ?? '').split(',').filter(Boolean);
    const boxes = (url.searchParams.get('boxes') ?? '').split(',').filter(Boolean);
    asked.push(kind === 'data' ? 'data' : { ids: ids.map(numberOf), boxes: boxes.length, display: url.searchParams.get('display') });
    const said = answers[kind]();
    // What the server knew when it was asked
    const list = kind === 'data' ? JSON.stringify(data()) : null;
    const html = kind === 'data' ? null : boxes.map(boxCard).join('') + ids.map((id) => puzzles.find((puzzle) => keyOf(puzzle) === id)).filter(Boolean).map(row).join('') + menuLines(['one', 'two', 'zero']);
    onTheWay++;
    await pause(answers[`${kind}Take`] ?? answers.takes ?? 1);
    onTheWay--;

    if (signal?.aborted) throw new DOMException('aborted', 'AbortError');
    if (said === 'offline') throw new TypeError('Failed to fetch');
    if (said !== 200) return { ...HTML, ok: false, status: said };

    return {
        ...HTML,
        json: async () => ({ ...JSON.parse(list), ...(answers.version ? { v: answers.version } : {}) }),
        text: async () => html,
    };
};

// ---- The page ----

const words = (message) => `data-filter-words='${JSON.stringify({ message, locale: 'en' })}'`;

async function page({ search = '', storage = {}, visit = {}, isHiddenByThePage = false, layout = {}, remember = null } = {}) {
    application.stop();
    document.body.replaceChildren();
    await pause(1);
    sessionStorage.clear();
    localStorage.clear();
    Object.assign(LAYOUT, { height: () => 100, screen: 20000, columns: 1, answer: null, y: 0, scripted: 0, hand: 0 }, layout);
    Object.entries(visit).forEach(([key, value]) => sessionStorage.setItem(key, value));
    window.history.replaceState(null, '', `/en/collection/1${search}`);
    Object.entries(storage).forEach(([key, value]) => localStorage.setItem(key, value));

    const first = puzzles.slice(0, 50).map((puzzle) => (box !== null && puzzle.number === 2 ? boxCard() : '') + row(puzzle)).join('');
    const template = document.createElement('template');
    template.innerHTML = `<div data-controller="collection-filter collection-selection" data-collection-filter-sort-key-value="sort" data-collection-filter-data-url-value="/en/collection-list/1/data.json" data-collection-filter-rows-url-value="/en/collection-list/1/rows?display=off">
        <form id="print" data-action="submit->collection-filter#listToPrint"><input type="hidden" name="puzzles"></form>
        <div class="filter-place"${remember === null ? '' : ' data-collection-filter-target="place"'}><div class="filter-row"></div><div class="filter-bar"><button id="filter-all"><span class="filter-pill-count"></span><span data-filters-on ${words('%count% on')}></span></button></div><input id="list-search" data-collection-filter-target="search" data-action="input->collection-filter#typed">
            <span data-collection-filter-target="visibleCount" ${words('%count% puzzle|%count% puzzles')} data-filter-words-of="%found% of %count%[ puzzles]">${puzzles.length} puzzles</span></div>
        ${remember === null ? '' : `<p hidden data-collection-filter-target="rememberedNote"></p><input type="checkbox" data-remembers='${JSON.stringify(remember)}' data-collection-filter-target="remember">`}
        <select data-collection-filter-target="manufacturer" data-logos='{"Trefl":"/trefl.png","A brand of others":"/others.png"}' data-action="change->collection-filter#filter"><option value="">Any</option></select>
        ${['', '1', '0'].map((value) => `<input type="radio" name="solved" value="${value}" ${value === '' ? 'checked' : ''} data-collection-filter-target="solvedChip" data-filter-of="solved" data-url-param="solved" data-action="change->collection-filter#filter">`).join('')}
        ${['', 'name', 'easiest'].map((value, index) => `<button type="button" data-collection-filter-target="sortChoice" data-sort="${value}" data-action="collection-filter#sort"${index === 0 ? ' aria-current="true"' : ''}><span class="action-list-icon"></span>${value}</button>`).join('')}
        <div id="collection-list-container"><div class="row puzzle-rows" data-collection-filter-target="rows">${first}</div>
        <div hidden data-collection-filter-target="waits"></div><p hidden data-collection-filter-target="outOfDate"></p>
        <div data-collection-filter-target="end" data-step='${JSON.stringify({ message: 'Show %count% more', locale: 'en' })}' data-count="%shown% of %total%" data-all-came="All shown">
            <a href="?part=2" id="more" data-action="collection-filter#showMore"><span data-show-more-label></span><span class="d-none" data-show-more-wheel></span></a><span data-show-more-count></span><span data-show-more-all><button type="button" id="all" data-action="collection-filter#showAll">Show all</button></span></div>
        <div class="hidden" data-collection-filter-target="noResults"><div data-nothing-because="search" hidden></div></div></div>
        ${menuLines(['zero', 'one', 'two'])}
        <button type="button" id="select-all" data-action="collection-selection#selectAll"></button>
        <div hidden data-collection-selection-target="bar"><span data-collection-selection-target="count"></span><span data-collection-selection-target="inputs"></span></div>
    </div>`;
    if (isHiddenByThePage) template.content.firstElementChild.classList.add('opens-later');
    document.body.append(template.content);
    await application.start();
    await Promise.resolve();
}

const $ = (selector) => document.querySelector(selector);
const part = (name) => $(`[data-collection-filter-target="${name}"]`);
const here = () => [...part('rows').children].filter(({ dataset }) => dataset.emptyPlace === undefined).map((card) => (card.dataset.boxId === undefined ? numberOf(card.dataset.puzzleId) : 'box'));
const span = (numbers) => (numbers.length === 0 ? '' : `${numbers[0]}..${numbers.at(-1)} (${numbers.length})`);
const state = () => ({
    rows: span(here()),
    rowsHidden: part('rows').hidden,
    count: part('visibleCount').style.visibility === 'hidden' ? null : part('visibleCount').textContent,
    nothingFound: !part('noResults').classList.contains('hidden'),
    waits: part('waits').hidden ? part('rows').querySelector('[data-empty-place="asked"]')?.dataset.said ?? null : part('waits').dataset.said ?? 'waiting',
    outOfDate: !part('outOfDate').hidden,
    end: part('end').hidden ? null : $('[data-show-more-count]').textContent,
});
const click = (selector) => {
    const event = new MouseEvent('click', { bubbles: true, cancelable: true, detail: 1 });
    let taken = null;
    // Whether the script took the tap - a link nobody took leaves the page, which is not played here
    window.addEventListener('click', (heard) => { taken = heard.defaultPrevented; heard.preventDefault(); }, { once: true });
    $(selector).dispatchEvent(event);

    return taken;
};
const type = (text) => { $('#list-search').value = text; $('#list-search').dispatchEvent(new Event('input', { bubbles: true })); };
const pick = (value) => { const chip = $(`[name="solved"][value="${value}"]`); chip.checked = true; chip.dispatchEvent(new Event('change', { bubbles: true })); };
// Somebody scrolls: until the page stands still and what is needed there is there
const farRows = () => application.getControllerForElementAndIdentifier($('[data-controller]'), 'collection-filter')?.far;
const standStill = async () => {
    for (let quiet = 0; quiet < 3;) {
        await pause(20);
        const { filling, window: rows } = farRows();
        quiet = rows.moves || rows.frame || filling || onTheWay > 0 ? 0 : quiet + 1;
    }
};
const scrollTo = async (y) => { scrollToPixel(y); await standStill(); };
const stream = async (html, render) => {
    const template = document.createElement('template');
    template.innerHTML = html;
    const element = document.importNode(template.content.firstElementChild, true);
    document.body.append(element);
    element.dispatchEvent(new CustomEvent('turbo:before-stream-render', { bubbles: true }));
    element.remove();
    render?.();
    await settle();
};
const selected = () => $('[data-collection-selection-target="inputs"] input')?.value.split(',').length ?? 0;

const scenarios = {
    async more() {
        makeList(180);
        await page();
        const before = state();
        await settle();
        const known = state();
        const taken = click('#more');
        await settle();
        const more = { ...state(), taken, focus: numberOf(document.activeElement.dataset.puzzleId ?? idOf(0)) };
        click('#all');
        await settle();
        const all = state();
        const numbers = [...part('rows').querySelectorAll('[data-lines]')].slice(98, 102).map((menu) => menu.dataset.lines);
        await scrollTo(500 + 170 * 100);

        return { before, known, more, all, near: state(), asked: asked.map((one) => (one === 'data' ? one : `${span(one.ids)} ${one.display}`)), lines: $('#row-menu-lines').content.children.length, numbers };
    },

    async search() {
        makeList(400);
        await page();
        await settle();
        asked = [];
        answers.takes = 40;
        type('puzzle 0003');
        const meanwhile = state();
        await settle();
        const found = { ...state(), asked: [...asked] };
        asked = [];
        type('');
        await settle();
        const cleared = { ...state(), asked: [...asked] };
        type('nothing like this');
        await settle();
        const nothing = state();
        type('');
        pick('1');
        await settle();

        return { meanwhile, found, cleared, nothing, solved: { ...state(), address: location.search } };
    },

    // Letters typed one after another: only the last question counts
    async typing() {
        makeList(400);
        await page();
        await settle();
        answers.takes = 40;
        type('puzzle 0003');
        await pause(5);
        type('puzzle 0004');
        await settle();

        return { rows: here(), typed: $('#list-search').value };
    },

    async order() {
        makeList(400);
        answers.takes = 30;
        await page({ storage: { sort: 'name' }, isHiddenByThePage: true });
        const before = { ...state(), listIsSeen: $('.opens-later') === null };
        const seen = new Set();
        const watch = setInterval(() => { if (!part('rows').hidden) seen.add(here()[0]); }, 1);
        await settle();
        clearInterval(watch);
        const after = state();

        return { before, after, firstRowsSeen: [...seen] };
    },

    // "Remember my filters": they are in the address before the list is asked for, so the rest is as by a link
    async remembered() {
        makeList(400);
        const key = 'msp-filters:ada:collection:1';
        const seen = { newest: '2026-12-05T10:00:00', rows: 400 };
        const storage = { [key]: JSON.stringify({ v: 1, at: 1, seen, chosen: 'brand=Trefl&solved=1' }) };
        const remember = { player: 'ada', list: 'collection:1', seen };
        const kept = () => JSON.parse(localStorage.getItem(key)).chosen;
        answers.takes = 30;
        await page({ storage, isHiddenByThePage: true, remember });
        const saysLastTime = () => !$('[data-collection-filter-target="rememberedNote"]').hidden;
        const before = { ...state(), listIsSeen: $('.opens-later') === null, address: location.search, saysLastTime: saysLastTime() };
        const firstRows = new Set();
        const watch = setInterval(() => { if (!part('rows').hidden) firstRows.add(here().slice(0, 3).join()); }, 1);
        await settle();
        clearInterval(watch);
        const after = { ...state(), brand: $('select').value, kept: kept(), saysLastTime: saysLastTime() };

        // A redirect: Turbo puts the page's own address back before the list is known
        await page({ storage, remember });
        window.history.replaceState(null, '', '/en/collection/1');
        document.dispatchEvent(new Event('turbo:load'));
        await settle();
        const redirected = { brand: $('select').value, address: location.search, count: state().count };

        // Something chosen before the list is known: the kept brand, not in its field yet, is not lost
        await page({ storage, remember });
        pick('0');
        const early = kept();
        await settle();

        return { before, after, firstRowsSeen: [...firstRows], redirected, early, late: { kept: kept(), address: location.search } };
    },

    // The address has a filter whose choices only the data knows
    async address() {
        makeList(400);
        await page({ search: '?brand=Trefl&q=puzzle' });
        const before = state();
        const kept = location.search;
        await settle();

        return { before, kept, after: { ...state(), brand: $('select').value, brands: [...$('select').options].map(({ textContent }) => textContent), logos: [...$('select').options].map(({ dataset }) => JSON.parse(dataset.data).logo ?? null), address: location.search } };
    },

    async noList() {
        const results = {};

        for (const [name, prepare] of Object.entries({
            offline: () => { answers.data = () => 'offline'; },
            serverError: () => { answers.data = () => 500; },
            closed: () => { answers.data = () => 404; },
            otherVersion: () => { answers.version = 2; },
        })) {
            makeList(400);
            prepare();
            await page();
            await settle();
            const at = state();
            type('puzzle 0399');
            const here399 = [...part('rows').children].filter((card) => card.style.display !== 'none').length;
            type('nothing like this');
            const typed = state();
            type('');
            results[name] = { at, found: here399, typed, linkWorks: click('#more') === false };
        }

        makeList(400);
        answers.data = () => 'offline';
        await page();
        await settle();
        type('puzzle 0001');
        answers.data = () => 200;
        application.getControllerForElementAndIdentifier($('[data-controller]'), 'collection-filter').askAgain();
        await settle();
        results.again = state();

        return results;
    },

    async noRows() {
        makeList(400);
        await page();
        await settle();
        answers.rows = () => 'offline';
        click('#more');
        await settle();
        const more = { ...state(), wheel: !$('[data-show-more-wheel]').classList.contains('d-none') };
        type('puzzle 0002');
        await settle();
        const typed = state();
        answers.rows = () => 200;
        application.getControllerForElementAndIdentifier($('[data-controller]'), 'collection-filter').askAgain();
        await settle();

        return { more, typed, again: state() };
    },

    // Another device took rows off meanwhile: the server leaves them out
    async leftMeanwhile() {
        makeList(120);
        await page();
        await settle();
        puzzles = puzzles.filter(({ number }) => number !== 60 && number !== 61);
        click('#more');
        await settle();

        return { ...state(), has60: here().includes(60) };
    },

    // "Solved puzzles": a loan draws the row anew, wherever it stands
    async solvedList() {
        kindOfList = 'solved';
        makeList(400);
        await page();
        await settle();
        const lent = async (number, people) => {
            Object.assign(puzzles[number - 1], { people });
            const target = `library-solved-${idOf(number)}`;
            const html = row(puzzles[number - 1]);
            await stream(`<turbo-stream action="replace" target="${target}"><template>${html}</template></turbo-stream>`, () => { const old = document.getElementById(target); if (old) old.outerHTML = html; });
        };
        const find = async (word) => { type(word); await settle(); const found = here(); type(''); await settle(); return found; };
        const before = await find('zoe');
        await lent(300, 'zoe lender\n');
        await lent(5, 'zoe lender\n');
        const after = await find('zoe');
        // Seen, scrolled away from, and changed then: never as it was before
        type('puzzle 0001');
        await settle();
        const seen = here();
        type('');
        await settle();
        await lent(400, 'adam\n');
        type('adam');
        await settle();
        const again = $(`#library-solved-${idOf(400)}`)?.dataset.people ?? null;

        return { before, after, seen, again, count: state().count };
    },

    // A wish from far down the list, found by the search: it leaves, and comes back with Undo
    async wishlist() {
        kindOfList = 'wishlist';
        makeList(400);
        await page();
        await settle();
        const id = `library-wishlist-${idOf(300)}`;
        const find = async () => { type('puzzle 0101'); await settle(); const found = here(); type(''); await settle(); return found; };
        const all = puzzles;
        const before = await find();
        // Found by the search, removed there, and the whole list again
        type('puzzle 0101');
        await settle();
        puzzles = all.filter(({ number }) => number !== 300);
        await stream(`<turbo-stream action="take_off" target="${id}"><template></template></turbo-stream>`, () => takeOff(id));
        type('');
        await settle();
        const gone = { count: state().count, found: await find() };
        puzzles = all;
        await stream(`<turbo-stream action="put_back" target="${id}"></turbo-stream>`, () => putBack(id));
        await settle();

        return { before, gone, back: { count: state().count, found: await find() } };
    },

    // Puzzle 300 is borrowed (the first row) and one's own (the 301st): two rows, one puzzle
    async twoRowsOfOnePuzzle() {
        kindOfList = 'unsolved';
        const pair = `puzzle ${String(101).padStart(4, '0')}`;
        const start = async () => {
            makeList(400);
            puzzles.unshift({ ...puzzles[299], loan: true, people: 'zoe lender\n' });
            await page();
            await settle();
        };
        const keys = () => [...part('rows').children].filter(({ dataset }) => dataset.puzzleId !== undefined).map(({ dataset }) => (dataset.rowKey === undefined ? 'own' : 'borrowed'));
        const ticked = () => [...part('rows').querySelectorAll('input')].filter(({ checked }) => checked).length;
        const find = async (word) => { type(word); await settle(); const found = { numbers: here(), keys: keys(), ticked: ticked(), count: state().count }; type(''); await settle(); return found; };
        // What the site does with a row: by the name of the row
        const drawn = async (puzzle) => {
            const target = `library-unsolved-${keyOf(puzzle)}`;
            await stream(`<turbo-stream action="replace" target="${target}"><template>${row(puzzle)}</template></turbo-stream>`, () => { const old = document.getElementById(target); if (old) old.outerHTML = row(puzzle); });
        };
        const removed = async (puzzle) => {
            const target = `library-unsolved-${keyOf(puzzle)}`;
            puzzles = puzzles.filter((one) => one !== puzzle);
            await stream(`<turbo-stream action="remove" target="${target}"></turbo-stream>`, () => document.getElementById(target)?.remove());
        };
        const [loan, own] = [() => puzzles.find((one) => one.loan), () => puzzles.find((one) => one.number === 300 && !one.loan)];

        await start();
        const both = { first: here().slice(0, 3), count: state().count, ...await find(pair) };
        $(`[data-row-key] input`).click();
        const one = { selected: selected(), ...await find(pair) };
        // Shift from the borrowed row three rows further: not from the other row of the puzzle
        $(`input[value="${idOf(3)}"]`).dispatchEvent(new MouseEvent('click', { bubbles: true, shiftKey: true }));
        const range = selected();
        click('#select-all');
        const all = selected();

        // Changed far away: one's own alone
        await start();
        Object.assign(own(), { people: 'adam\n' });
        await drawn(own());
        const changed = [(await find('adam')).keys, (await find('zoe')).keys];

        // Given back: one's own stays, and stays ticked
        $(`[data-row-key] input`).click();
        await removed(loan());
        const returned = { count: state().count, selected: selected(), ...await find(pair) };

        // One's own gone, far away: the borrowed one stays where it is
        await start();
        await removed(own());
        const kept = { count: state().count, first: here()[0], ...await find(pair) };

        // Given back without a tick: nothing is ticked by that
        await start();
        await removed(loan());
        const untouched = { selected: selected(), ...await find(pair) };

        return { both, one, range, all, changed, returned, kept, untouched };
    },

    async changes() {
        makeList(400);
        await page();
        await settle();
        const card = (number) => `library-collection-${idOf(number)}`;
        // Not in the page: moved away, and solved
        await stream(`<turbo-stream action="leave_together" rows="${card(300)} ${card(3)}"></turbo-stream>`, () => document.getElementById(card(3)).remove());
        const moved = state();
        await stream(`<turbo-stream action="replace" target="${card(301)}"><template>${row({ ...puzzles[300], name: 'renamed', solved: 1 })}</template></turbo-stream>`);
        type('renamed');
        await settle();
        const renamed = here();
        type('');
        await settle();
        // In the page: drawn anew, without most of what it said
        const old = document.getElementById(card(5));
        await stream(`<turbo-stream action="replace" target="${card(5)}"><template></template></turbo-stream>`, () => {
            const again = old.cloneNode(true);
            again.removeAttribute('data-brand');
            old.replaceWith(again);
        });
        type('trefl 0396');
        await settle();
        const redrawn = here();
        type('');
        await settle();
        // At one tap, and back with Undo
        takeOff(card(7));
        await settle();
        const taken = { ...state(), has: here().includes(7) };
        putBack(card(7));
        await settle();

        return { moved, renamed, redrawn, taken, back: { ...state(), at: here().indexOf(7) } };
    },

    // The owner's comments are found on rows that are not in the page, and what a stream says of them
    async ownWords() {
        makeList(400);
        puzzles.forEach((puzzle) => { puzzle.comment = { 5: 'top shelf\n', 300: 'top shelf\n', 390: 'cellar\n' }[puzzle.number] ?? ''; });
        await page();
        await settle();
        const found = async (words) => {
            type(words);
            await settle();

            return here();
        };
        const before = [await found('Top shelf'), await found('cellar')];
        await found('');
        for (const number of [5, 390]) {
            const id = `library-collection-${idOf(number)}`;
            const values = { comment: 'attic\n', stranger: 'x' };
            await stream(`<turbo-stream action="set_data" target="${id}" values='${JSON.stringify(values)}'></turbo-stream>`, () => setData(document.getElementById(id), values));
        }

        return { before, after: [await found('shelf'), await found('cellar'), await found('attic')], count: state().count };
    },

    // "Print the list": the puzzles of the moment in their order, also those that are not in the page and those in a closed box
    async print() {
        makeList(400, true);
        await page();
        const asked = () => {
            $('#print').dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
            const { value } = $('#print input');

            return value === '' || value === 'none' ? value : value.split(',').map(numberOf);
        };
        const early = asked();
        await settle();
        const plain = asked();
        click('[data-sort="name"]');
        await settle();
        const byName = asked();
        type('ravensburger');
        await settle();
        const filtered = asked();
        type('no such puzzle');
        await settle();

        return { early, plain, byName: [byName.length, new Set(byName).size, byName.slice(0, 4)], filtered: [filtered.length, filtered.every((number) => number % 2 === 0)], nothing: asked() };
    },

    // An answer that was on its way while a row changed may be older than the change
    async changedMeanwhile() {
        makeList(120);
        await page();
        await settle();
        answers.takes = 30;
        asked = [];
        click('#more');
        await pause(5);
        await stream('<turbo-stream action="replace" target="collection-item-1-comment"><template></template></turbo-stream>');
        await settle();

        return { asked: asked.length, rows: span(here()) };
    },

    // Streams that only say how a puzzle looks, for a row that was in the page a moment ago: the row comes anew, and the
    // filters know what the streams did not say
    async looks() {
        const results = {};

        for (const [name, targets] of Object.entries({
            mark: ['.puzzle-mark-'],
            statuses: ['.puzzle-toggles-', '.puzzle-pills-', '.puzzle-card-switches-'],
            menu: ['.puzzle-dropdown-actions-', '.more-menu .puzzle-dropdown-actions-'],
            // The last row of a club's card, by its id
            loan: ['#organization-loan-'],
            chip: ['.qa-chip-label-'],
        })) {
            makeList(400);
            await page();
            await settle();
            type('puzzle 0003');
            await settle();
            asked = [];
            Object.assign(puzzles[4], { solved: 1, mark: 'solved' });
            for (const start of targets) await stream(`<turbo-stream action="replace" ${start.startsWith('#') ? `target="${start.slice(1)}` : `targets="${start}`}${idOf(5)}"><template></template></turbo-stream>`);
            await pause(150);
            await settle();
            const data = asked.filter((one) => one === 'data').length;
            // Before the row is there again: only the list can have said it
            answers.rows = () => 'offline';
            pick('1');
            type('');
            const { count } = state();
            pick('');
            await settle();
            answers.rows = () => 200;
            asked = [];
            application.getControllerForElementAndIdentifier($('[data-controller]'), 'collection-filter').askAgain();
            await settle();
            results[name] = { data, count, fetched: asked.flatMap(({ ids }) => ids), mark: $(`.puzzle-mark-${idOf(5)}`).textContent, position: here().indexOf(5) };
        }

        return results;
    },

    // The list asked for once more: rows, ticks, opened rows and what is chosen stay; without an answer nothing is said
    async renewal() {
        makeList(400, true);
        await page();
        await settle();
        click('.opens');
        click('#more');
        await settle();
        $(`input[value="${idOf(9)}"]`).click();
        const card = $(`#library-collection-${idOf(9)}`);
        const before = { ...state(), order: here().join() };
        const look = (number) => `<turbo-stream action="update" targets=".puzzle-mark-${idOf(number)}"><template></template></turbo-stream>`;
        answers.data = () => 'offline';
        await stream(look(300));
        await pause(150);
        await settle();
        const failed = { ...state(), order: here().join() };
        answers.data = () => 200;
        // Any stream makes up for it; another device took one off
        puzzles = puzzles.filter(({ number }) => number !== 10);
        await stream('<turbo-stream action="append" target="toasts"><template></template></turbo-stream>');
        await pause(150);
        await settle();

        return { before, failed, after: { ...state(), has10: here().includes(10), sameCard: card.isConnected, ticked: selected(), boxIsOpen: here().slice(0, 4) } };
    },

    // "Remove from …" answered while its row was not in the page any more: Undo has no card to bring back, the page is loaded
    // again (turbo-stream-actions.js `put_back`)
    async undoWithoutCard() {
        makeList(400);
        await page();
        await settle();
        const card = `library-collection-${idOf(5)}`;
        type('puzzle 0003');
        await settle();
        await stream(`<turbo-stream action="take_off" target="${card}"><template></template></turbo-stream>`, () => takeOff(card));
        type('');
        await settle();

        return { has: here().includes(5), count: state().count, isPutBack: putBack(card) };
    },

    // Left with the browser's own Back or Forward: the address is the next page's already. The row at the upper edge is kept,
    // and rows above it that are higher the next time do not move it - unless somebody moved the page meanwhile
    async place() {
        const layout = { screen: 800 };
        makeList(400);
        await page({ layout });
        await settle();
        scrollToPixel(500 + 30 * 100 + 40);
        window.history.pushState(null, '', '/en/faq');
        window.dispatchEvent(new window.PopStateEvent('popstate'));
        const visit = { ...sessionStorage };
        const at = () => { const card = [...part('rows').children].find(({ dataset }) => dataset.puzzleId === idOf(31)); return card.getBoundingClientRect().top; };
        const back = async (hand) => {
            makeList(400);
            answers.takes = 20;
            await page({ visit, layout });
            LAYOUT.y = 3540;
            const together = asked.map((one) => (one === 'data' ? one : one.ids.length));
            hand?.();
            LAYOUT.height = () => 105;
            await settle();
            const settled = at();
            // The "More" of a long comment
            LAYOUT.height = () => 107;
            part('rows').firstElementChild.classList.add('is-cut');
            await settle();

            return { at: [settled, at()], together };
        };

        const deep = async () => {
            makeList(1000);
            LAYOUT.height = () => 100;
            await page({ layout, visit: { 'msp-rows-in-steps:visit-1:/en/collection/1': 'all', 'msp-far-rows:visit-1:/en/collection/1': JSON.stringify({ height: 100000, row: idOf(700), top: -40, rows: Array.from({ length: 88 }, (_, index) => [idOf(660 + index)]) }) } });
            LAYOUT.y = 500 + 699 * 100 + 40;
            await standStill();
            const edge = [...part('rows').children].find((child) => child.dataset.emptyPlace === undefined && child.getBoundingClientRect().bottom > 0);

            return { together: asked.slice(0, 2).map((one) => (one === 'data' ? one : span(one.ids))), deep: [numberOf(edge.dataset.puzzleId), edge.getBoundingClientRect().top], asked: asked.filter((one) => one !== 'data').reduce((sum, { ids }) => sum + ids.length, 0) };
        };

        return {
            kept: Object.entries(visit).filter(([key]) => key.startsWith('msp-far-rows')).map(([key, value]) => { const { rows, near, above, isEnd, order, orderKey, ...place } = JSON.parse(value); return [key, place, span(rows.map(([id]) => numberOf(id))), near === undefined ? null : [span(near.map(([id]) => numberOf(id))), above, order, isEnd]]; }),
            back: await back(),
            moved: await back(() => window.dispatchEvent(new Event('wheel'))),
            ...await deep(),
        };
    },

    // 5,000 puzzles, "Show all", a phone's screen: what the page holds does not grow
    async bounded() {
        const layout = { screen: 800, height: (number) => (number % 7 === 0 ? 180 : 96) };
        const count = () => part('rows').querySelectorAll('*').length;
        const total = () => placesOf(part('rows')).height;
        makeList(5000);
        await page({ layout });
        await settle();
        click('#all');
        await settle();
        const start = { rows: here().length, elements: count(), height: Math.round(total() / 1000) };
        const most = { rows: 0, elements: 0 };
        const seen = [];
        const blank = [];
        const positions = [];
        for (let y = 0; y < 20000; y += 640) {
            scrollToPixel(y);
            await pause(30);
            most.rows = Math.max(most.rows, here().length);
            most.elements = Math.max(most.elements, count());
        }
        await standStill();
        for (const y of [100000, 300000, 450000, 200000, 1000]) {
            await scrollTo(y);
            most.rows = Math.max(most.rows, here().length);
            most.elements = Math.max(most.elements, count());
            const onScreen = [...part('rows').children].filter((child) => { const { top, bottom } = child.getBoundingClientRect(); return bottom > 0 && top < 800; });
            positions.push(onScreen.every((card) => card.getAttribute('aria-posinset') === String(numberOf(card.dataset.puzzleId ?? idOf(0))) && card.getAttribute('aria-setsize') === '5000'));
            blank.push(onScreen.some(({ dataset }) => dataset.emptyPlace !== undefined));
            seen.push(onScreen.length > 0);
        }
        const numbers = here();

        return { start, most, blank, seen, inOrder: numbers.every((number, index) => index === 0 || number > numbers[index - 1]), shelf: farRows().shelf.size, positions };
    },

    // Heights nobody knew: the row at the upper edge stays, and while a fling runs no script moves the page
    async steady() {
        makeList(1600);
        await page({ layout: { screen: 800, height: (number) => (number <= 50 ? 100 : 160) } });
        await settle();
        click('#all');
        await settle();
        await scrollTo(60000);
        const rowAt = () => { const card = [...part('rows').children].find((child) => child.dataset.emptyPlace === undefined && child.getBoundingClientRect().bottom > 0); return [card.dataset.puzzleId, card.getBoundingClientRect().top]; };
        const jumps = [];
        LAYOUT.scripted = 0;
        for (let step = 0; step < 60; step++) {
            const [id, top] = rowAt();
            LAYOUT.hand = Date.now();
            scrollToPixel(LAYOUT.y - 200);
            await pause(20);
            const card = [...part('rows').children].find(({ dataset }) => dataset.puzzleId === id);
            if (card) jumps.push(Math.round(card.getBoundingClientRect().top - top - 200));
        }
        const whileMoving = LAYOUT.scripted;
        const [id, top] = rowAt();
        await standStill();
        const card = [...part('rows').children].find(({ dataset }) => dataset.puzzleId === id);

        return { jumps: jumps.filter((jump) => jump !== 0), steps: jumps.length, whileMoving, still: Math.round(card.getBoundingClientRect().top - top) };
    },

    // The row with the focus, or an open menu, stays with its neighbours
    async held() {
        makeList(1000);
        await page({ layout: { screen: 800 } });
        await settle();
        click('#all');
        await settle();
        await scrollTo(500 + 100 * 100);
        $(`[data-puzzle-id="${idOf(103)}"] a`).focus();
        await scrollTo(500 + 700 * 100);
        const focused = { rows: here().slice(0, 3), focus: numberOf(document.activeElement.closest('[data-puzzle-id]')?.dataset.puzzleId ?? idOf(0)) };
        document.activeElement.blur();
        await scrollTo(500 + 500 * 100);

        return { focused, left: here().includes(103) };
    },

    // Undo while somebody is far from the row: it comes back to its place, and nothing on the screen moves
    async undoFromAfar() {
        makeList(1000);
        await page({ layout: { screen: 800 } });
        await settle();
        click('#all');
        await settle();
        await scrollTo(500 + 100 * 100);
        const id = `library-collection-${idOf(103)}`;
        // As the site does: the focus goes to the next row, which stays in the page then
        $(`#${id} a`).focus();
        takeOff(id);
        await settle();
        await scrollTo(500 + 700 * 100 + 30);
        const edge = () => { const card = [...part('rows').children].find((child) => child.dataset.emptyPlace === undefined && child.getBoundingClientRect().bottom > 0); return [numberOf(card.dataset.puzzleId), card.getBoundingClientRect().top]; };
        const away = [edge(), state().count];
        // The Undo is tapped: the row that had the focus is let go before the answer is there, the message goes with it
        document.activeElement.blur();
        await scrollTo(500 + 760 * 100 + 30);
        await scrollTo(500 + 700 * 100 + 30);
        const neighbours = here().filter((number) => number > 90 && number < 120).length;
        putBack(id);
        await standStill();
        const focus = numberOf(document.activeElement.closest('[data-puzzle-id]')?.dataset.puzzleId ?? idOf(0));

        return { away, neighbours, focus, back: [edge(), state().count], order: here().every((number, index, all) => index === 0 || number > all[index - 1]) };
    },

    // Shift over rows that are not in the page, two rows in a line, a phone turned
    async lines() {
        makeList(1000);
        await page({ layout: { screen: 800, columns: 2 } });
        await settle();
        click('#all');
        await settle();
        $(`input[value="${idOf(5)}"]`).click();
        await scrollTo(500 + 300 * 100);
        const first = here()[0];
        const whole = [first % 2, here().length % 2];
        $(`input[value="${idOf(601)}"]`).dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true, shiftKey: true }));
        const between = selected();
        const edge = [...part('rows').children].find((child) => child.dataset.emptyPlace === undefined && child.getBoundingClientRect().bottom > 0);
        const before = [edge.dataset.puzzleId, edge.getBoundingClientRect().top];
        LAYOUT.columns = 1;
        window.innerWidth = 400;
        window.dispatchEvent(new window.Event('resize'));
        await standStill();
        const after = [...part('rows').children].find(({ dataset }) => dataset.puzzleId === before[0]);

        return { whole, between, turned: Math.round(after.getBoundingClientRect().top - before[1]), rows: here().length };
    },

    /** A tablet is turned: `resize` and the media query's `change` in either order; `stylesToo`: also the styles wait for the query */
    async turnedTablet() {
        const turn = async (from, to, order, { stylesToo = false } = {}) => {
            makeList(1000);
            // Narrow rows are higher
            await page({ layout: { screen: 800, columns: from, height: () => (LAYOUT.columns === 2 ? 130 : 100) } });
            await settle();
            click('#all');
            await settle();
            window.innerWidth = from === 2 ? 1000 : 700;
            window.dispatchEvent(new window.Event('resize'));
            await scrollTo(500 + 60 * 100 + 30);
            const far = farRows();
            const rowAtTheEdge = () => [...part('rows').children].find((child) => child.dataset.emptyPlace === undefined && child.getBoundingClientRect().bottom > 0);
            const { puzzleId } = rowAtTheEdge().dataset;
            const before = rowAtTheEdge().getBoundingClientRect().top;
            let laid = 0;
            const { turned } = far;
            far.turned = (...at) => { laid++; turned.apply(far, at); };
            LAYOUT.answer = from;
            const say = {
                resize: () => {
                    window.innerWidth = to === 2 ? 1000 : 700;
                    if (!stylesToo) LAYOUT.columns = to;
                    window.dispatchEvent(new window.Event('resize'));
                },
                query: () => {
                    LAYOUT.columns = to;
                    LAYOUT.answer = null;
                    window.innerWidth = to === 2 ? 1000 : 700;
                    twoInALine.dispatchEvent(new window.Event('change'));
                },
            };
            order.forEach((event) => say[event]());
            const row = () => [...part('rows').children].find(({ dataset }) => dataset.puzzleId === puzzleId);
            const atOnce = Math.round(row().getBoundingClientRect().top - before);
            await standStill();
            const rows = here();
            const facts = {
                atOnce,
                moved: Math.round(row().getBoundingClientRect().top - before),
                laid,
                // Whole lines only, and the scroll bar tells the truth
                whole: to === 1 || (rows[0] % 2 === 1 && rows.length % 2 === 0),
                high: part('rows').getBoundingClientRect().height,
            };
            const open = hearing.size;
            document.body.replaceChildren();
            await pause(1);

            return { ...facts, listening: [open, hearing.size] };
        };
        const late = ['resize', 'query'];
        const early = ['query', 'resize'];

        return {
            upright: [await turn(2, 1, late), await turn(2, 1, late, { stylesToo: true }), await turn(2, 1, early)],
            onItsSide: [await turn(1, 2, late), await turn(1, 2, late, { stylesToo: true }), await turn(1, 2, early)],
        };
    },

    // One of the two rows of a line is known already: it waits for the other one
    async half() {
        makeList(1000);
        await page({ layout: { screen: 800, columns: 2 } });
        await settle();
        type('puzzle 0600');
        await settle();
        type('');
        await settle();
        click('#all');
        await settle();
        answers.takes = 80;
        scrollToPixel(500 + 200 * 100);
        let isAlone = false;
        for (let step = 0; step < 30; step++) { await pause(10); isAlone ||= here().includes(401) && !here().includes(402); }
        await standStill();

        return { isAlone, came: here().includes(401) && here().includes(402) };
    },

    // The rows that stood first the last time are asked for together with the list
    async early() {
        const first = { storage: { sort: 'name' } };
        const visit = async (before) => {
            makeList(400);
            answers.takes = 20;
            before?.();
            await page(first);
            const together = asked.map((one) => (one === 'data' ? one : one.ids.length));
            await settle();

            return { together, all: asked.map((one) => (one === 'data' ? one : one.ids.length)), rows: span(here()), waits: state().waits };
        };
        const never = await visit();
        const kept = localStorage.getItem('msp-first-rows');
        first.storage['msp-first-rows'] = kept;
        const again = await visit();
        // One of them has left the list, and two others stand first now
        const changed = await visit(() => { puzzles = puzzles.filter(({ number }) => number !== 390); puzzles.find(({ number }) => number === 200).name = 'a'; });
        const lost = await visit(() => { let questions = 0; answers.rows = () => (questions++ === 0 ? 'offline' : 200); });
        // The rows are there, the list is still on its way: one of them gets another name, and one puzzle leaves the list
        const whileItWaits = (change) => () => { answers.rowsTake = 5; answers.dataTake = 40; setTimeout(change, 20); };
        const meanwhile = await visit(whileItWaits(() => {
            puzzles.find(({ number }) => number === 395).mark = 'lent';
            stream(`<turbo-stream action="replace" target="library-collection-${idOf(395)}"><template></template></turbo-stream>`);
        }));
        meanwhile.mark = $(`.puzzle-mark-${idOf(395)}`).textContent;
        const left = await visit(whileItWaits(() => {
            puzzles = puzzles.filter(({ number }) => number !== 5);
            stream(`<turbo-stream action="remove" target="library-collection-${idOf(5)}"></turbo-stream>`, () => $(`#library-collection-${idOf(5)}`).remove());
        }));
        left.count = state().count;
        const rubbish = await (async () => { first.storage['msp-first-rows'] = '{"x"'; return visit(); })();
        type('puzzle 0001');
        await settle();

        return { never, again, changed, lost, meanwhile, left, rubbish, lists: Object.keys(JSON.parse(kept)), size: kept.length, typed: Object.values(JSON.parse(localStorage.getItem('msp-first-rows'))).map((rows) => rows.length) };
    },

    // The button names the order the rows stand in
    async button() {
        const button = () => $('[data-sort][aria-current]').dataset.sort;
        const says = () => ({ button: button(), first: here()[0], remembered: localStorage.getItem('sort') });
        makeList(400);
        answers.data = () => 500;
        await page({ storage: { sort: 'name' } });
        await settle();
        const refused = says();
        answers.data = () => 200;
        farRows().list.askAgain();
        const asking = button();
        await settle();
        const again = says();
        makeList(400);
        answers.data = () => 500;
        await page();
        await settle();
        $('[data-sort="name"]').click();
        await settle();
        const tapped = says();
        answers.data = () => 200;
        $('[data-sort="name"]').click();
        await settle();
        const taken = says();
        // The list is known, only the rows of that order are refused: what stands there is of that order
        makeList(400);
        await page();
        await settle();
        answers.rows = () => 500;
        $('[data-sort="name"]').click();
        await settle();

        return { refused, asking, again, tapped, taken, rows: { button: button(), rows: here().length, waits: state().waits } };
    },

    // The connection is gone while somebody scrolls
    async lostOnTheWay() {
        makeList(1000);
        await page({ layout: { screen: 800 } });
        await settle();
        click('#all');
        await settle();
        answers.rows = () => 'offline';
        await scrollTo(500 + 400 * 100);
        const lost = state();
        answers.rows = () => 200;
        const questions = asked.length;
        await scrollTo(500 + 402 * 100);
        const same = asked.length - questions;
        await scrollTo(500 + 800 * 100);
        const further = state();

        return { lost, same, further };
    },

    // The second before the grey shapes begins anew with "Try again"
    async lateShapes() {
        makeList(400);
        await page();
        await settle();
        answers.rows = () => 'offline';
        answers.takes = 300;
        type('puzzle 0003');
        await settle();
        const failed = state().waits;
        answers.rows = () => 200;
        answers.takes = 1100;
        application.getControllerForElementAndIdentifier($('[data-controller]'), 'collection-filter').askAgain();
        await pause(900);
        const again = { rowsHidden: part('rows').hidden, now: part('waits').classList.contains('ls-now') };
        await settle();

        return { failed, again, after: here() };
    },

    async box() {
        makeList(400, true);
        await page();
        await settle();
        const closed = { rows: here().slice(0, 4), count: state().count, end: state().end };
        click('.opens');
        await settle();
        const open = here().slice(0, 5);
        click('.opens');
        await settle();
        const again = here().slice(0, 4);
        type('big box');
        await settle();
        const named = { rows: here(), count: state().count };
        // One of its puzzles alone
        type('puzzle 0281');
        await settle();
        const alone = here();
        type('');
        $('[data-sort="easiest"]').click();
        await settle();
        const apart = here().includes('box');

        return { closed, open, again, named, alone, apart };
    },

    async selection() {
        makeList(400);
        await page();
        await settle();
        $(`input[value="${idOf(1)}"]`).click();
        type('puzzle 0001');
        await settle();
        const away = selected();
        $(`input[value="${idOf(400)}"]`).click();
        type('');
        await settle();
        const back = { selected: selected(), ticked: $(`input[value="${idOf(1)}"]`).checked };
        pick('1');
        await settle();
        click('#select-all');
        const all = selected();
        click('#more');
        await settle();

        return { away, back, all, everyTicked: [...part('rows').querySelectorAll('input')].every(({ checked }) => checked), rows: here().length };
    },

    // Back: as many rows as were opened, and the page as high as it was before they are there
    async back() {
        makeList(400);
        answers.takes = 20;
        await page({ visit: { 'msp-rows-in-steps:visit-1:/en/collection/1': '150', 'msp-far-rows:visit-1:/en/collection/1': JSON.stringify({ extent: 150, height: 9000 }) } });
        const before = { ...state(), height: part('waits').style.minHeight };
        await settle();
        const after = { ...state(), height: part('waits').style.minHeight };

        return { before, after };
    },
};

const names = JSON.parse(readFileSync(0, 'utf8'));
const result = {};

for (const name of names) {
    result[name] = await scenarios[name]();
}

process.stdout.write(JSON.stringify(result));
process.exit(process.exitCode ?? 0);
