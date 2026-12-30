// The card "Is it the same puzzle?" and the scanner's window over it, for tests/ImprovementScanScriptTest.php: the real scripts
// in jsdom with the real Stimulus and Bootstrap. The answer may come while the window slides in, while it is there and while it
// fades out. jsdom has no layout, so this is the order of things. The clock stands still until a scenario lets the time pass.
// Prints {scenario: "ok" | error}.

import assert from 'node:assert/strict';
import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const modules = {
    '@hotwired/stimulus': pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href,
    bootstrap: pathToFileURL(path.join(path.dirname(require.resolve('bootstrap/package.json')), 'dist/js/bootstrap.esm.js')).href,
    '@hotwired/turbo': `data:text/javascript,${encodeURIComponent('export const renderStreamMessage = (html) => globalThis.answerOnThePage(html);')}`,
};
registerHooks({
    resolve: (specifier, context, nextResolve) => (modules[specifier]
        ? { url: modules[specifier], format: 'module', shortCircuit: true }
        : nextResolve(specifier, context)),
});

const { window } = new JSDOM('<!doctype html><html lang="en"><body></body></html>', { url: 'https://msp.test/', pretendToBeVisual: true });
for (const name of ['window', 'document', 'navigator', 'MutationObserver', 'Element', 'HTMLElement', 'Node', 'Event', 'CustomEvent', 'MouseEvent', 'KeyboardEvent', 'EventTarget']) {
    Object.defineProperty(globalThis, name, { value: name === 'window' ? window : window[name], configurable: true, writable: true });
}

const TRANSITION_MS = 300;
const styleOf = window.getComputedStyle.bind(window);
window.getComputedStyle = globalThis.getComputedStyle = (element) => (element.matches('.modal, .modal-dialog, .modal-backdrop')
    ? { transitionDuration: `${TRANSITION_MS / 1000}s`, transitionDelay: '0s', getPropertyValue: () => '' }
    : styleOf(element));

const seen = [];
window.Element.prototype.scrollIntoView = function () {
    seen.push(this.className);
};

const { Application } = await import('@hotwired/stimulus');
const { default: ImprovementScan } = await import('../assets/controllers/improvement_scan_controller.js');
const { default: SamePuzzle } = await import('../assets/controllers/same_puzzle_controller.js');
const application = Application.start(document.documentElement);
application.register('improvement-scan', ImprovementScan);
application.register('same-puzzle', SamePuzzle);

const realTimeout = globalThis.setTimeout;
const settle = () => new Promise((resolve) => realTimeout(resolve, 0));
let now = 0;
let timers = [];
globalThis.setTimeout = window.setTimeout = (run, ms = 0) => {
    const timer = { run, at: now + ms };
    timers.push(timer);

    return timer;
};
globalThis.clearTimeout = window.clearTimeout = (timer) => {
    timers = timers.filter((other) => other !== timer);
};
const pass = async (ms) => {
    const end = now + ms;
    await settle();
    for (let next; (next = timers.filter(({ at }) => at <= end).sort((a, b) => a.at - b.at)[0]);) {
        now = next.at;
        timers = timers.filter((timer) => timer !== next);
        next.run();
        await settle();
    }
    now = end;
};

let answer;
globalThis.fetch = () => new Promise((resolve) => {
    answer = () => resolve({ headers: { get: () => 'text/vnd.turbo-stream.html' }, text: async () => 'card' });
});

const CARD = `<div class="same-puzzle" id="line" data-controller="same-puzzle"><div class="card" tabindex="-1" data-same-puzzle-target="card">
    <button id="no" data-action="same-puzzle#answer" data-same-puzzle-answer-param="no"></button></div>
    <p tabindex="-1" data-same-puzzle-target="after" hidden><button id="again" data-action="improvement-scan#open" data-puzzle-id="p1"></button></p></div>`;
let opened = 0;
let cardOnThePage = CARD;
globalThis.answerOnThePage = () => {
    document.getElementById('line').outerHTML = cardOnThePage;
    document.getElementById('yes')?.addEventListener('click', (event) => {
        event.preventDefault();
        opened += 1;
    });
};

