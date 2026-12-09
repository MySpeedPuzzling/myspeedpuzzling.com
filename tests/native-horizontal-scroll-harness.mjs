// Runs assets/native_horizontal_scroll.js in jsdom for tests/NativeHorizontalScrollScriptTest.php: which element a touch
// marks with `data-native-prevent-pull-to-refresh`, so Hotwire Android's pull-to-refresh leaves a sideways swipe on a strip
// alone. jsdom has no layout: each element's scrollWidth / clientWidth come from its data-sw / data-cw attributes. The
// scenarios come on stdin as a JSON list of {html, touch (a selector)}; one fact list per scenario is printed: the ids
// of the marked elements, and whether Hotwire's own bubble listener on `document` saw the mark.
//
// By hand: echo '[{"html":"<div id=s style=\"overflow-x:auto\" data-sw=900 data-cw=300><a id=c>x</a></div>","touch":"#c"}]' | node tests/native-horizontal-scroll-harness.mjs

import { readFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');

const moduleUrl = pathToFileURL(path.join(path.dirname(new URL(import.meta.url).pathname), '../assets/native_horizontal_scroll.js')).href;
const { installNativeHorizontalScroll } = await import(moduleUrl);

const scenarios = JSON.parse(readFileSync(0, 'utf8'));
const results = [];

for (const scenario of scenarios) {
    const dom = new JSDOM(`<!doctype html><html><body>${scenario.html}</body></html>`, { url: 'https://example.test/en/puzzle' });
    const win = dom.window;
    const doc = win.document;

    const size = (attribute) => function () {
        return Number(this.getAttribute(attribute) ?? 0);
    };
    Object.defineProperty(win.Element.prototype, 'scrollWidth', { get: size('data-sw') });
    Object.defineProperty(win.Element.prototype, 'clientWidth', { get: size('data-cw') });

    // A page wider than the screen: <body> and <html> overflow too - they are never marked
    if (scenario.pageOverflows) {
        for (const element of [doc.body, doc.documentElement]) {
            element.setAttribute('data-sw', '1200');
            element.setAttribute('data-cw', '390');
            element.style.overflowX = 'auto';
        }
    }

    let error = null;
    let hotwireSaw = null;
    try {
        installNativeHorizontalScroll(win);
        // Hotwire Android's own listener (core/assets/js/turbo.js elementTouchStart): document, bubble phase
        doc.addEventListener('touchstart', (event) => {
            hotwireSaw = !!event.target.closest('[data-native-prevent-pull-to-refresh]');
        });
        doc.querySelector(scenario.touch).dispatchEvent(new win.Event('touchstart', { bubbles: true }));
    } catch (e) {
        error = String(e);
    }

    results.push({
        marked: [...doc.querySelectorAll('[data-native-prevent-pull-to-refresh]')].map((element) => element.id || element.tagName.toLowerCase()),
        hotwireSaw,
        error,
    });
}

process.stdout.write(JSON.stringify(results));
