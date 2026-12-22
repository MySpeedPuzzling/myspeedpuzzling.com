// Runs the real Stimulus controller of "Turn the current picture" (assets/controllers/picture_turn_controller.js, with
// the real @hotwired/stimulus) in jsdom for tests/PictureTurnScriptTest.php. The scenarios' names come on stdin as a
// JSON list; one object of observed facts per scenario is printed.
//
// By hand: echo '["turns"]' | node tests/picture-turn-harness.mjs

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

const dom = new JSDOM('<!doctype html><html><body></body></html>', { url: 'https://example.test/en/puzzle/1/suggest-change', pretendToBeVisual: true });
const { window } = dom;

for (const name of ['window', 'document', 'MutationObserver', 'Element', 'HTMLElement', 'HTMLInputElement', 'Node', 'Event', 'CustomEvent', 'KeyboardEvent', 'MouseEvent']) {
    globalThis[name] = name === 'window' ? window : window[name];
}

const { Application } = await import(stimulusUrl);
const { default: PictureTurnController } = await import('../assets/controllers/picture_turn_controller.js');

const application = Application.start(window.document.documentElement);
application.register('picture-turn', PictureTurnController);

const settle = () => new Promise((resolve) => setTimeout(resolve, 20));

// The part as templates/puzzle-report/_propose_changes_form.html.twig renders it
async function mount(degrees) {
    document.body.innerHTML = `
        <div data-controller="picture-turn">
            <img alt="" data-picture-turn-target="picture">
            <button type="button" id="left" data-action="picture-turn#left"></button>
            <button type="button" id="right" data-action="picture-turn#right"></button>
            <span data-picture-turn-target="hint"></span>
            <span data-picture-turn-target="turned" hidden></span>
            <input type="hidden" value="${degrees}" data-picture-turn-target="degrees">
        </div>`;
    await settle();
}

const state = () => ({
    degrees: document.querySelector('input').value,
    transform: document.querySelector('img').style.transform,
    turned: !document.querySelector('[data-picture-turn-target="turned"]').hidden,
    hint: !document.querySelector('[data-picture-turn-target="hint"]').hidden,
});
const press = (id) => {
    document.getElementById(id).click();

    return state();
};

const scenarios = {
    async turns() {
        await mount('');

        return { start: state(), right: press('right'), back: press('left'), left: press('left') };
    },

    async circle() {
        await mount('');
        press('right');
        press('right');

        return { threeQuarters: press('right'), full: press('right') };
    },

    // A refused form comes back with what was turned
    async refused() {
        await mount('270');

        return { start: state(), right: press('right') };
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
