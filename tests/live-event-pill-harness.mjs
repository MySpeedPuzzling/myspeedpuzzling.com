// Runs assets/live_event_when.js over the shared case table (tests/fixtures/live-event-when-cases.json - the PHP twin
// runs the same file) and the real assets/controllers/live_event_pill_controller.js (with the real @hotwired/stimulus)
// in jsdom for tests/LiveEventPillScriptTest.php: the server's words stay, the next timer is set for the round's start
// second, and at that second the pill says Live with the pulsing dot - a fake clock and captured timers, no real waits.
// One object of observed facts is printed.
//
// By hand: node tests/live-event-pill-harness.mjs

import { createRequire, registerHooks } from 'node:module';
import { readFileSync } from 'node:fs';
import path from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const here = path.dirname(fileURLToPath(import.meta.url));

const stimulusUrl = pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href;

registerHooks({
    resolve(specifier, context, nextResolve) {
        if (specifier === '@hotwired/stimulus') {
            return { url: stimulusUrl, format: 'module', shortCircuit: true };
        }

        return nextResolve(specifier, context);
    },
});

const dom = new JSDOM('<!doctype html><html lang="en"><body></body></html>', { url: 'https://example.test/en/faq', pretendToBeVisual: true });
const { window } = dom;

for (const name of ['window', 'document', 'MutationObserver', 'Element', 'HTMLElement', 'Node', 'Event', 'CustomEvent', 'MouseEvent', 'KeyboardEvent']) {
    globalThis[name] = name === 'window' ? window : window[name];
}

// The clock and the timers are ours
let nowMs = 1_800_000_000_000;
Date.now = () => nowMs;
const timers = [];
window.setTimeout = (callback, delay) => {
    timers.push({ callback, delay });

    return timers.length;
};
window.clearTimeout = () => {};

const { Application } = await import(stimulusUrl);
const { whenOf, manyOf } = await import('../assets/live_event_when.js');
const { default: PillController } = await import('../assets/controllers/live_event_pill_controller.js');

const facts = { one: {}, many: {} };
const cases = JSON.parse(readFileSync(path.join(here, 'fixtures/live-event-when-cases.json'), 'utf8'));
const flat = (when) => [when.state, when.key, when.hours, when.minutes, when.nextStart];
cases.one.forEach((testCase) => {
    facts.one[testCase.name] = flat(whenOf(testCase.windows, testCase.at));
});
cases.many.forEach((testCase) => {
    facts.many[testCase.name] = flat(manyOf(testCase.events.map((windows) => whenOf(windows, testCase.at)), testCase.at));
});

const application = Application.start(window.document.documentElement);
application.register('live-event-pill', PillController);

const settle = () => new Promise((resolve) => { globalThis.setTimeout(resolve, 20); });

const texts = {
    starting: 'starting',
    in_minutes: 'in %minutes% min',
    in_hours_minutes: 'in %hours% h %minutes% min',
    in_hours: 'in %hours% h',
    live: 'Live',
    next_in_minutes: 'next in %minutes% min',
    next_in_hours_minutes: 'next in %hours% h %minutes% min',
    next_in_hours: 'next in %hours% h',
    today: 'Today',
    many_live: 'Live · 2 events',
    many_next: '2 events · %when%',
    many_today: '2 events today',
};
const now = () => Math.floor(nowMs / 1000);
const start = now() + 25 * 60;

// The server's texts for that start: the browser only picks one (the round's zone named when the viewer's clock differs)
const starts = JSON.stringify([[start, 'Europe/Prague', 'starts at 18:00', 'starts at 18:00 (Czechia Time)']]);
const goneAt = start + 3600 + 600;
const onePill = (viewerZone) => `<div class="live-event-pill" data-controller="live-event-pill" data-live-event-pill-texts-value='${JSON.stringify(texts)}' data-live-event-pill-viewer-zone-value="${viewerZone}">`
    + `<a class="live-event-pill-link" href="/en/events/x" data-live-event-pill-target="event" data-windows="[[${start},${start + 3600}]]" data-starts='${starts}' data-gone-at="${goneAt}" data-label="X is on today" data-role-word="">`
    + '<span class="live-dot is-upcoming" data-role="dot"></span><span class="live-event-pill-text"><span class="live-event-pill-name">X</span>'
    + '<span class="live-event-pill-when" data-role="when">in 25 min</span></span></a></div>';

