// Runs checked_count_controller.js on the page "Copy these puzzles to other nights" for
// tests/Controller/Leagues/CopyRoundPuzzlesControllerTest.php: the HTML comes on stdin, printed is what the form says
// after each step.

import { readFileSync } from 'node:fs';
import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const stimulus = pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href;

registerHooks({
    resolve: (specifier, context, nextResolve) => (specifier === '@hotwired/stimulus' ? { url: stimulus, format: 'module', shortCircuit: true } : nextResolve(specifier, context)),
});

const { window } = new JSDOM(readFileSync(0, 'utf8'), { url: 'https://example.test/' });

for (const name of ['window', 'document', 'MutationObserver', 'Element', 'HTMLElement', 'Node', 'Event', 'CustomEvent', 'KeyboardEvent', 'MouseEvent']) {
    globalThis[name] = name === 'window' ? window : window[name];
}

const { Application } = await import('@hotwired/stimulus');
const form = document.querySelector('[data-copy-puzzles-form]');
const application = new Application(form.parentElement);
application.register('checked-count', (await import('../assets/controllers/checked_count_controller.js')).default);
await application.start();
await new Promise((resolve) => setTimeout(resolve, 0));

const button = form.querySelector('button[type="submit"]');
const all = form.querySelector('[data-checked-count-target="all"]');
const note = form.querySelector('[data-copy-puzzles-replaced]');
const says = () => ({
    ticked: form.querySelectorAll('input[name="nights[]"]:checked').length,
    button: button.textContent,
    disabled: button.disabled,
    all: all.hidden ? null : all.textContent,
    note: note.hidden ? null : note.textContent,
});
const steps = { opened: says() };

all.click();
steps.all = says();
form.querySelector('[data-copy-replaces]').click();
steps.replacing = says();
all.click();
steps.none_empty = says();
form.querySelector('[data-copy-replaces]').click();
steps.nothing = says();

console.log(JSON.stringify(steps));
