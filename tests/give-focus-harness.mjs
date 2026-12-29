// The focus a script moves when a window opens or closes (assets/give_focus.js) in jsdom, for tests/GiveFocusScriptTest.php: which
// options focus() gets. jsdom draws no ring. Prints {scenario: "ok" | error}.

import assert from 'node:assert/strict';
import { createRequire } from 'node:module';

const { JSDOM } = createRequire(import.meta.url)('jsdom');
const { window } = new JSDOM('<button id="opener" data-bs-toggle="modal"></button><button id="other"></button><input id="field"><div class="modal"></div>', { url: 'https://msp.test/en', pretendToBeVisual: true });
globalThis.window = window;
globalThis.document = window.document;
const { giveFocus } = await import('../assets/give_focus.js');

const $ = (selector) => window.document.querySelector(selector);
const asked = [];
const { focus } = window.HTMLElement.prototype;
window.HTMLElement.prototype.focus = function (options) {
    asked.push(options);
    focus.call(this, options);
};
const tap = () => $('#other').dispatchEvent(new window.Event('pointerdown', { bubbles: true }));
const key = (name, target = '#other') => $(target).dispatchEvent(new window.KeyboardEvent('keydown', { key: name, bubbles: true }));
const given = () => {
    asked.length = 0;
    giveFocus($('#opener'));
    assert.equal(window.document.activeElement.id, 'opener', 'the focus itself goes there for everybody');

    return asked[0];
};
const QUIET = { preventScroll: true, focusVisible: false };
const AS_ALWAYS = { preventScroll: true };

const scenarios = {
    'nothing touched yet (a screen reader): the browser decides'() {
        assert.deepEqual(given(), AS_ALWAYS);
    },
    'after a tap no ring, after a key as always'() {
        tap();
        assert.deepEqual(given(), QUIET);

        for (const name of ['Tab', 'Escape', 'Enter', ' ', 'ArrowDown']) {
            tap();
            key(name);
            assert.deepEqual(given(), AS_ALWAYS, name);
        }
    },
    'a word typed into a field is no moving around by keys, Tab out of it is'() {
        tap();
        key('a', '#field');
        assert.deepEqual(given(), QUIET);
        key('Tab', '#field');
        assert.deepEqual(given(), AS_ALWAYS);
    },
    'the pages of online events, the results desk and the participants sheet stay as they were'() {
        tap();
        document.body.className = 'links-as-before';
        assert.deepEqual(given(), AS_ALWAYS);
        document.body.className = '';

        for (const name of ['results-desk', 'participants-sheet']) {
            $('#other').dataset.controller = name;
            assert.deepEqual(given(), AS_ALWAYS, name);
        }

        delete $('#other').dataset.controller;
        assert.deepEqual(given(), QUIET);
    },
    'Bootstrap gave the focus back by itself: once more without the ring, with a key it stays'() {
        const hidden = () => $('.modal').dispatchEvent(new window.Event('hidden.bs.modal', { bubbles: true }));
        tap();
        $('#opener').focus();
        asked.length = 0;
        hidden();
        assert.deepEqual(asked, [QUIET]);
        assert.equal(document.activeElement.id, 'opener');
        key('Escape');
        asked.length = 0;
        hidden();
        assert.deepEqual(asked, []);
        tap();
        $('#other').focus();
        asked.length = 0;
        hidden();
        assert.deepEqual(asked, [], 'only what opens a window by itself');
    },
};

const results = {};

for (const [name, run] of Object.entries(scenarios)) {
    try {
        run();
        results[name] = 'ok';
    } catch (error) {
        results[name] = String(error?.message);
    }
}

process.stdout.write(JSON.stringify(results), () => process.exit(0));