// A viewer in New York is told whose 18:00 it is
window.document.body.innerHTML = onePill('America/New_York');
await settle();
facts.elsewhere = { title: window.document.querySelector('[data-role="when"]').title };

// One event, its round in 25 minutes - as the server rendered it, for a viewer in Prague
window.document.body.innerHTML = onePill('Europe/Prague');
await settle();
const pill = window.document.querySelector('.live-event-pill');
const link = pill.querySelector('a');
const words = () => link.querySelector('[data-role="when"]').textContent;
const dot = () => [...link.querySelector('[data-role="dot"]').classList].filter((name) => name.startsWith('is-'));

facts.connected = { words: words(), dot: dot(), nextTimerMs: timers.at(-1)?.delay, title: link.querySelector('[data-role="when"]').title, aria: link.getAttribute('aria-label') };

// 30 s later: still counting down
nowMs += 30_000;
timers.at(-1).callback();
facts.halfAMinuteLater = { words: words(), dot: dot() };

// One second before the start, then the start second itself: the timer was set for it
nowMs = (start - 1) * 1000;
timers.at(-1).callback();
facts.aSecondBefore = { words: words(), dot: dot(), nextTimerMs: timers.at(-1).delay };
nowMs = start * 1000 + 50;
timers.at(-1).callback();
facts.atTheStart = { words: words(), dot: dot(), aria: link.getAttribute('aria-label') };

// The phone slept through the round's end: shown again, told at once - no timer needed
nowMs = (start + 3600 + 5) * 1000;
const timersBefore = timers.length;
window.document.dispatchEvent(new window.Event('visibilitychange'));
facts.shownAgain = { words: words(), dot: dot(), toldAtOnce: timers.length > timersBefore, hidden: pill.hidden };

// Its day is over (data-gone-at): the pill goes
nowMs = goneAt * 1000;
timers.at(-1).callback();
facts.gone = { hidden: pill.hidden };

// Several events: the button's words follow the soonest, then Live
const second = now() + 6 * 3600;
window.document.body.innerHTML = `<div class="live-event-pill dropup" data-controller="live-event-pill" data-live-event-pill-texts-value='${JSON.stringify(texts)}'>`
    + '<button type="button" class="live-event-pill-link"><span class="live-dot is-today" data-live-event-pill-target="manyDot"></span><span class="live-event-pill-name" data-live-event-pill-target="manyText">2 events today</span></button>'
    + `<a data-live-event-pill-target="event" data-windows="[[${now() + 40 * 60},${now() + 100 * 60}]]" data-gone-at="${now() + 110 * 60}"><span class="live-dot" data-role="dot"></span><span data-role="when"></span></a>`
    + `<a data-live-event-pill-target="event" data-windows="[[${second},${second + 3600}]]"><span class="live-dot" data-role="dot"></span><span data-role="when"></span></a></div>`;
await settle();
const many = () => window.document.querySelector('[data-live-event-pill-target="manyText"]').textContent;
const rows = () => [...window.document.querySelectorAll('[data-role="when"]')].map((element) => element.textContent);
facts.manyPill = { connected: { label: many(), rows: rows() } };
nowMs += 40 * 60 * 1000;
timers.at(-1).callback();
facts.manyPill.whenOneStarts = { label: many(), rows: rows() };
// The first one's live window past midnight ended (its data-gone-at): its row goes, the pill stays for the other
nowMs += 70 * 60 * 1000;
timers.at(-1).callback();
const events = [...window.document.querySelectorAll('[data-live-event-pill-target="event"]')];
facts.manyPill.whenOneIsGone = { hidden: events.map((element) => element.hidden), pillHidden: window.document.querySelector('.live-event-pill').hidden, label: many() };

process.stdout.write(JSON.stringify(facts));
process.exit(0);
