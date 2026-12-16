// The result page's two scripts (assets/controllers/result_hero_controller.js, optional_frame_controller.js) with the real
// Stimulus in jsdom, for tests/ResultPageScriptTest.php. Each scenario is its own hero in one document, on a clock of its
// own (no real waits). Prints what is on the page afterwards as JSON.

import { createRequire, registerHooks } from 'node:module';
import { fileURLToPath, pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const stimulusUrl = pathToFileURL(fileURLToPath(new URL('../node_modules/@hotwired/stimulus/dist/stimulus.js', import.meta.url))).href;
registerHooks({
    resolve: (specifier, context, next) => specifier === '@hotwired/stimulus'
        ? { url: stimulusUrl, format: 'module', shortCircuit: true }
        : next(specifier, context),
});

const hero = (id, timeId) => `<section id="${id}" data-controller="result-hero" data-result-hero-celebrate-value="true" data-result-hero-time-id-value="${timeId}">
    <div data-result-hero-target="picture"><img data-case="${id}" src="x.jpg" data-result-hero-target="image" data-action="error->result-hero#withoutPicture"></div><p>28:20</p></section>`;
const dom = new JSDOM(`<!DOCTYPE html><html><body>${hero('good', 'a')}${hero('again', 'a')}${hero('broken', 'b')}${hero('undecodable', 'c')}${hero('late', 'd')}${hero('narrow', 'e')}
    <turbo-frame id="missing" data-controller="optional-frame"></turbo-frame><turbo-frame id="offline" data-controller="optional-frame"></turbo-frame><turbo-frame id="fine" data-controller="optional-frame"></turbo-frame></body></html>`, { url: 'https://msp.test/en/time-added/1', pretendToBeVisual: true });
const w = dom.window;
for (const key of ['Event', 'CustomEvent', 'EventTarget', 'Node', 'Element', 'HTMLElement', 'MutationObserver', 'KeyboardEvent', 'MouseEvent']) {
    globalThis[key] = w[key];
}
globalThis.window = w;
globalThis.document = w.document;
w.matchMedia = () => ({ matches: false, addEventListener() {}, removeEventListener() {} });
globalThis.matchMedia = w.matchMedia;

const timers = [];
globalThis.setTimeout = (run) => timers.push(run);
globalThis.clearTimeout = (id) => { if (id) timers[id - 1] = null; };
const fireTimers = () => timers.splice(0, timers.length, ...timers.map(() => null)).forEach((run) => run?.());

const context = new Proxy({}, { get: (target, key) => target[key] ?? (() => {}), set: (target, key, value) => { target[key] = value; return true; } });
w.HTMLCanvasElement.prototype.getContext = () => context;
globalThis.Path2D = class { moveTo() {} lineTo() {} bezierCurveTo() {} closePath() {} };
const image = w.HTMLImageElement.prototype;
Object.defineProperty(image, 'complete', { get: () => true });
Object.defineProperty(image, 'naturalWidth', { get() { return this.dataset.case === 'broken' ? 0 : 800; } });
Object.defineProperty(image, 'naturalHeight', { get() { return this.dataset.case === 'narrow' ? 1160 : 600; } });
Object.defineProperty(image, 'clientWidth', { get() { return this.dataset.case === 'narrow' ? 110 : 390; } });
Object.defineProperty(image, 'clientHeight', { get() { return this.dataset.case === 'narrow' ? 160 : 290; } });
image.decode = function () {
    return { undecodable: () => Promise.reject(new Error('undecodable')), late: () => new Promise(() => {}) }[this.dataset.case]?.() ?? Promise.resolve();
};

const failures = [];
process.on('unhandledRejection', (error) => failures.push(String(error)));
const settle = () => new Promise((resolve) => { setImmediate(() => setImmediate(resolve)); });

const { Application } = await import('@hotwired/stimulus');
const app = Application.start();
app.handleError = (error) => failures.push(String(error));
app.register('result-hero', (await import('../assets/controllers/result_hero_controller.js')).default);
app.register('optional-frame', (await import('../assets/controllers/optional_frame_controller.js')).default);
await settle();

const $ = (id) => w.document.getElementById(id);
const pieces = () => Object.fromEntries(['good', 'again', 'broken', 'undecodable', 'late', 'narrow'].map((id) => [id, $(id).querySelectorAll('canvas').length]));
const landing = pieces();
fireTimers();
await settle();
const afterwards = pieces();

const prevented = {};
for (const [id, name] of [['missing', 'turbo:frame-missing'], ['offline', 'turbo:fetch-request-error']]) {
    const event = new w.CustomEvent(name, { bubbles: true, cancelable: true });
    $(id).dispatchEvent(event);
    prevented[id] = event.defaultPrevented;
}

console.log(JSON.stringify({
    landing,
    afterwards,
    brokenPictureHidden: $('broken').querySelector('img').hidden,
    timesShown: [...w.document.querySelectorAll('section p')].filter((time) => time.textContent === '28:20').length,
    hidden: Object.fromEntries(['missing', 'offline', 'fine'].map((id) => [id, $(id).hidden === true || $(id).hasAttribute('hidden')])),
    prevented,
    failures,
}));
process.exit(0);
