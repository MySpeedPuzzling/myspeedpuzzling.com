// Runs the real Stimulus controller of the ticked results on "My data" (assets/controllers/result_selection_controller.js,
// with the real @hotwired/stimulus) in jsdom for tests/ResultSelectionScriptTest.php. The scenarios' names come on stdin
// as a JSON list; one object of observed facts per scenario is printed.
//
// By hand: echo '["ticks"]' | node tests/result-selection-harness.mjs

import { readFileSync } from 'node:fs';
import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');

// The package's "main" is its UMD build - the controller imports named exports, like the bundler gives it
const stimulusUrl = pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href;

registerHooks({
    resolve(specifier, context, nextResolve) {
        if (specifier === '@hotwired/stimulus') {
            return { url: stimulusUrl, format: 'module', shortCircuit: true };
        }

        return nextResolve(specifier, context);
    },
});

const dom = new JSDOM('<!doctype html><html><body></body></html>', { url: 'https://example.test/en/my-data', pretendToBeVisual: true });
const { window } = dom;

for (const name of ['window', 'document', 'MutationObserver', 'Element', 'HTMLElement', 'HTMLInputElement', 'Node', 'Event', 'CustomEvent', 'KeyboardEvent', 'MouseEvent']) {
    globalThis[name] = name === 'window' ? window : window[name];
}

const { Application } = await import(stimulusUrl);
const { default: ResultSelectionController } = await import('../assets/controllers/result_selection_controller.js');

const application = Application.start(window.document.documentElement);
application.register('result-selection', ResultSelectionController);

const settle = () => new Promise((resolve) => setTimeout(resolve, 20));

// jsdom lays nothing out: the layout CSS shows is said here - the wide table's boxes or the phone's list's
let shown = 'table';
window.Element.prototype.getClientRects = function () {
    return this.closest(shown === 'table' ? 'tr' : 'li') !== null ? [{}] : [];
};

// Three results as templates/my_data/_results.html.twig renders them: each in the table and in the phone's list
async function mount() {
    shown = 'table';
    const tick = (id) => `<label><input type="checkbox" value="${id}" data-result-selection-target="checkbox" data-action="click->result-selection#toggle"></label>`;
    const ids = ['a', 'b', 'c'];
    document.body.innerHTML = `
        <div id="page" data-controller="result-selection" data-result-selection-count-text-value='{"message":"1 selected|%count% selected","locale":"en"}'
             data-action="click->result-selection#rowClick keydown.esc@window->result-selection#escape:capture turbo:submit-end@window->result-selection#submitted">
            <button type="button" id="start" data-result-selection-target="start" data-action="result-selection#start">Select</button>
            <table><tbody>${ids.map((id) => `<tr data-row-select><th>${tick(id)}<a href="#t${id}">${id}</a></th></tr>`).join('')}</tbody></table>
            <ul>${ids.map((id) => `<li data-row-select>${tick(id)}<a href="#l${id}">${id}</a></li>`).join('')}</ul>
            <form id="bar" hidden data-result-selection-target="bar">
                <div data-result-selection-target="inputs"></div>
                <span data-result-selection-target="count"></span>
                <button type="button" id="all" data-action="result-selection#selectAll">All</button>
            </form>
        </div>
        <form id="save" data-result-selection-form></form>`;
    await settle();
}

const $ = (selector) => document.querySelector(selector);
const box = (place, id) => $(`${place} input[value="${id}"]`);
const click = (element, options = {}) => element.dispatchEvent(new window.MouseEvent('click', { bubbles: true, cancelable: true, ...options }));
const escape = (element) => element.dispatchEvent(new window.KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true }));
const ticked = (place) => [...document.querySelectorAll(`${place} input:checked`)].map((one) => one.value).join('');
const state = () => ({
    table: ticked('tr'),
    list: ticked('li'),
    posted: new window.FormData($('#bar')).getAll('timeIds[]').sort().join(''),
    bar: !$('#bar').hidden,
    count: $('[data-result-selection-target="count"]').textContent,
    selecting: $('#page').classList.contains('my-data-selecting'),
});

const scenarios = {
    async ticks() {
        await mount();
        const start = state();
        click(box('tr', 'a'));
        const one = state();
        click(box('tr', 'c'), { shiftKey: true });
        const range = state();
        click(box('tr', 'b'));
        const without = state();

        return { start, one, range, without };
    },

    // A link opens its result - unless something is being ticked: then it ticks it. click() is false when prevented
    async links() {
        await mount();
        const opens = click($('tr a'));
        click(box('tr', 'b'));
        const prevented = click($('tr a')) === false;

        return { opens, nothing: state().table, prevented, after: state() };
    },

    async phone() {
        await mount();
        shown = 'list';
        click($('#start'));
        const choosing = state();
        const prevented = click($('li a')) === false;
        const tapped = state();
        click($('#start'));

        return { choosing, prevented, tapped, done: state() };
    },

    async clears() {
        await mount();
        click($('#all'));
        const all = state();
        document.body.insertAdjacentHTML('beforeend', '<div class="modal show" id="modal"></div>');
        // The modal's own listener sits on the document and is done with the key before it reaches the window
        document.addEventListener('keydown', () => $('#modal').remove(), { once: true });
        escape(document.body);
        const modalOpen = state();
        document.body.insertAdjacentHTML('beforeend', '<input type="text" id="cell">');
        escape($('#cell'));
        const inACell = state();
        const refused = new window.CustomEvent('turbo:submit-end', { bubbles: true, detail: { success: false } });
        $('#save').dispatchEvent(refused);
        const afterRefusal = state();
        $('#save').dispatchEvent(new window.CustomEvent('turbo:submit-end', { bubbles: true, detail: { success: true } }));
        const saved = state();
        click(box('tr', 'a'));
        escape(document.body);

        return { all, modalOpen, inACell, afterRefusal, saved, escaped: state() };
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
