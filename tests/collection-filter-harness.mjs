// Runs the real Stimulus controllers of a collection page (assets/controllers/collection_filter_controller.js and
// collection_selection_controller.js, with the real @hotwired/stimulus) in jsdom for
// tests/CollectionFilterScriptTest.php: the Solved / Solved by the owner / Lent filters, the pills and the address with a link's ?owner_solved, every sort, the sort remembered
// per collection, "Clear all",
// and a big collection sorted with the selection controller on the same element. Tom Select is stubbed - the brand select is
// not part of these scenarios. The scenarios' names come on stdin as a JSON list; one object of observed facts per
// scenario is printed.
//
// By hand: echo '["chips"]' | node tests/collection-filter-harness.mjs

import { readFileSync } from 'node:fs';
import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');

const stimulusUrl = pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href;
const turboStub = 'data:text/javascript,export const session = { restorationIdentifier: "visit-1", navigator: { currentVisit: { action: "advance" } } };';
const tomSelectStub = 'data:text/javascript,export default class TomSelect { constructor() { throw new Error("not in these scenarios"); } }';

registerHooks({
    resolve(specifier, context, nextResolve) {
        if (specifier === '@hotwired/stimulus') {
            return { url: stimulusUrl, format: 'module', shortCircuit: true };
        }

        // Only the identifier of the history entry is read
        if (specifier === '@hotwired/turbo') {
            return { url: turboStub, format: 'module', shortCircuit: true };
        }

        if (specifier === 'tom-select') {
            return { url: tomSelectStub, format: 'module', shortCircuit: true };
        }

        return nextResolve(specifier, context);
    },
});

const dom = new JSDOM('<!doctype html><html><body></body></html>', { url: 'https://example.test/en/collection/1', pretendToBeVisual: true });
const { window } = dom;

for (const name of ['window', 'document', 'MutationObserver', 'Element', 'HTMLElement', 'HTMLInputElement', 'Node', 'Event', 'CustomEvent', 'KeyboardEvent', 'MouseEvent', 'localStorage', 'sessionStorage', 'location']) {
    globalThis[name] = name === 'window' ? window : window[name];
}

// The browser says the size of a box it has laid out, once at first and whenever it changes
let watched = [];
globalThis.ResizeObserver = window.ResizeObserver = class {
    constructor(says) { this.says = says; }
    observe(element) { watched.push({ observer: this, element }); }
    disconnect() { watched = watched.filter(({ observer }) => observer !== this); }
};
const laidOut = (height) => {
    window.HTMLElement.prototype.getBoundingClientRect = () => ({ height, width: 0, top: 0, bottom: 0, left: 0, right: 0 });
    watched.forEach(({ observer }) => observer.says());
    delete window.HTMLElement.prototype.getBoundingClientRect;
};

const { Application } = await import(stimulusUrl);
const { default: FilterController } = await import('../assets/controllers/collection_filter_controller.js');
const { default: LoanController } = await import('../assets/controllers/organization_loan_controller.js');
const { default: AddFormController } = await import('../assets/controllers/puzzle_collection_form_controller.js');
const { putBack, takeOff } = await import('../assets/taken_off.js');
const { installHeldRow } = await import('../assets/held_row.js');
const { setData } = await import('../assets/row_data.js');
const { default: SelectionController } = await import('../assets/controllers/collection_selection_controller.js');

let updates = 0;
const update = SelectionController.prototype.update;
SelectionController.prototype.update = function () {
    updates++;
    return update.call(this);
};

const application = Application.start(window.document.documentElement);
application.register('collection-filter', FilterController);
application.register('collection-selection', SelectionController);
application.register('organization-loan', LoanController);
application.register('puzzle-collection-form', AddFormController);

