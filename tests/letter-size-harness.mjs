// Runs the script of templates/_letter_size.html.twig in jsdom for tests/LetterSizeScriptTest.php: what <html> says for a size of the
// letters, after a change while the page is open, on the next page of Turbo and for a page that went. jsdom lays nothing out, the
// heights of the two probes are given here: a line height in px grows with the letters on Android and the iPhone, not on the iPad. And whether the apps' menu marks its lines (native_menu_controller.js). Prints the observed
// facts as JSON.
//
// By hand: node tests/letter-size-harness.mjs

import { readFileSync } from 'node:fs';
import { createRequire, registerHooks } from 'node:module';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');

// The template has no Twig but its comment
const part = readFileSync(new URL('../templates/_letter_size.html.twig', import.meta.url), 'utf8').replace(/\{#[\s\S]*?#\}/, '').trim();
const [, probe, script] = part.match(/^(<span[^>]*>0<\/span>\s*<span[^>]*>0<\/span>)\s*<script>([\s\S]*)<\/script>$/);

const { window } = new JSDOM('<!doctype html><html class="native-app"><body></body></html>', { runScripts: 'outside-only' });
const page = window.document.documentElement;
let size = 100;
let linesGrow = false;
let watching = [];

window.HTMLElement.prototype.getBoundingClientRect = function () {
    return { height: !this.isConnected ? 0 : (this.style.lineHeight === '100px' && !linesGrow ? 100 : size) };
};
window.ResizeObserver = class {
    constructor(heard) { this.heard = heard; }
    observe(element) { watching.push({ element, observer: this }); }
    disconnect() { watching = watching.filter(({ observer }) => observer !== this); }
};

const says = () => [page.getAttribute('data-letters'), page.style.getPropertyValue('--letters')];
const line = () => page.style.getPropertyValue('--line-letters');
const open = (height) => {
    size = height;
    window.document.body.innerHTML = probe;
    window.eval(script);

    return says();
};
const facts = { sizes: Object.fromEntries([85, 100, 104, 112, 115, 124, 130, 135, 150, 165, 180, 200, 230].map((height) => [height, open(height)])) };

facts.lines = { ipad: (open(165), line()), normal: (open(100), line()) };
linesGrow = true;
facts.lines.phones = (open(165), line());
linesGrow = false;

open(100);
size = 150;
watching.forEach(({ observer }) => observer.heard());
facts.changed = says();
size = 100;
watching.forEach(({ observer }) => observer.heard());
facts.changedBack = says();

open(200);
const [old] = watching;
window.document.body.innerHTML = '';
old.observer.heard();
facts.pageGone = says();
open(200);
facts.watched = watching.length;

window.ResizeObserver = undefined;
facts.withoutObserver = open(130);

// The menu under the page: with an iPhone's large letters the root stays 16 px, on Android it grows like the words
registerHooks({
    resolve: (specifier, context, next) => (specifier === '@hotwired/stimulus'
        ? { url: 'data:text/javascript,export class Controller {}', format: 'module', shortCircuit: true }
        : next(specifier, context)),
});
globalThis.window = window;
globalThis.document = window.document;
globalThis.getComputedStyle = window.getComputedStyle.bind(window);
globalThis.requestAnimationFrame = () => 0;
globalThis.cancelAnimationFrame = () => {};
const { default: Menu } = await import('../assets/controllers/native_menu_controller.js');
const marks = (root, words) => {
    page.style.fontSize = `${root}px`;
    window.document.body.innerHTML = `<main><a><span class="menu-line-words" style="font-size: ${words}px">Help</span></a></main>`;
    const menu = Object.assign(new Menu(), { element: window.document.querySelector('main'), layoutTries: 0 });
    menu.update();

    return menu.element.className;
};
facts.menu = { normal: marks(16, 15), iphone: marks(16, 30), android: marks(32, 30) };

console.log(JSON.stringify(facts));
