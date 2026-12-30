// Runs "Don't show this result yet" (assets/controllers/hidden_until_controller.js) with the real @hotwired/stimulus and
// the real Tom Select in jsdom, for tests/HiddenUntilScriptTest.php: "When an event starts" loads the rounds and shows
// them as the "Competition / event" picker's cards in a searchable picker - what it holds, shows and posts, and the
// plain select when the answer has no cards.
//
// Faked: fetch (the round list). The scenarios come on stdin as a JSON list; one object of observed facts per scenario
// is printed.
//
// By hand: echo '[{"name":"cards"}]' | node tests/hidden-until-harness.mjs

import { readFileSync } from 'node:fs';
import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');

const stimulusUrl = pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href;

registerHooks({
    resolve(specifier, context, nextResolve) {
        if (specifier === '@hotwired/stimulus') {
            return { url: stimulusUrl, format: 'module', shortCircuit: true };
        }

        return nextResolve(specifier, context);
    },
});

const dom = new JSDOM('<!doctype html><html><body></body></html>', { url: 'https://example.test/en/puzzle-add', pretendToBeVisual: true });
const { window } = dom;

for (const name of ['window', 'document', 'navigator', 'MutationObserver', 'Element', 'HTMLElement', 'HTMLInputElement', 'HTMLSelectElement', 'HTMLFormElement', 'Node', 'Event', 'CustomEvent', 'KeyboardEvent', 'MouseEvent', 'FocusEvent', 'CSS']) {
    Object.defineProperty(globalThis, name, { value: name === 'window' ? window : window[name], configurable: true, writable: true });
}
globalThis.getComputedStyle = window.getComputedStyle.bind(window);
window.HTMLElement.prototype.scrollIntoView = function () {};
if (!globalThis.CSS) {
    globalThis.CSS = { escape: (value) => String(value).replace(/["\\]/g, '\\$&') };
}

const ROUND_A = '018d0005-0000-0000-0000-000000000001';
const ROUND_B = '018d0005-0000-0000-0000-000000000002';
const GONE = '018d0005-0000-0000-0000-000000000009';
const EVENT = '018d0041-0000-0000-0000-000000000021';

const CARDS = {
    events: [{ name: 'Teams 1000', rounds: [{ id: ROUND_A, label: 'Teams · Sat 12 Dec, 13:00' }, { id: ROUND_B, label: 'Final · Sat 12 Dec, 15:00' }] }],
    options: [
        { value: ROUND_A, text: '<div class="pick-row--event"><span class="pick-row__name">Teams</span> <small>Sat 12 Dec, 13:00</small><div class="pick-row__facts">Teams 1000 · Canadian Speed Puzzlers</div></div>', label: 'Teams 1000 – Teams · Sat 12 Dec, 13:00', keywords: 'Teams Teams 1000 Canadian Speed Puzzlers CSP', optgroup: EVENT },
        { value: ROUND_B, text: '<div class="pick-row--event"><span class="pick-row__name">Final</span></div>', label: 'Teams 1000 – Final · Sat 12 Dec, 15:00', keywords: 'Final Teams 1000 Canadian Speed Puzzlers CSP', optgroup: EVENT },
    ],
    optgroups: [{ value: EVENT, label: 'Teams 1000', logo: '/logo.png' }],
};
const PLAIN_ONLY = { events: CARDS.events };

const { Application } = await import(stimulusUrl);
const { default: HiddenUntilController } = await import('../assets/controllers/hidden_until_controller.js');

const application = Application.start(window.document.documentElement);
application.register('hidden-until', HiddenUntilController);

const wait = (ms = 0) => new Promise((resolve) => setTimeout(resolve, ms));
const escapeAttr = (text) => String(text).replace(/&/g, '&amp;').replace(/"/g, '&quot;').replace(/</g, '&lt;');

let answer = CARDS;
let fetched = 0;
globalThis.fetch = window.fetch = async () => {
    fetched++;

    return { ok: true, status: 200, json: async () => JSON.parse(JSON.stringify(answer)) };
};

// templates/hidden_results/_add_form_field.html.twig with the switch on and "When an event starts" chosen - only what
// the controller reads
async function mount({ chosen = null, chosenLabel = '' } = {}) {
    document.body.innerHTML = '';
    await wait(5);
    const texts = { loading: 'Loading', none: 'No upcoming rounds', failed: 'Failed', choose: 'Choose a round…', missing: 'Choose when', noMatch: 'No round matches' };
    const option = chosen !== null
        ? `<option value="${chosen}" selected>${chosenLabel.replace(/&/g, '&amp;').replace(/</g, '&lt;')}</option>`
        : '<option value="">Choose a round…</option>';

    document.body.innerHTML = `
        <form id="form">
            <div data-controller="hidden-until" data-hidden-until-rounds-url-value="/en/hidden-until-rounds.json" data-hidden-until-texts-value="${escapeAttr(JSON.stringify(texts))}">
                <input type="checkbox" name="hidden_until[on]" value="1" checked data-hidden-until-target="switch" data-action="hidden-until#toggle">
                <fieldset data-hidden-until-target="panel">
                    <input type="radio" name="hidden_until[mode]" value="time" data-hidden-until-target="mode" data-action="hidden-until#changeMode">
                    <input type="radio" name="hidden_until[mode]" value="round" checked data-hidden-until-target="mode" data-action="hidden-until#changeMode">
                    <div data-hidden-until-target="timeFields" class="d-none">
                        <input type="text" name="hidden_until[at]" value="" data-hidden-until-target="at">
                        <select name="hidden_until[timezone]" data-hidden-until-target="zone"><option value="Europe/Prague" selected>Europe/Prague</option></select>
                    </div>
                    <div data-hidden-until-target="roundFields">
                        <select id="hidden-until-round" name="hidden_until[round]" data-hidden-until-target="round" data-action="hidden-until#pickRound">${option}</select>
                        <input type="hidden" name="hidden_until[round_label]" value="${escapeAttr(chosenLabel)}" data-hidden-until-target="roundLabel">
                        <div data-hidden-until-target="roundStatus"></div>
                    </div>
                    <div class="d-none" data-hidden-until-target="missing"></div>
                </fieldset>
            </div>
        </form>`;
    await wait(30);
}

const select = () => document.getElementById('hidden-until-round');
const tomSelect = () => select().tomselect || null;
const posted = () => Object.fromEntries(new window.FormData(document.getElementById('form')).entries());

async function run(scenario) {
    answer = scenario.plain ? PLAIN_ONLY : CARDS;
    fetched = 0;
    const facts = {};

    if (scenario.name === 'cards') {
        await mount();
        const ts = tomSelect();
        facts.picker = ts !== null;
        facts.fetched = fetched;
        ts.open();
        await wait(5);
        facts.header = document.querySelector('.ts-dropdown .optgroup-header')?.innerHTML ?? null;
        facts.rows = [...document.querySelectorAll('.ts-dropdown .option')].map((row) => row.querySelector('.pick-row__name')?.textContent ?? row.textContent);
        ts.setValue(ROUND_A);
        await wait(5);
        facts.shown = document.querySelector('.ts-control .item .pick-row__name')?.textContent ?? null;
        facts.posted = posted();
        facts.isOpen = ts.isOpen;
    }

    if (scenario.name === 'search') {
        await mount();
        const ts = tomSelect();
        ts.focus();
        ts.setTextboxValue(scenario.typed);
        ts.refreshOptions(true);
        await wait(5);
        facts.rows = [...document.querySelectorAll('.ts-dropdown .option')].map((row) => row.dataset.value);
        facts.noResults = document.querySelector('.ts-dropdown .no-results')?.textContent ?? null;
    }

    if (scenario.name === 'kept') {
        await mount({ chosen: scenario.chosen, chosenLabel: scenario.label });
        const ts = tomSelect();
        facts.value = ts.getValue();
        facts.itemHtml = document.querySelector('.ts-control .item')?.innerHTML ?? null;
        facts.optionCount = Object.keys(ts.options).length;
        facts.posted = posted();
    }

    if (scenario.name === 'missing') {
        await mount();
        const form = document.getElementById('form');
        const event = new window.Event('submit', { bubbles: true, cancelable: true });
        form.dispatchEvent(event);
        facts.prevented = event.defaultPrevented;
        facts.controlRed = tomSelect().control.classList.contains('border-danger');
        facts.message = document.querySelector('[data-hidden-until-target="missing"]').textContent;
        tomSelect().setValue(ROUND_B);
        await wait(5);
        facts.controlRedAfterPick = tomSelect().control.classList.contains('border-danger');
    }

    if (scenario.name === 'plain') {
        await mount();
        facts.picker = tomSelect() !== null;
        facts.options = [...select().options].map((option) => option.textContent);
        facts.groups = [...select().querySelectorAll('optgroup')].map((group) => group.label);
        select().value = ROUND_B;
        select().dispatchEvent(new window.Event('change', { bubbles: true }));
        facts.posted = posted();
    }

    if (scenario.name === 'reconnect') {
        await mount();
        tomSelect().setValue(ROUND_B);
        await wait(5);
        const element = document.querySelector('[data-controller="hidden-until"]');
        const parent = element.parentNode;
        parent.removeChild(element);
        await wait(10);
        facts.restored = !element.querySelector('select').classList.contains('tomselected');
        parent.appendChild(element);
        await wait(30);
        facts.picker = tomSelect() !== null;
        facts.wrappers = document.querySelectorAll('.ts-wrapper').length;
        facts.valueAfter = tomSelect()?.getValue() ?? null;
        facts.shownAfter = document.querySelector('.ts-control .item .pick-row__name')?.textContent ?? null;
        facts.posted = posted();
    }

    return facts;
}

const names = JSON.parse(readFileSync(0, 'utf8'));
const results = [];
for (const scenario of names) {
    results.push(await run(scenario));
}
process.stdout.write(JSON.stringify(results));
process.exit(0);
