// Short words are kept on the device until they are sent (assets/controllers/kept_words_controller.js and
// assets/kept_words.js with the real comment controller, real Stimulus in jsdom) for tests/KeptWordsScriptTest.php. Every
// "page" is a new document with the storage and the cookie of the one before - Back, a pull down, another profile and
// Back. Prints the observed facts as JSON.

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

const stored = new Map();
const storage = new Proxy({
    getItem: (key) => stored.get(key) ?? null,
    setItem: (key, value) => {
        if (full) {
            throw new Error('QuotaExceededError');
        }
        stored.set(key, String(value));
    },
    removeItem: (key) => stored.delete(key),
}, { ownKeys: () => [...stored.keys()], getOwnPropertyDescriptor: () => ({ enumerable: true, configurable: true }) });

let full = false;
let cookie = '';
let ahead = 0;
let window = null;
let application = null;
const realNow = Date.now;
Date.now = () => realNow() + ahead;

const { Application } = await import('@hotwired/stimulus');
const { default: KeptWords } = await import('../assets/controllers/kept_words_controller.js');
const { default: ResultComments } = await import('../assets/controllers/result_comments_controller.js');
const { default: FeedbackScreenshots } = await import('../assets/controllers/feedback_screenshots_controller.js');
const { default: PuzzleQaForm } = await import('../assets/controllers/puzzle_qa_form_controller.js');
const { installKeptWords } = await import('../assets/kept_words.js');

const tick = () => new Promise((resolve) => setTimeout(resolve, 5));

// As result_comments/_composer.html.twig renders it, below a comment one can answer
const composer = (player, text) => `<section data-controller="result-comments"><button class="rc-reply" data-parent="c1" data-name="Ada" data-action="result-comments#reply">Reply</button>
    <form method="post" action="/en/result/r1/comments" data-result-comments-target="form"><input type="hidden" name="parent" value="" data-result-comments-target="parent">
    <div class="d-none" data-result-comments-target="replying"><span data-result-comments-target="replyingName" data-template="Replying to __NAME__"></span><button type="button" id="cancel" data-action="result-comments#cancelReply">x</button></div>
    <textarea name="text" data-result-comments-target="field" data-controller="kept-words" data-kept-words-player-value="${player}" data-kept-words-place-value="result-r1" data-kept-words-also-value="[&quot;parent&quot;]"
        data-action="input->result-comments#input kept-words:back->result-comments#wordsBack">${text}</textarea><button data-result-comments-target="submit" disabled>Send</button></form></section>`;
const chat = (player, place) => `<form method="post" action="/chat"><textarea name="message" data-controller="kept-words" data-kept-words-player-value="${player}" data-kept-words-place-value="${place}"></textarea></form>`;
// _feedback_message.html.twig and _feedback_screenshots.html.twig; `kept` = a picture the server kept with a refused message
const feedback = (page, { text = '', kept = '' } = {}) => `<form method="post" action="/en/feedback"><textarea name="feedback_form[message]" data-controller="kept-words" data-kept-words-player-value="ada" data-kept-words-place-value="feedback"
        data-kept-words-also-value="[&quot;feedback_form[url]&quot;,&quot;had_screenshots&quot;]">${text}</textarea><input type="hidden" name="feedback_form[url]" value="${page}">
    <div data-controller="feedback-screenshots" data-feedback-screenshots-max-value="3"><ul data-feedback-screenshots-target="list">${kept}</ul><input type="hidden" name="had_screenshots" value="" data-feedback-screenshots-target="had">
    <p id="again" hidden data-feedback-screenshots-target="again">Please add them again</p><input type="file" data-feedback-screenshots-target="input" data-action="change->feedback-screenshots#picked">
    <button type="button" data-feedback-screenshots-target="addButton">Add</button><p data-feedback-screenshots-target="error"></p></div></form>`;

