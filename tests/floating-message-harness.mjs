// Runs the real floating message (assets/controllers/toast_controller.js, assets/floating_message.js) with the real
// Stimulus in jsdom for tests/FloatingMessageTest.php: how long a message stays, what holds it, which one shows when
// several come, and that Back never says it again. The clock is moved by hand. jsdom has no layout: where the message stands
// is seen in a browser only, but for the buttons of an open window, which get their place here by hand. The kinds' markup (base.html.twig's <template>) on stdin, the container's own
// actions (base.html.twig) as the argument, facts on stdout.

import { readFileSync } from 'node:fs';
import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const stimulusUrl = pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href;

registerHooks({
    resolve: (specifier, context, next) => (specifier === '@hotwired/stimulus' ? { url: stimulusUrl, format: 'module', shortCircuit: true } : next(specifier, context)),
});

const kinds = readFileSync(0, 'utf8');
const dom = new JSDOM(`<!doctype html><html><body data-controller="toast"><input id="field"><div id="toast-container" data-undo-failed="Not undone" data-toast-target="container" data-action="${process.argv[2]}"></div><template id="floating-message-template">${kinds}</template></body></html>`, { pretendToBeVisual: true });
const { window } = dom;

for (const name of ['window', 'document', 'MutationObserver', 'Element', 'HTMLElement', 'HTMLFormElement', 'Node', 'Event', 'CustomEvent', 'MouseEvent', 'KeyboardEvent']) {
    globalThis[name] = name === 'window' ? window : window[name];
}

globalThis.getComputedStyle = window.getComputedStyle.bind(window);
document.elementsFromPoint = () => [];
window.matchMedia = () => ({ matches: false });

let now = 0;
let timers = [];
Object.defineProperty(globalThis, 'performance', { value: { now: () => now }, configurable: true });
window.setTimeout = (run, wait) => { timers.push({ id: timers.length + now * 1000 + 1, run, at: now + wait }); return timers.at(-1).id; };
window.setInterval = (run, every) => { timers.push({ id: timers.length + now * 1000 + 1, run, at: now + every, every }); return timers.at(-1).id; };
window.clearTimeout = window.clearInterval = (id) => { timers = timers.filter((timer) => timer.id !== id); };

const settle = () => new Promise((resolve) => setTimeout(resolve, 5));
const pass = async (ms) => {
    for (const end = now + ms; now < end;) {
        now += 50;
        timers.filter((timer) => timer.at <= now).forEach((timer) => {
            timers = timer.every ? timers : timers.filter((one) => one !== timer);
            timer.at += timer.every ?? 0;
            timer.run();
        });
        await settle();
    }
};
const shown = () => [...document.querySelectorAll('.floating-message')].map((message) => `${message.dataset.kind}: ${message.querySelector('[data-floating-message-text]').textContent}`);
const tell = async (message, type) => { document.dispatchEvent(new CustomEvent('toast:show', { detail: { message, type } })); await settle(); };
// As the server's stream does it
const append = async (text, action = '') => {
    const message = document.getElementById('floating-message-template').content.firstElementChild.cloneNode(true);
    message.querySelector('[data-floating-message-text]').textContent = text;
    message.insertAdjacentHTML('beforeend', action);
    document.getElementById('toast-container').append(message);
    await settle();
};
const stays = async (limit = 20000) => { const from = now; while (shown().length > 0 && now - from < limit) { await pass(250); } return now - from; };

const { Application } = await import('@hotwired/stimulus');
const { default: ToastController } = await import('../assets/controllers/toast_controller.js');
const { say } = await import('../assets/floating_message.js');
const application = Application.start();
application.register('toast', ToastController);
await settle();

const facts = {};

facts.kinds = {};
for (const type of ['success', 'info', 'warning', 'danger', 'error', undefined]) {
    say('<b>Puzzle</b>', type);
    await settle();
    facts.kinds[type ?? 'none'] = shown();
    await pass(1000);
}
await stays();

await tell('Saved');
facts.short = await stays();

const link = '<div data-floating-message-action><a href="#" data-action="toast#used">Open</a></div>';
await append('Moved', link);
facts.withAction = await stays();

