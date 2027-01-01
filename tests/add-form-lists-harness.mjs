// Runs the add form's brand picker (assets/controllers/time_form_autocomplete_controller.js) and its "Competition /
// event" picker (assets/controllers/competition_picker_controller.js) with the real @hotwired/stimulus and the real
// Tom Select in jsdom, for tests/AddFormListsScriptTest.php: both lists are fetched after the page has drawn
// (AddFormBrandsController, AddFormCompetitionsController) - what the pickers hold, show and send while the list is on
// its way, once it is here, and when it cannot be had.
//
// Faked: fetch (the lists, a brand's puzzles) and Symfony UX Autocomplete's controller - a stand-in that does what it
// does for an <input>: `autocomplete:pre-connect` with the Tom Select settings from the input's options attribute, Tom
// Select, `autocomplete:connect`. It is registered `autocompleteAfterMs` after the page (the real one is a lazy chunk),
// so a list can arrive before or after Tom Select. The scenarios come on stdin as a JSON list; one object of observed
// facts per scenario is printed. With `--serve` (AddFormListsScriptTest, tests/harness-serve.mjs) one scenario per line.
//
// Time is virtual (tests/harness-clock.mjs): a list that answers after 11 s, the controllers' own 10 s timeout and Tom
// Select's throttle run on the clock - in milliseconds. Each scenario gets a fresh jsdom window, a fresh Tom Select and
// a clock without the timers the previous one left behind.
//
// By hand: echo '[{"name":"brand-list-late"}]' | node tests/add-form-lists-harness.mjs

import { readFileSync } from 'node:fs';
import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';
import { createVirtualClock, installVirtualClock } from './harness-clock.mjs';
import { serve } from './harness-serve.mjs';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');

const stimulusUrl = pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href;
// Bootstrap's Modal as far as the scanner sheet needs it: one instance per element, `show` on the element while open,
// `hidden.bs.modal` when it closes; an element without the stand-in's marker (the pickers' tests) gets a no-op instance
const bootstrapStub = 'data:text/javascript,' + encodeURIComponent(`
const instances = new WeakMap();
const noop = { show() {}, hide() {} };
class Modal {
    constructor(element) { this.element = element; if (element) { instances.set(element, this); } }
    // Like Bootstrap: \`show\` at once, \`shown.bs.modal\` after the fade (300 ms), hide() ignored while it fades in
    show() {
        if (this.transitioning || this.element.classList.contains('show')) { return; }
        this.element.classList.add('show');
        this.transitioning = true;
        setTimeout(() => {
            this.transitioning = false;
            this.element.dispatchEvent(new this.element.ownerDocument.defaultView.CustomEvent('shown.bs.modal'));
        }, 300);
    }
    hide() {
        if (!this.transitioning && this.element?.classList.contains('show')) {
            this.element.classList.remove('show');
            this.element.dispatchEvent(new this.element.ownerDocument.defaultView.CustomEvent('hidden.bs.modal'));
        }
    }
    static getOrCreateInstance(element) { return element?.dataset?.stubModal !== undefined ? (instances.get(element) ?? new Modal(element)) : noop; }
    static getInstance(element) { return element?.dataset?.stubModal !== undefined ? (instances.get(element) ?? null) : noop; }
}
export { Modal };
`);

registerHooks({
    resolve(specifier, context, nextResolve) {
        if (specifier === '@hotwired/stimulus') {
            return { url: stimulusUrl, format: 'module', shortCircuit: true };
        }

        if (specifier === 'bootstrap') {
            return { url: bootstrapStub, format: 'module', shortCircuit: true };
        }

        return nextResolve(specifier, context);
    },
});

const clock = createVirtualClock();
installVirtualClock(clock);

let dom = null;
let window = null;
let TomSelect = null;

// A fresh window for each scenario, the globals pointing at it, the clock without the previous scenario's timers
function freshWindow() {
    clock.reset();
    dom?.window.close();
    dom = new JSDOM('<!doctype html><html><body></body></html>', { url: 'https://example.test/en/puzzle-add', pretendToBeVisual: true });
    window = dom.window;
    window.visualViewport = Object.assign(new window.EventTarget(), { width: 390, height: 700, scale: 1 });
    installVirtualClock(clock, [window]);

    // jsdom measures nothing. The failed list's line: its words over "Try again" are two lines, "Loading" is one
    Object.defineProperty(window.HTMLElement.prototype, 'offsetHeight', { configurable: true, get() {
        const shut = this.closest('.ts-dropdown') && !this.closest('.dropdown-active');

        return this.classList.contains('ts-list-failed') && !shut ? Math.max(this.querySelector('button') ? 84 : 44, parseFloat(this.style.minHeight) || 0) : 0;
    } });

    for (const name of ['window', 'document', 'navigator', 'MutationObserver', 'Element', 'HTMLElement', 'HTMLInputElement', 'HTMLFormElement', 'Node', 'Event', 'CustomEvent', 'KeyboardEvent', 'MouseEvent', 'FocusEvent']) {
        Object.defineProperty(globalThis, name, { value: name === 'window' ? window : window[name], configurable: true, writable: true });
    }
    globalThis.getComputedStyle = window.getComputedStyle.bind(window);

    // Tom Select afresh too: it numbers its instances (the ids of its elements) from its own counter
    delete require.cache[require.resolve('tom-select')];
    TomSelect = require('tom-select');
}

freshWindow();

const BRAND_LIST_URL = '/en/add-form-brands.json';
const COMPETITION_LIST_URL = '/en/add-form-competitions.json';

const RAVENSBURGER = '018d0001-0000-0000-0000-000000000001';
const TREFL = '018d0001-0000-0000-0000-000000000002';
const BRANDS = [
    { value: TREFL, text: '<div class="brand">Trefl (10)</div>', name: 'Trefl', eanPrefix: '' },
    { value: RAVENSBURGER, text: '<div class="brand">Ravensburger (20)</div>', name: 'Ravensburger', eanPrefix: '' },
];
const PUZZLE = '018d0003-0000-0000-0000-000000000001';

const EVENT = '018d0041-0000-0000-0000-000000000021';
const SERIES = 'series:018d0040-0000-0000-0000-000000000001';
const COMPETITIONS = {
    options: [
        { value: SERIES, text: '<div>Harbor Nights</div>', keywords: 'Harbor Nights' },
        { value: EVENT, text: '<div>Hilltop Weekend</div>', keywords: 'Hilltop Weekend' },
    ],
    optgroups: [],
};

const world = { fetched: [], answers: {}, links: [] };

// The harness lets time pass (the player waits); `delay` is a stand-in's own wait, on the same clock
const wait = (ms = 0) => clock.advance(ms);
const delay = (ms = 0) => new Promise((resolve) => setTimeout(resolve, ms));

async function settle(rounds = 8) {
    for (let i = 0; i < rounds; i++) {
        await wait(0);
    }
}

