// Runs the real Stimulus controller of the copies on "Your copy" (assets/controllers/copies_stepper_controller.js,
// with the real @hotwired/stimulus) in jsdom for tests/CopiesStepperScriptTest.php: − / + step the number within
// 1-99, the buttons are disabled at the ends, typing keeps them in step, the keyboard is never dropped. The
// scenarios' names come on stdin as a JSON list; one object of observed facts per scenario is printed.
//
// By hand: echo '["steps"]' | node tests/copies-stepper-harness.mjs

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

const dom = new JSDOM('<!doctype html><html><body></body></html>', { url: 'https://example.test/en/my-data/puzzle/1', pretendToBeVisual: true });
const { window } = dom;

for (const name of ['window', 'document', 'MutationObserver', 'Element', 'HTMLElement', 'HTMLInputElement', 'Node', 'Event', 'CustomEvent', 'KeyboardEvent', 'MouseEvent']) {
    globalThis[name] = name === 'window' ? window : window[name];
}

const { Application } = await import(stimulusUrl);
const { default: CopiesStepperController } = await import('../assets/controllers/copies_stepper_controller.js');

const application = Application.start(window.document.documentElement);
application.register('copies-stepper', CopiesStepperController);

const settle = () => new Promise((resolve) => setTimeout(resolve, 20));

// The stepper as templates/my_data/_copy_extras.html.twig renders it (the server disables "−" at 1 already)
async function mount(value) {
    document.body.innerHTML = `
        <form id="your-copy-form"></form>
        <div data-controller="copies-stepper">
            <button type="button" data-copies-stepper-target="less" data-action="copies-stepper#less"${Number(value) <= 1 ? ' disabled' : ''}>−</button>
            <input type="number" form="your-copy-form" name="copies" value="${value}" min="1" max="99" step="1"
                   data-copies-stepper-target="input" data-action="input->copies-stepper#sync">
            <button type="button" data-copies-stepper-target="more" data-action="copies-stepper#more">+</button>
        </div>`;
    await settle();
}

const input = () => document.querySelector('input[name="copies"]');
const less = () => document.querySelector('[data-copies-stepper-target="less"]');
const more = () => document.querySelector('[data-copies-stepper-target="more"]');
const state = () => ({ value: input().value, less: less().disabled, more: more().disabled });
const type = (value) => {
    input().value = value;
    input().dispatchEvent(new Event('input', { bubbles: true }));
};

const scenarios = {
    // One copy: "−" can not go lower; + twice, − once
    async steps() {
        await mount('1');
        const start = state();
        more().click();
        more().click();
        const twice = state();
        let changes = 0;
        input().addEventListener('change', () => changes++);
        less().click();
        const back = state();

        return { start, twice, back, changes, formValue: new window.FormData(document.getElementById('your-copy-form')).get('copies') };
    },

    // At the ends the button stops and the keyboard moves to the other one
    async ends() {
        await mount('98');
        more().focus();
        more().click();
        const top = state();
        const focusAtTop = document.activeElement === less();
        more().click();
        const stillTop = state();

        await mount('2');
        less().focus();
        less().click();
        const bottom = state();
        const focusAtBottom = document.activeElement === more();

        return { top, focusAtTop, stillTop, bottom, focusAtBottom };
    },

    // Typed values keep the buttons in step; something that is no number disables neither and + starts from 1
    async typed() {
        await mount('5');
        type('99');
        const ninetyNine = state();
        type('1');
        const one = state();
        type('');
        const empty = state();
        more().click();
        const fromEmpty = state();
        type('150');
        more().click();
        const over = state();

        return { ninetyNine, one, empty, fromEmpty, over };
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