// Drawn by the server and handed over by a Live component (_undo_message.html.twig)
const drawnMessage = document.getElementById('floating-message-template').content.firstElementChild.cloneNode(true);
drawnMessage.querySelector('[data-floating-message-text]').textContent = 'Left the line-up';
drawnMessage.insertAdjacentHTML('beforeend', link);
document.dispatchEvent(new CustomEvent('toast:show', { detail: { html: drawnMessage.outerHTML } }));
await settle();
facts.drawn = [shown(), await stays()];

await append('Moved', link);
document.querySelector('.floating-message a').focus();
await pass(15000);
facts.focused = shown();
document.getElementById('field').focus();
facts.afterFocus = await stays();

await append('Moved', link);
document.querySelector('.floating-message a').click();
await pass(300);
facts.used = shown();

// A finger that moves on sends it away; a mouse pressed on it and let go elsewhere only held it
const pointer = async (target, type, pointerType, clientY) => { target.dispatchEvent(Object.assign(new MouseEvent(type, { bubbles: true, clientY }), { pointerType })); await settle(); };
await tell('Saved');
await pointer(document.querySelector('.floating-message'), 'pointerdown', 'touch', 0);
await pointer(document.querySelector('.floating-message'), 'pointerup', 'touch', 60);
await pass(300);
facts.swiped = shown();
await tell('Saved');
await pointer(document.querySelector('.floating-message'), 'pointerdown', 'mouse', 0);
await pass(8000);
facts.pressed = shown();
await pointer(document.body, 'pointerup', 'mouse', 300);
facts.afterPress = await stays();

// A tap: anywhere on one without an action, never on one with - it might have missed Undo. Marked words are not a tap
// (a mouse, the finger's events are the same; detail 0 = the keys)
const tap = async (selector, detail = 1) => {
    const target = document.querySelector(selector);
    for (const type of detail === 0 ? [] : ['pointerdown', 'pointerup']) {
        await pointer(target, type, 'mouse', 0);
    }
    target.dispatchEvent(new MouseEvent('click', { bubbles: true, detail }));
    await pass(300);
};
await tell('Saved');
await tap('[data-floating-message-text]');
facts.tapped = [shown()];
await append('Moved', link);
await tap('[data-floating-message-text]');
facts.tapped.push(shown());
await tap('.floating-message-close');
facts.tapped.push(shown());
await tell('Saved');
window.getSelection().selectAllChildren(document.querySelector('[data-floating-message-text]'));
await tap('[data-floating-message-text]');
facts.tapped.push(shown());
window.getSelection().removeAllRanges();
await tap('.floating-message-close .bi');
facts.tapped.push(shown());
// The pages of online events: as before, a tap only holds it
document.getElementById('toast-container').classList.add('is-as-before');
await tell('Saved');
await tap('[data-floating-message-text]');
facts.tapped.push(shown());
document.getElementById('toast-container').classList.remove('is-as-before');
await stays();

// The × pressed with the keys: the focus goes back to where it was, or to what is on the screen when that is gone
const page = document.body.insertAdjacentElement('beforeend', document.createElement('main'));
page.innerHTML = '<a href="#" id="first">First</a><button id="removed">Remove</button>';
facts.focusAfter = [];
for (const from of ['field', 'removed']) {
    await append('Moved', link);
    document.getElementById(from).focus();
    document.querySelector('.floating-message a').focus();
    document.querySelector('.floating-message-close').focus();
    if (from === 'removed') {
        document.getElementById(from).remove();
    }
    await tap('.floating-message-close', 0);
    facts.focusAfter.push(document.activeElement.id, shown().length);
}
page.remove();

// Longer words, and the same said in Japanese, take longer to read
await tell('The section is hidden. It stays here until you show it again.');
facts.longer = [await stays()];
await tell('セクションを非表示にしました。もう一度表示するまでここに残ります。');
facts.longer.push(await stays());

// Two flash messages of the page itself: put on the screen a moment later, one after the other
for (const text of ['Saved', 'Not moved']) {
    const message = document.getElementById('floating-message-template').content.firstElementChild.cloneNode(true);
    message.querySelector('[data-floating-message-text]').textContent = text;
    message.setAttribute('data-came-with-page', '');
    document.getElementById('toast-container').append(message);
}
await settle();
facts.withPage = [shown()];
await pass(200);
facts.withPage.push(shown());
await pass(6500);
facts.withPage.push(shown());
await stays();