// The answer of a list: {delayMs, status, body} or 'network'; a brand's puzzles always answer at once
globalThis.fetch = async (url, init = {}) => {
    const target = String(url);
    world.fetched.push(target.replace('https://example.test', ''));

    // What the form sends beside the save (link_suggested_puzzle_ean)
    if (target.includes('scan-suggestion')) {
        world.links.push({ puzzle: target.split('/').at(-2), ...JSON.parse(init.body) });
        return { ok: true, status: 200, json: async () => ({ linked: true }) };
    }

    // A scanned code's lookup (puzzle_by_ean_search): {network}, {hang} (only the page's abort ends it), {html} (a page
    // instead of the answer), {status, body, delayMs}
    if (target.includes('puzzle-by-ean-search')) {
        const answer = world.eanAnswers.shift() ?? { status: 200, body: { puzzles: [], brands: [] } };
        if (answer.hang) {
            return new Promise((resolve, reject) => {
                init.signal?.addEventListener('abort', () => reject(new window.DOMException('Aborted', 'AbortError')));
            });
        }
        if (answer.delayMs) { await delay(answer.delayMs); }
        if (answer.network) { throw new TypeError('Failed to fetch'); }
        return {
            ok: answer.status >= 200 && answer.status < 300,
            status: answer.status,
            json: async () => {
                if (answer.html) { throw new SyntaxError('Unexpected token <'); }
                return structuredClone(answer.body);
            },
        };
    }

    // The check of the time (first_try_check): the notice, its question answered or not
    if (target.includes('/time-check')) {
        return { ok: true, status: 200, text: async () => timeNotice(new URL(target, 'https://example.test').searchParams.get('pace_confirmed') !== '') };
    }

    // The editions somebody types, where the scenario has `editionAnswers`: {status, delayMs, options, network}
    if (world.editionAnswers !== null && target.includes('competition-picker/editions')) {
        const answer = world.editionAnswers.shift() ?? {};
        if (answer.delayMs) { await delay(answer.delayMs); }
        if (answer.network) { throw new TypeError('Failed to fetch'); }
        return { ok: (answer.status ?? 200) === 200, status: answer.status ?? 200, json: async () => ({ options: structuredClone(answer.options ?? []), optgroups: [] }) };
    }

    if (target.includes('puzzle-by-brand')) {
        world.puzzleFetches = (world.puzzleFetches ?? 0) + 1;
        const own = world.puzzleAnswers.shift();
        if (own) {
            // This request's own answer: {delayMs, status, results} or {hang: true}
            await delay(own.hang ? 10 ** 9 : own.delayMs ?? 0);
            return { ok: (own.status ?? 200) === 200, status: own.status ?? 200, json: async () => ({ results: structuredClone(own.results ?? []) }) };
        }
        if (world.puzzleAnswer === 'network') { await delay(world.puzzleDelayMs ?? 0); throw new TypeError('Failed to fetch'); }
        if (world.puzzleAnswer === 500) { await delay(world.puzzleDelayMs ?? 0); return { ok: false, status: 500, json: async () => null }; }
        if (world.puzzleDelayMs) { await delay(world.puzzleDelayMs); }
        if (world.puzzleResults) { return { ok: true, status: 200, json: async () => ({ results: world.puzzleResults }) }; }
        return { ok: true, status: 200, json: async () => ({ results: [{ value: PUZZLE, text: '<div>Flower Shop</div>', name: 'Flower Shop', piecesCount: 500 }] }) };
    }

    const key = target.includes(BRAND_LIST_URL) ? 'brands' : 'competitions';
    const answers = world.answers[key];
    const answer = Array.isArray(answers) ? (answers.shift() ?? { status: 200, body: key === 'brands' ? { options: world.brandsOverride ?? BRANDS } : COMPETITIONS }) : answers;

    // A connection gone quiet: nothing ever comes, only the page's own abort ends it
    if (answer.hang) {
        return new Promise((resolve, reject) => {
            init.signal?.addEventListener('abort', () => reject(new window.DOMException('Aborted', 'AbortError')));
        });
    }

    if (answer.delayMs) {
        await delay(answer.delayMs);
    }

    if (answer === 'network' || answer.network) {
        throw new TypeError('Failed to fetch');
    }

    return {
        ok: answer.status >= 200 && answer.status < 300,
        status: answer.status,
        json: async () => {
            if (answer.html) {
                throw new SyntaxError('Unexpected token <');
            }

            // A slow body: the headers came at once, the rest takes its time (aborted like a real body)
            if (answer.bodyDelayMs) {
                await new Promise((resolve, reject) => {
                    const timer = setTimeout(resolve, answer.bodyDelayMs);
                    init.signal?.addEventListener('abort', () => {
                        clearTimeout(timer);
                        reject(new window.DOMException('Aborted', 'AbortError'));
                    });
                });
            }

            // A copy, like a real answer: Tom Select writes its order into the options it is given
            return structuredClone(answer.body);
        },
    };
};

const { Application, Controller } = await import(stimulusUrl);
const { default: TimeFormAutocompleteController } = await import('../assets/controllers/time_form_autocomplete_controller.js');
const { default: CompetitionPickerController } = await import('../assets/controllers/competition_picker_controller.js');
const { default: TypedBarcodeController } = await import('../assets/controllers/typed_barcode_controller.js');
const { checkTypedBarcode } = await import('../assets/typed_barcode.js');
const { default: FirstTryCheckController } = await import('../assets/controllers/first_try_check_controller.js');
const { default: EventWizardPuzzlesController } = await import('../assets/controllers/event_wizard_puzzles_controller.js');

// What Symfony UX Autocomplete does for an <input> with local options
class FakeAutocompleteController extends Controller {
    connect() {
        const settings = JSON.parse(this.element.getAttribute('data-symfony--ux-autocomplete--autocomplete-tom-select-options-value') || '{}');
        const options = { ...settings, render: {}, shouldLoad: () => false };

        this.element.dispatchEvent(new CustomEvent('autocomplete:pre-connect', { bubbles: true, detail: { options } }));
        const tomSelect = new TomSelect(this.element, options);
        this.element.dispatchEvent(new CustomEvent('autocomplete:connect', { bubbles: true, detail: { tomSelect, options } }));
    }

    disconnect() {
        if (world.realDisconnect) { this.element.tomselect?.destroy(); }
    }
}

