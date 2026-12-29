// Runs the real same_box_controller.js (with the real @hotwired/stimulus) in jsdom for tests/SameBoxScriptTest.php: what the
// button of the "Same box" tab says before a tick, with one, and after it is taken back. Input: the button's attributes. With
// `html` instead: which tiles are seen before and after "Show all", and where the focus went. With `found`: what the search
// field says after each found puzzle is ticked, and with another word typed meanwhile. With
// `strip`: how far the window scrolls once something was found.

import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';
import { serve } from './harness-serve.mjs';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const stimulusUrl = pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href;

registerHooks({
    resolve(specifier, context, nextResolve) {
        return specifier === '@hotwired/stimulus' ? { url: stimulusUrl, format: 'module', shortCircuit: true } : nextResolve(specifier, context);
    },
});

const { window } = new JSDOM('<!doctype html><html><body></body></html>', { url: 'https://msp.test/', pretendToBeVisual: true });

for (const name of ['window', 'document', 'MutationObserver', 'Element', 'HTMLElement', 'Node', 'Event', 'KeyboardEvent', 'MouseEvent', 'CustomEvent']) {
    globalThis[name] = name === 'window' ? window : window[name];
}

const { Application } = await import(stimulusUrl);
const { default: SameBox } = await import('../assets/controllers/same_box_controller.js');
Application.start(document.documentElement).register('same-box', SameBox);
const settled = () => new Promise((resolve) => { setTimeout(resolve, 0); });

await serve(async ({ button, words, html, found, strip }) => {
    if (strip) {
        // The numbers of an iPhone with its keyboard up: what is seen of the window, the field in it, the first result
        const rects = { '.modal-body': strip.seen, '[data-same-box-target=query]': strip.field, '[data-same-box-target=results] li': strip.result };
        window.Element.prototype.getBoundingClientRect = function () {
            const [top, bottom] = Object.entries(rects).find(([selector]) => this.matches(selector))?.[1] ?? [0, 0];

            return { top, bottom };
        };
        window.visualViewport = strip.view ? { offsetTop: 0, height: strip.view } : null;
        globalThis.fetch = async () => ({ ok: true, text: async () => '<li data-puzzle-id="a"><input type="checkbox"></li>' });
        document.body.innerHTML = `<div class="modal"><div class="modal-dialog modal-dialog-scrollable"><div class="modal-body"><form data-controller="same-box" data-same-box-url-value="http://localhost/search">
            <input data-same-box-target="query" data-action="search->same-box#searchNow"><ul data-same-box-target="list"></ul><ul data-same-box-target="results"></ul></form></div></div></div>`;
        await settled();
        const field = document.querySelector('[data-same-box-target=query]');
        field.value = 'Lake';
        field.dispatchEvent(new Event('search', { bubbles: true }));
        await settled();

        return document.querySelector('.modal-body').scrollTop;
    }

    if (found) {
        const tiles = (ids) => ids.map((id) => `<li data-puzzle-id="${id}"><input type="checkbox" data-action="same-box#ticked"></li>`).join('');
        let answer = tiles(found);
        globalThis.fetch = async () => ({ ok: true, text: async () => answer });
        document.body.innerHTML = `<form data-controller="same-box" data-same-box-url-value="http://localhost/search">
            <input data-same-box-target="query" data-action="search->same-box#searchNow"><ul data-same-box-target="list"></ul><ul data-same-box-target="results"></ul></form>`;
        await settled();
        const field = document.querySelector('[data-same-box-target=query]');
        const search = async (word) => { field.value = word; field.dispatchEvent(new Event('search', { bubbles: true })); await settled(); };
        const tickNext = () => { document.querySelector('[data-same-box-target=results] input').click(); return field.value; };
        await search('Lake');
        const said = found.map(tickNext);
        answer = tiles(['one-more']);
        await search('Lake');
        field.value = 'Harbour';
        said.push(tickNext());

        return said;
    }

    if (html) {
        document.body.innerHTML = html;
        await settled();
        const seen = () => [...document.querySelectorAll('.same-box-tile:not([hidden])')].map((tile) => tile.dataset.puzzleId);
        const before = seen();
        document.querySelector('[data-action="same-box#showAll"]').click();

        return { before, after: seen(), focus: document.activeElement.value, button: document.querySelector('.show-more') !== null };
    }

    document.body.innerHTML = `<form data-controller="same-box">
        <ul data-same-box-target="list"><li data-same-box-target="tile" data-puzzle-id="waits"><input type="hidden" name="shown[]" value="waits"></li>
        <li data-same-box-target="tile" data-puzzle-id="new"><input type="checkbox" name="puzzles[]" value="new" data-action="same-box#ticked"></li></ul>
        <ul data-same-box-target="results"></ul><button type="submit" data-same-box-target="submit" ${button}>${words}</button></form>`;
    await settled();
    const says = () => { const { hidden, textContent } = document.querySelector('button'); return hidden ? null : textContent; };
    const steps = [says()];
    const tick = document.querySelector('[type=checkbox]');
    tick.click();
    steps.push(says());
    tick.click();
    steps.push(says());

    return steps;
});
