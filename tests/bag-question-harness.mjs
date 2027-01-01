// Runs the real Stimulus controller of "What did you solve?" (assets/controllers/bag_question_controller.js, real
// @hotwired/stimulus) in jsdom for tests/BagQuestionScriptTest.php and prints what the form is after each step.
//
// By hand: node tests/bag-question-harness.mjs

import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const stimulusUrl = pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href;

registerHooks({
    resolve: (specifier, context, nextResolve) => specifier === '@hotwired/stimulus'
        ? { url: stimulusUrl, format: 'module', shortCircuit: true }
        : nextResolve(specifier, context),
});

const { window } = new JSDOM('<!doctype html><html><body></body></html>', { url: 'https://example.test/en/', pretendToBeVisual: true });

for (const name of ['window', 'document', 'MutationObserver', 'Element', 'HTMLElement', 'HTMLInputElement', 'Node', 'Event', 'CustomEvent', 'KeyboardEvent', 'MouseEvent', 'requestAnimationFrame', 'cancelAnimationFrame']) {
    globalThis[name] = name === 'window' ? window : window[name];
}

const { Application } = await import(stimulusUrl);
const { default: BagQuestionController } = await import('../assets/controllers/bag_question_controller.js');
const { pickedBag, piecesOfPickedBag } = await import('../assets/picked_bag.js');

const WHOLE = '018d0003-0000-7000-8000-000000000001';
const OTHER = '018d0003-0000-7000-8000-000000000002';
// As bag_question/_question.html.twig renders it
const question = (whole) => `
    <input type="hidden" name="bag_of" value="${whole}">
    <input type="radio" name="bag_answer" value="whole" data-action="bag-question#show">
    <input type="radio" name="bag_answer" value="bag" data-action="bag-question#show">
    <div data-bag-question-target="which">
        <input type="radio" class="is-invalid" name="bag" value="id-a" data-bag-question-target="bag" data-action="bag-question#show" data-mark="A" data-name="Bag A" data-pieces="3000" data-words="3000 pieces" data-image="a.jpg" data-solved>
        <input type="radio" name="bag" value="id-c" data-bag-question-target="bag" data-action="bag-question#show" data-mark="C" data-name="Bag C" data-pieces="2500" data-words="2500 pieces">
        <div class="invalid-feedback" id="bag_error">Tap your bag.</div>
        <div data-bag-question-target="row" hidden><img data-bag-question-target="image" hidden><b data-bag-question-target="name"></b><i data-bag-question-target="pieces"></i></div>
        <p data-bag-question-target="here" data-words="%bag% is here already." hidden></p>
        <div data-bag-question-target="again" data-words="You solved %bag% already." hidden><p data-bag-question-target="againWords"></p></div>
        <input type="radio" name="bag" value="new" data-bag-question-target="new" data-action="bag-question#show">
    </div>
    <div class="d-none" data-bag-question-target="newFields">
        <input name="bag_label" data-bag-question-target="label" data-action="change->bag-question#labelled"><input name="bag_pieces" value="3 000">
    </div>`;

document.body.innerHTML = `
    <form>
        <div id="chosen"><div id="card" data-controller="bag-question">${question(WHOLE)}</div></div>
        <input data-time-form-autocomplete-target="puzzle" value="${WHOLE}">
        <div id="picker" data-controller="bag-question" data-bag-question-url-value="/en/bag-question/__PUZZLE__" data-bag-question-min-pieces-value="6000"></div>
        <label for="form_finishedPuzzlesPhoto"><span class="field-label-text">Photo</span> <span class="field-optional">optional</span></label>
        <p data-bag-photo hidden>The finished puzzle becomes the bag's picture for all.</p>
    </form>`;

const asked = [];
globalThis.fetch = async (url) => {
    asked.push(url);

    return { status: 200, text: async () => question(url.split('/').pop()) };
};

const application = new Application(document.documentElement);
application.handleError = (error) => { throw error; };
await application.start();
application.register('bag-question', BagQuestionController);

const form = document.querySelector('form');
const soon = () => new Promise((resolve) => { setTimeout(resolve, 5); });
const find = (selector) => form.querySelector(selector);
const target = (name) => find(`[data-bag-question-target="${name}"]`);
const state = () => ({
    bag: pickedBag(form),
    pieces: piecesOfPickedBag(form),
    row: target('row').hidden ? null : [target('name').textContent, target('pieces').textContent, target('image').getAttribute('src')],
    again: target('again').hidden ? null : target('againWords').textContent,
    here: target('here').hidden ? null : target('here').textContent,
    newFields: !target('newFields').classList.contains('d-none'),
    photoNeeded: find('label[for$="_finishedPuzzlesPhoto"]').classList.contains('required'),
    photoWords: !find('[data-bag-photo]').hidden,
    mistake: find('.invalid-feedback') !== null,
});
const pick = (name, value) => { find(`[name="${name}"][value="${value}"]`).click(); return state(); };
const puzzle = async (id, piecesCount) => {
    find('[data-time-form-autocomplete-target="puzzle"]').value = id;
    form.dispatchEvent(new CustomEvent('ppm:piecesCountUpdated', { detail: { piecesCount } }));
    await soon();

    return [...form.querySelectorAll('[name="bag_of"]')].map((input) => [input.parentElement.id, input.value === id]);
};

await soon();
const facts = { start: state() };
facts.oneBag = pick('bag_answer', 'bag');
facts.solvedBag = pick('bag', 'id-a');
facts.newBag = pick('bag', 'new');
// A refused form comes back like this: the empty place connects last
application.getControllerForElementAndIdentifier(find('#picker'), 'bag-question').show();
facts.newBagWithTheOtherPlace = state();
target('label').value = 'bag c';
target('label').dispatchEvent(new Event('change', { bubbles: true }));
facts.typedKnown = state();
pick('bag', 'new');
facts.whole = pick('bag_answer', 'whole');

facts.samePuzzle = await puzzle(WHOLE, 9000);
// "Change": the list takes the card's place and says the same puzzle, with what was answered
pick('bag_answer', 'bag');
pick('bag', 'new');
target('label').value = 'G';
find('#chosen').classList.add('hidden');
facts.changeOpened = await puzzle(WHOLE, 9000);
facts.answerCameAlong = [state(), target('label').value, form.querySelectorAll('[name="bag_answer"]').length];
facts.askedSoFar = asked.length;
facts.tappedThere = pick('bag', 'id-c');
facts.saidAgain = await puzzle(WHOLE, 9000);
facts.smallPuzzle = await puzzle(OTHER, 1000);
facts.bigPuzzle = await puzzle(OTHER, 9000);
facts.firstPuzzleAgain = await puzzle(WHOLE, 9000);
facts.noPuzzle = await puzzle('', null);
facts.asked = asked;

console.log(JSON.stringify(facts));
window.close();
