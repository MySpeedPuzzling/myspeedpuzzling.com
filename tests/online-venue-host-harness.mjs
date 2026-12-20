// The hosts' attendance view (assets/controllers/online_venue_live_controller.js, the real Stimulus in jsdom on a virtual
// clock) for tests/OnlineVenueHostScriptTest.php: a host taps on places of the screen, not on elements - a little layout
// (rows below each other, a removed row pulls the next ones up) says which button is under the finger. Prints what the
// server was told and what the rows said, as JSON.

import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';
import { createVirtualClock, installVirtualClock } from './harness-clock.mjs';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const stimulusUrl = pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href;

registerHooks({
    resolve(specifier, context, nextResolve) {
        if (specifier === '@hotwired/stimulus') {
            return { url: stimulusUrl, format: 'module', shortCircuit: true };
        }

        return nextResolve(specifier, context);
    },
});

const ROW_HEIGHT = 100;
const card = (name) => `<div data-venue-answered="in" tabindex="-1"><p>${name} is in</p><form method="post" action="https://msp.test/undo/${name}"><button type="submit" data-venue-undo>Undo</button></form></div>`;
const row = (name) => `<li data-venue-waiting="${name}">`
    + `<form method="post" action="https://msp.test/answer/${name}"><input type="hidden" name="decision" value="yes"><button type="submit" data-venue-let-in-as="${name}">Let in as ${name}</button></form>`
    + `<form method="post" action="https://msp.test/answer/${name}"><input type="hidden" name="decision" value="no"><button type="submit" data-venue-decline>Don't let in</button></form></li>`;

const dom = new JSDOM('<!doctype html><html><body></body></html>', { url: 'https://msp.test/en/attendance' });
const { window } = dom;
for (const name of ['window', 'document', 'MutationObserver', 'Element', 'HTMLElement', 'HTMLFormElement', 'Node', 'Event', 'CustomEvent', 'MouseEvent', 'KeyboardEvent', 'FormData']) {
    globalThis[name] = name === 'window' ? window : window[name];
}
const clock = createVirtualClock(1_000_000);
installVirtualClock(clock, [window]);
Object.defineProperty(globalThis, 'performance', { value: { now: () => Date.now() }, configurable: true });
Object.defineProperty(window.document, 'visibilityState', { value: 'visible', configurable: true });
window.scrollBy = () => {};

// The layout: a row as high as it was made (the script keeps an answered one at its height), its buttons in a line, Undo far
// to the right of them
const heightOf = (element) => Math.max(element.querySelector('[data-venue-answered]') ? 40 : ROW_HEIGHT, parseFloat(element.style.minHeight) || 0);
window.Element.prototype.getBoundingClientRect = function () {
    const own = this.closest('[data-venue-waiting]');
    const rows = [...window.document.querySelectorAll('[data-venue-waiting]')];
    const top = rows.slice(0, Math.max(0, rows.indexOf(own))).reduce((sum, each) => sum + heightOf(each), 0);

    if (this === own) {
        return { left: 0, top, bottom: top + heightOf(own), height: heightOf(own) };
    }

    const left = this.matches('[data-venue-undo]') ? 300 : (this.matches('[data-venue-decline]') ? 150 : 0);

    return { left, top: top + 50, bottom: top + 80, height: 30 };
};

let waiting = [];
let told = [];
let answerAfterMs = 100;
let changesAt = null;
let reads = [];
globalThis.fetch = window.fetch = async (url, options = {}) => {
    if (options.method !== 'POST') {
        reads.push(Date.now());

        // The server's clock is an hour ahead of this computer's
        return new Response(`<ul${changesAt === null ? '' : ` data-venue-changes-at="${changesAt + 3_600_000}"`}>${waiting.map(row).join('')}</ul>`, { status: 200, headers: { Date: new Date(Date.now() + 3_600_000).toUTCString() } });
    }

    const name = url.split('/').pop();
    const what = url.includes('/undo/') ? 'undo' : options.body.get('decision');
    const read = options.body.getAll('together[]');
    told.push([what, name, ...read].join(' '));
    await new Promise((resolve) => setTimeout(resolve, answerAfterMs));

    if (name === 'Refused') {
        return new Response(JSON.stringify({ level: 'warning', message: 'Somebody here has that name already.', card: null }), { status: 200 });
    }

    // Their pair has finished already: the host reads what that means first
    if (name === 'Paired' && !read.includes('row:finished')) {
        return new Response(JSON.stringify({ level: 'question', title: 'Together?', message: 'Finished already, in 48:12.', yes: 'Yes, together', together: ['row:finished'], card: null }), { status: 200 });
    }

    waiting = waiting.filter((each) => each !== name);

    return new Response(JSON.stringify({ level: 'success', message: `${name} is in`, card: card(name) }), { status: 200 });
};

/** A finger on a place of the screen: the button there gets the tap, whichever it is now */
function tap(x, y) {
    const under = [...window.document.querySelectorAll('button')].find((button) => {
        const { left, top } = button.getBoundingClientRect();

        return x >= left && x < left + 100 && y >= top && y < top + 30;
    });

    if (!under || under.classList.contains('disabled')) {
        return;
    }

    under.dispatchEvent(new window.Event('pointerdown', { bubbles: true }));
    under.dispatchEvent(new window.MouseEvent('click', { bubbles: true, cancelable: true, detail: 1 }));
}

const { Application } = await import('@hotwired/stimulus');
const { default: LiveController } = await import('../assets/controllers/online_venue_live_controller.js');
const application = Application.start(window.document.documentElement);
application.register('online-venue-live', LiveController);
application.register('organizer-confirm', (await import('../assets/controllers/organizer_confirm_controller.js')).default);

