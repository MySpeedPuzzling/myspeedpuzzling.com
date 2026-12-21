// Runs the real assets/controllers/live_event_pill_controller.js (with the real @hotwired/stimulus) in jsdom for
// tests/LiveEventPillScriptTest.php: shown unless put away for the event day, the × puts it away and remembers it, the
// next event day (another key) shows it again, old days are forgotten. Bootstrap is stubbed - no list is open here.
// One object of observed facts is printed.
//
// By hand: node tests/live-event-pill-harness.mjs

import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');

const stimulusUrl = pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href;
const bootstrapStub = 'data:text/javascript,export const Dropdown = { getInstance: () => null };';

registerHooks({
    resolve(specifier, context, nextResolve) {
        if (specifier === '@hotwired/stimulus') {
            return { url: stimulusUrl, format: 'module', shortCircuit: true };
        }

        if (specifier === 'bootstrap') {
            return { url: bootstrapStub, format: 'module', shortCircuit: true };
        }

        return nextResolve(specifier, context);
    },
});

const dom = new JSDOM('<!doctype html><html><body></body></html>', { url: 'https://example.test/en/faq', pretendToBeVisual: true });
const { window } = dom;

for (const name of ['window', 'document', 'MutationObserver', 'Element', 'HTMLElement', 'Node', 'Event', 'CustomEvent', 'MouseEvent', 'KeyboardEvent', 'localStorage']) {
    globalThis[name] = name === 'window' ? window : window[name];
}

const { Application } = await import(stimulusUrl);
const { default: PillController, DISMISSED_STORAGE_KEY } = await import('../assets/controllers/live_event_pill_controller.js');

const application = Application.start(window.document.documentElement);
application.register('live-event-pill', PillController);

const settle = () => new Promise((resolve) => setTimeout(resolve, 20));

// The pill as templates/live_event_pill/_pill.html.twig renders it - only what the controller reads
const render = async (keys) => {
    window.document.body.innerHTML = `<div class="live-event-pill" data-controller="live-event-pill" data-live-event-pill-keys-value='${JSON.stringify(keys)}'>`
        + '<a class="live-event-pill-link" href="/en/events/x">X</a>'
        + '<button type="button" class="live-event-pill-dismiss" data-action="live-event-pill#dismiss">×</button></div>';
    await settle();

    return window.document.querySelector('.live-event-pill');
};
const shown = (pill) => pill.classList.contains('is-ready');
const stored = () => JSON.parse(window.localStorage.getItem(DISMISSED_STORAGE_KEY) || '{}');

const facts = {};
const day1 = 'a1:2026-10-14';
const day2 = 'a1:2026-10-15';
const other = 'b2:2026-10-14';

let pill = await render([day1]);
facts.shownAtFirst = shown(pill);

pill.querySelector('.live-event-pill-dismiss').click();
await settle();
facts.hiddenAfterTheX = !shown(pill);
facts.storedKeys = Object.keys(stored());

// The next page of the same day: never shown, not even for a moment
pill = await render([day1]);
facts.shownOnTheNextPageOfTheDay = shown(pill);

// The next event day has its own key
pill = await render([day2]);
facts.shownOnTheNextEventDay = shown(pill);

// Several events: shown while one of them is not put away; × puts all of today's away
pill = await render([day1, other]);
facts.shownWithAnotherEventToo = shown(pill);
pill.querySelector('.live-event-pill-dismiss').click();
await settle();
facts.storedAfterTheSecondX = Object.keys(stored()).sort();

// A day put away more than 14 days ago is forgotten when the next one is stored
window.localStorage.setItem(DISMISSED_STORAGE_KEY, JSON.stringify({ 'old:2026-09-01': Date.now() - 15 * 24 * 3600 * 1000, [day1]: Date.now() }));
pill = await render([day2]);
pill.querySelector('.live-event-pill-dismiss').click();
await settle();
facts.storedAfterPruning = Object.keys(stored()).sort();

// Broken storage: shown, and × still hides it
window.localStorage.setItem(DISMISSED_STORAGE_KEY, '{not json');
pill = await render([day1]);
facts.shownWithBrokenStorage = shown(pill);

process.stdout.write(JSON.stringify(facts));
process.exit(0);
