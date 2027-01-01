// assets/controllers/round_places_controller.js in jsdom with the real Stimulus (tests/Controller/WholeTeamOrganiserControllerTest.php): the page's HTML
// comes on stdin, printed is what each step left behind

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

const { window } = new JSDOM(readFileSync(0, 'utf8'));

for (const name of ['window', 'document', 'MutationObserver', 'Element', 'HTMLElement', 'Node', 'Event', 'CustomEvent', 'KeyboardEvent', 'MouseEvent']) {
    globalThis[name] = name === 'window' ? window : window[name];
}

const { Application } = await import(stimulus);
const controller = (await import('../assets/controllers/round_places_controller.js')).default;
Application.start().register('round-places', controller);
await new Promise((resolve) => setTimeout(resolve, 0));

const { document } = window;
const rounds = [...document.querySelectorAll('[data-round-places-target="round"]')];
const place = (round) => round.querySelector('[data-round-places-target="place"]');
const same = document.querySelector('[data-round-places-target="same"]');
const look = () => ({
    rounds: rounds.map((round) => [place(round).value, round.querySelector('.rr-setting-places span').textContent, round.querySelector('[data-round-places-counts]')?.value ?? null, round.querySelector('[data-round-places-said]')?.textContent ?? null]),
    same: same === null || same.hidden ? null : same.querySelector('button').textContent,
});
const tick = (index) => rounds[index].querySelector('[data-round-places-whole]').click();
const type = (field, value) => {
    field.value = value;
    field.dispatchEvent(new window.Event('input', { bubbles: true }));
};
const steps = { start: look() };

type(place(rounds[1]), '42');
tick(1);
steps.teams = look();
tick(1);
steps.back = look();
tick(1);
type(place(rounds[1]), '12');
tick(1);
steps.changed = look();
type(place(rounds[1]), '');
tick(1);
steps.empty = look();
type(place(rounds[1]), '7');
type(same.querySelector('input'), '40');
same.querySelector('button').click();
steps.same = look();
tick(2);
steps.noSame = look();
document.querySelectorAll('[data-round-places-whole]').forEach((box) => {
    box.checked = false;
});
window.dispatchEvent(new window.CustomEvent('organizer-edit-form:restored'));
steps.restored = look();

console.log(JSON.stringify(steps));
