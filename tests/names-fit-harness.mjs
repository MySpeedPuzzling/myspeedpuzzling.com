// The names on two lines (assets/controllers/names_fit_controller.js, the real Stimulus in jsdom) for tests/NamesFitScriptTest.php.
// jsdom has no layout: a line is 20 px high and holds as many letters as the width says. Input: {texts, widths}; the element gets
// one width after the other, output: the text at each of them

import { readFileSync } from 'node:fs';
import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const stimulusUrl = pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href;
const { texts, widths } = JSON.parse(readFileSync(0, 'utf8'));

registerHooks({ resolve: (specifier, context, next) => (specifier === '@hotwired/stimulus' ? { url: stimulusUrl, format: 'module', shortCircuit: true } : next(specifier, context)) });

const dom = new JSDOM('<!doctype html><body><span data-controller="names-fit"></span></body>', { pretendToBeVisual: true });
for (const name of ['window', 'document', 'MutationObserver', 'Element', 'HTMLElement', 'Node', 'Event', 'CustomEvent']) {
    globalThis[name] = name === 'window' ? dom.window : dom.window[name];
}

let width = widths[0];
let resized;
globalThis.ResizeObserver = class {
    constructor(callback) { resized = callback; }
    observe() {}
    disconnect() {}
};
globalThis.getComputedStyle = () => ({ lineHeight: '20px', getPropertyValue: () => '' });

const element = document.querySelector('span');
element.setAttribute('data-names-fit-texts-value', JSON.stringify(texts));
element.textContent = texts[0];
Object.defineProperty(element, 'clientWidth', { get: () => width });
Object.defineProperty(element, 'scrollHeight', { get: () => Math.ceil(element.textContent.length / width) * 20 });

const { Application } = await import(stimulusUrl);
const { default: NamesFit } = await import('../assets/controllers/names_fit_controller.js');
Application.start().register('names-fit', NamesFit);
await new Promise((resolve) => setTimeout(resolve, 20));

const shown = widths.map((next) => {
    width = next;
    resized();

    return element.textContent;
});

console.log(JSON.stringify(shown));