await tell('first');
await pass(1000);
await tell('second');
facts.newer = shown();
await stays();

// Two of one answer: both are read
await append('Saved');
await append('Not moved');
facts.sameAnswer = [shown()];
await pass(6500);
facts.sameAnswer.push(shown());
await stays();

// Two quick taps: the Undo on the screen is the one of the last change
const undo = '<div data-floating-message-action><form></form></div>';
await append('On wishlist', undo);
await append('Off wishlist', undo);
facts.undoes = [shown()];
await stays();
facts.undoes.push(shown());
await append('On wishlist', undo);
document.querySelector('.floating-message form').setAttribute('aria-busy', 'true');
await pass(15000);
facts.undoes.push(shown());
document.querySelector('.floating-message form').removeAttribute('aria-busy');
await stays();

// An Undo that is refused: the error page never takes the page's place, and it is said. A switch of the puzzle page says it itself
facts.refused = [];
for (const attributes of ['data-undo', 'data-undo data-puzzle-toggle="wish"']) {
    for (const succeeded of [false, true]) {
        await append('Off wishlist', `<div data-floating-message-action><form ${attributes} data-action="turbo:submit-end->toast#used"></form></div>`);
        const form = document.querySelector('.floating-message form');
        const answer = new CustomEvent('turbo:before-fetch-response', { bubbles: true, cancelable: true, detail: { fetchResponse: { succeeded } } });
        form.dispatchEvent(answer);
        form.dispatchEvent(new CustomEvent('turbo:submit-end', { bubbles: true, detail: { success: succeeded } }));
        await pass(700);
        facts.refused.push([answer.defaultPrevented, shown()]);
        await stays();
    }
}

// It stands in an open dialog and is back on the page the moment that closes, not at the next look (jsdom knows no :modal)
const dialog = document.createElement('dialog');
const matches = dialog.matches.bind(dialog);
dialog.matches = (selector) => (selector === ':modal' ? dialog.open : matches(selector));
document.body.append(dialog);
const place = () => { const message = document.querySelector('.floating-message'); return `${message.closest('dialog') ? 'dialog' : 'page'}, ${message.style.animation === 'none' ? 'still' : 'fades in'}`; };
dialog.setAttribute('open', '');
await tell('Saved');
facts.dialog = [place()];
dialog.removeAttribute('open');
dialog.dispatchEvent(new window.Event('close'));
facts.dialog.push(place());
await settle();
facts.dialog.push(shown());
facts.afterDialog = await stays();
dialog.dispatchEvent(new window.Event('close'));

// What opens after it lies over it: its time stands still, and then it is there for 4 s at least
const container = document.getElementById('toast-container');
const open = (html) => { document.body.insertAdjacentHTML('beforeend', html); return document.body.lastElementChild; };
const bootstrapSays = async (element, name) => { element.dispatchEvent(new CustomEvent(name, { bubbles: true })); await settle(); };
const isUnder = () => container.classList.contains('is-under');
await append('Off wishlist', undo);
const said = document.querySelector('.floating-message');
await pass(9000);
const menu = open('<ul class="dropdown-menu"></ul>');
facts.under = [isUnder()];
menu.classList.add('show');
await bootstrapSays(menu, 'shown.bs.dropdown');
facts.under.push(isUnder());
await pass(60000);
facts.under.push(shown().length, isUnder());
menu.classList.remove('show');
await bootstrapSays(menu, 'hidden.bs.dropdown');
// The same element all the time: a screen reader hears it once
facts.under.push(isUnder(), document.querySelector('.floating-message') === said);
facts.afterMenu = await stays();

// Most of its time left: it keeps that
await append('Off wishlist', undo);
await pass(1000);
const sheet = open('<div class="filter-sheet show"></div>');
await pass(30000);
facts.underSheet = isUnder();
// Gone without closing: the row, the part or the page it stood in was drawn anew
sheet.remove();
facts.afterSheet = await stays();

