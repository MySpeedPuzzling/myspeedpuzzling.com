// "Show 17 more" under a short list whose other rows wait in the page (templates/_show_rest.html.twig) for
// tests/ShowMoreScriptTest.php: the scripts that open one, the real Stimulus in jsdom. Prints the rows shown, the
// line's words and where the focus is.

import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';
import { createVirtualClock, installVirtualClock } from './harness-clock.mjs';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const stimulusUrl = pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href;

registerHooks({
    resolve(specifier, context, next) {
        // kept_for_back.js only asks it for the history entry
        if (specifier === '@hotwired/turbo') {
            return { url: 'data:text/javascript,export const session = { restorationIdentifier: "entry" }', format: 'module', shortCircuit: true };
        }

        return specifier === '@hotwired/stimulus' ? { url: stimulusUrl, format: 'module', shortCircuit: true } : next(specifier, context);
    },
});

const line = (action, attributes = '') => `<button class="show-rest" data-action="${action}" ${attributes}><span data-show-rest-label>Show 4 more</span></button>`;
const label = JSON.stringify({ message: 'Show 1 more|Show %count% more', locale: 'en' });
const dom = new JSDOM(`<!doctype html><html><body>
    <div id="activity" data-controller="show-more-recent-activity"><div class="ra-list" data-show-more-recent-activity-target="list"><table><tr id="a1"></tr><tr id="a2" class="ra-extra"></tr></table>${line('show-more-recent-activity#revealRows')}</div></div>
    <div id="people" data-controller="players-spotlight-more"><ol><li id="p1"></li><li id="p2" data-players-spotlight-more-target="extra"></li></ol>${line('players-spotlight-more#reveal')}</div>
    <div id="pairs" data-controller="insights-pairs" data-insights-pairs-first-value="1" data-insights-pairs-step-value="2" data-insights-pairs-more-label-value='${label}' data-insights-pairs-fewer-label-value="Show fewer">
        <ul>${[1, 2, 3, 4].map((n) => `<li id="i${n}" data-insights-pairs-target="row" data-list="pairs"${n > 1 ? ' hidden' : ''}></li>`).join('')}</ul>${line('insights-pairs#more', 'data-insights-pairs-list-param="pairs"')}</div>
    <details id="fold" class="show-rest-list" data-controller="show-rest"><summary class="show-rest" data-action="click->show-rest#open"><span>Show 2 more</span></summary><ul data-show-rest-target="rows"><li id="f1"></li><li id="f2"></li></ul></details>
    <section id="table" data-controller="show-rest"><table><tbody><tr id="t1"></tr></tbody><tbody data-show-rest-target="rows"><tr id="t2"></tr></tbody></table>${line('show-rest#open')}</section>
    <section id="between" data-controller="show-rest"><div id="b1"></div><div id="b2" data-show-rest-target="row" data-shown></div><div id="b3" data-show-rest-target="row"></div>${line('show-rest#open')}</section>
    <details id="kept" data-controller="show-rest" data-show-rest-keep-value="found"><summary class="show-rest" data-action="click->show-rest#open"></summary><ul data-show-rest-target="rows"><li id="k1"></li></ul></details>
</body></html>`, { url: 'https://msp.test/' });
const { window } = dom;
// jsdom lays nothing out: a row that this screen shows already has a box
window.document.querySelector('[data-shown]').getClientRects = () => [{}];
for (const name of ['window', 'document', 'MutationObserver', 'Element', 'HTMLElement', 'Node', 'Event', 'CustomEvent', 'MouseEvent', 'KeyboardEvent']) {
    globalThis[name] = name === 'window' ? window : window[name];
}

globalThis.sessionStorage = window.sessionStorage;

const clock = createVirtualClock();
installVirtualClock(clock, [window]);

const { Application } = await import('@hotwired/stimulus');
const application = new Application(window.document.documentElement);
await application.start();
for (const [name, file] of [['show-more-recent-activity', 'show_more_recent_activity'], ['players-spotlight-more', 'players_spotlight_more'], ['insights-pairs', 'insights_pairs'], ['show-rest', 'show_rest']]) {
    application.register(name, (await import(`../assets/controllers/${file}_controller.js`)).default);
}
await clock.advance(20);

const $ = (selector) => window.document.querySelector(selector);
const tap = (list, detail) => {
    $(`#${list} .show-rest`).dispatchEvent(new window.MouseEvent('click', { bubbles: true, cancelable: true, detail }));

    return `${window.document.activeElement.id} ${window.document.activeElement.getAttribute('data-show-more-first')}`;
};
const pairs = (focus) => [window.document.querySelectorAll('#pairs li:not([hidden])').length, $('#pairs .show-rest').textContent, $('#pairs .show-rest').classList.contains('is-open'), focus];

// Back: the same rows come folded from the server, another list's too
const back = async (id, keep) => {
    $('body').insertAdjacentHTML('beforeend', `<details id="${id}" data-controller="show-rest"${keep}><ul data-show-rest-target="rows"></ul></details>`);
    await clock.advance(20);

    return $(`#${id}`).open;
};
const kept = [await back('early', ' data-show-rest-keep-value="found"'), tap('kept', 1), await back('again', ' data-show-rest-keep-value="found"'), await back('other', ' data-show-rest-keep-value="else"'), await back('plain', '')];

process.stdout.write(JSON.stringify({
    activity: [tap('activity', 1), $('.ra-list').className],
    people: [tap('people', 0), $('#people').className],
    pairs: [pairs(tap('pairs', 1)), pairs(tap('pairs', 1)), pairs('')],
    fold: [tap('fold', 0), $('#fold').open],
    table: [tap('table', 1), $('#table').className],
    between: [tap('between', 1), $('#between').className],
    kept,
    fewer: (tap('pairs', 1), pairs('').slice(0, 3)),
}));
process.exit(0);