const settle = () => new Promise((resolve) => setTimeout(resolve, 20));
const escape = (text) => String(text).replace(/&/g, '&amp;').replace(/"/g, '&quot;');

// A card as templates/_puzzle_library_item.html.twig renders it on a collection page - only the attributes the
// controllers read; `null` leaves an attribute out (a card re-rendered by a turbo stream)
function card(c, selectable) {
    const attributes = {
        'data-puzzle-id': c.id,
        'data-pieces-count': c.pieces,
        'data-search': c.name,
        'data-manufacturer': c.brand,
        'data-solved': c.solved,
        'data-lent': c.lent,
        'data-owner-solved': c.ownerSolved,
        'data-added': c.added,
        'data-name': c.name,
        'data-brand': c.brand,
        'data-ean': c.ean,
        'data-copies': 1,
        'data-difficulty-score': c.score,
        'data-difficulty-tier': c.tier,
        'data-offers': c.offers,
        'data-comment': c.comment,
        'data-people': c.people,
    };
    const rendered = Object.entries(attributes).filter(([, value]) => value !== null && value !== undefined).map(([key, value]) => `${key}="${escape(value)}"`).join(' ');

    return `<div class="col-12" data-collection-filter-target="item" ${rendered}>${selectable ? `<input type="checkbox" value="${c.id}" data-collection-selection-target="checkbox" data-action="click->collection-selection#toggle">` : ''}<span>${escape(c.name)}</span></div>`;
}

// `urlParam`: the name in the address (collections/_filters.html.twig: param)
const chips = (target, name, urlParam = name) => ['', '1', '0'].map((value) => `<input type="radio" name="${name}" value="${value}" ${value === '' ? 'checked' : ''} data-collection-filter-target="${target}" data-filter-of="${name}" data-url-param="${urlParam}" data-action="change->collection-filter#filter">`).join('');
const sorts = (values) => `<div class="filter-sort"><span class="filter-sort-words"></span>${values.map((value, index) => `<button type="button" data-collection-filter-target="sortChoice" data-sort="${value}" data-action="collection-filter#sort"${index === 0 ? ' aria-current="true"' : ''}><span class="action-list-icon">${index === 0 ? '<i class="bi"></i>' : ''}</span>${value === '' ? 'recent' : value}</button>`).join('')}</div>`;

// The row of pills as templates/filters/_bar.html.twig renders it for a script, and what stands in the sheet
const words = (message) => ` data-filter-words='${JSON.stringify({ message, locale: 'en' })}'`;
const chosenPill = (key, value, label) => `<template data-filter-state="${key}" data-value="${value}"><span class="filter-pill filter-pill--chosen" id="filter-${key}-${value}"><button type="button" class="filter-pill-open" data-filter-opens="${key}"><span class="filter-pill-words">${label}</span></button><button type="button" class="filter-pill-remove" data-action="collection-filter#removeFilter" data-collection-filter-filter-param="${key}"${value === 'on' ? '' : ` data-collection-filter-value-param="${value}"`} aria-label="Remove filter ${label}"></button></span></template>`;
const yesOrNo = (on) => `<button type="button" id="filter-offers" class="filter-pill" aria-pressed="${on}" data-filter-key-of="offers" data-action="collection-filter#toggleFilter" data-collection-filter-filter-param="offers"${on ? '' : ' data-filter-pill="offers"'}><i class="own-icon"></i>On the marketplace</button>`;
const PLACE = `<div class="filter-place" data-collection-filter-target="place">
    <input id="list-search" data-collection-filter-target="search" data-action="input->collection-filter#typed"><div class="filter-row"></div>
    <div class="filter-bar"><button type="button" id="filter-all">Filters<span class="filter-pill-count" data-filters-on hidden></span><span data-filters-on${words('%count% active')} hidden></span></button>
        ${[['pieces', 'Pieces'], ['difficulty', 'Difficulty'], ['solved', 'Solved or not'], ['lent', 'At home or lent out']].map(([key, label]) => `<button type="button" id="filter-${key}" data-filter-opens="${key}" data-filter-pill="${key}">${label}</button>`).join('')}
        ${yesOrNo(false)}
        ${chosenPill('pieces', 'on', '%filter% pieces')}${chosenPill('difficulty', '1', 'Very easy')}${chosenPill('difficulty', '0', 'Unknown')}
        ${chosenPill('solved', '1', 'Solved')}${chosenPill('solved', '0', 'Not solved')}${chosenPill('lent', '1', 'Lent out')}${chosenPill('lent', '0', 'At home')}
        <template data-filter-state="offers" data-value="on">${yesOrNo(true)}</template></div>
    <div class="filter-sheet"><div data-filter-part="pieces">
            <input type="radio" name="pieces" id="p-all" checked data-min="" data-max="" data-collection-filter-target="piecesChip" data-action="change->collection-filter#pickPieces"><label for="p-all">All</label>
            <input type="radio" name="pieces" id="p-1000" value="1000" data-min="990" data-max="1010" data-collection-filter-target="piecesChip" data-action="change->collection-filter#pickPieces"><label for="p-1000">1000</label>
            <input data-collection-filter-target="piecesMin" data-action="change->collection-filter#customPieces"><input data-collection-filter-target="piecesMax" data-action="change->collection-filter#customPieces"></div>
        <div data-filter-part="difficulty">${['1', '0'].map((value) => `<input type="checkbox" value="${value}" data-collection-filter-target="difficultyTier" data-action="change->collection-filter#filter">`).join('')}</div>
        <div data-filter-part="solved">${chips('solvedChip', 'solved')}</div><div data-filter-part="lent">${chips('lentChip', 'lent')}</div>
        <div data-filter-part="offers"><label class="filter-line"><i class="own-icon"></i><input type="checkbox" value="offers" data-filter-of="offers" data-collection-filter-target="availability" data-action="change->collection-filter#filter"></label></div>
        <!-- remember -->
        <div class="filter-sheet-foot"><button type="button" class="filter-clear" data-action="collection-filter#clearFilters">Clear all</button><button type="button" id="show"${words('{0}No puzzles to show|{1}Show 1 puzzle|]1,Inf[Show %count% puzzles')}></button></div></div>
</div>`;

// `page`: 'visitor' = "Solved by me" + "Solved by the owner" (marked for ?owner_solved), 'owner' = the owner's own
// "Solved" marked for it, 'stranger' = "Solved by me" only (may not know the owner's solves)
// What the bar's form sends: every ticked puzzle in one field (Value\PuzzleSelection)
const posted = () => [...document.querySelectorAll('[data-collection-selection-target="inputs"] input[name="puzzles"]')].flatMap((input) => input.value.split(','));

// filters/_remember.html.twig, the line under the count and what is said when nothing is left
const rememberSwitch = (remember) => `<p hidden data-collection-filter-target="rememberedNote">Opened with your filters from last time.</p>
    <input type="checkbox" id="remember" data-remembers='${JSON.stringify(remember)}' data-collection-filter-target="remember" data-action="change->collection-filter#remember">`;
const NOTHING = Object.entries({ filters: ['One filter', 'Two filters'], search: ['Only typed'], both: ['One and typed', 'Two and typed'], remembered: ['Hidden by one', 'Hidden by two'] })
    .map(([why, sentences]) => `<div data-nothing-because="${why}" hidden><p data-nothing-found='${JSON.stringify(sentences)}'></p>${why === 'remembered' ? `<p data-nothing-found='${JSON.stringify([', it is on', ', they are on'])}'></p>` : ''}</div>`).join('');

async function mount(cards, { sortKey = 'collection-sort:abc', selection = false, flex = true, page = null, place = false, query = '', steps = false, sortOptions = ['', 'oldest', 'latest', 'name', 'pieces_asc', 'pieces_desc', 'brand', 'ean', 'easiest', 'hardest'], remember = null, opensLater = false } = {}) {
    window.history.replaceState(null, '', `/en/collection/1${query}`);
    document.body.innerHTML = '';
    await settle();
    document.body.innerHTML = `
        <div${opensLater ? ' class="opens-later"' : ''} data-controller="collection-filter${selection ? ' collection-selection' : ''}" data-collection-filter-sort-key-value="${sortKey}"${selection ? ' data-action="click->collection-selection#cardClick keydown.esc@document->collection-selection#escape"' : ''}>
            ${place ? PLACE.replace('<!-- remember -->', remember === null ? '' : rememberSwitch(remember)) : `${chips('solvedChip', 'solved', page === 'owner' ? 'owner_solved' : 'solved')}
            ${page === 'visitor' ? chips('ownerSolvedChip', 'ownerSolved', 'owner_solved') : ''}
            ${chips('lentChip', 'lent')}`}
            ${sorts(sortOptions)}
            <span data-collection-filter-target="visibleCount"${remember === null ? '' : ' data-filter-words-of="%found% of %count%[ puzzles]"'}></span>
            <div class="row${steps ? ' rows-in-steps' : ''}" id="list"${flex ? ' style="display: flex"' : ''}>${cards.map((c) => card(c, selection)).join('')}</div>
            ${steps ? end() : ''}
            ${selection ? '<form data-collection-selection-target="bar" hidden><span data-collection-selection-target="count"></span><div data-collection-selection-target="inputs"></div></form>' : ''}
            <div class="hidden" data-collection-filter-target="noResults">${remember === null ? '' : NOTHING}</div>
        </div>`;
    await settle();
}

// The end of a long list as templates/_rows_in_steps.html.twig renders it
const end = () => `<div hidden data-collection-filter-target="end" data-step='${JSON.stringify({ message: 'Show 1 more|Show %count% more', locale: 'en' })}' data-count="%shown% of %total%" data-all-came="Everything is shown">
    <button type="button" data-action="collection-filter#showMore"><span data-show-more-label></span></button>
    <p><span data-show-more-count></span><span data-show-more-all><button type="button" data-action="collection-filter#showAll">Show all</button></span></p></div>`;

const shown = () => [...document.querySelectorAll('[data-collection-filter-target="item"]')].filter((item) => item.style.display !== 'none').map((item) => item.dataset.puzzleId);
// The order a person sees: the cards' CSS `order` (the sort), the page's own order where none is set
const order = () => [...document.querySelectorAll('[data-collection-filter-target="item"]')]
    .map((item, index) => ({ item, index, order: item.style.order === '' ? null : Number(item.style.order) }))
    .sort((a, b) => (a.order ?? a.index) - (b.order ?? b.index))
    .map(({ item }) => item.dataset.puzzleId);
// The order of the DOM - what keyboard focus and screen readers follow
const domOrder = () => [...document.querySelectorAll('[data-collection-filter-target="item"]')].map((item) => item.dataset.puzzleId);
const ordersLeft = () => [...document.querySelectorAll('[data-collection-filter-target="item"]')].filter((item) => item.style.order !== '').length;
// Until the cards have been moved into the sorted order in the DOM (idle chunks) and the CSS orders are cleared
const reconciled = async () => {
    for (let i = 0; i < 500 && ordersLeft() > 0; i++) await settle();
};
const pick = (name, value) => {
    const chip = document.querySelector(`input[name="${name}"][value="${value}"]`);
    chip.checked = true;
    chip.dispatchEvent(new Event('change', { bubbles: true }));
};
const sortBy = (value) => {
    document.querySelector(`[data-sort="${value}"]`).click();
};
const sortedBy = () => ({ value: document.querySelector('[data-sort][aria-current]').dataset.sort, words: document.querySelector('.filter-sort-words').textContent, ticks: document.querySelectorAll('.action-list-icon > i').length });
const controller = () => application.getControllerForElementAndIdentifier(document.querySelector('[data-controller~="collection-filter"]'), 'collection-filter');

// The big collection's size: several chunks (RECONCILE_CHUNK 60) of the DOM catching up with a sort
const BIG = 300;

// Page order = recently added first (GetCollectionItems)
const CARDS = [
    { id: 'p1', name: 'zebra crossing', brand: 'ravensburger', pieces: 1000, solved: '1', lent: '0', added: '2026-12-05T10:00:00', ean: '4005556123456', score: '0.4' },
    { id: 'p2', name: 'alpine lake', brand: 'trefl', pieces: 500, solved: '0', lent: '1', added: '2026-12-04T10:00:00', ean: '', score: '' },
    { id: 'p3', name: 'moon garden', brand: '', pieces: 1000, solved: '0', lent: '0', added: '2026-12-03T10:00:00', ean: '5900511012345', score: '0.9' },
    { id: 'p4', name: 'beach huts', brand: 'ravensburger', pieces: 300, solved: '1', lent: '1', added: '2026-12-02T10:00:00', ean: '84125', score: '0.1' },
    // Re-rendered by a stream: no solved / lent / name / brand / ean / score
    { id: 'p5', name: null, brand: null, pieces: 750, solved: null, lent: null, added: null, ean: null, score: null },
];

// The owner's solves as a visitor who may know them gets them - p5 re-rendered by a stream carries none
const OWNER_CARDS = CARDS.map((c, index) => ({ ...c, ownerSolved: c.id === 'p5' ? null : (index < 2 ? '1' : '0') }));
const checkedChips = () => [...document.querySelectorAll('input[type="radio"]:checked')].map((chip) => `${chip.name}=${chip.value}`);

// A full box in front of its first puzzle's card (collections/_box_card.html.twig)
function putBox(name, ids, id = 'b1') {
    ids.forEach((id) => document.querySelector(`[data-puzzle-id="${id}"]`).classList.add('collection-in-box'));
    document.querySelector('.collection-in-box').insertAdjacentHTML('beforebegin', `<div class="col-12 collection-box" data-collection-filter-target="box" data-box-id="${id}" data-name="${name}" data-search="\n${name}\n" data-box-puzzles='${JSON.stringify(ids)}'>
        <input type="checkbox" data-collection-selection-target="boxCheckbox" data-action="click->collection-selection#toggleBox">
        <a href="#box">${name}</a>
        <button type="button" class="collection-box-toggle" aria-expanded="false" data-action="collection-filter#toggleBox">One by one</button><span data-box-lent hidden><span data-box-lent-count>0</span></span></div>`);
}

const root = () => document.querySelector('[data-controller~="collection-filter"]');
const isHidden = (item) => item.style.display === 'none' || item.classList.contains('row-waits') || item.matches('.collection-in-box:not(.is-open), .collection-box.is-apart');
// What a person sees, in the order they see it: a box by its name, a puzzle by its id
const seen = () => [...document.querySelectorAll('#list > *')]
    .map((item, index) => ({ item, order: item.style.order === '' ? index : Number(item.style.order) }))
    .sort((a, b) => a.order - b.order)
    .filter(({ item }) => !isHidden(item))
    .map(({ item }) => item.dataset.puzzleId ?? item.dataset.name);

const scenarios = {
    // The page that loads itself again after a loan: what it came with is a closed box, its puzzles where they were added
    boxStaysOpen: async () => {
        const facts = () => ({ seen: seen(), dom: domOrder(), said: document.querySelector('.collection-box-toggle').getAttribute('aria-expanded'), kept: root().dataset.openBoxes ?? '' });
        const comesAgain = async (openBoxes) => {
            await mount(CARDS);
            putBox('happy days', ['p4', 'p2']);
            const page = document.body.innerHTML;
            document.body.innerHTML = '';
            await settle();
            document.body.innerHTML = page;
            if (openBoxes !== '') root().dataset.openBoxes = openBoxes;
            await settle();

            return facts();
        };

        const closed = await comesAgain('');
        document.querySelector('.collection-box-toggle').click();
        await settle();
        const opened = facts();
        const again = await comesAgain(opened.kept);
        document.querySelector('.collection-box-toggle').click();
        await settle();
        const closedAgain = facts();

        return { closed, opened, again, closedAgain, gone: await comesAgain('another-box') };
    },
    // "1 lent" makes the card of an open box a line higher: the row under it stays where it was
    boxGrowsAboveARow: async () => {
        await mount(CARDS.map((c) => ({ ...c, lent: '0' })));
        document.querySelectorAll('[data-puzzle-id]').forEach((row) => { row.id = `library-collection-${row.dataset.puzzleId}`; });
        putBox('happy days', ['p4', 'p2']);
        await settle();
        document.querySelector('.collection-box-toggle').click();
        await settle();
        const { prototype } = window.HTMLElement;
        const { scrollBy } = window;
        const moved = [];
        // 100 px a card, the box 21 more with its number; the list begins on the screen
        const topOf = (element) => {
            const place = [...document.querySelectorAll('#list > *')].indexOf(element);
            const box = document.querySelector('[data-box-id]');

            return place * 100 + (element !== box && !document.querySelector('[data-box-lent]').hidden && box.compareDocumentPosition(element) & 4 ? 21 : 0);
        };
        prototype.getClientRects = () => [{}];
        prototype.getBoundingClientRect = function () { const top = topOf(this); return { top, bottom: top + 100 }; };
        window.scrollBy = ({ top }) => moved.push(top);
        const lentIs = async (lent) => {
            const card = document.querySelector('[data-puzzle-id="p2"]');
            const next = card.cloneNode(true);
            next.dataset.lent = lent;
            card.replaceWith(next);
            await settle();

            return moved.splice(0);
        };
        installHeldRow(document);
        document.querySelector('[data-puzzle-id="p2"] span').click();
        const facts = { lent: await lentIs('1'), again: await lentIs('1'), returned: await lentIs('0') };
        // Those of Element are back
        delete prototype.getClientRects;
        delete prototype.getBoundingClientRect;
        window.scrollBy = scrollBy;

        return facts;
    },
    // Where the focus goes after "Remove from" and Undo, and whether its frame is seen: only for who uses the keyboard
    async undoRing() {
        const rings = [];
        const plain = window.HTMLElement.prototype.focus;
        window.HTMLElement.prototype.focus = function (options) { rings.push([this.closest('[data-puzzle-id]')?.dataset.puzzleId ?? null, options?.focusVisible ?? 'the browser decides', options?.preventScroll === true]); plain.call(this, options); };
        const walk = async (hand) => {
            await mount(CARDS);
            document.querySelectorAll('#list > *').forEach((item) => { item.id = `card-${item.dataset.puzzleId}`; item.insertAdjacentHTML('beforeend', '<a href="#" class="puzzle-row-name">name</a>'); });
            document.activeElement.blur();
            rings.length = 0;
            hand();
            takeOff('card-p2');
            await settle();
            document.activeElement.blur();
            putBack('card-p2');
            await settle();

            return [...rings];
        };
        const finger = await walk(() => document.body.dispatchEvent(new window.Event('pointerdown', { bubbles: true })));
        const keys = await walk(() => document.body.dispatchEvent(new window.KeyboardEvent('keydown', { key: 'Enter', bubbles: true })));
        window.HTMLElement.prototype.focus = plain;

        return { finger, keys };
    },

    // A card taken off at one tap and put back with Undo (assets/taken_off.js, docs/features/undo.md)
    async undo() {
        window.localStorage.clear();
        const count = () => document.querySelector('[data-collection-filter-target="visibleCount"]').textContent;
        const inTheDom = () => [...document.querySelectorAll('#list > *')].map((item) => item.dataset.puzzleId ?? item.dataset.name);
        const focus = () => document.activeElement.closest('[data-puzzle-id]')?.dataset.puzzleId ?? (document.activeElement.id || 'body');
        const start = async (cards, options = {}) => {
            await mount(cards, options);
            document.querySelectorAll('#list > *').forEach((item) => {
                item.id = `card-${item.dataset.puzzleId}`;
                item.querySelector('span').outerHTML = `<a class="puzzle-row-name" href="#">${item.dataset.name}</a><button type="button" class="puzzle-row-menu-button">more</button>`;
            });
            const container = document.createElement('div');
            container.id = 'container';
            document.getElementById('list').before(container);
            container.append(document.getElementById('list'));
            await settle();
        };
        const off = async (id, options) => { takeOff(`card-${id}`, options); await settle(); };
        const back = async (id) => { const answer = putBack(`card-${id}`); await settle(); return answer; };
        const facts = {};

        await start(CARDS, { selection: true });
        document.querySelector('#card-p2 button').focus();
        document.querySelector('#card-p2 input').click();
        const card = document.getElementById('card-p2');
        await off('p2');
        facts.off = { seen: seen(), count: count(), focus: focus() };
        document.activeElement.blur();
        facts.answer = await back('p2');
        facts.back = { seen: seen(), dom: inTheDom(), count: count(), focus: focus(), same: document.getElementById('card-p2') === card, ticked: card.querySelector('input').checked, look: card.classList.contains('collection-item-selected') };
        facts.again = [await back('p2'), seen()];
        facts.unknown = await back('p9');

        // Two, one after the other: each comes back as itself, in any order
        await off('p2');
        await off('p3');
        await back('p2');
        facts.firstOfTwo = seen();
        await back('p3');
        facts.bothOfTwo = seen();

        // Sorted by name; the sort is changed before the Undo; a filter that hides it now
        sortBy('name');
        await reconciled();
        facts.sorted = seen();
        await off('p4');
        await back('p4');
        document.activeElement.blur();
        facts.sortedBack = seen();
        await off('p4');
        sortBy('pieces_desc');
        await back('p4');
        facts.otherSort = seen();
        // The focus is on the card that is back: the rest waits until it has left the list
        document.activeElement.blur();
        await reconciled();
        facts.otherSortInTheDom = inTheDom();
        sortBy('');
        await reconciled();
        await off('p4');
        pick('solved', '0');
        await back('p4');
        facts.hiddenNow = seen();
        pick('solved', '');
        facts.shownAgain = seen();

        // The only one
        await start([CARDS[0]]);
        document.querySelector('#card-p1 button').focus();
        const nothing = document.createElement('p');
        nothing.id = 'nothing';
        await off('p1', { empties: 'container', emptyState: nothing });
        facts.empty = { inside: [...document.getElementById('container').children].map((child) => child.id), focus: focus() };
        await back('p1');
        facts.filled = { inside: [...document.getElementById('container').children].map((child) => child.id), seen: seen(), count: count(), focus: focus() };

        // One of a box
        await start(CARDS);
        putBox('happy days', ['p4', 'p2']);
        await settle();
        facts.box = seen();
        await off('p4');
        facts.boxApart = seen();
        await back('p4');
        facts.boxAgain = [seen(), inTheDom()];

        // The same with ticks: the whole box, one of it goes, and comes back
        await start(CARDS, { selection: true });
        putBox('happy days', ['p4', 'p2']);
        await settle();
        const boxTick = () => document.querySelector('[data-collection-selection-target="boxCheckbox"]');
        const boxState = () => [posted().sort(), boxTick() === null ? 'no box' : boxTick().indeterminate ? 'half' : boxTick().checked];
        boxTick().click();
        facts.boxTicks = [boxState()];
        await off('p4');
        facts.boxTicks.push(boxState());
        await back('p4');
        facts.boxTicks.push(boxState());
        boxTick().click();
        facts.boxTicks.push(boxState());

        // Long: what was opened stays open
        const many = Array.from({ length: 120 }, (_, index) => ({ id: `n${index + 1}`, name: `puzzle ${index}`, brand: '', pieces: 500, solved: '1', lent: '0', added: null, ean: '', score: '' }));
        await start(many, { steps: true });
        document.querySelector('[data-action="collection-filter#showMore"]').click();
        await off('n70');
        const without = [seen().length, seen().at(-1)];
        await back('n70');
        facts.steps = { without, back: [seen().length, seen().at(-1), seen()[69]] };

        // Turbo corrects the address and the page stays (after a redirect); then another page in between
        const turboRenders = () => {
            const detail = { render() {} };
            document.dispatchEvent(new CustomEvent('turbo:before-render', { detail }));

            return detail.render;
        };
        await off('n70');
        turboRenders();
        facts.samePage = await back('n70');
        await off('n70');
        turboRenders()(document.body, document.createElement('body'));
        facts.otherPage = await back('n70');

        return facts;
    },

    // A full box: one card, its puzzles behind it (docs/features/multi-box/README.md)
    async box() {
        window.localStorage.clear();
        await mount(CARDS, { selection: true });
        putBox('happy days', ['p4', 'p2']);
        await settle();
        const count = () => document.querySelector('[data-collection-filter-target="visibleCount"]').textContent;
        const facts = { page: seen(), count: count() };

        // The focus is on the button, as with a mouse or a keyboard (jsdom's click() leaves it where it was)
        const toggle = () => {
            document.querySelector('.collection-box button').focus();
            document.querySelector('.collection-box button').click();
        };
        toggle();
        facts.opened = seen();
        facts.expanded = document.querySelector('.collection-box button').getAttribute('aria-expanded');
        await settle();
        facts.openedInTheDom = [...document.querySelectorAll('#list > *')].map((item) => item.dataset.puzzleId ?? item.dataset.name);
        toggle();
        facts.closed = seen();
        document.activeElement.blur();

        facts.sorts = {};
        for (const by of ['oldest', 'name', 'pieces_asc', 'pieces_desc', 'hardest', '']) {
            sortBy(by);
            facts.sorts[by === '' ? 'recent' : by] = seen();
            await reconciled();
        }

        pick('solved', '1');
        facts.filtered = seen();
        pick('solved', '');
        facts.unfiltered = seen();
        facts.countAfter = count();

        const picked = () => posted().sort();
        const boxCheckbox = () => document.querySelector('.collection-box input');
        boxCheckbox().click();
        facts.ticked = picked();
        document.querySelector('[data-puzzle-id="p4"] span').click();
        facts.oneLeftOut = { picked: picked(), checked: boxCheckbox().checked, indeterminate: boxCheckbox().indeterminate };
        // While selecting, a tap on the card ticks the rest of the box instead of opening it
        document.querySelector('.collection-box a').click();
        facts.tapped = picked();
        const selection = application.getControllerForElementAndIdentifier(root(), 'collection-selection');
        selection.clear();
        facts.cleared = picked();

        // One of them is lent from its own menu
        const lent = () => [document.querySelector('[data-box-lent]').hidden, document.querySelector('[data-box-lent-count]').textContent];
        facts.lent = lent();
        document.querySelector('[data-puzzle-id="p2"]').dataset.lent = '0';
        document.querySelector('[data-puzzle-id="p4"]').dataset.lent = '0';
        controller().syncBoxes();
        facts.returned = lent();

        // A stream draws one card again: it goes back behind the box
        const old = document.querySelector('[data-puzzle-id="p4"]');
        old.insertAdjacentHTML('afterend', card(CARDS[3], true));
        old.remove();
        await settle();
        facts.redrawn = seen();

        // One is moved away: the box is not full any more
        document.querySelector('[data-puzzle-id="p4"]').remove();
        await settle();
        facts.takenApart = seen();

        return facts;
    },

    // Under a filter: one card while all of its puzzles pass, one by one when only some do, gone with none
    async boxFilters() {
        window.localStorage.clear();
        const cards = CARDS.map((c) => ({ ...c, tier: c.id === 'p2' ? '1' : '0', offers: c.id === 'p2' || c.id === 'p4' ? '2' : '0', pieces: c.id === 'p4' ? 500 : c.pieces, brand: c.id === 'p4' ? 'trefl' : c.brand }));
        await mount(cards, { selection: true, place: true });
        putBox('happy days', ['p4', 'p2']);
        // Beside the pills: Tom Select is not part of this page
        document.getElementById('list').insertAdjacentHTML('beforebegin', '<select data-collection-filter-target="manufacturer"><option value=""></option><option>trefl</option><option>ravensburger</option></select>');
        await settle();
        controller().tomSelect = { clear: () => { document.querySelector('select').value = ''; }, destroy() {} };

        const selection = application.getControllerForElementAndIdentifier(root(), 'collection-selection');
        // jsdom has no layout: what is hidden has no boxes
        const rects = window.Element.prototype.getClientRects;
        window.Element.prototype.getClientRects = function () {
            const hidden = this.closest('#list > *');
            return hidden !== null && isHidden(hidden) ? [] : [{}];
        };
        const facts = {};
        const look = (name) => {
            selection.selectAll();
            facts[name] = {
                seen: seen(),
                count: document.querySelector('[data-collection-filter-target="visibleCount"]').textContent,
                all: posted().sort(),
                nothing: !document.querySelector('[data-collection-filter-target="noResults"]').classList.contains('hidden'),
            };
            selection.clear();
        };
        const type = (words) => {
            document.getElementById('list-search').value = words;
            controller().typed();
        };
        const brand = (name) => {
            document.querySelector('select').value = name;
            controller().filter();
        };
        const tick = (selector, on) => {
            document.querySelector(selector).checked = on;
            controller().filter();
        };

        look('page');
        brand('trefl');
        look('brandOfAll');
        brand('ravensburger');
        look('brandOfNone');
        brand('');
        pick('lent', '1');
        look('lentAll');
        pick('solved', '1');
        look('lentAndSolvedSome');
        pick('lent', '');
        look('solvedSome');
        pick('solved', '');
        tick('[value="offers"]', true);
        look('offersAll');
        tick('[value="offers"]', false);
        tick('[data-collection-filter-target="difficultyTier"][value="1"]', true);
        look('difficultySome');
        tick('[data-collection-filter-target="difficultyTier"][value="1"]', false);
        document.querySelector('[data-collection-filter-target="piecesMax"]').value = '600';
        controller().customPieces();
        look('piecesAll');
        controller().clearFilters();
        type('alpine');
        look('typedOne');
        type('Happy');
        look('typedBox');
        document.querySelector('.collection-box button').click();
        look('typedBoxOpened');
        document.querySelector('.collection-box button').click();
        pick('solved', '0');
        look('typedBoxSolvedSome');
        pick('solved', '');
        sortBy('hardest');
        look('typedBoxByDifficulty');
        sortBy('');
        type('nothing at all');
        look('typedNothing');
        type('');
        look('again');
        window.Element.prototype.getClientRects = rects;

        return facts;
    },

    // "Solved by <owner>" chips with the viewer's own; a link's ?owner_solved checks the owner's group only
    async ownerSolved() {
        window.localStorage.clear();
        await mount(OWNER_CARDS, { page: 'visitor' });
        const none = shown();
        pick('ownerSolved', '1');
        const solvedByOwner = shown();
        pick('ownerSolved', '0');
        const notSolvedByOwner = shown();
        // And not solved by me either
        pick('solved', '0');
        const neither = shown();
        controller().clearFilters();
        const afterReset = { shown: shown(), chips: checkedChips() };

        await mount(OWNER_CARDS, { page: 'visitor', query: '?owner_solved=1' });
        const linkSolved = { shown: shown(), chips: checkedChips(), count: document.querySelector('[data-collection-filter-target="visibleCount"]').textContent };

        await mount(OWNER_CARDS, { page: 'visitor', query: '?owner_solved=0' });
        const linkNotSolved = { shown: shown(), chips: checkedChips() };

        // The owner opening their own link: their own "Solved" (data-solved)
        await mount(OWNER_CARDS, { page: 'owner', query: '?owner_solved=1' });
        const ownerPage = { shown: shown(), chips: checkedChips() };

        // Somebody who may not know the owner's solves: no such group, the collection shows unfiltered
        await mount(CARDS, { page: 'stranger', query: '?owner_solved=1' });
        const stranger = { shown: shown(), chips: checkedChips() };

        await mount(OWNER_CARDS, { page: 'visitor', query: '?owner_solved=yes&x=1' });
        const junk = { shown: shown(), chips: checkedChips() };

        window.history.replaceState(null, '', '/en/collection/1');

        return { none, solvedByOwner, notSolvedByOwner, neither, afterReset, linkSolved, linkNotSolved, ownerPage, stranger, junk };
    },

    // One Escape, one thing: the open filters first, the ticked puzzles with the next
    async escape() {
        const ticked = () => document.querySelectorAll('[data-collection-selection-target="checkbox"]:checked').length;
        const press = () => {
            document.body.dispatchEvent(new window.KeyboardEvent('keydown', { key: 'Escape', bubbles: true }));

            return ticked();
        };

        await mount(CARDS, { selection: true, place: true });
        document.querySelector('[data-collection-selection-target="checkbox"]').click();
        const sheet = document.querySelector('.filter-sheet');
        const result = { ticked: ticked() };

        ['is-panel-open', 'show'].forEach((open) => {
            sheet.classList.add(open);
            result[open] = press();
            sheet.classList.remove(open);
        });
        result.closed = press();

        // A card a stream takes away: the count keeps its words
        const count = document.querySelector('[data-collection-filter-target="visibleCount"]');
        count.dataset.filterWords = JSON.stringify({ message: '1 puzzle|%count% puzzles', locale: 'en' });
        document.querySelector('[data-puzzle-id="p1"]').remove();
        await settle();
        result.count = count.textContent;

        // One that has just come back keeps its row for its Undo and is not counted
        const row = document.querySelector('[data-puzzle-id="p2"]');
        const back = row.cloneNode(true);
        back.dataset.cameBack = '';
        row.replaceWith(back);
        await settle();
        result.cameBack = [count.textContent, back.style.display];
        back.replaceWith(row);
        await settle();
        result.undone = count.textContent;

        return result;
    },

    // The pills show what the fields hold, the address keeps it, Back reads it again
    async pills() {
        window.localStorage.clear();
        const cards = CARDS.map((c) => ({ ...c, tier: c.id === 'p2' ? '1' : '0', offers: c.id === 'p1' ? '2' : '0' }));
        const row = () => [...document.querySelectorAll('.filter-bar > button, .filter-bar > span')].filter((pill) => !pill.hidden).map((pill) => (pill.getAttribute('aria-pressed') === 'true' ? '+' : '') + pill.textContent);
        const facts = () => ({
            row: row(),
            shown: shown(),
            address: window.location.search,
            button: document.getElementById('show').textContent,
            clear: !document.querySelector('.filter-clear').disabled,
        });
        const tick = (value) => document.querySelector(`[data-collection-filter-target="difficultyTier"][value="${value}"]`).click();
        const result = {};

        await mount(cards, { place: true, query: '?return=x' });
        result.start = facts();
        pick('pieces', '1000');
        tick('1');
        tick('0');
        result.chosen = facts();
        result.label = document.querySelector('#filter-pieces-on .filter-pill-remove').getAttribute('aria-label');
        // Stimulus hears a pill just drawn a moment later
        await settle();
        document.querySelector('#filter-difficulty-1 .filter-pill-remove').click();
        document.getElementById('filter-offers').focus();
        document.getElementById('filter-offers').click();
        result.pressed = { ...facts(), focus: document.activeElement.textContent, icon: document.querySelector('[data-filter-part="offers"] .own-icon').className };
        await settle();
        document.querySelector('.filter-bar [aria-pressed="true"]').click();
        const from = document.querySelector('[data-collection-filter-target="piecesMin"]');
        from.value = '400';
        document.querySelector('[data-collection-filter-target="piecesMax"]').value = '';
        from.dispatchEvent(new Event('change', { bubbles: true }));
        result.ownRange = facts();

        const field = document.getElementById('list-search');
        field.value = 'garden';
        field.dispatchEvent(new Event('input', { bubbles: true }));
        const atOnce = shown();
        await new Promise((resolve) => setTimeout(resolve, 350));
        result.typed = { atOnce, address: window.location.search };

        // Back: the page comes new from its address
        await mount(cards, { place: true, query: window.location.search });
        result.back = { ...facts(), typed: document.getElementById('list-search').value, from: document.querySelector('[data-collection-filter-target="piecesMin"]').value };
        // The copy of a page keeps the drawn pills: they are drawn anew, not twice
        const copy = document.body.innerHTML;
        document.body.innerHTML = '';
        await settle();
        document.body.innerHTML = copy;
        await settle();
        result.copy = facts().row;
        document.querySelector('.filter-clear').click();
        result.cleared = { ...facts(), typed: document.getElementById('list-search').value };

        // What this page does not know is left out
        await mount(cards, { place: true, query: '?difficulty=9&solved=maybe&offers=yes&pieces=many&lent=' });
        result.junk = facts();

        // Nothing is lent out: no such filter, until one is
        await mount(cards.map((c) => ({ ...c, lent: '0', solved: '1', offers: '0' })), { place: true });
        result.nothingLent = row();
        document.querySelector('[data-puzzle-id="p1"]').dataset.lent = '1';
        controller().filter();
        result.oneLent = row();

        window.history.replaceState(null, '', '/en/collection/1');

        return result;
    },

    // An organization's collection: a stream draws the last row of a card again after a loan or a return
    async loan() {
        await mount(CARDS.slice(0, 4), { place: true });
        const row = (id, lent, message = null) => `<div id="organization-loan-${id}" data-controller="organization-loan" data-organization-loan-lent-value="${lent}"${message === null ? '' : ` data-organization-loan-message-value="${message}"`}><button data-organization-loan-target="focus" data-of="${id}"></button></div>`;
        document.querySelectorAll('[data-puzzle-id]').forEach((item) => item.insertAdjacentHTML('beforeend', `<div class="card">${row(item.dataset.puzzleId, item.dataset.lent === '1')}</div>`));
        document.querySelectorAll('[data-puzzle-id] > span').forEach((name) => name.remove());
        document.body.insertAdjacentHTML('beforeend', '<div id="organization-collection-status" role="status"></div>');
        putBox('happy days', ['p1', 'p3']);
        await settle();
        const facts = () => ({
            shown: shown(),
            count: document.querySelector('[data-collection-filter-target="visibleCount"]').textContent,
            focus: document.activeElement.dataset?.of ?? document.activeElement.closest('.filter-pill--chosen')?.textContent ?? document.activeElement.tagName.toLowerCase(),
            said: document.getElementById('organization-collection-status').textContent,
            grey: document.querySelectorAll('.puzzle-lent').length,
            inTheBox: document.querySelector('[data-box-lent]').hidden ? null : document.querySelector('[data-box-lent-count]').textContent,
        });
        const change = async (id, lent, message) => {
            document.getElementById(`organization-loan-${id}`).outerHTML = row(id, lent, message);
            await settle();
        };

        const onLoad = facts();
        // Lent with the window still closing: focus and the words wait for it
        document.body.classList.add('modal-open');
        await change('p1', true, 'Lent.');
        const windowOpen = facts();
        document.body.classList.remove('modal-open');
        document.dispatchEvent(new Event('hidden.bs.modal'));
        const lent = facts();
        // A page from Turbo's cache connects again: the message is said once
        const saidAgain = document.getElementById('organization-loan-p1').hasAttribute('data-organization-loan-message-value');
        pick('lent', '1');
        await change('p2', false, 'Back.');
        const returnedUnderLentOut = facts();
        await change('p1', false, 'Back too.');
        await change('p4', false, 'All back.');
        const noneLeft = facts();

        return { onLoad, windowOpen, lent, saidAgain, returnedUnderLentOut, noneLeft };
    },

    // Shift-click over a closed box takes the box, never a puzzle that waits hidden behind a box somewhere else
    async boxRange() {
        window.localStorage.clear();
        await mount(CARDS, { selection: true });
        // jsdom has no layout: what is hidden has no boxes
        const rects = window.Element.prototype.getClientRects;
        window.Element.prototype.getClientRects = function () {
            const hidden = this.closest('#list > *');
            return hidden !== null && isHidden(hidden) ? [] : [{}];
        };
        putBox('happy days', ['p2', 'p4']);
        await settle();

        const click = (id, shiftKey = false) => document.querySelector(`[data-puzzle-id="${id}"] input`).dispatchEvent(new window.MouseEvent('click', { bubbles: true, cancelable: true, shiftKey }));
        const picked = () => posted().sort();
        const selection = application.getControllerForElementAndIdentifier(root(), 'collection-selection');
        click('p3');
        click('p5', true);
        const besideTheBox = picked();
        selection.clear();
        click('p1');
        click('p3', true);
        const overTheBox = picked();
        selection.clear();
        selection.selectAll();
        const all = picked();
        window.Element.prototype.getClientRects = rects;
        selection.clear();

        // Lent and borrowed: one puzzle, a row on each tab
        const other = document.querySelector('[data-puzzle-id="p5"]').cloneNode(true);
        document.getElementById('list').append(other);
        await settle();
        const twoRows = [];
        for (const row of [other, document.querySelector('[data-puzzle-id="p5"]')]) {
            row.querySelector('input').click();
            twoRows.push([posted(), document.querySelectorAll('#list input:checked').length]);
        }

        // "Select all" on one tab: the puzzle is meant once, its row on the hidden tab shows the tick as well
        other.style.display = 'none';
        window.Element.prototype.getClientRects = function () { return this.style.display === 'none' ? [] : [{}]; };
        selection.selectAll();
        const ids = posted();
        const allOnOneTab = [ids.length === new Set(ids).size, ids.includes('p5'), other.querySelector('input').checked, document.querySelector('[data-collection-selection-target="count"]')?.textContent === String(ids.length)];
        selection.clear();
        window.Element.prototype.getClientRects = rects;
        other.style.display = '';

        // One of the two rows leaves: the other is there and ticked
        other.querySelector('input').click();
        other.remove();
        await settle();
        const oneRowLeft = [posted(), document.querySelectorAll('#list input:checked').length];

        return { besideTheBox, overTheBox, all, twoRows, allOnOneTab, oneRowLeft };
    },

    // The add dialog: "The whole box" follows the picked collection until the player chooses
    async boxChoice() {
        document.body.innerHTML = '';
        await settle();
        document.body.innerHTML = `<div data-controller="puzzle-collection-form" data-puzzle-collection-form-system-id-value="main" data-puzzle-collection-form-rest-of-box-value='{"main":"box-1"}'>
            <fieldset data-action="change->puzzle-collection-form#boxPicked"><input type="radio" name="box" value=""><input type="radio" name="box" value="box-1" checked></fieldset>
            <input data-puzzle-collection-form-target="collection" value="main"></div>`;
        const change = [];
        document.querySelector('[data-puzzle-collection-form-target]').tomselect = { on: (event, callback) => change.push(callback), blur() {}, options: {} };
        await settle();
        const ticked = () => document.querySelector('input[name="box"]:checked')?.value;
        const answers = [ticked()];
        for (const value of ['favourites', 'main', 'A new one']) {
            change[0](value);
            answers.push(ticked());
        }
        document.querySelector('input[name="box"][value="box-1"]').click();
        change[0]('favourites');

        const chosen = ticked();

        // A form sent back with the whole box ticked for a collection that would not suggest it
        const form = document.body.innerHTML;
        document.body.innerHTML = '';
        await settle();
        document.body.innerHTML = form.replace('value="main"></div>', 'value="favourites"></div>');
        const again = [];
        document.querySelector('[data-puzzle-collection-form-target]').tomselect = { on: (event, callback) => again.push(callback), blur() {}, options: {} };
        await settle();
        again[0]('A new one');

        return { answers, chosen, sentBack: ticked() };
    },

    // The viewer's Solved / Not solved and the owner's At home / Lent out - a card without the attribute stays
    async chips() {
        await mount(CARDS);
        pick('solved', '1');
        const solved = shown();
        pick('solved', '0');
        const notSolved = shown();
        pick('lent', '1');
        const notSolvedLent = shown();
        const count = document.querySelector('[data-collection-filter-target="visibleCount"]').textContent;
        pick('solved', '');
        pick('lent', '0');
        const atHome = shown();
        controller().clearFilters();
        const afterReset = shown();
        const chipsAfterReset = [...document.querySelectorAll('input[type="radio"]:checked')].map((chip) => `${chip.name}=${chip.value}`);

        return { solved, notSolved, notSolvedLent, count, atHome, afterReset, chipsAfterReset };
    },

    // Every sort; missing values last; equal ones by name (pieces, brand, EAN) or page order
    async sorts() {
        window.localStorage.clear();
        await mount(CARDS);
        const result = {};

        for (const value of ['oldest', 'latest', 'name', 'pieces_asc', 'pieces_desc', 'brand', 'ean', 'easiest', 'hardest', '']) {
            sortBy(value);
            result[value === '' ? 'recent' : value] = order();
        }

        return result;
    },

    // Easiest / Hardest: equal scores and the puzzles without one (last either way) by name, not by the page's order
    async difficultyTies() {
        window.localStorage.clear();
        await mount([
            { id: 't1', name: 'zebra crossing', brand: '', pieces: 500, solved: '1', lent: '0', added: '2026-12-05T10:00:00', ean: '', score: '0.5000' },
            { id: 't2', name: 'alpine lake', brand: '', pieces: 500, solved: '1', lent: '0', added: '2026-12-04T10:00:00', ean: '', score: '0.5000' },
            { id: 't3', name: 'yellow boats', brand: '', pieces: 500, solved: '1', lent: '0', added: '2026-12-03T10:00:00', ean: '', score: '' },
            { id: 't4', name: 'kiwi orchard', brand: '', pieces: 500, solved: '1', lent: '0', added: '2026-12-02T10:00:00', ean: '', score: '' },
            { id: 't5', name: 'mango tree', brand: '', pieces: 500, solved: '1', lent: '0', added: '2026-12-01T10:00:00', ean: '', score: '0.2000' },
        ]);
        const result = {};

        for (const value of ['easiest', 'hardest']) {
            sortBy(value);
            result[value] = order();
        }

        return result;
    },

    // The chosen sort is remembered per collection, put back on the next visit, kept by "Clear all"; an option the
    // page no longer has (a lapsed member's "easiest") and a storage that throws change nothing
    async remembered() {
        window.localStorage.clear();
        await mount(CARDS);
        sortBy('name');
        const stored = window.localStorage.getItem('collection-sort:abc');

        await mount(CARDS);
        const restored = { ...sortedBy(), order: order() };

        await mount(CARDS, { sortKey: 'collection-sort:other' });
        const otherCollection = sortedBy().value;

        window.localStorage.setItem('collection-sort:abc', 'easiest');
        await mount(CARDS, { sortOptions: ['', 'name'] });
        const unknownOption = { value: sortedBy().value, order: order() };

        await mount(CARDS);
        sortBy('hardest');
        controller().clearFilters();
        const afterClear = { stored: window.localStorage.getItem('collection-sort:abc'), order: order() };

        const setItem = window.localStorage.setItem;
        const getItem = window.localStorage.getItem;
        Object.defineProperty(window.localStorage, 'setItem', { value: () => { throw new Error('QuotaExceededError'); }, configurable: true });
        Object.defineProperty(window.localStorage, 'getItem', { value: () => { throw new Error('SecurityError'); }, configurable: true });
        let failing;
        try {
            await mount(CARDS);
            sortBy('pieces_asc');
            failing = order();
        } finally {
            Object.defineProperty(window.localStorage, 'setItem', { value: setItem, configurable: true });
            Object.defineProperty(window.localStorage, 'getItem', { value: getItem, configurable: true });
        }

        return { stored, restored, otherCollection, unknownOption, afterClear, failing };
    },

    // A big collection (300 cards: 5 chunks of the DOM catching up - the behaviour, not the speed: jsdom cannot tell how
    // fast a browser is, and every card more only made the scenario slower) with the selection controller on the same
    // element: a sort paints at once by CSS order and moves no card; the cards then follow in the DOM while idle, and
    // the orders are cleared - focus order = what is seen. Moving them recounts no selection; removing one does
    async big() {
        const cards = Array.from({ length: BIG }, (_, index) => ({
            id: `p${index}`,
            name: `puzzle ${String((index * 7919) % BIG).padStart(4, '0')}`,
            brand: ['ravensburger', 'trefl', 'clementoni', ''][index % 4],
            pieces: [500, 1000, 1500][index % 3],
            solved: index % 2 ? '1' : '0',
            lent: index % 5 ? '0' : '1',
            added: `2026-01-01T00:00:00`,
            ean: index % 3 ? String(4000000000000 + ((index * 104729) % BIG)) : '',
            score: '',
        }));
        window.localStorage.clear();
        await mount(cards, { selection: true });

        const box = document.querySelector('[data-collection-selection-target="checkbox"]');
        box.click();
        await settle();

        let moves = 0;
        const observer = new MutationObserver((records) => { moves += records.length; });
        observer.observe(document.getElementById('list'), { childList: true });

        const pageOrder = domOrder();
        updates = 0;
        sortBy('name');
        const movesAtOnce = moves;
        const sortedRight = order().slice(0, 3);
        const domAtOnce = domOrder().slice(0, 3);
        const seen = order();

        await reconciled();
        const domMatches = domOrder().join() === seen.join();
        const left = ordersLeft();
        const stillSelected = document.querySelectorAll('[data-collection-selection-target="checkbox"]:checked').length;
        // Every card was moved (5 chunks): not one recount of the selection
        const recountsWhileMoving = updates;

        // The same order again touches nothing
        const before = moves;
        sortBy('name');
        await reconciled();
        const movesSameOrder = moves - before;

        // A second sort while the first is still being moved ends in the second's order
        sortBy('pieces_desc');
        await settle();
        sortBy('brand');
        const brandSeen = order();
        await reconciled();
        const secondSortWins = domOrder().join() === brandSeen.join() && ordersLeft() === 0;

        // Back to the page's order
        sortBy('');
        await reconciled();
        const backToPage = domOrder().join() === pageOrder.join();

        pick('solved', '1');
        const visibleSolved = shown().length;
        observer.disconnect();

        const cardCount = order().length;

        // A Turbo Stream removes the selected card (moved to another collection): the selection and "Total found" follow
        pick('solved', '');
        updates = 0;
        box.closest('[data-collection-filter-target="item"]').remove();
        await settle();
        const afterRemoval = {
            recounts: updates,
            selected: posted().length,
            barHidden: document.querySelector('[data-collection-selection-target="bar"]').hidden,
            visibleCount: document.querySelector('[data-collection-filter-target="visibleCount"]').textContent,
        };

        return { cards: cardCount, movesAtOnce, sortedRight, domAtOnce, domMatches, left, stillSelected, recountsWhileMoving, movesSameOrder, secondSortWins, backToPage, visibleSolved, afterRemoval };
    },

    // From 51 puzzles on: 50 rows, "Show 50 more", "Show all" (rows_in_steps.js)
    async steps() {
        window.localStorage.clear();
        const names = Array.from({ length: 120 }, (_, index) => ({
            id: `n${index + 1}`, name: `puzzle ${String(120 - index).padStart(3, '0')}`, brand: '', pieces: 500, solved: index % 2 === 0 ? '1' : '0', lent: '0',
            added: null, ean: '', score: '',
        }));
        const tap = (action) => document.querySelector(`[data-action="collection-filter#${action}"]`).click();
        const facts = () => {
            const rows = seen();
            const more = document.querySelector('[data-collection-filter-target="end"]');

            return {
                rows: rows.length,
                first: rows[0] ?? null,
                last: rows.at(-1) ?? null,
                button: more.hidden ? null : more.querySelector('[data-show-more-label]').textContent,
                count: more.hidden ? null : more.querySelector('[data-show-more-count]').textContent,
                all: !more.hidden && !more.querySelector('[data-show-more-all]').hidden,
                found: document.querySelector('[data-collection-filter-target="visibleCount"]').textContent,
            };
        };
        const focus = () => document.activeElement?.dataset?.puzzleId ?? document.activeElement?.dataset?.name ?? null;
        const picked = () => posted().length;
        const result = {};

        await mount(names, { selection: true, steps: true });
        result.page = facts();
        result.handedOver = !document.getElementById('list').classList.contains('rows-in-steps');
        tap('showMore');
        result.more = { ...facts(), focus: focus() };
        await new Promise((resolve) => setTimeout(resolve, 120));
        result.said = document.querySelector('[role="status"]').textContent;

        // The same choice again (what a loan does) keeps the rows, another one starts at 50
        controller().filter();
        result.sameAgain = facts().rows;
        pick('solved', '1');
        result.filtered = facts();
        // jsdom has no layout: what is hidden has no boxes
        const rects = window.Element.prototype.getClientRects;
        window.Element.prototype.getClientRects = function () {
            const card = this.closest('#list > *');
            return card !== null && isHidden(card) ? [] : [{}];
        };
        application.getControllerForElementAndIdentifier(root(), 'collection-selection').selectAll();
        result.pickedOfFiltered = picked();
        window.Element.prototype.getClientRects = rects;
        application.getControllerForElementAndIdentifier(root(), 'collection-selection').clear();
        pick('solved', '');
        result.unfiltered = facts();

        // The order seen counts, not the one of the DOM: the last ones by date are the first ones by name
        sortBy('name');
        result.sorted = facts();
        tap('showAll');
        result.everything = { ...facts(), focus: focus() };
        document.activeElement.blur();
        await reconciled();
        result.stillEverything = facts().rows;
        sortBy('');
        await reconciled();
        result.pageOrder = facts();

        // A row leaves: the next one comes up
        document.querySelector('[data-puzzle-id="n1"]').remove();
        document.querySelector('[data-puzzle-id="n2"]').remove();
        await settle();
        result.removed = facts();

        // A closed box is one row, the words count its puzzles
        await mount(names, { selection: true, steps: true });
        putBox('happy days', ['n1', 'n2', 'n3', 'n60']);
        await settle();
        result.box = facts();
        document.querySelector('.collection-box button').click();
        await settle();
        result.boxOpened = facts();
        pick('solved', '0');
        result.boxApart = facts();

        // 51 puzzles: one more, no "Show all" beside it; 50: nothing at all
        await mount(names.slice(0, 51), { steps: true });
        result.fiftyOne = facts();
        document.querySelector('[data-puzzle-id="n3"]').remove();
        await settle();
        result.fifty = facts();

        // Back: as many rows as were shown on that history entry
        window.sessionStorage.clear();
        await mount(names, { steps: true });
        tap('showMore');
        // Tom Select gives the brand select back with its first brand while the page leaves
        const leaving = controller();
        leaving.tomSelect = { destroy: () => { leaving.solvedChipTargets[1].checked = true; } };
        const list = document.querySelector('[data-controller~="collection-filter"]');
        list.remove();
        await settle();
        await mount(names, { steps: true });
        result.back = facts().rows;
        pick('solved', '1');
        await mount(names, { steps: true });
        result.backAfterAFilter = facts().rows;

        // The filter is in the address, and so are the rows shown under it
        await mount(names, { steps: true });
        pick('solved', '1');
        tap('showMore');
        await mount(names, { steps: true, query: window.location.search });
        result.backToTheFilteredRows = facts();

        return result;
    },

    // Rows of a very long list leave the page while they are out of sight (`data-let-go`) - they are still in the list
    async letGo() {
        window.localStorage.clear();
        const cards = Array.from({ length: 60 }, (_, index) => ({ id: `n${index + 1}`, name: `puzzle ${String(index + 1).padStart(2, '0')}`, brand: 'trefl', pieces: 500, solved: index % 2 === 0 ? '1' : '0', lent: '0' }));
        await mount(cards, { selection: true, steps: true });
        putBox('happy days', ['n1', 'n2', 'n3', 'n4']);
        await settle();
        const cardOf = (id) => document.querySelector(`[data-puzzle-id="${id}"]`);
        const letGo = (ids) => ids.forEach((id) => { cardOf(id).dataset.letGo = ''; cardOf(id).remove(); });
        const selection = () => application.getControllerForElementAndIdentifier(root(), 'collection-selection');
        const box = () => document.querySelector('.collection-box');
        const facts = () => ({
            posted: posted().sort((a, b) => Number(a.slice(1)) - Number(b.slice(1))).join(' '),
            count: document.querySelector('[data-collection-filter-target="visibleCount"]').textContent,
            box: box() === null ? 'gone' : (box().classList.contains('is-apart') ? 'apart' : (box().querySelector('input').checked ? 'ticked' : 'there')),
        });
        const result = {};
        // jsdom has no layout: what is hidden has no place, the rest has one
        const { getClientRects } = window.Element.prototype;
        window.Element.prototype.getClientRects = function () { return isHidden(this) ? [] : [{}]; };

        box().querySelector('input').click();
        ['n5', 'n10', 'n11'].forEach((id) => cardOf(id).querySelector('input').click());
        letGo(['n3', 'n5', 'n40']);
        await settle();
        result.away = facts();

        // Back in the page as the server wrote it, without a tick
        const back = cardOf('n6').cloneNode(true);
        back.dataset.puzzleId = 'n5';
        back.dataset.solved = '1';
        back.dataset.letGo = '';
        back.querySelector('input').value = 'n5';
        cardOf('n6').before(back);
        await settle();
        delete back.dataset.letGo;
        result.back = { ...facts(), ticked: back.querySelector('input').checked, look: back.classList.contains('collection-item-selected') };

        // Taken off the list for good
        cardOf('n10').remove();
        await settle();
        result.removed = facts();

        // The filters and "Select all" mean the whole list: n3 is away and solved, n40 away and not
        pick('solved', '1');
        result.solved = facts();
        selection().clear();
        result.cleared = facts();
        selection().selectAll();
        result.allSolved = facts();
        pick('solved', '');
        selection().selectAll();
        result.all = { ...facts(), posted: posted().length, away: ['n3', 'n40'].every((id) => posted().includes(id)) };
        window.Element.prototype.getClientRects = getClientRects;

        return result;
    },

    // A brand and a name typed together: only when no row holds what was typed as it is
    async brandAndName() {
        window.localStorage.clear();
        await mount([
            { id: 'lake', name: 'lake in the hills', brand: 'trefl' },
            { id: 'cats', name: 'cats', brand: 'trefl' },
            { id: 'sea', name: 'lake and sea', brand: 'castor land' },
            { id: 'land', name: 'land cats', brand: 'schmidt' },
        ].map((c, index) => ({ pieces: 500, solved: 0, lent: 0, added: index, ...c })), { place: true });
        const found = {};

        for (const words of ['trefl lake', 'Lake tref', 'hills trefl', 'land lake', 'land cats', 'refl lake', 'schmidt lake', 'lake sea']) {
            document.getElementById('list-search').value = words;
            controller().typed();
            found[words] = shown().join(' ');
        }

        return found;
    },

    // On the owner's page the search finds the comments and the people a row names; what a saved comment changes, too
    async ownWords() {
        window.localStorage.clear();
        await mount([
            { id: 'lake', name: 'lake', brand: 'trefl', comment: 'top shelf\n', people: '' },
            { id: 'cats', name: 'cats', brand: 'trefl', comment: '', people: 'eva novak\n' },
            { id: 'sea', name: 'sea', brand: 'castor' },
        ].map((c, index) => ({ pieces: 500, solved: 0, lent: 0, added: index, ...c })), { place: true });
        const found = (words) => {
            document.getElementById('list-search').value = words;
            controller().typed();

            return shown().join(' ');
        };
        const before = Object.fromEntries(['Top shelf', 'Nová', 'trefl shelf', 'cellar', 'laketop'].map((words) => [words, found(words)]));
        ['lake', 'sea'].forEach((id) => setData(document.querySelector(`[data-puzzle-id="${id}"]`), { comment: 'cellar\n' }));
        setData(null, { comment: 'nobody' });

        return { before, after: Object.fromEntries(['shelf', 'cellar'].map((words) => [words, found(words)])) };
    },

    // What is about the rows alone steps back while something is typed and nothing is found: never for the filters, never in between
    async aboveRows() {
        window.localStorage.clear();
        await mount(['lake', 'lagoon', 'cats'].map((id, index) => ({ id, name: id, brand: 'trefl', pieces: 500, solved: 0, lent: 0, added: index })), { place: true });
        const list = document.getElementById('list');
        const rows = [1, 2].map(() => {
            const row = document.createElement('div');
            row.className = 'd-flex';
            row.dataset.collectionFilterTarget = 'aboveRows';
            list.before(row);

            return row;
        });
        const field = document.getElementById('list-search');
        field.focus();
        await settle();
        const changes = [];
        new window.MutationObserver((seen) => changes.push(...seen.map(({ target }) => target.className))).observe(rows[0], { attributes: true, attributeFilter: ['class'] });
        const type = async (words) => {
            field.value = words;
            controller().typed();
            await Promise.resolve();

            return `${words}: ${shown().length} found, ${rows.every((row) => row.classList.contains('d-none')) ? 'back' : rows.some((row) => row.classList.contains('d-none')) ? 'one of two' : 'there'}`;
        };
        const typed = [];

        for (const words of ['la', 'lag', 'lagx', 'lagxy', 'lag', 'x', '']) typed.push(await type(words));

        const pieces = document.querySelector('[data-collection-filter-target="piecesMin"]');
        pieces.value = '900';
        controller().filter();
        const byFilter = await type('');
        const both = await type('la');

        return { typed, byFilter, both, changes, focus: document.activeElement === field };
    },

    // An offer of a whole box (sell-swap/_item.html.twig) is one row with the pieces of all its puzzles
    async rememberedWithABox() {
        const mine = { player: 'ada', list: 'offers:1', seen: { newest: '2026-12-05T10:00:00', rows: 7 } };
        const cards = [
            ...CARDS,
            { id: 'box', name: 'four seasons', brand: 'trefl', pieces: '500 1000', added: '2026-12-06T10:00:00' },
            { id: 'smallBox', name: 'two gardens', brand: 'trefl', pieces: '300 500', added: '2026-12-07T10:00:00' },
        ];
        const open = () => mount(cards, { place: true, remember: mine });
        window.localStorage.clear();
        await open();
        pick('pieces', '1000');
        const byHand = shown();
        window.localStorage.setItem('msp-filters:ada:offers:1', JSON.stringify({ v: 1, at: 1, seen: mine.seen, chosen: 'pieces=1000' }));
        await open();
        const facts = { byHand, remembered: shown(), note: !document.querySelector('[data-collection-filter-target="rememberedNote"]').hidden };
        window.localStorage.clear();

        return facts;
    },

    // "Remember my filters": the entry itself is remembered-filters-harness.mjs's, here is what the list does with it
    async rememberMine() {
        const key = 'msp-filters:ada:collection:1';
        const mine = { player: 'ada', list: 'collection:1', seen: { newest: '2026-12-05T10:00:00', rows: 5 } };
        const open = (given = {}) => mount(CARDS, { place: true, remember: mine, ...given });
        const facts = () => ({
            shown: shown(),
            count: document.querySelector('[data-collection-filter-target="visibleCount"]').textContent,
            pills: [...document.querySelectorAll('[data-filter-drawn]')].map((pill) => pill.id),
            note: !document.querySelector('[data-collection-filter-target="rememberedNote"]').hidden,
            nothing: document.querySelector('[data-nothing-because]:not([hidden])')?.textContent ?? null,
            isOn: document.querySelector('#remember').checked,
            address: window.location.search,
            waits: document.querySelector('.opens-later') !== null,
        });
        const kept = () => JSON.parse(window.localStorage.getItem(key))?.chosen;
        const turn = (on) => {
            const box = document.querySelector('#remember');
            box.checked = on;
            box.dispatchEvent(new Event('change', { bubbles: true }));
        };
        const type = (text) => {
            const field = document.querySelector('#list-search');
            field.value = text;
            field.dispatchEvent(new Event('input', { bubbles: true }));
        };
        window.localStorage.clear();
        await open();
        pick('solved', '1');
        const offAtFirst = { ...facts(), entries: window.localStorage.length };
        turn(true);
        pick('lent', '1');
        type('beach');
        const written = kept();

        // How high the pills are is kept with them, for the next first paint
        const room = () => JSON.parse(window.localStorage.getItem(key))?.room?.height ?? null;
        const rooms = { searched: (laidOut(120), room()) };
        type('');
        laidOut(36);
        rooms.laidOut = room();
        pick('lent', '');
        rooms.changed = room();
        laidOut(78);
        rooms.laidOutAgain = room();
        pick('lent', '1');
        laidOut(83);
        await open({ query: '?solved=0' });
        laidOut(40);
        rooms.byLink = room();

        await open({ opensLater: true });
        const next = facts();
        document.querySelector('#filter-lent-1 [data-collection-filter-filter-param="lent"]:last-child').click();
        const touched = { note: facts().note, kept: kept() };
        document.querySelector('.filter-sheet-foot .filter-clear').click();
        const cleared = { ...facts(), kept: kept() };
        await open();
        const afterClear = facts();

        // Everything is hidden by them, then by a search as well
        window.localStorage.setItem(key, JSON.stringify({ v: 1, at: 1, seen: mine.seen, chosen: 'pieces=4000&solved=1&difficulty=77' }));
        await open();
        const allHidden = facts();
        type('beach');
        const allHiddenAndTyped = facts().nothing;

        // What this list has no use for goes, alone it leaves the whole list without a word
        window.localStorage.setItem(key, JSON.stringify({ v: 1, at: 1, seen: mine.seen, chosen: 'solved=9&difficulty=77' }));
        await open();
        const gone = facts();

        window.localStorage.setItem(key, JSON.stringify({ v: 1, at: 1, seen: mine.seen, chosen: 'pieces=1000' }));
        await open({ query: '?solved=0' });
        const byLink = facts();
        // After a redirect Turbo puts the address of the page back
        await open();
        window.history.replaceState(null, '', '/en/collection/1');
        document.dispatchEvent(new Event('turbo:load'));
        const afterRedirect = window.location.search;
        turn(false);
        const off = { note: facts().note, entries: window.localStorage.length };
        await open({ remember: null });
        const somebodyElses = { shown: shown(), address: window.location.search, count: document.querySelector('[data-collection-filter-target="visibleCount"]').textContent };

        // Back: as the page was left, with the line - or without it, once something was changed there
        const { session } = await import(turboStub);
        const goes = async (visit, given) => {
            session.navigator.currentVisit = visit;
            await open(given);
            session.navigator.currentVisit = null;
            session.restorationIdentifier = visit.restorationIdentifier;

            return facts().note;
        };
        const link = (restorationIdentifier) => ({ action: 'advance', restorationIdentifier });
        const back = (restorationIdentifier) => [{ action: 'restore', restorationIdentifier }, { query: '?pieces=1000' }];
        window.localStorage.setItem(key, JSON.stringify({ v: 1, at: 1, seen: mine.seen, chosen: 'pieces=1000' }));
        const line = { opened: await goes(link('first')) };
        line.byLink = await goes(link('second'), { query: '?pieces=500' });
        line.back = await goes(...back('first'));
        line.backAgain = await goes(...back('first'));
        line.backToTheLink = await goes({ action: 'restore', restorationIdentifier: 'second' }, { query: '?pieces=500' });
        await goes(...back('first'));
        line.refreshed = await goes({ action: 'replace', restorationIdentifier: 'third', refresh: { scroll: 'preserve' } }, { query: '?pieces=1000' });
        pick('solved', '1');
        line.changed = facts().note;
        line.backToTheChanged = await goes({ action: 'restore', restorationIdentifier: 'third' }, { query: '?pieces=1000&solved=1' });

        // Pulled to refresh in the apps: loaded anew at the address without the filters
        window.sessionStorage.setItem('msp-last-page', window.location.pathname);
        session.navigator.currentVisit = null;
        await open();
        const pulled = facts();
        window.sessionStorage.clear();

        return { rooms, line, pulled, offAtFirst, written, next, touched, cleared, afterClear, allHidden, allHiddenAndTyped, gone, byLink, afterRedirect, off, somebodyElses };
    },

    // A list that is not a flex row (CSS order would do nothing): the cards move at once
    async block() {
        window.localStorage.clear();
        await mount(CARDS, { flex: false });
        sortBy('name');
        return { dom: domOrder(), ordersLeft: ordersLeft() };
    },
};

const answers = [];

for (const name of JSON.parse(readFileSync(0, 'utf8'))) {
    try {
        answers.push(await scenarios[name]());
    } catch (error) {
        answers.push({ crashed: `${error?.stack ?? error}` });
    }
}

process.stdout.write(JSON.stringify(answers));
process.exit(0);