async function open(body, { viewer = null } = {}) {
    application?.stop();
    window?.close();
    const meta = viewer === null ? '' : `<meta name="msp-native-auth" data-msp-viewer="${viewer}">`;
    window = new JSDOM(`<!doctype html><html><head>${meta}</head><body>${body}</body></html>`, { url: 'https://msp.test/en/result/r1', pretendToBeVisual: true }).window;
    Object.defineProperty(window, 'localStorage', { value: storage });
    if (cookie !== '') {
        window.document.cookie = cookie;
    }
    for (const name of ['window', 'document', 'MutationObserver', 'Element', 'HTMLElement', 'HTMLInputElement', 'Node', 'Event', 'CustomEvent', 'KeyboardEvent', 'MouseEvent']) {
        Object.defineProperty(globalThis, name, { value: name === 'window' ? window : window[name], configurable: true, writable: true });
    }
    globalThis.getComputedStyle = window.getComputedStyle.bind(window);
    globalThis.CSS = { escape: (value) => String(value) };
    installKeptWords();
    application = new Application(window.document.documentElement);
    application.handleError = (error) => { throw error; };
    // Before the words are back, as on a page: its counter hears of them by the event only
    application.register('puzzle-qa-form', PuzzleQaForm);
    application.register('kept-words', KeptWords);
    application.register('result-comments', ResultComments);
    application.register('feedback-screenshots', FeedbackScreenshots);
    await application.start();
    await tick();
    window.document.dispatchEvent(new window.CustomEvent('turbo:load'));
}

const $ = (selector) => window.document.querySelector(selector);
const type = (text) => {
    $('textarea').value = text;
    $('textarea').dispatchEvent(new window.Event('input', { bubbles: true }));
};
const words = () => $('textarea').value;
const look = () => ({ words: words(), parent: $('[name=parent]').value, chip: $('[data-result-comments-target=replying]').classList.contains('d-none') ? '' : $('[data-result-comments-target=replyingName]').textContent, send: !$('[data-result-comments-target=submit]').disabled });
const send = (success = null) => {
    // Turbo takes the form over and prevents the browser's own way, higher up in the page
    window.document.addEventListener('submit', (event) => event.preventDefault(), { once: true });
    $('form').dispatchEvent(new window.Event('submit', { bubbles: true, cancelable: true }));
    if (success !== null) {
        $('form').dispatchEvent(new window.CustomEvent('turbo:submit-end', { bubbles: true, detail: { success } }));
    }
};
const fresh = async (body = composer('ada', ''), options = {}) => {
    stored.clear();
    cookie = '';
    ahead = 0;
    full = false;
    await open(body, options);
};
const facts = {};

await fresh();
type('Lovely puzzle, was the sky');
await open('<p>a profile</p>');
await open(composer('ada', ''));
facts.back = look();
type('');
await open(composer('ada', ''));
facts.emptied = look();

await fresh();
type('Thank you');
$('.rc-reply').click();
await open(composer('ada', ''));
facts.reply = look();
$('#cancel').click();
await open(composer('ada', ''));
facts.replyTakenBack = look();

for (const [name, answer] of [['sent', true], ['refused', false], ['noAnswer', null]]) {
    await fresh();
    type('Once is enough');
    send(answer);
    await open(composer('ada', ''));
    facts[name] = words();
}

await fresh();
type('What I typed');
await open(composer('ada', 'What the server sent back'));
facts.serverWins = words();

// Two fields of one form (a feature request, an artist's page) and a form about something else on the same page
const several = (reported, player = 'ada') => `<form id="request" method="post" action="/en/feature-requests/new">
    <input name="title" data-controller="kept-words" data-kept-words-player-value="${player}" data-kept-words-place-value="new-request-title">
    <textarea name="description" data-controller="kept-words" data-kept-words-player-value="${player}" data-kept-words-place-value="new-request-description"></textarea></form>
    <form method="post" action="/en/report"><textarea name="details" data-controller="kept-words" data-kept-words-player-value="${player}" data-kept-words-place-value="report-${reported}"></textarea></form>`;
