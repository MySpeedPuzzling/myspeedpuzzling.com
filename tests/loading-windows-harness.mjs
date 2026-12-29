// What stands in a small window until its content is there (assets/controllers/players_card_controller.js and
// line_up_sheet_controller.js, the real Stimulus in jsdom) for tests/LoadingWindowsScriptTest.php: the shapes at once,
// an error that leaves the window open, a visit for an answer from elsewhere. Prints the observed facts as JSON.

import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';
import { createVirtualClock, installVirtualClock } from './harness-clock.mjs';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const stimulusUrl = pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href;
const bootstrap = 'data:text/javascript,export const Modal = { getOrCreateInstance: () => ({ show() {} }), getInstance: () => null };';

registerHooks({
    resolve(specifier, context, next) {
        if (specifier === '@hotwired/stimulus') return { url: stimulusUrl, format: 'module', shortCircuit: true };
        if (specifier === 'bootstrap') return { url: bootstrap, format: 'module', shortCircuit: true };

        return next(specifier, context);
    },
});

const dom = new JSDOM(`<!doctype html><html><body data-controller="players-card">
    <a id="person" href="/anna" data-player-card="/card/anna">Anna</a>
    <template id="player-card-waiting"><div>shapes</div></template>
    <a id="tier" href="/statistics" data-standing-card="/card/tier">Expert</a>
    <template id="standing-card-waiting"><div>shapes of the tier</div></template>
    <button id="chip" data-controller="line-up-sheet" data-line-up-sheet-url-value="/line-ups" data-action="line-up-sheet#open"></button>
    <div id="line-up-sheet" data-controller="line-up-sheet">
        <turbo-frame id="line-up-chooser" data-line-up-sheet-frame></turbo-frame>
        <template data-line-up-sheet-waiting><div>shapes</div></template>
    </div>
</body></html>`, { url: 'https://msp.test/en/players', pretendToBeVisual: true });
const { window } = dom;
window.matchMedia = () => ({ matches: false });
globalThis.window = window;
for (const name of ['document', 'MutationObserver', 'Element', 'HTMLElement', 'Node', 'Event', 'CustomEvent', 'KeyboardEvent', 'MouseEvent', 'CSS']) {
    globalThis[name] = window[name];
}

const $ = (selector) => window.document.querySelector(selector);
const settle = () => clock.advance(20);
const click = async (selector) => {
    $(selector).dispatchEvent(new window.MouseEvent('click', { bubbles: true, cancelable: true }));
    await settle();
};

const clock = createVirtualClock();
installVirtualClock(clock, [window]);

const { Application } = await import('@hotwired/stimulus');
const application = new Application(window.document.documentElement);
await application.start();
application.register('players-card', (await import('../assets/controllers/players_card_controller.js')).default);
application.register('line-up-sheet', (await import('../assets/controllers/line_up_sheet_controller.js')).default);
await settle();

const visits = [];
const missing = (selector, redirected) => {
    const event = new window.CustomEvent('turbo:frame-missing', {
        bubbles: true,
        cancelable: true,
        detail: { response: { redirected }, visit: () => visits.push(redirected ? 'elsewhere' : 'error') },
    });
    $(selector).dispatchEvent(event);

    return event.defaultPrevented;
};
const card = () => $('#player-card') === null ? null : [$('#player-card').textContent, $('#player-card').getAttribute('src'), $('#player-card').dataset.controller];

const out = { card: [], visits };
await click('#person');
out.card.push(card());
missing('#player-card', false);
out.card.push(card());
// "Try again" is gone by the time its own click arrives at the page: still a tap inside the card
$('#player-card').innerHTML = '<button id="again">Try again</button>';
$('#again').addEventListener('click', () => { $('#player-card').textContent = 'shapes'; });
await click('#again');
out.card.push(card());
missing('#player-card', true);
out.card.push(card());
// Loaded, then Compare answers with a page that is not the card
await click('#person');
$('#player-card').dispatchEvent(new window.CustomEvent('turbo:frame-load', { bubbles: true }));
missing('#player-card', false);
out.card.push(card());
// The line under a profile's tabs has shapes of its own in the same window
await click('#tier');
out.tier = card();

const frame = $('#line-up-chooser');
let reloads = 0;
frame.reload = () => { reloads += 1; };
const sheet = () => [frame.textContent, frame.getAttribute('src'), reloads];
await click('#chip');
out.sheet = [sheet()];
frame.innerHTML = '<p>This did not load.</p>';
await click('#chip');
out.sheet.push(sheet());
frame.innerHTML = '<div class="lu-chooser">Anna and Tom</div>';
await click('#chip');
out.sheet.push(sheet());
out.rowsStay = missing('#line-up-chooser', false);

process.stdout.write(JSON.stringify(out));
process.exit(0);
