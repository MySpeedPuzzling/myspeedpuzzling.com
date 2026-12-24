// Runs the real floating message (assets/controllers/toast_controller.js, assets/floating_message.js) with the real
// Stimulus in jsdom for tests/FloatingMessageTest.php: how long a message stays, what holds it, which one shows when
// several come, and that Back never says it again. The clock is moved by hand. jsdom has no layout: where the message stands
// is seen in a browser only. The kinds' markup (base.html.twig's <template>) on stdin, facts on stdout.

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
const dom = new JSDOM(`<!doctype html><html><body data-controller="toast"><input id="field"><div id="toast-container" data-toast-target="container" data-action="pointerdown->toast#swipeStart"></div><template id="floating-message-template">${kinds}</template></body></html>`, { pretendToBeVisual: true });
const { window } = dom;

for (const name of ['window', 'document', 'MutationObserver', 'Element', 'HTMLElement', 'Node', 'Event', 'CustomEvent', 'MouseEvent', 'KeyboardEvent']) {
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

await tell('Saved');
window.dispatchEvent(new window.Event('pagehide'));
await settle();
facts.left = shown();

console.log(JSON.stringify(facts));
process.exit(0);