// Said while the window is open: over it. A menu opened in that window lies over it again
const modal = open('<div class="modal show"></div>');
await tell('Saved');
facts.intoWindow = [isUnder()];
menu.classList.add('show');
await pass(250);
facts.intoWindow.push(isUnder());
// A newer one is the answer to what was just done there
await append('Off wishlist', undo);
facts.intoWindow.push(isUnder(), shown());
menu.remove();
modal.remove();
await stays();

// A question opened later: the message does not move into it
await tell('Saved');
dialog.setAttribute('open', '');
await pass(250);
facts.question = [place(), isUnder()];
dialog.removeAttribute('open');
await pass(250);
facts.question.push(place(), isUnder());
await stays();

// Above the buttons of an open window: how far it goes up on a phone 844 px high, 60 px high itself, at rest 18 px from the end
const boxOf = Element.prototype.getBoundingClientRect;
const at = (top, bottom, left = 0, right = 390) => ({ top, bottom, left, right, width: right - left, height: bottom - top });
const places = new Map([[container, at(826, 826, 12, 378)]]);
Element.prototype.getBoundingClientRect = function () { return places.get(this) ?? boxOf.call(this); };
Object.defineProperties(HTMLElement.prototype, { offsetHeight: { get: () => 60, configurable: true }, offsetWidth: { get: () => 366, configurable: true } });
window.innerHeight = 844;
const lift = () => document.querySelector('.floating-message').style.getPropertyValue('--floating-message-lift') || 'at rest';
const overWindow = async (html, feet, { seen = 844, before = () => {}, after = null } = {}) => {
    window.visualViewport = { scale: 1, height: seen, offsetTop: 0 };
    const opened = open(html);
    const itMatches = opened.matches.bind(opened);
    opened.matches = (selector) => selector !== ':modal' && itMatches(selector);
    opened.querySelectorAll('.modal-footer, .form-end, .filter-sheet-foot').forEach((foot, i) => places.set(foot, feet[i]));
    before();
    await tell('Not sent');
    const lifts = [lift()];
    if (after !== null) {
        await after(opened);
        await pass(250);
        lifts.push(lift());
    }
    opened.remove();
    await stays();
    window.visualViewport = undefined;
    return lifts.join(', then ');
};
const sheet1 = '<div class="modal show"><div class="modal-footer"><div class="form-end"></div></div></div>';
const twoButtons = [at(724, 844), at(736, 832)];
facts.overFeet = {
    foot: await overWindow(sheet1, twoButtons),
    endOfTheForm: await overWindow('<div class="modal show"><div class="modal-body"><div class="form-end"></div></div></div>', [at(736, 832)]),
    filters: await overWindow('<div class="filter-sheet show"><div class="filter-sheet-foot"></div></div>', [at(770, 844)]),
    dialog: await overWindow('<dialog open><div class="modal-footer"></div></dialog>', [at(770, 844)]),
    // The keyboard takes 336 px, the buttons stand above it
    keyboard: await overWindow(sheet1, [at(388, 508), at(400, 496)], { seen: 508 }),
    // The keyboard comes after the message
    keyboardLater: await overWindow(sheet1, twoButtons, { after: () => {
        window.visualViewport.height = 508;
        [...places.keys()].filter((foot) => foot.isConnected && foot !== container).forEach((foot) => places.set(foot, at(388, 508)));
    } }),
    // A window in the middle of a computer's screen ends above it, one beside it is not in the way
    higherUp: await overWindow(sheet1, [at(500, 620), at(512, 608)]),
    beside: await overWindow(sheet1, [at(724, 844, 400, 800), at(736, 832, 400, 800)]),
    // The end of a form on the page itself, and of a window that is closed
    page: await overWindow('<div><div class="form-end"></div></div>', [at(736, 832)]),
    closed: await overWindow('<div class="modal"><div class="modal-footer"></div></div>', [at(724, 844)]),
    noRoom: await overWindow(sheet1, [at(40, 844), at(52, 832)]),
    onlineEvent: await overWindow(sheet1, twoButtons, { before: () => container.classList.add('is-as-before') }),
};
container.classList.remove('is-as-before');
Element.prototype.getBoundingClientRect = boxOf;

await tell('Saved');
window.dispatchEvent(new window.Event('pagehide'));
await settle();
facts.left = shown();

console.log(JSON.stringify(facts));
process.exit(0);
