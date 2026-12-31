// A line, a notice or a heading that only a script can give the focus to draws no ring (components/_buttons.scss), read from the built
// sheet, for tests/GiveFocusScriptTest.php. Prints {scenario: "ok" | error}.

import assert from 'node:assert/strict';
import { createRequire } from 'node:module';
import { fileURLToPath } from 'node:url';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const postcss = require('postcss');
const { compile } = require('../assets/build/compile-sheet.js');

const rules = [];
postcss.parse(compile(fileURLToPath(new URL('../assets/styles/app.scss', import.meta.url)))).walkRules((rule) => {
    if (rule.selector.includes('[tabindex="-1"]:not(a, button')) {
        rules.push(rule);
    }
});

const { document } = new JSDOM('<body></body>').window;
/** Does the rule reach the element? The focus itself is left out: jsdom does not know when a browser shows it */
const isReached = (html, page = '') => {
    document.body.className = page;
    document.body.innerHTML = html;

    return document.querySelector('[data-here]').matches(rules[0].selector.replace(':focus-visible', ''));
};

const scenarios = {
    'one rule without weight takes the ring, so every ring a part draws itself wins'() {
        assert.equal(rules.length, 1);
        assert.match(rules[0].selector, /^:where\(.*:focus-visible\)$/s);
        assert.equal(rules[0].nodes.map(String).join(), 'outline: 0');
    },
    'what is only read'() {
        for (const html of [
            '<div class="form-text" role="status" tabindex="-1" autofocus data-here></div>',
            '<div role="alert" tabindex="-1" data-here></div>',
            '<h2 class="part-title" tabindex="-1" data-here></h2>',
            '<p tabindex="-1" data-here></p>',
        ]) {
            assert.equal(isReached(html), true, html);
        }
    },
    'what can be pressed or typed into, a row and what the keyboard reaches by itself keep theirs'() {
        for (const html of [
            '<button tabindex="-1" data-here></button>',
            '<a href="/en" tabindex="-1" data-here></a>',
            '<input tabindex="-1" data-here>',
            '<textarea tabindex="-1" data-here></textarea>',
            '<details><summary tabindex="-1" data-here></summary></details>',
            '<div role="button" tabindex="-1" data-here></div>',
            '<div role="menuitem" tabindex="-1" data-here></div>',
            '<div role="option" tabindex="-1" data-here></div>',
            '<div role="radio" tabindex="-1" data-here></div>',
            '<div role="tab" tabindex="-1" data-here></div>',
            '<table><tr tabindex="-1" data-here></tr></table>',
            '<div tabindex="0" data-here></div>',
        ]) {
            assert.equal(isReached(html), false, html);
        }
    },
    'the pages of online events, the Results desk and the participants sheet stay as they are until March 2027, an ordinary organiser page does not'() {
        const line = '<p tabindex="-1" data-here></p>';

        assert.equal(isReached(line, 'links-as-before'), false);

        assert.equal(isReached(`<div class="mng">${line}</div>`), true, 'an ordinary organiser page');

        for (const layout of ['links-as-before', 'desk-as-before']) {
            assert.equal(isReached(`<div class="mng">${line}</div>`, layout), false, layout);
        }

        for (const page of ['participants-sheet', 'compete', 'online-join', 'online-stage']) {
            assert.equal(isReached(`<div class="${page}">${line}</div>`), false, page);
        }
    },
};

const results = {};

for (const [name, run] of Object.entries(scenarios)) {
    try {
        run();
        results[name] = 'ok';
    } catch (error) {
        results[name] = String(error);
    }
}

console.log(JSON.stringify(results));
