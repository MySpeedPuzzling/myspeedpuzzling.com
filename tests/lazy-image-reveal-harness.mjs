// Lazy puzzle pictures over a Live Component re-render (assets/lazy_image_reveal.js) with the real Stimulus and the real
// live library (its idiomorph) in jsdom, for tests/LazyImageRevealScriptTest.php: a list's rows keep their ids, another
// sort moves a row from the first four (rendered `loaded`, no `onload`) further down. The PHP test hands over the rows
// as LazyImageTwigExtension renders them - before and after the re-render - and gets back which pictures are shown.
// Input on stdin: {before: [{id, html}], after: [{id, html}], reveal: bool}; prints the observed facts as JSON.

import { readFileSync } from 'node:fs';
import { createRequire, registerHooks } from 'node:module';
import { fileURLToPath, pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const input = JSON.parse(readFileSync(0, 'utf8'));
const stimulusUrl = pathToFileURL(fileURLToPath(new URL('../node_modules/@hotwired/stimulus/dist/stimulus.js', import.meta.url))).href;
registerHooks({
    resolve(specifier, context, nextResolve) {
        if (specifier === '@hotwired/stimulus') {
            return { url: stimulusUrl, format: 'module', shortCircuit: true };
        }

        return nextResolve(specifier, context);
    },
});

// The rows like _player_solvings.html.twig keys them (`solved-solo-<puzzleId>`), one picture each
const list = (rows) => `<div id="list" data-controller="live" data-live-name-value="PlayerSolvedPuzzles" `
    + `data-live-url-value="/en/_components/PlayerSolvedPuzzles" data-live-props-value='{"@checksum":"c1"}'>`
    + `<table><tbody>${rows.map((row) => `<tr id="${row.id}"><td>${row.html}</td></tr>`).join('')}</tbody></table></div>`;

const dom = new JSDOM(`<!DOCTYPE html><html><body>${list(input.before)}</body></html>`, { url: 'https://msp.test/en/player-profile/1', pretendToBeVisual: true });
const w = dom.window;
for (const key of Object.getOwnPropertyNames(w)) {
    if (!(key in globalThis)) {
        try {
            globalThis[key] = w[key];
        } catch {
            // read-only in node
        }
    }
}
for (const key of ['Event', 'CustomEvent', 'EventTarget', 'DOMException', 'Node', 'Element', 'HTMLElement', 'MutationObserver']) {
    globalThis[key] = w[key];
}
for (const key of ['addEventListener', 'removeEventListener', 'dispatchEvent', 'requestAnimationFrame', 'cancelAnimationFrame', 'getComputedStyle']) {
    globalThis[key] = w[key].bind(w);
}
class NoIntersectionObserver {
    observe() {}
    unobserve() {}
    disconnect() {}
}
w.IntersectionObserver = NoIntersectionObserver;
globalThis.IntersectionObserver = NoIntersectionObserver;
globalThis.window = w;
globalThis.document = w.document;

// jsdom loads no pictures: every picture counts as loaded (the browser had them all - they were on screen)
Object.defineProperty(w.HTMLImageElement.prototype, 'complete', { configurable: true, get: () => true });
Object.defineProperty(w.HTMLImageElement.prototype, 'naturalWidth', { configurable: true, get: () => 80 });

// The component's answer: the rows in their new order
w.Response = Response;
globalThis.fetch = async () => new Response(list(input.after), { status: 200, headers: { 'Content-Type': 'application/vnd.live-component+html' } });

const { installLazyImageReveal } = await import('../assets/lazy_image_reveal.js');
if (input.reveal) {
    installLazyImageReveal(w.document);
}

const { Application } = await import('../node_modules/@hotwired/stimulus/dist/stimulus.js');
const live = await import('../vendor/symfony/ux-live-component/assets/dist/live_controller.js');
const application = Application.start();
application.register('live', live.default);
const settle = (ms = 80) => new Promise((resolve) => setTimeout(resolve, ms));
await settle();

const picture = (id) => w.document.getElementById(id).querySelector('img');
// What each picture's own `onload` did when it loaded (the lazy ones: rows 5+)
w.document.querySelectorAll('#list img.lazy-img:not(.loaded)').forEach((img) => img.classList.add('loaded'));
const nodes = new Map(input.before.map((row) => [row.id, picture(row.id)]));
const shown = () => [...w.document.querySelectorAll('#list tr')].map((row) => [row.id, row.querySelector('img').classList.contains('loaded')]);
const out = { before: shown() };

const component = await live.getComponent(w.document.getElementById('list'));
await component.render();
await settle();

out.after = shown();
// The library kept each row's picture (moved it), it did not make a new one - a new one would load again by itself
out.samePictures = input.before.every((row) => nodes.get(row.id) === picture(row.id));

process.stdout.write(JSON.stringify(out));
process.exit(0);
