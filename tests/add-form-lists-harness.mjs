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
const bootstrapStub = 'data:text/javascript,' + encodeURIComponent('const modal = { show() {}, hide() {} }; export const Modal = class { constructor() { return modal; } static getOrCreateInstance() { return modal; } static getInstance() { return modal; } };');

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
    installVirtualClock(clock, [window]);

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

const world = { fetched: [], answers: {} };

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

    if (target.includes('puzzle-by-brand')) {
        world.puzzleFetches = (world.puzzleFetches ?? 0) + 1;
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
function page({ brand = '', embeddedBrands = [], puzzle = '', competition = '', embeddedCompetitions = [], noListUrl = false, chosenPuzzle = null, card = false }) {
    return `<form data-ppm-validator-active-puzzle-pieces-value="500">
        <div data-controller="time-form-autocomplete"${chosenPuzzle ? ` data-time-form-autocomplete-chosen-puzzle-value="${attribute(chosenPuzzle)}"` : ''}${card ? ' data-time-form-autocomplete-options-on-demand-value="true"' : ''}>
            ${card ? '<div id="card" data-time-form-autocomplete-target="chosenCard"><button type="button" id="cross" data-action="click->time-form-autocomplete#replacePuzzle"></button></div><div id="pickers" class="hidden" data-time-form-autocomplete-target="pickerCard"></div>' : ''}
            <input type="text" name="puzzle_add_form[brand]" value="${brand}" required
                data-controller="symfony--ux-autocomplete--autocomplete"
                data-symfony--ux-autocomplete--autocomplete-tom-select-options-value="${attribute({ create: true, persist: false, maxItems: 1, closeAfterSelect: true, createOnBlur: true, options: embeddedBrands, searchField: ['name', 'eanPrefix'] })}"
                data-fetch-url="/en/puzzle-by-brand-autocomplete/"
                ${noListUrl ? '' : `data-brand-options-url="${BRAND_LIST_URL}" data-chosen-brand-label="Chosen brand" data-brand-suggestion-text="Did you mean %brand%?" data-brand-keep-text="Keep “%typed%”" data-brand-use-text="Use brand %brand%"`}
                data-time-form-autocomplete-target="brand">
            <input type="text" name="puzzle_add_form[puzzle]" value="${puzzle}" required
                data-controller="symfony--ux-autocomplete--autocomplete"
                data-symfony--ux-autocomplete--autocomplete-tom-select-options-value="${attribute({ create: true, persist: false, maxItems: 1, closeAfterSelect: true, createOnBlur: true, searchField: ['name'] })}"
                data-time-form-autocomplete-target="puzzle">
            <div class="d-none" data-time-form-autocomplete-target="newPuzzle">
                <input type="text" id="pieces" name="puzzle_add_form[puzzlePiecesCount]">
                <select name="puzzle_add_form[alternativeNames][0][language]"><option value="en" selected>en</option></select>
            </div>
        </div>
        <input type="text" id="time" name="puzzle_add_form[time]">
        <div data-controller="competition-picker" data-competition-picker-editions-url-value="/en/competition-picker/editions">
            <input type="text" name="puzzle_add_form[competition]" value="${competition}"
                data-controller="symfony--ux-autocomplete--autocomplete"
                data-symfony--ux-autocomplete--autocomplete-tom-select-options-value="${attribute({ create: false, persist: false, maxItems: 1, closeAfterSelect: true, createOnBlur: false, options: embeddedCompetitions.options ?? [], optgroups: embeddedCompetitions.optgroups ?? [], searchField: ['text', 'keywords'] })}"
                data-competition-options-url="${COMPETITION_LIST_URL}">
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

async function scenario(item) {
    freshWindow();
    world.realDisconnect = !!item.reconnectAtMs;
    world.fetched = []; world.puzzleResults = item.puzzleResults ?? null; world.brandsOverride = item.brands ?? null; world.puzzleAnswer = item.puzzleAnswer ?? null; world.puzzleDelayMs = item.puzzleDelayMs ?? 0; world.puzzleFetches = 0;
    world.answers = {
        brands: item.brandAnswers ?? [{ status: 200, body: { options: item.brands ?? BRANDS }, delayMs: item.brandDelayMs ?? 0 }],
        competitions: item.competitionAnswers ?? [{ status: 200, body: COMPETITIONS, delayMs: item.competitionDelayMs ?? 0 }],
    };

    window.document.body.innerHTML = page(item.page ?? {});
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
    application.register('symfony--ux-autocomplete--autocomplete', FakeAutocompleteController);
    await settle();

    if (item.reconnectAtMs) {
        await wait(item.reconnectAtMs);
        const parent = form.parentNode; form.remove(); await settle(); parent.append(form); await settle();
    }

    let brandTom = brandInput.tomselect;

    // A form opened for one puzzle: its card, and the cross that swaps it for the pickers
    if (item.page?.card) {
        return cardScenario(item, form, application);
    }

    const competitionTom = competitionInput.tomselect;
    const facts = { name: item.name };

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
            // What leaving the field does (createOnBlur) - jsdom fires no blur for a focus it never gave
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

    // Saved before the lists arrived: what the request would carry
    facts.sentEarly = formValues(form);

    await wait(item.waitForListsMs ?? 200);
    await settle();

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

    if (item.pickCompetition) {
        competitionTom.focus();
        competitionTom.addItem(item.pickCompetition);
        competitionTom.close();
        competitionTom.blur();
        await settle();
        // The picker forgets editions fetched by typing on close/change - never the fetched default list
        facts.competitionOptionsAfterPick = Object.keys(competitionTom.options).sort();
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
