// Runs assets/cleared_filters.js in jsdom for tests/ClearedFiltersScriptTest.php. jsdom has no layout: an element is seen when
// it is in the page and nothing around it is hidden. Prints {scenario: "ok" | error}.

import assert from 'node:assert/strict';
import { createRequire } from 'node:module';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const { installClearedFilters } = await import('../assets/cleared_filters.js');

const LIST = '<ul class="rows"><li><a href="/p" tabindex="-1">picture</a><input id="tick"><a href="/one" id="one">One</a></li><li><a href="/two">Two</a></li></ul>';
const nothing = (tag = 'button', more = '') => `<div class="nothing"><${tag} id="clear" data-clears-filters=""${more}>Clear all</${tag}></div>`;
const FILTERS = '<div class="filter-place"><input id="search"><div class="filter-row"><div class="filter-bar"><button id="filter-all">Filters</button></div><button id="order">Order</button></div></div>';

const page = (html) => {
    const { window } = new JSDOM(`<!doctype html><body><header><a href="/" id="logo">Logo</a></header><main>${html}</main><footer><a href="/about">About</a></footer></body>`, { url: 'https://msp.test/', pretendToBeVisual: true });
    const { document } = window;

    window.scrolled = [];
    window.HTMLElement.prototype.getClientRects = function () { return this.isConnected && this.closest('[hidden]') === null ? [{}] : []; };
    const focus = window.HTMLElement.prototype.focus;
    window.HTMLElement.prototype.focus = function (options) {
        window.scrolled.push(options?.preventScroll !== true);

        if (this.closest('details:not([open])') === null) {
            focus.call(this, options);
        }
    };
    installClearedFilters(document);

    const $ = (selector) => document.querySelector(selector);

    return {
        window, document, $,
        press: (selector = '#clear', init = {}) => {
            // Anything but the focus of the press itself is the script's
            focus.call($(selector));
            $(selector).dispatchEvent(new window.MouseEvent('click', { bubbles: true, cancelable: true, ...init }));
        },
        settle: () => new Promise((resolve) => { window.setTimeout(resolve, 5); }),
        load: () => document.dispatchEvent(new window.Event('turbo:load')),
    };
};

const scenarios = {
    'a list drawn again by the server': async () => {
        const { $, press, settle, document, window } = page(`<div data-controller="live">${FILTERS}<button id="manage">Manage my offers</button><div id="body">${nothing()}</div></div><a href="/next">Next part</a>`);
        press();
        await settle();
        assert.equal(document.activeElement.id, 'clear', 'nothing moves before the answer');
        $('#body').innerHTML = `<a href="?type=solo" class="seg-switch-option">Solo</a>${LIST}`;
        await settle();
        assert.equal(document.activeElement.id, 'one', 'not the button that stood there already, not a switch above the list, never the picture that is skipped by keys, never a field');
        assert.deepEqual(window.scrolled, [false], 'the page stays where it is');
    },
    'a list filtered in the browser': async () => {
        const { $, press, settle, document } = page(`${FILTERS}<div id="list" hidden><details><summary>Columns</summary><button>Save</button></details>${LIST}</div>${nothing()}`);
        press();
        $('#list').hidden = false;
        $('.nothing').hidden = true;
        await settle();
        assert.equal(document.activeElement.id, 'one', 'never what is folded away');
    },
    'the filters of this list, not of another one': async () => {
        const { $, press, settle, document } = page(`${FILTERS}<a href="/other">Other list</a>${FILTERS}<div id="body">${nothing()}</div>`);
        press();
        $('#body').innerHTML = LIST;
        await settle();
        assert.equal(document.activeElement.id, 'one');
    },
    'an address: the next page': async () => {
        const { $, press, load, document } = page(`${FILTERS}<div id="body">${nothing('a', ' href="/list"')}</div>`);
        press();
        $('main').innerHTML = `${FILTERS}${LIST}`;
        load();
        assert.equal(document.activeElement.id, 'one');
        $('main').innerHTML = `${FILTERS}${LIST}`;
        load();
        assert.equal(document.activeElement, document.body, 'only that one page');
    },
    'an address opened in another tab': async () => {
        const { $, press, load, document } = page(`${FILTERS}<div id="body">${nothing('a', ' href="/list"')}</div>`);
        press('#clear', { metaKey: true });
        $('main').innerHTML = `${FILTERS}${LIST}`;
        load();
        assert.equal(document.activeElement, document.body);
    },
    'somebody went on meanwhile': async () => {
        const { $, press, settle, document, window } = page(`<div data-controller="live">${FILTERS}<div id="body">${nothing()}</div></div>`);
        press();
        $('#search').focus();
        $('#body').innerHTML = LIST;
        await settle();
        assert.equal(document.activeElement.id, 'search', 'the focus is somewhere');

        $('#body').innerHTML = nothing();
        press();
        document.dispatchEvent(new window.KeyboardEvent('keydown', { key: 'Tab', bubbles: true }));
        $('#body').innerHTML = LIST;
        await settle();
        assert.equal(document.activeElement, document.body, 'a key was pressed since');
    },
    'nothing came back, or no filters are there': async () => {
        const { $, press, settle, document } = page(`<div data-controller="live">${FILTERS}<div id="body">${nothing()}</div></div><a href="/next">Next part</a>`);
        press();
        $('#body').innerHTML = '';
        await settle();
        assert.equal(document.activeElement, document.body, 'never what follows the list');

        const bare = page(`<div id="body">${nothing()}</div>`);
        bare.press();
        bare.$('#body').innerHTML = LIST;
        await bare.settle();
        assert.equal(bare.document.activeElement, bare.document.body);
    },
};

const results = {};

for (const [name, run] of Object.entries(scenarios)) {
    try {
        await run();
        results[name] = 'ok';
    } catch (error) {
        results[name] = String(error.message ?? error);
    }
}

console.log(JSON.stringify(results));
process.exit(0);