function attribute(value) {
    return JSON.stringify(value).replace(/&/g, '&amp;').replace(/"/g, '&quot;');
}

// `noListUrl`: a form that embeds its whole brand list (edit time, add to round, the wizards) - no data-brand-options-url
// `chosenPuzzle`: the add form's option of a refused save's picked puzzle (PuzzleAddController, chosen_puzzle_option)
// `scanner`: the add form's barcode sheet (_solving_time_form.html.twig) - its button, the sheet, the message line and the EAN field
const SCANNER_TEXTS = { eanLookingUp: 'Looking up %ean% …', eanLookupFailed: 'Could not look up %ean%.', tryAgain: 'Try again' };
const SHARED_TEXTS = { notThis: 'Not this', several: 'Several %count%', none: 'None', showAll: 'Show all %count%', alsoOn: 'Also on', alsoOnSeveral: 'Also on these', keepMine: 'Keep mine', kept: 'Kept', searchName: 'Search name', chooseBrand: 'Choose brand', backTo: 'Back to %puzzle%', proposed: 'Proposed', whichOfBox: 'Which of the box?', solved: 'Solved', wholeAsOne: 'All as one', inBox: 'In the box %box%', withPuzzle: 'With %puzzle%', withOthers: 'With others' };
// `typed`: "Type it" beside the scan button and the texts of a code no puzzle has (docs/features/barcode-scanner/typed-barcode.md)
const TYPED_TEXTS = { start: 'Start', wrong: 'Wrong', length: 'Length %count%', complete: 'Complete' };
const MISSED_TEXTS = { proposed: 'Suggest %ean%', decline: 'Decline', changeNumber: 'Change' };
const TYPED_VALUES = ` data-time-form-autocomplete-suggestion-link-url-value="/en/scan-suggestion/__PUZZLE__/link" data-time-form-autocomplete-missed-code-texts-value="${attribute(MISSED_TEXTS)}"`;
const TYPED_ROW = `<div id="entry" tabindex="-1" data-controller="typed-barcode" data-typed-barcode-texts-value="${attribute(TYPED_TEXTS)}" data-action="typed-barcode:open@document->typed-barcode#open typed-barcode:found->time-form-autocomplete#lookUpTyped">
    <div id="entry-buttons" data-typed-barcode-target="buttons"><button type="button" id="type-it" data-action="click->typed-barcode#open"></button></div>
    <div id="entry-typing" class="d-none" data-typed-barcode-target="typing">
        <input type="text" id="number" form="" data-typed-barcode-target="input" data-action="input->typed-barcode#type change->typed-barcode#keepInside keydown->typed-barcode#key">
        <button type="button" id="find" data-action="click->typed-barcode#find"></button>
        <div id="hint" data-typed-barcode-target="hint"></div>
    </div>
</div>`;
function scannerParts(shared, typed) {
    return {
        values: ` data-time-form-autocomplete-ean-search-url-value="/en/puzzle-by-ean-search/__EAN__" data-time-form-autocomplete-not-found-message-value="Puzzle with EAN %ean% not found." data-time-form-autocomplete-suggestion-texts-value="${attribute(SCANNER_TEXTS)}"${shared ? ` data-time-form-autocomplete-shared-code-texts-value="${attribute(SHARED_TEXTS)}"` : ''}${typed ? TYPED_VALUES : ''}`,
        markup: `${typed ? TYPED_ROW : ''}<div id="notice" class="notice-by-script"><div class="notice"><div id="message" class="d-none" data-time-form-autocomplete-target="scannerMessage"></div></div></div>
            <button type="button" id="scan" data-action="click->time-form-autocomplete#openScanner"></button>
            <div id="sheet" class="modal" data-stub-modal data-time-form-autocomplete-target="scannerModal"><button type="button" data-barcode-scanner-target="toggleButton"></button><button type="button" id="type-instead" data-action="click->time-form-autocomplete#typeInstead"></button></div>`,
        ean: '<input type="text" id="ean" name="puzzle_add_form[puzzleEan]" data-time-form-autocomplete-target="eanInput" data-action="input->time-form-autocomplete#offerSameBox input->time-form-autocomplete#codeTyped change->time-form-autocomplete#codeLeft"><div id="same" class="d-none" data-time-form-autocomplete-target="sameBox"><input type="checkbox" name="same_box" value="1" disabled><label data-time-form-autocomplete-target="sameBoxLabel"></label></div>',
    };
}

// `ownPuzzle`: the edit form's puzzle of the result (EditTimeController, own_puzzle)
// `timeCheck`: a refused save's question about the time (first_try/_notice.html.twig), `confirmed` = "Yes, it's right" given,
// `move` = the first try is ticked and "Make this result my first try" was the answer
const TIME_KEY = 'key-of-this-time';
const timeNotice = (confirmed) => `<div data-pace-checked>${confirmed ? 'Said right' : `<button type="button" id="yes" data-action="first-try-check#confirmPace" data-first-try-check-key-param="${TIME_KEY}">Yes</button>`}</div>`;
const timeCheckParts = ({ confirmed, move = false }) => `<input type="checkbox" name="first_try" value="1"${move ? ' checked' : ''} data-first-try-check-target="checkbox">
        <input type="hidden" name="first_try_resolution" value="${move ? 'move' : ''}" data-first-try-check-target="resolution">
        <input type="hidden" name="pace_confirmed" value="${confirmed ? TIME_KEY : ''}" data-first-try-check-target="paceConfirmed">
        <input type="hidden" value="0" data-first-try-check-target="hours"><input type="hidden" value="9" data-first-try-check-target="minutes"><input type="hidden" value="30" data-first-try-check-target="seconds">
        <div data-first-try-check-target="notice">${timeNotice(confirmed)}</div>`;

function page({ timeCheck = null, brand = '', embeddedBrands = [], puzzle = '', competition = '', embeddedCompetitions = [], noListUrl = false, chosenPuzzle = null, ownPuzzle = null, card = false, scanner = false, sharedCode = false, typed = false, brandSearch = ['name', 'eanPrefix'], takesSameBrand = false, noFailedWords = false, noNewNames = false }) {
    // `noNewNames`: the edit form - its brands are in the page, nothing is added, a search without a hit says so
    const nothing = 'data-list-nothing-found="Nothing for “%query%”"';
    const scan = scanner ? scannerParts(sharedCode, typed) : { values: '', markup: '', ean: '' };
    return `<form data-ppm-validator-active-puzzle-pieces-value="500"${timeCheck ? ' data-controller="first-try-check" data-first-try-check-url-value="/en/time-check" data-first-try-check-pace-value="true"' : ''}>
        ${timeCheck ? timeCheckParts(timeCheck) : ''}
        <div data-controller="time-form-autocomplete"${noNewNames ? ' data-time-form-autocomplete-allow-new-value="false"' : ''}${chosenPuzzle ? ` data-time-form-autocomplete-chosen-puzzle-value="${attribute(chosenPuzzle)}"` : ''}${ownPuzzle ? ` data-time-form-autocomplete-own-puzzle-value="${attribute(ownPuzzle)}"` : ''}${card ? ' data-time-form-autocomplete-options-on-demand-value="true"' : ''}${scan.values}>
            ${scan.markup}
            ${card ? '<div id="card" data-time-form-autocomplete-target="chosenCard"><button type="button" id="cross" data-action="click->time-form-autocomplete#replacePuzzle"></button></div><div id="pickers" class="hidden" data-time-form-autocomplete-target="pickerCard"></div>' : ''}
            <input type="text" name="puzzle_add_form[brand]" value="${brand}" required
                data-controller="symfony--ux-autocomplete--autocomplete"
                data-symfony--ux-autocomplete--autocomplete-tom-select-options-value="${attribute({ create: !noNewNames, persist: false, maxItems: 1, closeAfterSelect: true, createOnBlur: !noNewNames, options: embeddedBrands, searchField: brandSearch })}" ${noNewNames ? nothing : ''}
                data-fetch-url="/en/puzzle-by-brand-autocomplete/"${takesSameBrand ? ' data-takes-same-brand="true"' : ''}
                ${noListUrl ? '' : `data-brand-options-url="${BRAND_LIST_URL}" data-chosen-brand-label="Chosen brand" data-brand-suggestion-text="Did you mean %brand%?" data-brand-keep-text="Keep “%typed%”" data-brand-use-text="Use brand %brand%"`}
                data-time-form-autocomplete-target="brand">
            <input type="text" name="puzzle_add_form[puzzle]" value="${puzzle}" required
                data-controller="symfony--ux-autocomplete--autocomplete"
                data-symfony--ux-autocomplete--autocomplete-tom-select-options-value="${attribute({ create: !noNewNames, persist: false, maxItems: 1, closeAfterSelect: true, createOnBlur: !noNewNames, searchField: ['name'] })}" ${noNewNames ? nothing : ''}
                ${noFailedWords ? '' : 'data-list-failed="Not loaded." data-list-again="Again" data-list-loading="Loading"'}
                data-time-form-autocomplete-target="puzzle" data-first-try-check-target="puzzle">
            <div class="d-none" data-time-form-autocomplete-target="newPuzzle">
                <input type="text" id="pieces" name="puzzle_add_form[puzzlePiecesCount]">
                <input type="text" name="puzzle_add_form[puzzleEans][0]">
                <input type="text" name="puzzle_add_form[puzzleBrandCodes][0]">
                ${scan.ean}
                <select name="puzzle_add_form[alternativeNames][0][language]"><option value="en" selected>en</option></select>
            </div>
        </div>
        <input type="text" id="time" name="puzzle_add_form[time]">
        <div data-controller="competition-picker" data-competition-picker-editions-url-value="/en/competition-picker/editions">
            <input type="text" name="puzzle_add_form[competition]" value="${competition}"
                data-controller="symfony--ux-autocomplete--autocomplete"
                data-symfony--ux-autocomplete--autocomplete-tom-select-options-value="${attribute({ create: false, persist: false, maxItems: 1, closeAfterSelect: true, createOnBlur: false, options: embeddedCompetitions.options ?? [], optgroups: embeddedCompetitions.optgroups ?? [], searchField: ['text', 'keywords'] })}"
                ${nothing}${noNewNames ? '' : ` data-competition-options-url="${COMPETITION_LIST_URL}"`}>
        </div>
    </form>`;
}

function type(tom, text) {
    tom.control_input.value = text;
    tom.control_input.dispatchEvent(new window.Event('input', { bubbles: true }));
}

const rows = (tom) => Array.from(tom.dropdown_content.querySelectorAll('[data-selectable]'))
    .map((row) => (row.classList.contains('create') ? '+' + (row.querySelector('.create__name')?.textContent ?? '') : row.textContent.trim()));

function formValues(form) {
    const data = new window.FormData(form);

    return {
        brand: data.has('puzzle_add_form[brand]') ? data.get('puzzle_add_form[brand]') : null,
        puzzle: data.has('puzzle_add_form[puzzle]') ? data.get('puzzle_add_form[puzzle]') : null,
        competition: data.has('puzzle_add_form[competition]') ? data.get('puzzle_add_form[competition]') : null,
    };
}

async function cardScenario(item, form, application) {
    const brandInput = form.querySelector('[name="puzzle_add_form[brand]"]');
    const puzzleInput = form.querySelector('[name="puzzle_add_form[puzzle]"]');
    const snapshot = () => ({
        cardShown: !form.querySelector('#card').classList.contains('hidden'),
        pickersShown: !form.querySelector('#pickers').classList.contains('hidden'),
        puzzleDisabled: puzzleInput.disabled,
        brandOptions: Object.keys(brandInput.tomselect.options).length,
        activePieces: form.dataset.ppmValidatorActivePuzzlePiecesValue,
        fetched: [...world.fetched].filter((url) => !url.includes('competitions')),
        time: form.querySelector('#time').value,
        sent: formValues(form),
    });
    const facts = { name: item.name };

    await wait(200);
    form.querySelector('#time').value = '1:23';
    facts.before = snapshot();

    if (item.cross) {
        let changes = 0;
        form.addEventListener('change', (event) => { changes += event.target === puzzleInput ? 1 : 0; });
        form.querySelector('#cross').click();
        await wait(200);
        await settle();
        facts.after = snapshot();
        facts.puzzleChangeEvents = changes;
        facts.brandFocused = window.document.activeElement === brandInput.tomselect.control_input;
    }

    if (item.pickBrand) {
        brandInput.tomselect.setValue(item.pickBrand);
        await wait(200);
        await settle();
        puzzleInput.tomselect.setValue(item.pickPuzzle);
        await settle();
        facts.picked = snapshot();
    }

    application.stop();

    if (clock.errors.length > 0) {
        throw clock.errors[0];
    }

    return facts;
}

// The add form's scanner sheet: opened, a code read (the barcode-scanner controller's `barcode-scanner:scanned`), the
// lookup answering as the scenario says; what the sheet, the message line and the form show at each step
async function scanScenario(item, form, application) {
    const sheet = form.querySelector('#sheet');
    const message = form.querySelector('#message');
    const snapshot = () => ({
        sheetOpen: sheet.classList.contains('show'),
        message: message.classList.contains('d-none') ? null : message.textContent.trim(),
        spinner: message.querySelector('[data-testid="scan-lookup-looking-up"]') !== null,
        tryAgain: message.querySelector('[data-testid="scan-lookup-try-again"]') !== null,
        ean: form.querySelector('#ean').value,
        newPuzzleShown: !form.querySelector('[data-time-form-autocomplete-target="newPuzzle"]').classList.contains('d-none'),
        lookups: world.fetched.filter((url) => url.includes('puzzle-by-ean-search')).length,
    });
    const read = (code) => window.document.dispatchEvent(new CustomEvent('barcode-scanner:scanned', { detail: { code } }));
    const facts = { name: item.name, closedTimes: 0 };
    sheet.addEventListener('hidden.bs.modal', () => { facts.closedTimes++; });
    const errors = []; const realError = console.error; console.error = (...args) => errors.push(String(args[0]));

    form.querySelector('#scan').click();
    await settle();
    facts.opened = snapshot();

    // A read while the sheet still fades in (Bootstrap ignores hide() then); else after the fade
    if (item.readDuringFade) {
        read('4005556149988');
        await settle();
        facts.readDuringFade = snapshot();
        await wait(400);
        await settle();
        facts.afterFade = snapshot();
        await wait(item.waitAfterReadMs ?? 16000);
        await settle();
        facts.settled = snapshot();
        console.error = realError;
        facts.consoleErrors = errors.length;
        application.stop();
        if (clock.errors.length > 0) { throw clock.errors[0]; }
        return facts;
    }
    await wait(400);
    await settle();

    read('4005556149988');
    await settle();
    facts.rightAfterRead = snapshot();
    await wait(300);
    await settle();
    facts.whileLookingUp = snapshot();
    await wait(item.waitAfterReadMs ?? 16000);
    await settle();
    facts.settled = snapshot();

    if (item.tapTryAgain) {
        message.querySelector('[data-testid="scan-lookup-try-again"]')?.click();
        await wait(1000);
        await settle();
        facts.afterTryAgain = snapshot();
    }

    // The scanner opened again while a slow lookup of the last code is still on its way: its answer is not shown
    if (item.reopenWhileLooking) {
        form.querySelector('#scan').click();
        await wait(400);
        await settle();
        facts.reopened = snapshot();
        await wait(item.reopenWhileLooking);
        await settle();
        facts.afterOldAnswer = snapshot();
    }

    console.error = realError;
    facts.consoleErrors = errors.length;
    application.stop();

    if (clock.errors.length > 0) {
        throw clock.errors[0];
    }

    return facts;
}

// A scanned code the catalogue has on other puzzles: `steps` = {scan} | {tap: testid} | {row: puzzleId} | {brand} | {puzzle}
async function sharedCodeScenario(item, form, application) {
    const tom = (name) => form.querySelector(`[name="puzzle_add_form[${name}]"]`).tomselect;
    const facts = { name: item.name, steps: [] };
    const errors = []; const realError = console.error; console.error = (...args) => errors.push(args.map(String).join(' '));
    // Saves that got through, and what the form's own listeners heard from the number field
    let saves = 0; let formEvents = 0;
    form.addEventListener('submit', (event) => { saves += event.defaultPrevented ? 0 : 1; event.preventDefault(); });
    for (const name of ['input', 'change', 'keydown']) { form.addEventListener(name, (event) => { formEvents += event.target.id === 'number' ? 1 : 0; }); }
    await wait(400);

    for (const step of item.steps) {
        if (step.scan) {
            form.querySelector('#scan').click();
            await wait(400);
            window.document.dispatchEvent(new CustomEvent('barcode-scanner:scanned', { detail: { code: step.scan } }));
        }
        if (step.type !== undefined) {
            const number = form.querySelector('#number');
            if (form.querySelector('#entry-typing').classList.contains('d-none')) { form.querySelector('#type-it').click(); }
            number.value = step.type;
            number.dispatchEvent(new window.Event('input', { bubbles: true }));
        }
        if (step.click) { form.querySelector(step.click).click(); }
        if (step.enter) { form.querySelector('#number').dispatchEvent(new window.KeyboardEvent('keydown', { key: 'Enter', bubbles: true, cancelable: true })); }
        if (step.ean !== undefined) { form.querySelector('#ean').value = step.ean; form.querySelector('#ean').dispatchEvent(new window.Event('input', { bubbles: true })); }
        if (step.leaveEan) { form.querySelector('#ean').dispatchEvent(new window.Event('change', { bubbles: true })); }
        if (step.suggested) { form.querySelector(`[data-scan-suggestions] [data-puzzle-id="${step.suggested}"]`).click(); }
        if (step.save) { form.requestSubmit(); }
        if (step.tap) { form.querySelector(`[data-testid="shared-code-${step.tap}"]`).click(); }
        if (step.row) { form.querySelector(`[data-shared-code] [data-puzzle-id="${step.row}"]`).click(); }
        if (step.wait) { await wait(1500); }
        if (step.clear) { tom(step.clear).clear(); }
        if (step.brand) { tom('brand').setValue(step.brand); }
        if (step.puzzle) { tom('puzzle').addOption({ value: step.puzzle, text: step.puzzle }); tom('puzzle').setValue(step.puzzle); }
        const focused = window.document.activeElement === tom('puzzle').control_input;
        await wait(600);
        await settle();
        const panel = form.querySelector('[data-shared-code]');
        facts.steps.push({
            ...formValues(form),
            ean: form.querySelector('#ean').value,
            panel: panel?.dataset.testid ?? null,
            panelInMessage: panel !== null && form.querySelector('#notice')?.contains(panel) === true,
            panels: form.querySelectorAll('[data-shared-code]').length,
            panelText: panel?.textContent ?? null,
            rows: panel?.querySelectorAll('[data-puzzle-id]').length ?? 0,
            box: panel?.querySelector('.shared-box') ? {
                head: panel.querySelector('.shared-box__head').textContent,
                tiles: [...panel.querySelectorAll('.shared-box [data-puzzle-id]')].map((tile) => ({ id: tile.dataset.puzzleId, text: tile.textContent, says: tile.getAttribute('aria-label'), next: tile.classList.contains('is-next') })),
                injected: panel.querySelectorAll('script, img').length,
            } : null,
            sameBox: form.querySelector('#same')?.classList.contains('d-none') ? null : (form.querySelector('#same label')?.textContent ?? null),
            sameBoxSent: form.querySelector('#same input')?.disabled === false,
            newPuzzleShown: !form.querySelector('[data-time-form-autocomplete-target="newPuzzle"]').classList.contains('d-none'),
            options: Object.keys(tom('puzzle').options),
            puzzleFocused: focused,
            message: form.querySelector('#message').classList.contains('d-none') ? null : form.querySelector('#message').textContent.trim(),
            ...(item.page.typed ? {
                typing: !form.querySelector('#entry-typing').classList.contains('d-none'),
                number: form.querySelector('#number').value,
                hint: form.querySelector('#hint').textContent,
                invalid: form.querySelector('#number').classList.contains('is-invalid'),
                active: window.document.activeElement?.id ?? null,
            } : {}),
            sheetOpen: form.querySelector('#sheet').classList.contains('show'),
            links: [...world.links],
            lookups: world.fetched.filter((url) => url.includes('puzzle-by-ean-search')),
            saves, formEvents,
        });
    }

    console.error = realError;
    facts.consoleErrors = errors;
    application.stop();
    if (clock.errors.length > 0) { throw clock.errors[0]; }
    return facts;
}

// A brand chosen like a person does it and then keys, wherever the cursor is, while the brand's puzzles are on their way
// (`puzzleDelayMs`): `steps` = {choose: name, by: 'tap'|'enter'} | {into: 'brand'|'puzzle'} | {keys: text} | {pieces} | {brandCode} | {typedEan} | {press: key} | {wait: ms} | {tap: 'time'} | {leave: true} (to no field) |
// {scanBrands: [{id, name}]} | {tapRow: true} (the first brand in the open list) | {tapOffer: true} ("Add as a new brand") | {viewport: height} | {again: 'list'|'field'} | {toAgain: true} (Tab to it)
async function keysScenario(item, form, application) {
    const tom = (name) => form.querySelector(`[name="puzzle_add_form[${name}]"]`).tomselect;
    const CODES = { Enter: 13, Backspace: 8, ArrowDown: 40, Escape: 27, Tab: 9 };
    const key = (target, name, kind) => {
        const event = new window.KeyboardEvent(kind, { key: name, bubbles: true, cancelable: true });
        for (const code of ['keyCode', 'which']) { Object.defineProperty(event, code, { value: CODES[name] ?? name.charCodeAt(0) }); }
        return target.dispatchEvent(event);
    };
    // An Enter nobody took would send the form
    let enterLeftToTheForm = 0;
    const press = (name) => { if (key(window.document.activeElement, name, 'keydown') && name === 'Enter') { enterLeftToTheForm++; } };
    const keys = (text) => {
        for (const letter of text) {
            const field = window.document.activeElement;
            if (key(field, letter, 'keydown') && key(field, letter, 'keypress') && 'value' in field) {
                field.value += letter;
                field.dispatchEvent(new window.Event('input', { bubbles: true }));
            }
        }
    };
    const rowsOf = (name) => [...tom(name).dropdown_content.querySelectorAll('[data-selectable]:not(.create)')];
    const cursor = () => {
        const active = window.document.activeElement;
        return ['brand', 'puzzle', 'competition'].find((name) => active === tom(name).control_input || active === tom(name).control) ?? (active.id || active.tagName);
    };
    // jsdom calls the page unfocused while the cursor goes from one field to the next, and Tom Select then skips its blur
    window.document.hasFocus = () => true;
    const facts = { name: item.name, steps: [] };
    await wait(400);

    for (const step of item.steps) {
        if (step.choose) {
            tom('brand').focus();
            keys(step.choose);
            await wait(350);
            if (step.by === 'enter') { press('Enter'); } else {
                rowsOf('brand')[0].dispatchEvent(new window.MouseEvent('click', { bubbles: true, cancelable: true }));
            }
        }
        if (step.scanBrands) {
            // A scan that found several brands (`touch`: on a phone)
            globalThis.matchMedia = () => ({ matches: item.touch === true, addEventListener() {}, removeEventListener() {} });
            application.getControllerForElementAndIdentifier(form.querySelector('[data-controller="time-form-autocomplete"]'), 'time-form-autocomplete')
                ._handleMultipleBrandsFound(step.scanBrands, '4005556000000');
        }
        if (step.viewport) {
            // What is seen of the page: lower while a phone's keyboard is up
            globalThis.matchMedia = () => ({ matches: item.touch === true, addEventListener() {}, removeEventListener() {} });
            window.visualViewport.height = step.viewport;
            window.visualViewport.dispatchEvent(new window.Event('resize'));
        }
        if (step.tapRow) { rowsOf('brand')[0].dispatchEvent(new window.MouseEvent('click', { bubbles: true, cancelable: true })); }
        if (step.tapOffer) { tom('brand').dropdown_content.querySelector('.create').dispatchEvent(new window.MouseEvent('click', { bubbles: true, cancelable: true })); }
        if (step.into) { tom(step.into).focus(); await wait(20); }
        if (step.keys) { keys(step.keys); }
        // At once, not key by key: signs the harness's keys stand for something else in
        if (step.paste) { type(tom(step.in), step.paste); }
        if (step.pieces) { form.querySelector('input[name$="[puzzlePiecesCount]"]').value = step.pieces; }
        if (step.brandCode) { form.querySelector('input[name*="[puzzleBrandCodes]"]').value = step.brandCode; }
        if (step.typedEan) { form.querySelector('input[name*="[puzzleEans]"]').value = step.typedEan; }
        if (step.press) { press(step.press); }
        if (step.again) {
            const button = form.querySelector(step.again === 'list' ? '.ts-dropdown > .ts-list-failed button' : '[data-testid="list-failed"] button');
            // As on an iPhone: a press nobody stopped takes the cursor out of its field, and the keyboard closes
            if (button.dispatchEvent(new window.MouseEvent('mousedown', { bubbles: true, cancelable: true }))) { window.document.activeElement.blur(); }
            button.click();
        }
        if (step.toAgain) { form.querySelector('[data-testid="list-failed"] button').focus(); }
        if (step.leave) { window.document.activeElement.blur(); }
        if (step.tap) { form.querySelector(`#${step.tap}`).focus(); }
        await wait(step.wait ?? 20);
        await settle();
        const sent = formValues(form);
        facts.steps.push({
            did: Object.entries(step).map(([what, value]) => `${what} ${value}`).join(', '),
            cursor: cursor(),
            brand: (tom('brand').options[sent.brand]?.name ?? sent.brand) || null,
            brandText: tom('brand').control_input.value,
            puzzleValue: sent.puzzle ?? '',
            puzzle: (tom('puzzle').options[sent.puzzle]?.name ?? sent.puzzle) || null,
            puzzleText: tom('puzzle').control_input.value,
            brandOpen: tom('brand').isOpen,
            puzzleOpen: tom('puzzle').isOpen,
            rows: tom('puzzle').isOpen ? rows(tom('puzzle')) : [],
            loading: tom('puzzle').wrapper.classList.contains('loading'),
            newPuzzleShown: !form.querySelector('[data-time-form-autocomplete-target="newPuzzle"]').classList.contains('d-none'),
            puzzleFetches: world.puzzleFetches,
            enterLeftToTheForm,
            enterWaits: tom('puzzle').wrapper.classList.contains('ts-enter-waits'),
            time: form.querySelector('#time').value,
            suggestion: form.querySelector('.js-brand-suggestion-accept')?.textContent ?? null,
            failed: form.querySelector('[data-testid="list-failed"]')?.textContent ?? null,
            failedInList: tom('puzzle').isOpen ? (tom('puzzle').dropdown.querySelector('.ts-list-failed')?.textContent ?? null) : null,
            failedHeights: [form.querySelector('[data-testid="list-failed"]'), tom('puzzle').dropdown.querySelector('.ts-list-failed')].map((box) => box?.offsetHeight ?? 0),
            nothingFound: ['brand', 'puzzle', 'competition'].flatMap((name) => (tom(name).isOpen ? [...tom(name).dropdown_content.querySelectorAll('.no-results')].map((row) => `${name}: ${row.innerHTML}`) : [])),
            competitionOpen: tom('competition').isOpen,
            competitionFailed: tom('competition').isOpen ? (tom('competition').dropdown.querySelector('.ts-list-failed')?.textContent ?? null) : null,
            competitionLoading: tom('competition').isOpen && tom('competition').dropdown_content.querySelector('.spinner') !== null,
            failedLines: form.querySelectorAll('.ts-list-failed').length,
        });
    }

    delete globalThis.matchMedia;
    application.stop();
    if (clock.errors.length > 0) { throw clock.errors[0]; }
    return facts;
}

// The puzzle picker watched while its brand's list comes: whether the shown puzzle stays the very same element, and what
// the form hears meanwhile. `open`: the player opened the list before it was here
function watchPicker(form, open) {
    const input = form.querySelector('[name="puzzle_add_form[puzzle]"]');
    const tom = input.tomselect;
    const shown = tom.control.querySelector('.item');
    const seen = { heard: [], pieces: [], emptied: 0, swaps: 0, list: [] };
    new window.MutationObserver((changes) => { seen.swaps += changes.length; }).observe(tom.control, { childList: true });
    for (const name of ['input', 'change']) { form.addEventListener(name, (event) => { if (event.target === input) { seen.heard.push(`${name} ${input.value}`); } }); }
    form.addEventListener('ppm:piecesCountUpdated', (event) => { seen.pieces.push(event.detail.piecesCount); });
    for (const name of ['clear', 'item_remove']) { tom.on(name, () => { seen.emptied++; }); }
    for (const name of ['dropdown_open', 'dropdown_close']) { tom.on(name, () => { seen.list.push(name); }); }
    if (open) { tom.focus(); }

    return () => ({
        ...structuredClone(seen),
        sameElement: shown !== null && shown === tom.control.querySelector('.item'),
        order: Object.values(tom.options).sort((a, b) => a.$order - b.$order).map((option) => option.value),
        rows: tom.isOpen ? Array.from(tom.dropdown_content.querySelectorAll('.option')).map((row) => row.dataset.value) : [],
        marked: tom.isOpen ? (tom.activeOption?.dataset.value ?? null) : null,
        cursorInPuzzle: window.document.activeElement === tom.control_input,
    });
}

async function scenario(item) {
    if (item.check) { return item.check.map((text) => checkTypedBarcode(text)); }
    freshWindow();
    world.links = [];
    world.realDisconnect = !!item.reconnectAtMs;
    world.fetched = []; world.puzzleResults = item.puzzleResults ?? null; world.brandsOverride = item.brands ?? null; world.puzzleAnswer = item.puzzleAnswer ?? null; world.puzzleDelayMs = item.puzzleDelayMs ?? 0; world.puzzleFetches = 0; world.puzzleAnswers = [...(item.puzzleAnswers ?? [])]; world.eanAnswers = [...(item.eanAnswers ?? [])]; world.editionAnswers = item.editionAnswers ? [...item.editionAnswers] : null;
    world.answers = {
        brands: item.brandAnswers ?? [{ status: 200, body: { options: item.brands ?? BRANDS }, delayMs: item.brandDelayMs ?? 0 }],
        competitions: item.competitionAnswers ?? [{ status: 200, body: COMPETITIONS, delayMs: item.competitionDelayMs ?? 0 }],
    };

    window.document.body.innerHTML = page(item.page ?? {})
        + '<div id="toast-container" data-lost-view="Not loaded" data-again-text="Again" data-working-text="Loading" data-slow-text="Slow"></div>';
    const form = window.document.querySelector('form');
    const brandInput = form.querySelector('[name="puzzle_add_form[brand]"]');
    const competitionInput = form.querySelector('[name="puzzle_add_form[competition]"]');

    // Browser form restore: the input gets its value after the page's controllers connected, before Tom Select
    if (item.restoredBrand) {
        brandInput.value = item.restoredBrand;
    }

    // The event wizard's Puzzles grid (event_wizard_puzzles_controller.js): an ancestor hands every brand picker the
    // brands in its own `autocomplete:pre-connect` listener, after the picker's own
    if (item.wizard) {
        const wizard = window.document.createElement('div');
        wizard.setAttribute('data-controller', 'event-wizard-puzzles');
        wizard.setAttribute('data-event-wizard-puzzles-brands-value', JSON.stringify(BRANDS));
        form.parentNode.insertBefore(wizard, form);
        wizard.append(form);
    }

    const application = Application.start(window.document.documentElement);
    application.register('time-form-autocomplete', TimeFormAutocompleteController);
    application.register('typed-barcode', TypedBarcodeController);
    application.register('first-try-check', FirstTryCheckController);
    application.register('competition-picker', CompetitionPickerController);
    application.register('event-wizard-puzzles', EventWizardPuzzlesController);
    await settle();

    if (item.restoredBrandLate) {
        brandInput.value = item.restoredBrandLate;
    }

    // The browser put another puzzle back into the hidden field (tab discarded, back)
    if (item.restoredPuzzle) {
        form.querySelector('[name="puzzle_add_form[puzzle]"]').value = item.restoredPuzzle;
    }

    if (item.crossBeforeTomSelect) {
        form.querySelector('#cross').click();
    }

    await wait(item.autocompleteAfterMs ?? 0);
    // The pickers stand above the screen: how often the page was held still while they were built (keep_place.js)
    let held = 0;
    const { getBoundingClientRect } = window.Element.prototype;
    const { elementFromPoint } = window.document;

    if (item.pickersAbove) {
        window.Element.prototype.getBoundingClientRect = function () { return this.matches('.ts-wrapper') ? { top: -60, bottom: -10 } : getBoundingClientRect.call(this); };
        window.document.elementFromPoint = () => { held++; return null; };
    }

    application.register('symfony--ux-autocomplete--autocomplete', FakeAutocompleteController);
    await settle();

    if (item.reconnectAtMs) {
        await wait(item.reconnectAtMs);
        const parent = form.parentNode; form.remove(); await settle(); parent.append(form); await settle();
    }

    let brandTom = brandInput.tomselect;

    if (item.keysAfterBrand) {
        return keysScenario(item, form, application);
    }

    if (item.page?.scanner && item.steps) {
        return sharedCodeScenario(item, form, application);
    }

    if (item.page?.scanner) {
        return scanScenario(item, form, application);
    }

    // A form opened for one puzzle: its card, and the cross that swaps it for the pickers
    if (item.page?.card) {
        return cardScenario(item, form, application);
    }

    const competitionTom = competitionInput.tomselect;
    const facts = { name: item.name, held };

    facts.brandOptionsAtStart = Object.keys(brandTom.options).length;
    // The polite live region the suggestion appears in: in the page and empty before anything is suggested
    const region = form.querySelector('.js-brand-suggestion-region');
    facts.regionAtStart = region ? { role: region.getAttribute('role'), live: region.getAttribute('aria-live'), empty: region.childElementCount === 0 } : null;
    facts.newPuzzleShownAtStart = !form.querySelector('[data-time-form-autocomplete-target="newPuzzle"]').classList.contains('d-none');
    facts.brandShownAtStart = brandTom.control.querySelector('.item')?.textContent.trim() ?? null;
    facts.brandValueAtStart = brandTom.getValue();
    facts.spinnerWhileLoading = brandTom.wrapper.classList.contains('loading');
    // The puzzle picker before its brand's list has come
    const puzzleTomAtStart = form.querySelector('[name="puzzle_add_form[puzzle]"]').tomselect;
    facts.puzzleShownAtStart = puzzleTomAtStart?.control.querySelector('.item')?.textContent.trim() ?? null;
    facts.puzzleValueAtStart = puzzleTomAtStart?.getValue() ?? null;
    facts.sentAtStart = formValues(form);
    const picker = item.watchPicker ? watchPicker(form, item.watchPicker === 'open') : null;
    // The list that comes empties the picker and fills it again: how high it is meanwhile (a chosen puzzle's picture makes it higher)
    if (item.pickersAbove) {
        const { wrapper } = puzzleTomAtStart;
        const height = () => Math.max(Number.parseInt(wrapper.style.minHeight, 10) || 0, wrapper.querySelector('.item') ? 96 : 50);
        Object.defineProperty(wrapper, 'offsetHeight', { get: height });
        facts.pickerHeights = [];
        puzzleTomAtStart.on('clear', () => facts.pickerHeights.push(height()));
        puzzleTomAtStart.on('item_add', () => facts.pickerHeights.push(height()));
        facts.pickerFreed = () => wrapper.style.minHeight === '';
    }

    if (item.typeBrand) {
        brandTom.focus();
        type(brandTom, item.typeBrand);
        await wait(320);
        facts.rowsWhileLoading = rows(brandTom);
        facts.sentBeforeList = formValues(form);

        if (item.enter) {
            const enter = new window.KeyboardEvent('keydown', { key: 'Enter', bubbles: true, cancelable: true });
            Object.defineProperty(enter, 'keyCode', { value: 13 });
            Object.defineProperty(enter, 'which', { value: 13 });
            brandTom.control_input.dispatchEvent(enter);
            await settle();
            facts.brandValueRightAfterEnter = brandTom.getValue();
            facts.typedTextAfterEnter = brandTom.control_input.value;
            facts.openAfterEnter = brandTom.isOpen;
        }

        // A puzzle name typed right after, while the list is still on its way
        if (item.typePuzzle) {
            const puzzleTom = form.querySelector('[name="puzzle_add_form[puzzle]"]').tomselect;
            puzzleTom.focus();
            type(puzzleTom, item.typePuzzle);
            await wait(320);
            const enter = new window.KeyboardEvent('keydown', { key: 'Enter', bubbles: true, cancelable: true });
            Object.defineProperty(enter, 'keyCode', { value: 13 });
            Object.defineProperty(enter, 'which', { value: 13 });
            puzzleTom.control_input.dispatchEvent(enter);
            await settle();
            facts.puzzleRightAfterTyping = puzzleTom.getValue();
        }

        if (item.retypeBrand) {
            brandTom.focus(); type(brandTom, item.retypeBrand); await wait(320);
            facts.retypeTextBefore = brandTom.control_input.value;
        }

        if (item.typeIntoPuzzleAfterMs) {
            await wait(item.typeIntoPuzzleAfterMs);
            const puzzleTom = form.querySelector('[name="puzzle_add_form[puzzle]"]').tomselect;
            facts.activeBeforeStray = window.document.activeElement?.getAttribute?.('class') || window.document.activeElement?.id;
            if (window.document.activeElement === puzzleTom.control_input) {
                type(puzzleTom, '45'); await wait(320);
                puzzleTom.onBlur(); await settle();
            }
            facts.puzzleAfterStray = puzzleTom.getValue();
            facts.newPuzzleAfterStray = !form.querySelector('[data-time-form-autocomplete-target="newPuzzle"]').classList.contains('d-none');
        }

        if (item.focusTime) {
            const puzzleTom = form.querySelector('[name="puzzle_add_form[puzzle]"]').tomselect;
            puzzleTom.blur(); brandTom.blur();
            const t = form.querySelector('#time'); t.focus(); t.value = '1:2';
            facts.activeBeforeList = window.document.activeElement?.id || window.document.activeElement?.className || window.document.activeElement?.tagName;
        }

        // A new-puzzle field filled while the list is on its way (here: the pieces)
        if (item.fillPieces) {
            const pieces = form.querySelector('#pieces');
            pieces.value = item.fillPieces;
            pieces.dispatchEvent(new window.Event('input', { bubbles: true }));
        }

        if (item.afterEnterMs) {
            await wait(item.afterEnterMs);
            facts.brandValueAfterWait = brandTom.getValue();
            facts.puzzleEnabledAfterWait = !form.querySelector('[name="puzzle_add_form[puzzle]"]').disabled;
        }

        if (item.blur) {
            // What leaving the field does (createOnBlur): the cursor goes, and Tom Select hears of it (it asks whether the
            // page has the focus, which jsdom denies) - jsdom fires no blur for a focus it never gave
            window.document.hasFocus = () => true;
            brandTom.control_input.blur();
            brandTom.onBlur();
            facts.typedTextAfterBlur = brandTom.control_input.value;
            await settle();
            facts.brandValueRightAfterBlur = brandTom.getValue();
        }
    }

    // A barcode scan that found several brands, while the list is still on its way
    if (item.scanBrands) {
        const controller = application.getControllerForElementAndIdentifier(form.querySelector('[data-controller="time-form-autocomplete"]'), 'time-form-autocomplete');
        controller._handleMultipleBrandsFound(item.scanBrands, '4005556000000');
        await settle();
        facts.rowsAfterScan = rows(brandTom);
    }

    if (item.openCompetition) {
        competitionTom.focus();
        await settle();
        facts.competitionRowsWhileLoading = rows(competitionTom);
    }

    // The name the form came back with taken out by its cross while the brand's puzzles are on their way ('' = nothing
    // else typed)
    if (item.retypePuzzle !== undefined) {
        const puzzleTom = form.querySelector('[name="puzzle_add_form[puzzle]"]').tomselect;
        puzzleTom.clear();
        if (item.retypePuzzle !== '') { puzzleTom.createItem(item.retypePuzzle); }
        await settle();
    }

    // "Yes, it's right" about the time, while the brand's puzzles are on their way
    if (item.sayTimeRight) {
        form.querySelector('#yes').click();
        await settle();
    }

    // Saved before the lists arrived: what the request would carry
    facts.sentEarly = formValues(form);

    await wait(item.waitForListsMs ?? 200);

    if (item.pickersAbove) {
        facts.pickerFreed = facts.pickerFreed();
        facts.heldForTheList = held - facts.held;
        window.Element.prototype.getBoundingClientRect = getBoundingClientRect;
        window.document.elementFromPoint = elementFromPoint;
    }

    await settle();

    if (picker) { facts.picker = picker(); }
    // The cross on the shown puzzle: a typed one is gone from the list too, as Tom Select does with what was typed
    if (item.takeOutPuzzle) {
        const puzzleTom = form.querySelector('[name="puzzle_add_form[puzzle]"]').tomselect;
        puzzleTom.clear();
        await settle();
        facts.optionsAfterTakingOut = Object.keys(puzzleTom.options);
    }
    if (item.page?.timeCheck) {
        facts.time = {
            confirmed: form.querySelector('[name="pace_confirmed"]').value,
            judged: form.querySelector('[data-pace-checked]') !== null,
            asked: world.fetched.filter((url) => url.includes('/time-check')).length,
        };
    }
    if (item.page?.timeCheck?.move) {
        const answer = () => form.querySelector('[name="first_try_resolution"]').value;
        facts.move = { afterList: answer() };
        // Something the answer about the first try has nothing to do with, then something it was given for
        for (const [name, field] of [['afterAComment', '#time'], ['afterAnotherTime', '[data-first-try-check-target="minutes"]']]) {
            form.querySelector(field).value = '12';
            form.querySelector(field).dispatchEvent(new window.Event('change', { bubbles: true }));
            facts.move[name] = answer();
        }
    }
    if (item.reconnectAtMs) { brandTom = brandInput.tomselect; }
    facts.brandTextAfterList = brandTom.control_input.value;
    facts.brandOpenAfterList = brandTom.isOpen;
    facts.brandActiveAfterList = brandTom.activeOption?.textContent?.trim() ?? null;
    facts.activeAfterList = window.document.activeElement?.id || window.document.activeElement?.getAttribute?.('class') || window.document.activeElement?.tagName;
    facts.puzzleOpenAfterList = form.querySelector('[name="puzzle_add_form[puzzle]"]').tomselect?.isOpen;
    facts.puzzleFetches = world.puzzleFetches;
    // "Did you mean …?" under the brand field
    const suggestion = () => form.querySelector('.js-brand-suggestion');
    facts.suggestion = suggestion()?.querySelector('span')?.textContent.replace(/\s+/g, ' ').trim() ?? null;
    facts.suggestionKeep = suggestion()?.querySelector('.js-brand-suggestion-keep')?.textContent ?? null;

    if (item.suggestion === 'accept' && suggestion()) {
        suggestion().querySelector('.js-brand-suggestion-accept').click();
        await wait(50);
        await settle();
        facts.activeAfterSuggestion = window.document.activeElement?.id || window.document.activeElement?.tagName;
        facts.puzzleOpenAfterSuggestion = form.querySelector('[name="puzzle_add_form[puzzle]"]').tomselect?.isOpen;
    } else if (item.suggestion === 'keep' && suggestion()) {
        suggestion().querySelector('.js-brand-suggestion-keep').click();
        await settle();
    }

    facts.suggestionHtml = suggestion()?.outerHTML ?? null;
    // Elements a typed or player-made name could have smuggled in: none
    facts.suggestionElements = suggestion() ? suggestion().querySelectorAll('img, script, iframe').length : null;
    facts.suggestionAfter = suggestion() !== null;
    facts.piecesValue = form.querySelector('#pieces').value;
    facts.brandOptions = Object.keys(brandTom.options).length;
    facts.brandValue = brandTom.getValue();
    facts.brandShown = brandTom.control.querySelector('.item')?.textContent.trim() ?? null;
    facts.brandInputValue = brandInput.value;
    facts.puzzleValue = form.querySelector('[name="puzzle_add_form[puzzle]"]').value;
    facts.newPuzzleShown = !form.querySelector('[data-time-form-autocomplete-target="newPuzzle"]').classList.contains('d-none');
    const puzzleTomAfter = form.querySelector('[name="puzzle_add_form[puzzle]"]').tomselect;
    facts.puzzleShown = puzzleTomAfter?.control.querySelector('.item')?.textContent.trim() ?? null;
    facts.puzzleItems = puzzleTomAfter ? puzzleTomAfter.items.length : null;
    facts.puzzleOptions = puzzleTomAfter ? Object.keys(puzzleTomAfter.options).length : null;
    facts.spinnerAfter = brandTom.wrapper.classList.contains('loading');
    facts.brandRowsAfter = brandTom.isOpen ? rows(brandTom) : null;
    facts.brandOrder = Object.values(brandTom.options).filter((option) => option.name).sort((a, b) => a.$order - b.$order).map((option) => option.name);

    if (item.focusBrandAgain) {
        brandTom.blur();
        brandTom.focus();
        await wait(50);
        await settle();
        facts.brandOptionsAfterRetry = Object.keys(brandTom.options).length;
    }

    facts.competitionOptions = Object.keys(competitionTom.options).sort();
    facts.competitionValue = competitionTom.getValue();
    facts.competitionShown = competitionTom.control.querySelector('.item')?.textContent.trim() ?? null;
    facts.competitionRowsAfter = competitionTom.isOpen ? rows(competitionTom) : null;

    // Words typed into the event picker: the rows as they stand, and which one Enter would take
    if (item.typeCompetition) {
        competitionTom.focus();
        type(competitionTom, item.typeCompetition);
        await wait(600);
        await settle();
        facts.competitionRowsTyped = rows(competitionTom);
        facts.competitionMarked = competitionTom.activeOption?.textContent.trim() ?? null;
        facts.competitionHeader = competitionTom.dropdown_content.querySelector('.optgroup-header')?.innerHTML ?? null;
    }

    if (item.pickCompetition) {
        competitionTom.focus();
        competitionTom.addItem(item.pickCompetition);
        competitionTom.close();
        competitionTom.blur();
        await settle();
        // The picker forgets editions fetched by typing on close/change - never the fetched default list
        facts.competitionOptionsAfterPick = Object.keys(competitionTom.options).sort();
    }

    // Saved with the brand or the puzzle missing, then a tap on that field, then something chosen in it
    if (item.saveRefused) {
        const field = form.querySelector(`[name="puzzle_add_form[${item.saveRefused}]"]`);
        const tom = field.tomselect;
        field.id = item.saveRefused;
        // A page that glides is stopped by the keyboard of a phone: at once, and before the cursor goes in
        window.Element.prototype.scrollIntoView = function (options) {
            facts.scrolled = {
                toItsField: this.contains(tom.wrapper) && !this.matches('form'),
                glides: options.behavior === 'smooth' || window.document.documentElement.style.scrollBehavior !== 'auto',
                block: options.block,
                cursorBefore: window.document.activeElement === tom.control_input,
            };
        };
        const save = async () => {
            brandTom.blur();
            form.querySelector('[name="puzzle_add_form[puzzle]"]').tomselect.blur();
            await settle();
            form.requestSubmit();
            await wait(300);
            await settle();
        };
        // The browser checks nothing: the form's own script is the one that stops it
        form.noValidate = item.unchecked === true;
        await save();
        // Scrolled away and saved again without a change
        facts.first = facts.scrolled;
        facts.scrolled = null;
        await save();
        facts.sentences = form.querySelectorAll('.js-puzzle-required-error').length;
        const input = tom.control_input;
        const heard = () => (input.getAttribute('aria-describedby') ?? '').split(' ').map((id) => window.document.getElementById(id)?.textContent ?? '').join(' ').trim();
        facts.refused = { cursor: window.document.activeElement === input, open: tom.isOpen, heard: heard(), invalid: input.getAttribute('aria-invalid') };
        tom.control.click();
        await wait(50);
        await settle();
        facts.openAfterTap = tom.isOpen;
        tom.createItem('Something new');
        await settle();
        facts.heardAfterChoice = [heard(), input.getAttribute('aria-invalid'), form.querySelectorAll('.js-puzzle-required-error').length];
    }

    facts.sent = formValues(form);
    facts.fetched = world.fetched.filter((url) => !url.includes('puzzle-by-brand'));

    application.stop();
    brandTom.destroy();
    form.querySelector('[name="puzzle_add_form[puzzle]"]').tomselect?.destroy();
    competitionTom.destroy();

    if (clock.errors.length > 0) {
        throw clock.errors[0];
    }

    return facts;
}

if (process.argv.includes('--serve')) {
    await serve(scenario);
} else {
    const input = JSON.parse(readFileSync(0, 'utf8'));
    const results = [];

    for (const item of input) {
        results.push(await scenario(item));
    }

    process.stdout.write(JSON.stringify(results));
    dom.window.close();
}