const typeInto = (name, text) => {
    $(`[name=${name}]`).value = text;
    $(`[name=${name}]`).dispatchEvent(new window.Event('input', { bubbles: true }));
};
const all = () => ['title', 'description', 'details'].map((name) => $(`[name=${name}]`).value);
await fresh(several('player-p1'));
typeInto('title', 'Dark puzzles');
await open(several('player-p1'));
facts.onlyTheTitle = all();
typeInto('description', 'I sort at night');
typeInto('details', 'Rude words');
await open(several('result-r1'));
facts.anotherThing = all();
send(true);
await open(several('player-p1'));
facts.oneFormSent = all();
// A report holds words about somebody else: nothing of it for another account, nothing left once that account was here
await open(several('player-p1', 'ben'));
facts.reportAnotherAccount = { fields: all(), left: stored.size };
await open(several('player-p1'));
facts.reportBackToTheFirst = all();
typeInto('details', 'Rude words');
cookie = 'msp_signed_out=1800000000';
await open('<p>signed out</p>');
facts.reportSignedOutWeb = stored.size;
await open(several('player-p1'));
facts.reportSignedInAgain = all();
await fresh(several('player-p1'), { viewer: 'ada:member' });
typeInto('details', 'Rude words');
await open('<p>signed out</p>', { viewer: '' });
facts.reportSignedOutApp = stored.size;

await fresh();
type('Not for others');
await open(composer('ben', ''));
facts.anotherAccount = { words: words(), left: stored.size };
await open(composer('ada', ''));
facts.backToTheFirst = words();

await fresh();
type('Before the sign-out');
cookie = 'msp_signed_out=1800000000';
await open('<p>signed out</p>');
facts.signedOutWeb = stored.size;
await open(composer('ada', ''));
type('After it');
await open(composer('ada', ''));
facts.afterTheSignOut = words();

await fresh(composer('ada', ''), { viewer: 'ada:member' });
type('In the app');
await open('<p>another page</p>', { viewer: 'ada' });
facts.appSameAccount = stored.size;
await open('<p>signed out</p>', { viewer: '' });
facts.appSignedOut = stored.size;

await fresh();
type('Yesterday');
ahead = 23 * 60 * 60 * 1000;
await open(composer('ada', ''));
facts.sameDay = words();
ahead = 25 * 60 * 60 * 1000;
await open('<p>any page</p>');
facts.afterADay = stored.size;

await fresh(chat('ada', 'chat-1'));
type('For the first');
await open(chat('ada', 'chat-2'));
facts.otherChat = words();
await open(chat('ada', 'chat-1'));
facts.sameChat = words();

// A first message that was refused, the two have a conversation: the words go on in that one. They cannot be sent
// again, so they stand there without a form and read-only (_first_message_refused_body.html.twig)
const refusedAt = (text) => `<div class="field"><textarea id="message" readonly data-controller="kept-words" data-kept-words-player-value="ada" data-kept-words-place-value="chat-1" data-kept-words-refused-at-value="first-bob">${text}</textarea></div>`;
await fresh(chat('ada', 'first-bob'));
type('Is it complete?');
await open(refusedAt('Is it complete?'));
facts.refusedForm = words();
// As Turbo keeps the page for Back
const leftPage = window.document.body.innerHTML;
await open(chat('ada', 'chat-1'));
facts.goesOnThere = words();
send(true);
await open(leftPage);
await open(chat('ada', 'chat-1'));
facts.backAfterSending = words();
await open(chat('ada', 'first-bob'));
facts.firstPlace = words();

const draft = () => ({ words: words(), page: $('[name="feedback_form[url]"]').value, again: !$('#again').hidden });
const pick = async () => {
    Object.defineProperty($('input[type=file]'), 'files', { value: [new File(['x'], 'shot.png', { type: 'image/png' })], configurable: true, writable: true });
    $('input[type=file]').dispatchEvent(new window.Event('change', { bubbles: true }));
    await tick();
};
await fresh(feedback('/en/puzzle'));
type('The filter');
await open(feedback('/en/events'));
facts.feedback = draft();
await pick();
facts.feedbackPicture = draft();
await open(feedback('/en/events'));
facts.feedbackPictureGone = draft();
await open(feedback('/en/events'));
facts.feedbackStillGone = draft();
await pick();
$('[data-feedback-screenshots-target=item] button').click();
await open(feedback('/en/events'));
facts.feedbackPictureTakenOut = draft();
send(true);
await open(feedback('/en/events'));
facts.feedbackSent = draft();
await open(feedback('/en/events', { text: 'Refused', kept: '<li data-feedback-screenshots-target="item"></li>' }));
type('Refused, and more');
facts.feedbackRefused = draft();
await open(feedback('/en/events'));
facts.feedbackRefusedLeft = draft();
await fresh(feedback('/en/puzzle'));
type('Its picture is still on its way');
pick();
send();
facts.feedbackWaiting = { left: stored.size };
await new Promise((resolve) => setTimeout(resolve, 50));
facts.feedbackWaited = { left: stored.size };

