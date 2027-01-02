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
        <div class="field"><input type="hidden" data-time-form-autocomplete-target="puzzle" value="${WHOLE}"></div>
        <div id="picker" data-controller="bag-question" data-bag-question-url-value="/en/bag-question/__PUZZLE__" data-bag-question-min-pieces-value="6000"></div>
        <input id="hours">
        <label for="form_finishedPuzzlesPhoto"><span class="field-label-text">Photo</span> <span class="field-optional">optional</span></label>
        <p data-bag-photo hidden>The finished puzzle becomes the bag's picture for all.</p>
    </form>`;

const asked = [];
/** What happens while the question is asked for */
let onTheWay = async () => {};
globalThis.fetch = async (url) => {
    asked.push(url);

    await onTheWay();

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
const puzzle = async (id, piecesCount, chosen = true) => {
    find('[data-time-form-autocomplete-target="puzzle"]').value = id;
    form.dispatchEvent(new CustomEvent('ppm:piecesCountUpdated', { detail: { piecesCount, chosen } }));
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
facts.asked = [...asked];

// --- The question is brought into sight once after a choice, when it is not there. Frames are drawn by hand, the page is 800 px
// high under a header of 100: the puzzle's field begins at `page.field`, the question 120 px below it, its answers 90 px more.
const page = { field: 0, moves: [] };
const frames = new Map();
let drawn = 0;
let clock = 0;
window.requestAnimationFrame = (look) => { frames.set(++drawn, look); return drawn; };
window.cancelAnimationFrame = (frame) => frames.delete(frame);
const draw = (ms, each = () => {}) => {
    for (const until = clock + ms; clock < until;) {
        clock += 50;
        each();
        const looks = [...frames.values()];
        frames.clear();
        looks.forEach((look) => look(clock));
    }
};
Object.defineProperty(document, 'scrollingElement', { value: document.documentElement });
document.documentElement.style.setProperty('--header-height', '100px');
window.innerHeight = 800;
const box = (top, height) => ({ top, bottom: top + height, height });
Element.prototype.getBoundingClientRect = function () {
    return this.matches('.field') ? box(page.field, 100) : (this.matches('#picker') ? box(page.field + 120, 300) : box(page.field + 180, 30));
};
Element.prototype.scrollIntoView = function () { page.moves.push(this.id || this.className); page.field = 116; };
const big = (id, chosen = true) => puzzle(id, 9000, chosen);
/** Another puzzle is chosen with its field at this height: what was brought up, and when */
// An event of a person, `after` ms from the choice: jsdom's own times are no times of this clock
let now = 1000;
window.performance.now = () => now;
const person = (name, after, touches = 0) => window.dispatchEvent(Object.defineProperties(new Event(name), { timeStamp: { value: now + after }, touches: { value: { length: touches } } }));
const choose = async (field, { chosen = true, during = async () => {}, before = () => {}, each = () => {} } = {}) => {
    await puzzle('', null);
    onTheWay = during;
    Object.assign(page, { field, moves: [] });
    await big(OTHER, chosen);
    before();
    draw(1000, each);

    return page.moves;
};

facts.sight = {
    above: await choose(-400),
    below: await choose(700),
    inSight: await choose(300),
    answersUnderTheEnd: await choose(600),
    byTheList: await choose(-400, { chosen: false }),
};
await choose(-400);
page.field = -400;
await big(OTHER);
draw(1000);
facts.sight.saidAgain = page.moves;
find('#hours').focus();
facts.sight.whileTyping = await choose(-400);
find('#hours').blur();
facts.sight.takenByHand = await choose(-400, { before: () => person('wheel', 300) });
// The answer comes late: the page was scrolled before it, or the finger still rests on it
facts.sight.takenBeforeTheAnswer = await choose(-400, { during: async () => { person('touchstart', 80, 1); person('touchend', 200); } });
facts.sight.fingerRestsOnIt = await choose(-400, { during: async () => person('touchstart', 80, 1) });
person('touchend', 0);
// The tap that chose, told only after the choice, and a finger that was there before it: once it is gone
facts.sight.theTapItself = await choose(-400, { during: async () => { person('touchstart', -20, 1); person('pointerdown', -20); person('touchend', -5); } });
let held = 0;
let movedUnderIt = 0;
facts.sight.fingerFromBefore = await choose(-400, {
    during: async () => person('touchstart', -20, 1),
    each: () => { held += 1; movedUnderIt = held <= 10 ? page.moves.length : movedUnderIt; held === 10 && person('touchend', 500); },
});
facts.sight.movedUnderTheFinger = movedUnderIt;
// The keyboard leaves and the page goes back: seen for a moment, and then not
let goesBack = 0;
facts.sight.pageStillMoves = await choose(300, { each: () => { goesBack += 1; page.field = goesBack <= 4 ? 300 - goesBack * 150 : page.field; } });
// The puzzle and its question do not fit together (large letters): the question goes first
window.innerHeight = 320;
facts.sight.littleRoom = await choose(-400);

console.log(JSON.stringify(facts));
window.close();