const scanner = () => document.getElementById('window');
const isGone = () => scanner().style.display === 'none' && document.querySelector('.modal-backdrop') === null && !document.body.classList.contains('modal-open');
const cardHasTheFocus = () => document.activeElement === document.querySelector('.card');
const read = async () => {
    scanner().dispatchEvent(new CustomEvent('barcode-scanner:scanned', { detail: { code: '4005556202027' }, bubbles: true }));
    await settle();
};
const openPage = async () => {
    document.body.innerHTML = `<div data-controller="improvement-scan" data-improvement-scan-url-value="/scan/__PUZZLE__" data-improvement-scan-token-value="t"
        data-action="barcode-scanner:scanned->improvement-scan#scanned"><p id="line"><button id="scan" data-action="improvement-scan#open" data-puzzle-id="p1"></button></p>
        <div class="modal fade" id="window" tabindex="-1" style="display: none" data-improvement-scan-target="modal"><div class="modal-dialog"></div></div></div>`;
    await settle();
    seen.length = 0;
};
const tap = async (id) => {
    document.getElementById(id).click();
    await settle();
};
const cardIsThere = () => {
    assert.ok(isGone(), 'the window has gone');
    assert.deepEqual(seen, ['card'], 'the card came into sight, once');
    assert.ok(cardHasTheFocus(), 'the card has the focus');
};

const scenarios = {
    'the answer comes while the window slides in: it closes once it stands': async () => {
        await openPage();
        await tap('scan');
        await pass(TRANSITION_MS + 50);
        assert.ok(scanner().classList.contains('show'), 'it slides in');
        await read();
        answer();
        await settle();
        assert.deepEqual(seen, [], 'not under the window');
        await pass(3000);
        cardIsThere();
    },
    'the answer comes while the window stands': async () => {
        await openPage();
        await tap('scan');
        await pass(2000);
        await read();
        answer();
        await settle();
        await pass(TRANSITION_MS);
        assert.deepEqual(seen, [], 'not before the window has gone');
        await pass(3000);
        cardIsThere();
    },
    'the answer comes while the window fades out, also after "Scan again"': async () => {
        await openPage();
        await tap('scan');
        await pass(2000);
        await read();
        await pass(1600);
        assert.ok(!scanner().classList.contains('show') && !isGone(), 'it fades out');
        answer();
        await settle();
        assert.deepEqual(seen, [], 'not under the window');
        await pass(3000);
        cardIsThere();

        await tap('no');
        assert.equal(document.querySelector('.card'), null);
        seen.length = 0;
        await tap('again');
        await pass(2000);
        await read();
        await pass(1600);
        answer();
        await pass(3000);
        cardIsThere();
    },
    'the answer comes after the window has gone': async () => {
        await openPage();
        await tap('scan');
        await pass(2000);
        await read();
        await pass(5000);
        assert.ok(isGone());
        answer();
        await pass(0);
        cardIsThere();
        assert.equal(opened, 0, 'the short window waits for a tap');
    },
    'somebody used the puzzle in between: the card comes back and opens the short window, once': async () => {
        await openPage();
        cardOnThePage = CARD.replace('data-controller="same-puzzle"', 'data-controller="same-puzzle" data-same-puzzle-opens-value="true"')
            .replace('<button id="no"', '<a id="yes" href="/window" data-same-puzzle-target="opens" data-action="same-puzzle#answer" data-same-puzzle-answer-param="yes"></a><button id="no"');
        answerOnThePage();
        await pass(0);
        cardIsThere();
        assert.equal(opened, 1);

        document.dispatchEvent(new CustomEvent('hidden.bs.modal'));
        await pass(1000);
        assert.equal(opened, 1, 'not again when that window closes');
        await tap('yes');
        assert.ok(document.querySelector('.card'), 'the card stays until it is sent');
    },
};

const results = {};
for (const [name, scenario] of Object.entries(scenarios)) {
    try {
        await scenario();
        results[name] = 'ok';
    } catch (error) {
        results[name] = String(error.message ?? error);
    }
}
console.log(JSON.stringify(results));
process.exit(0);