// What jsdom lacks of a dialog: `close` comes after the call that closed it, as in a browser
Object.defineProperty(window.HTMLDialogElement.prototype, 'showModal', { configurable: true, value() { this.open = true; } });
Object.defineProperty(window.HTMLDialogElement.prototype, 'close', { configurable: true, value() {
    if (this.open) {
        this.open = false;
        setTimeout(() => this.dispatchEvent(new window.Event('close')), 0);
    }
} });

async function open(names, latency = 100) {
    waiting = names;
    told = [];
    answerAfterMs = latency;
    window.document.body.innerHTML = '';
    await clock.advance(50);
    window.document.body.innerHTML = '<div data-controller="organizer-confirm"><div data-controller="online-venue-live" data-online-venue-live-url-value="https://msp.test/list" data-online-venue-live-topic-value="" data-online-venue-live-hub-value="" data-online-venue-live-failed-value="Not sent" data-action="submit->online-venue-live#answer">'
        + `<div data-online-venue-live-target="list"><ul>${names.map(row).join('')}</ul></div><p data-online-venue-live-target="said"></p></div>`
        + '<dialog data-organizer-confirm-target="dialog" data-action="click->organizer-confirm#backdrop close->organizer-confirm#closed"><h2 data-organizer-confirm-target="title"></h2><p data-organizer-confirm-target="text"></p>'
        + '<button type="button" data-action="organizer-confirm#no">Cancel</button><button type="button" data-action="organizer-confirm#yes" data-organizer-confirm-target="yes"></button></dialog></div>';
    await clock.advance(50);
}

const rows = () => [...window.document.querySelectorAll('[data-venue-waiting]')].map((each) => each.querySelector('[data-venue-answered] p, [data-venue-refused]')?.textContent ?? each.dataset.venueWaiting);
const facts = {};

// The same place tapped twice, whatever the pause and whoever is faster, the server or the finger
facts.doubleTaps = {};
for (const latency of [50, 250, 900]) {
    for (const pause of [80, 300, 400, 800, 1200, 3150, 3600]) {
        await open(['Sophia', 'Ethan', 'Jack'], latency);
        tap(50, 60);
        await clock.advance(pause);
        tap(50, 60);
        await clock.advance(1500);
        facts.doubleTaps[`${latency}/${pause}`] = told.join(', ');
    }
}

await open(['Sophia', 'Ethan']);
tap(200, 60);
await clock.advance(400);
tap(200, 60);
await clock.advance(1500);
facts.doubleNo = told.join(', ');

// Ten people, a host who answers every 300 ms: the rows stay where they are, nobody is skipped, nobody waits
const ten = ['A', 'B', 'C', 'D', 'E', 'F', 'G', 'H', 'I', 'J'];
await open(ten, 700);
for (let i = 0; i < ten.length; i += 1) {
    tap(50, i * ROW_HEIGHT + 60);
    await clock.advance(300);
}
facts.fast = told.join(', ');
await clock.advance(1000);
facts.fastRows = rows();
await clock.advance(5000);
facts.afterQuiet = rows();

// A new person and an answer of another host arrive while this host works: the list stands still until they pause
await open(['Sophia', 'Ethan', 'Jack']);
tap(50, 60);
await clock.advance(200);
waiting = ['Jack', 'Nora'];
for (let i = 0; i < 12; i += 1) {
    window.document.querySelector('ul').dispatchEvent(new window.Event('pointerdown', { bubbles: true }));
    await clock.advance(2000);
}
facts.whileWorking = rows();
await clock.advance(3100);
facts.afterWork = rows();

// A refusal leaves the row as it is, with the reason under its buttons; Undo sends the take-back
await open(['Refused', 'Ethan']);
tap(50, 60);
await clock.advance(500);
facts.refused = rows();
await open(['Sophia', 'Ethan']);
tap(50, 60);
await clock.advance(1500);
tap(350, 60);
await clock.advance(200);
facts.undo = told.join(', ');

// Into a pair that has finished: a question first, and a double tap does not answer it - cancelled, nothing is kept
const dialog = () => window.document.querySelector('dialog');
const press = (text) => [...dialog().querySelectorAll('button')].find((button) => button.textContent === text).dispatchEvent(new window.MouseEvent('click', { bubbles: true, cancelable: true }));
const shown = () => (dialog().open ? [...dialog().querySelectorAll('h2, p')].map((each) => each.textContent).join(' ') : null);
await open(['Paired', 'Ethan']);
facts.question = [];
tap(50, 60);
await clock.advance(200);
facts.question.push(shown());
press('Yes, together');
await clock.advance(800);
facts.question.push(shown(), told.join(', '));
press('Cancel');
await clock.advance(50);
facts.question.push(shown(), rows().join(', '), window.document.querySelectorAll('input[name="together[]"]').length);
await clock.advance(4000);
tap(50, 60);
await clock.advance(1000);
press('Yes, together');
await clock.advance(200);
facts.question.push(shown(), told.join(', '), rows().join(', '));

// A round somebody waits for begins between two polls: the list is read again right then, not up to 20 s later
await open(['Gus']);
changesAt = Date.now() + 27_000;
reads = [];
await clock.advance(40_000);
facts.readsAfterTheStart = reads.map((at) => at - changesAt).filter((at) => at >= 0 && at < 2500).length;
facts.reads = reads.length;
changesAt = null;
facts.errors = clock.errors.map(String);

process.stdout.write(JSON.stringify(facts));
process.exit(0);