await fresh();
full = true;
type('No room');
facts.noStorage = look();

// A question about a puzzle (puzzle_qa/_form_body.html.twig): its counter knows the words that came back
const question = (player, puzzle) => `<form method="post" action="/en/puzzle/${puzzle}/questions/ask" data-controller="puzzle-qa-form" data-puzzle-qa-form-max-value="20">
    <textarea name="text" data-controller="kept-words" data-kept-words-player-value="${player}" data-kept-words-place-value="qa-question-${puzzle}" data-puzzle-qa-form-target="field"
        data-action="input->puzzle-qa-form#update kept-words:back->puzzle-qa-form#update"></textarea><div id="counter" data-puzzle-qa-form-target="counter"></div></form>`;
const asked = () => ({ words: words(), counter: $('#counter').textContent });
await fresh(question('ada', 'p1'));
type('Is the sky all one?');
await open(question('ada', 'p1'));
facts.question = asked();
await open(question('ada', 'p2'));
facts.questionOtherPuzzle = asked();
cookie = 'msp_signed_out=1800000000';
await open('<p>signed out</p>');
facts.questionSignedOut = stored.size;

// A solve on a private puzzle (unlisted_puzzles/solve.html.twig): its time starts at 0, its day at today, a tick box at no
const solve = ({ day = '02.01.2027', today = day, hours = '0', refused = false } = {}) => {
    const kept = (name, fresh = null) => `data-controller="kept-words" data-kept-words-player-value="ada" data-kept-words-place-value="solve-${name}"`
        + (fresh === null ? '' : ` data-kept-words-fresh-value="${fresh}"`) + (refused ? ` data-kept-words-refused-at-value="solve-${name}"` : '');

    return `<form method="post" action="/solve"><input type="number" name="hours" value="${hours}" ${kept('hours', '0')}><input type="number" name="minutes" value="0" ${kept('minutes', '0')}>
        <input name="day" value="${day}" ${kept('day', refused ? null : today)} data-kept-words-with-the-rest-value="true"><input type="checkbox" name="first" value="1" ${kept('first')}></form>`;
};
const solved = () => [...['hours', 'minutes', 'day'].map((name) => $(`[name=${name}]`).value), $('[name=first]').checked];
const tickFirst = (checked) => {
    $('[name=first]').checked = checked;
    $('[name=first]').dispatchEvent(new window.Event('input', { bubbles: true }));
};
await fresh(solve());
typeInto('hours', '1');
typeInto('day', '31.12.2026');
tickFirst(true);
await open('<p>the puzzle</p>');
await open(solve());
facts.solve = solved();
typeInto('hours', '0');
typeInto('day', '02.01.2027');
tickFirst(false);
facts.solveAsFresh = stored.size;
await open(solve());
facts.solveUntouched = solved();
typeInto('hours', '2');
await open(solve({ hours: '3' }));
facts.solveServerWins = solved();
await fresh(solve({ hours: '4', day: '30.12.2026', refused: true }));
await open(solve());
facts.solveRefusedAndLeft = solved();
typeInto('minutes', '5');
send(true);
await open(solve());
facts.solveSaved = { fields: solved(), left: stored.size };
// Typed before midnight, the day untouched, opened again after it
typeInto('hours', '1');
await open(solve({ day: '03.01.2027' }));
facts.solveAfterMidnight = solved();
await fresh(solve());
typeInto('hours', '1');
typeInto('hours', '0');
await open(solve({ day: '03.01.2027' }));
facts.solveNothingTypedAfterMidnight = solved();
// Its calendar was there first
await fresh(solve());
typeInto('day', '31.12.2026');
await open('<p>the puzzle</p>');
await open(solve().replace('data-controller="kept-words" data-kept-words-player-value="ada" data-kept-words-place-value="solve-day"', 'data-kept-words-player-value="ada" data-kept-words-place-value="solve-day"'));
let shownDay = null;
$('[name=day]')._flatpickr = { setDate: (day) => { shownDay = day; } };
$('[name=day]').dataset.controller = 'kept-words';
await tick();
facts.solveCalendarFirst = [solved()[2], shownDay];

console.log(JSON.stringify(facts));
process.exit(0);
