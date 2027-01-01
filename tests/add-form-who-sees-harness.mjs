// Runs the real Stimulus controller of "Who can see this puzzle?" (assets/controllers/who_sees_puzzle_controller.js, real
// @hotwired/stimulus) in jsdom for tests/AddFormWhoSeesScriptTest.php and prints what the form is after each step.
//
// By hand: node tests/add-form-who-sees-harness.mjs

import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const stimulusUrl = pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href;

registerHooks({
    resolve(specifier, context, nextResolve) {
        return specifier === '@hotwired/stimulus'
            ? { url: stimulusUrl, format: 'module', shortCircuit: true }
            : nextResolve(specifier, context);
    },
});

const { window } = new JSDOM('<!doctype html><html><body></body></html>', { url: 'https://example.test/en/', pretendToBeVisual: true });

for (const name of ['window', 'document', 'MutationObserver', 'Element', 'HTMLElement', 'HTMLInputElement', 'Node', 'Event', 'CustomEvent', 'KeyboardEvent', 'MouseEvent', 'requestAnimationFrame', 'cancelAnimationFrame']) {
    globalThis[name] = name === 'window' ? window : window[name];
}

const { Application } = await import(stimulusUrl);
const { default: WhoSeesPuzzleController } = await import('../assets/controllers/who_sees_puzzle_controller.js');

// As puzzle_add.html.twig, _solving_time_form.html.twig and puzzle_add/_who_sees.html.twig render them for a stopwatch (the one
// form that asks in a collection only), `?mode=collection`
document.body.innerHTML = `
    <div>${['speed_puzzling', 'relax', 'collection'].map((mode) => `<input type="radio" name="form-mode" value="${mode}"${mode === 'collection' ? ' checked' : ''}>`).join('')}</div>
    <form data-controller="who-sees-puzzle" data-who-sees-puzzle-collection-only-value="true" data-puzzle-for="everybody">
        <div id="new-puzzle" data-time-form-autocomplete-target="newPuzzle">
            <div data-who-sees-puzzle-target="question">
                <input type="radio" name="puzzle_for" value="everybody" checked><input type="radio" name="puzzle_for" value="me">
            </div>
        </div>
        <div class="d-none" data-who-sees-puzzle-target="notice">
            <button type="button" id="back" data-action="who-sees-puzzle#backToCollection"></button>
            <button type="button" id="show" data-action="who-sees-puzzle#showToEverybody"></button>
        </div>
        <input name="pieces" aria-required="true" data-who-sees-puzzle-target="needed">
        <div data-who-sees-puzzle-target="off"><input name="other_name" value="Zq Garten"><input type="checkbox" name="unboxed" value="1" checked></div>
    </form>`;

const application = new Application(document.documentElement);
application.handleError = (error) => { throw error; };
await application.start();
application.register('who-sees-puzzle', WhoSeesPuzzleController);

const form = document.querySelector('form');
const soon = () => new Promise((resolve) => { setTimeout(resolve, 0); });
const radio = (name, value) => document.querySelector(`[name="${name}"][value="${value}"]`);
const shown = (target) => !document.querySelector(`[data-who-sees-puzzle-target="${target}"]`).classList.contains('d-none');
const state = () => ({
    answer: form.dataset.puzzleFor,
    question: shown('question'),
    notice: shown('notice'),
    off: document.querySelector('[data-who-sees-puzzle-target="off"]').inert === true,
    typed: document.querySelector('[name="other_name"]').value,
    switchedOn: document.querySelector('[name="unboxed"]').checked,
    needed: document.querySelector('[name="pieces"]').getAttribute('aria-required'),
    focus: document.activeElement === document.body ? null : document.activeElement.value,
});
const pick = (name, value) => { radio(name, value).click(); return state(); };
const press = (id) => {
    document.getElementById(id).click();
    const after = state();
    document.activeElement.blur();

    return after;
};

await soon();
const facts = { start: state() };
facts.onlyMe = pick('puzzle_for', 'me');
facts.everybody = pick('puzzle_for', 'everybody');
facts.everybodyInSpeed = pick('form-mode', 'speed_puzzling');
pick('form-mode', 'collection');
pick('puzzle_for', 'me');
facts.onlyMeInSpeed = pick('form-mode', 'speed_puzzling');
facts.backToCollection = press('back');
pick('form-mode', 'speed_puzzling');
facts.shownToEverybody = press('show');
pick('form-mode', 'collection');

const place = form.parentElement;
form.remove();
await soon();
form.querySelector('[value="me"]').checked = true;
place.append(form);
await soon();
facts.restored = state();
facts.connectedAgain = pick('puzzle_for', 'everybody');

form.remove();
await soon();
form.querySelector('[value="me"]').checked = true;
radio('form-mode', 'relax').click();
facts.leftAlone = form.dataset.puzzleFor;

// Every other form asks in each mode
form.dataset.whoSeesPuzzleCollectionOnlyValue = 'false';
place.append(form);
await soon();
radio('form-mode', 'collection').click();
pick('puzzle_for', 'me');
facts.onlyMeWithASolve = pick('form-mode', 'relax');

// An existing puzzle is picked instead and given up again: time_form_autocomplete_controller.js hides and shows the block
const newPuzzle = document.getElementById('new-puzzle');
newPuzzle.classList.add('d-none');
await soon();
facts.existingPuzzle = state();
newPuzzle.classList.remove('d-none');
await soon();
facts.newPuzzleAgain = state();
form.remove();
await soon();
form.dataset.whoSeesPuzzleCollectionOnlyValue = 'true';

// Refused with the time of a stopwatch: the page comes back at the notice, once
radio('form-mode', 'relax').checked = true;
const notice = form.querySelector('[data-who-sees-puzzle-target="notice"]');
notice.setAttribute('autofocus', '');
notice.tabIndex = -1;
facts.shownAt = [];
window.Element.prototype.scrollIntoView = function ({ block }) { facts.shownAt.push([this === notice, block]); };
const twoFrames = () => new Promise((resolve) => { window.requestAnimationFrame(() => window.requestAnimationFrame(() => setTimeout(resolve, 0))); });
place.append(form);
await soon();
await twoFrames();
facts.refused = { notice: shown('notice'), focus: document.activeElement === notice };
form.remove();
await soon();
place.append(form);
await soon();
await twoFrames();

process.stdout.write(JSON.stringify(facts));
process.exit(0);
