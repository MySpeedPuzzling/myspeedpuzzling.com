// Runs the real Stimulus controller of the ticks of "Your official times" (assets/controllers/own_times_together_controller.js)
// in jsdom for tests/OwnTimesTogetherScriptTest.php. One object of observed facts is printed.
//
// By hand: node tests/own-times-together-harness.mjs

import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const stimulusUrl = pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href;

registerHooks({
    resolve(specifier, context, nextResolve) {
        return specifier === '@hotwired/stimulus' ? { url: stimulusUrl, format: 'module', shortCircuit: true } : nextResolve(specifier, context);
    },
});

const { window } = new JSDOM('<!doctype html><html><body></body></html>', { url: 'https://example.test/en/your-official-times/1' });

for (const name of ['window', 'document', 'MutationObserver', 'Element', 'HTMLElement', 'Node', 'Event', 'CustomEvent', 'KeyboardEvent', 'MouseEvent']) {
    globalThis[name] = name === 'window' ? window : window[name];
}

const { Application } = await import(stimulusUrl);
const { default: Controller } = await import('../assets/controllers/own_times_together_controller.js');
const application = Application.start(window.document.documentElement);
application.register('own-times-together', Controller);

const settle = () => new Promise((resolve) => { setTimeout(resolve, 0); });

// As templates/own_official_times/_together.html.twig prints it: four rows, three of them ticked, three at once
const page = () => {
    const labels = JSON.stringify(['none', 'one', 'two', 'three']);
    const button = '<button type="submit" data-own-times-together-target="button"><span data-own-times-together-target="label">three</span></button>';
    const rows = ['a', 'b', 'c', 'd'].map((key, index) => `<li>
        <input type="checkbox" id="${key}" data-key="${key}" data-own-times-together-target="time" data-action="own-times-together#timeTicked"${index < 3 ? ' checked' : ''}>
        <input type="checkbox" id="first-${key}" value="${key}" data-own-times-together-target="firstTry" data-action="own-times-together#firstTryTicked"></li>`).join('');

    window.document.body.innerHTML = `<form data-controller="own-times-together" data-own-times-together-labels-value='${labels}' data-own-times-together-at-once-value="3" data-own-times-together-event-value="1"
        data-action="turbo:submit-start->own-times-together#sent turbo:submit-end->own-times-together#answered">${button}
        <input type="checkbox" id="all" data-own-times-together-target="allFirstTries" data-action="own-times-together#allFirstTriesTicked"><ul>${rows}</ul>${button}</form>`;
};

const box = (id) => window.document.getElementById(id);
const facts = () => ({
    ticked: ['a', 'b', 'c', 'd'].filter((key) => box(key).checked).join(''),
    off: ['a', 'b', 'c', 'd'].filter((key) => box(key).disabled).join(''),
    first: ['a', 'b', 'c', 'd'].filter((key) => box(`first-${key}`).checked).join(''),
    all: box('all').disabled ? 'off' : box('all').checked,
    buttons: [...window.document.querySelectorAll('button')].map((button) => `${button.textContent}${button.disabled ? ' off' : ''}`),
});
const tap = (...ids) => {
    ids.forEach((id) => box(id).click());

    return facts();
};
const tell = (name) => {
    window.document.querySelector('form').dispatchEvent(new window.CustomEvent(name, { bubbles: true }));

    return facts();
};

const seen = {};
page();
await settle();
seen.opened = facts();
seen.oneTakenAway = tap('b');
seen.allFirstTries = tap('all');
seen.oneMoreIsAFirstTryToo = tap('d');
seen.oneWasNot = tap('first-a');
// A puzzle opened, and back: the page comes as it was printed
page();
await settle();
seen.cameBack = facts();
seen.nothing = tap('a', 'c', 'd');
tap('a');
seen.sent = tell('turbo:submit-start');
seen.noAnswerCame = tell('turbo:submit-end');

process.stdout.write(JSON.stringify(seen));
window.close();
