// Runs the site search's browser half (docs/features/site-search.md) for tests/SiteSearchScriptTest.php: the rules in
// assets/site_search.js, and the web overlay + panel controllers (site_search_overlay_controller.js,
// site_search_controller.js) with the real @hotwired/stimulus in jsdom - focus in the same tap, the shortcuts, Esc,
// the focus trap, the arrow keys, recent searches (text only, the player's own key), the filter chips, the scroll lock
// that keeps the page from moving sideways and the native field's events.
// Prints {"scenarios": {name: "ok" | error}}. Faked: fetch (the results fragment) and localStorage (jsdom's own).
//
// By hand: node tests/site-search-harness.mjs

import assert from 'node:assert/strict';
import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');

const stimulusUrl = pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href;

registerHooks({
    resolve(specifier, context, nextResolve) {
        if (specifier === '@hotwired/stimulus') {
            return { url: stimulusUrl, format: 'module', shortCircuit: true };
        }
        return nextResolve(specifier, context);
    },
});

const dom = new JSDOM('<!doctype html><html><body></body></html>', { url: 'https://example.test/en/faq', pretendToBeVisual: true });
const { window } = dom;
for (const name of ['window', 'document', 'navigator', 'MutationObserver', 'Element', 'HTMLElement', 'HTMLInputElement', 'Node', 'Event', 'CustomEvent', 'KeyboardEvent', 'MouseEvent', 'FocusEvent', 'localStorage']) {
    Object.defineProperty(globalThis, name, { value: name === 'window' ? window : window[name], configurable: true, writable: true });
}
// jsdom lays nothing out: every element counts as shown (the trap filters on getClientRects)
window.Element.prototype.getClientRects = function () { return [{}]; };
window.Element.prototype.scrollIntoView = function () {};

const rules = await import('../assets/site_search.js');
const { Application } = await import('@hotwired/stimulus');
const { default: PanelController } = await import('../assets/controllers/site_search_controller.js');
const { default: OverlayController } = await import('../assets/controllers/site_search_overlay_controller.js');


const requests = [];
let answerWithoutChips = false;
// How the next questions end: {lost: true}, {status: 503}, or {waits: true} - the scenario ends it itself
let ends = null;
const waiting = [];
const RESULTS = '<section role="group" data-site-search-group="puzzles"><a href="/en/puzzle/1" role="option" data-site-search-option data-site-search-hit id="">One</a><a href="/en/puzzle/2" role="option" data-site-search-option data-site-search-hit>Two</a></section>';
const NONE = '<div class="ss-none"><p data-site-search-none>No matches for “zz”</p><a href="/en/puzzle-add">Add a puzzle</a></div>';
const SUGGESTIONS = '<section class="ss-people"><a href="/en/player-profile/1" data-site-search-option>Fav</a></section>';
// The answer's chips (_filters.html.twig): the type shown is the server's - a text starting "all" has no puzzles, so a
// chosen Puzzles comes back as All
const chip = (type, label, shown) => `<button type="button" class="ss-filter" aria-pressed="${type === shown ? 'true' : 'false'}" data-type="${type}" data-label="${label}" data-action="pointerdown->site-search#keepFocus click->site-search#filter">${label}</button>`;
const FILTERS = (shown) => `<div class="ss-filters" data-site-search-target="filters" data-site-search-filters data-type="${shown}"><div role="group">${chip('all', 'All', shown)}${chip('puzzles', 'Puzzles', shown)}${chip('players', 'Players', shown)}</div></div>`;
// A repaired typing mistake (_repair.html.twig)
const REPAIR = '<div class="ss-repair" data-site-search-target="repair" data-site-search-repair data-text="No matches. Showing results for river.">No matches. Showing results for river.</div>';
globalThis.fetch = window.fetch = async (url, { signal } = {}) => {
    const target = new URL(String(url));
    requests.push(target.pathname + target.search);
    if (ends?.waits) {
        const answer = await new Promise((resolve, reject) => {
            waiting.push(resolve);
            signal?.addEventListener('abort', () => reject(signal.reason));
        });
        if (answer === 'lost') {
            throw new TypeError('Failed to fetch');
        }
    }
    if (ends?.lost) {
        throw new TypeError('Failed to fetch');
    }
    if (ends?.status) {
        return { ok: false, status: ends.status, text: async () => '<h1>Error</h1>' };
    }
    const q = target.searchParams.get('q');
    const requested = target.searchParams.get('type') ?? 'all';
    const shown = q && q.startsWith('all') ? 'all' : requested;
    // One kind of results only (a players-only answer): the server sends no chips row
    const body = q ? (q.startsWith('zz') ? NONE : (answerWithoutChips ? '' : FILTERS(shown)) + (q.startsWith('rep') ? REPAIR : '') + RESULTS) : SUGGESTIONS;
    return { ok: true, text: async () => body };
};

const KEY = 'msp-recent-searches:player-1';

function panelMarkup(mode, type = '') {
    return `
<div class="ss ss-mode-${mode}" data-controller="site-search" data-site-search-mode-value="${mode}"${type ? ` data-site-search-type-value="${type}"` : ''}
     data-site-search-results-url-value="/en/search/results" data-site-search-recent-key-value="${KEY}"
     data-site-search-remove-label-value="Remove “%query%”" data-site-search-results-label-value="Results: %count%"
     data-action="barcode-scanner:scanned->site-search#scanned">
  <div class="ss-bar" role="search">
    <input type="${mode === 'native' ? 'hidden' : 'search'}" name="q" data-site-search-target="input"
           data-action="input->site-search#typed change->site-search#typed keydown->site-search#keydown">
    <button type="button" data-site-search-target="clear" data-action="site-search#clear" hidden>x</button>
    <button type="button" id="scan" data-site-search-target="scanButton">scan</button>
    <button type="button" id="cancel" data-action="site-search#cancel">Cancel</button>
  </div>
  <div class="ss-body">
    <div class="ss-filters" data-site-search-target="filters" data-site-search-filters data-type="all" hidden></div>
    <div class="ss-repair" data-site-search-target="repair" data-site-search-repair hidden></div>
    <div data-site-search-target="empty">
      <section data-site-search-target="recent" hidden>
        <button type="button" id="clear-all" data-action="site-search#clearRecent">Clear all</button>
        <ul data-site-search-target="recentList"></ul>
      </section>
      <button type="button" id="scan-row" data-action="site-search#scan">Scan</button>
      <div data-site-search-target="suggestions"></div>
      <a href="/en/puzzles" id="browse">Puzzles</a>
    </div>
    <div id="ss-list-${mode}" data-site-search-target="results" hidden></div>
  </div>
  <p data-site-search-target="status"></p>
  <template data-site-search-target="recentTemplate"><li><button type="button" class="ss-recent-go" data-action="site-search#pickRecent"><span data-text></span></button><button type="button" class="ss-recent-x" data-action="site-search#removeRecent">x</button></li></template>
</div>`;
}

// One application for every scenario (stopping one in jsdom left its controllers behind): each page swaps the body's
// markup and connects the overlay controller afresh, like a Turbo visit
const application = Application.start(document.documentElement);
application.register('site-search', PanelController);
application.register('site-search-overlay', OverlayController);

async function page({ mode = 'overlay', recent = null, type = '' } = {}) {
    document.body.removeAttribute('data-controller');
    document.body.innerHTML = '';
    await tick();
    window.localStorage.clear();
    ends = null;
    if (recent !== null) {
        window.localStorage.setItem(KEY, recent);
    }
    requests.length = 0;
    document.body.className = '';
    document.body.innerHTML = mode === 'overlay'
        ? `<header><a href="/en/search" id="open" data-action="click->site-search-overlay#open">Search</a><input id="other"></header>
           <div class="ss-overlay" data-site-search-overlay-target="overlay" hidden>
             <div class="ss-backdrop" id="backdrop" data-action="click->site-search-overlay#close"></div>
             <div class="ss-sheet" data-site-search-overlay-target="sheet" data-action="site-search:close->site-search-overlay#close">${panelMarkup(mode)}</div>
           </div>`
        : panelMarkup(mode, type);
    document.body.insertAdjacentHTML('beforeend', '<div id="toast-container" data-lost-view="This did not load." data-again-text="Try again"></div>');
    document.body.setAttribute('data-controller', 'site-search-overlay');
    await tick();
    return { getControllerForElementAndIdentifier: (element, identifier) => application.getControllerForElementAndIdentifier(element, identifier), stop() {} };
}

const tick = () => new Promise((resolve) => setTimeout(resolve, 0));
const wait = (ms) => new Promise((resolve) => setTimeout(resolve, ms));
const $ = (selector) => document.querySelector(selector);
const input = () => $('input[name="q"]');
const key = (target, init) => target.dispatchEvent(new window.KeyboardEvent('keydown', { bubbles: true, cancelable: true, ...init }));
// jsdom's KeyboardEvent may not take the legacy keyCode from its init - set it on the event itself
const imeKey = (target, keyName, { keyCode = 0, isComposing = false } = {}) => {
    const event = new window.KeyboardEvent('keydown', { key: keyName, bubbles: true, cancelable: true, isComposing });
    Object.defineProperty(event, 'keyCode', { value: keyCode });
    target.dispatchEvent(event);
};

async function type(text) {
    input().value = text;
    input().dispatchEvent(new window.Event('input', { bubbles: true }));
    await wait(rules.DEBOUNCE_MS + 30);
    await tick();
}

// Typed and asked at once (Enter), no pause to wait for
async function ask(text) {
    input().value = text;
    input().dispatchEvent(new window.Event('input', { bubbles: true }));
    key(input(), { key: 'Enter' });
    await turns();
}
// Every promise that can go on has gone on: no clock
const turns = async () => {
    for (let turn = 0; turn < 10; turn += 1) {
        await new Promise((resolve) => setImmediate(resolve));
    }
};
const shown = () => ({
    rows: document.querySelectorAll('[data-site-search-target="results"] [data-site-search-option]').length,
    words: $('.ls-words')?.textContent ?? null,
    chips: [...document.querySelectorAll('.ss-filter')].filter((button) => button.getAttribute('aria-pressed') === 'true').map((button) => button.dataset.type),
    popup: input().getAttribute('aria-expanded'),
});

const scenarios = {
    // --- assets/site_search.js ---
    'recent: newest first, once, at most 8, short text not kept': () => {
        let list = [];
        for (const query of ['one', 'two', 'three', 'four', 'five', 'six', 'seven', 'eight', 'nine']) {
            list = rules.rememberRecent(list, query);
        }
        assert.equal(list.length, 8);
        assert.equal(list[0], 'nine');
        list = rules.rememberRecent(list, '  FIVE ');
        assert.equal(list[0], 'FIVE');
        assert.equal(list.filter((item) => item.toLowerCase() === 'five').length, 1);
        assert.deepEqual(rules.rememberRecent(['abc'], 'x'), ['abc']);
        assert.deepEqual(rules.forgetRecent(['abc', 'Def'], 'def'), ['abc']);
    },
    'recent: unreadable storage is an empty list': () => {
        const storage = (value) => ({ getItem: () => value });
        assert.deepEqual(rules.readRecent(storage('{"a":1}'), KEY), []);
        assert.deepEqual(rules.readRecent(storage('not json'), KEY), []);
        assert.deepEqual(rules.readRecent({ getItem: () => { throw new Error('denied'); } }, KEY), []);
        assert.deepEqual(rules.readRecent(storage('["ok", 5, "ok", "x", "fine"]'), KEY), ['ok', 'fine']);
        assert.equal(rules.writeRecent({ setItem: () => { throw new Error('full'); } }, KEY, ['a']), false);
    },
    'arrow keys: down from the field, up back to it, no wrap': () => {
        assert.equal(rules.moveActive(3, -1, 'ArrowDown'), 0);
        assert.equal(rules.moveActive(3, 2, 'ArrowDown'), 2);
        assert.equal(rules.moveActive(3, 0, 'ArrowUp'), -1);
        assert.equal(rules.moveActive(3, 1, 'End'), 2);
        assert.equal(rules.moveActive(3, -1, 'Home'), null, 'Home in the field moves the caret');
        assert.equal(rules.moveActive(0, -1, 'ArrowDown'), -1);
        assert.equal(rules.moveActive(3, 1, 'a'), null);
    },
    'focus trap: last to first, first to last with Shift, outside to the first': () => {
        assert.equal(rules.trapIndex(4, 3, false), 0);
        assert.equal(rules.trapIndex(4, 0, true), 3);
        assert.equal(rules.trapIndex(4, 1, false), null);
        assert.equal(rules.trapIndex(4, -1, false), 0);
        assert.equal(rules.trapIndex(0, -1, false), null);
    },
    'shortcuts: "/" not while typing, Ctrl/⌘+K always': () => {
        assert.equal(rules.opensSearch({ key: '/' }, false), true);
        assert.equal(rules.opensSearch({ key: '/' }, true), false);
        assert.equal(rules.opensSearch({ key: 'k', ctrlKey: true }, true), true);
        assert.equal(rules.opensSearch({ key: 'K', metaKey: true }, false), true);
        assert.equal(rules.opensSearch({ key: 'k' }, false), false);
        assert.equal(rules.isTypingIn({ tagName: 'INPUT', type: 'text' }), true);
        assert.equal(rules.isTypingIn({ tagName: 'INPUT', type: 'checkbox' }), false);
        assert.equal(rules.isTypingIn({ tagName: 'DIV', isContentEditable: true }), true);
    },

    // --- the overlay ---
    'the tap opens the overlay and focuses the field in the same tap': async () => {
        const app = await page();
        $('#open').click();
        assert.equal(document.activeElement, input(), 'focused synchronously, inside the gesture');
        assert.equal($('.ss-overlay').hidden, false);
        assert.ok(document.body.classList.contains('global-search-shown'));
        await tick();
        assert.ok(requests.includes('/en/search/results'), 'the favourites load on the first open');
        assert.ok($('[data-site-search-target="suggestions"] .ss-people'));
        app.stop();
    },
    'Esc closes and gives the focus back; "/" and Ctrl+K open, "/" in a field does not': async () => {
        const app = await page();
        $('#open').focus();
        key(document.body, { key: '/' });
        assert.equal($('.ss-overlay').hidden, false);
        key(input(), { key: 'Escape' });
        assert.equal($('.ss-overlay').classList.contains('is-open'), false);
        await wait(OverlayController.CLOSE_MS + 20);
        assert.equal($('.ss-overlay').hidden, true);
        assert.equal(document.activeElement, $('#open'));
        assert.ok(!document.body.classList.contains('global-search-shown'));

        $('#other').focus();
        key($('#other'), { key: '/' });
        assert.equal($('.ss-overlay').hidden, true, 'a "/" typed into a field');
        key($('#other'), { key: 'k', ctrlKey: true });
        assert.equal($('.ss-overlay').hidden, false);
        app.stop();
    },
    'Tab stays inside the overlay': async () => {
        const app = await page();
        $('#open').click();
        const last = $('#browse');
        last.focus();
        key(last, { key: 'Tab' });
        assert.equal(document.activeElement, input(), 'from the last to the first');
        key(input(), { key: 'Tab', shiftKey: true });
        assert.equal(document.activeElement, last, 'Shift+Tab from the first to the last');
        app.stop();
    },
    'Cancel and the backdrop close it': async () => {
        const app = await page();
        $('#open').click();
        $('#cancel').click();
        assert.equal($('.ss-overlay').classList.contains('is-open'), false);
        $('#open').click();
        $('#backdrop').click();
        assert.equal($('.ss-overlay').classList.contains('is-open'), false);
        app.stop();
    },

    // --- the panel ---
    'typing asks once after a pause; the arrow keys move through the results; Enter opens one and keeps the text': async () => {
        const app = await page();
        $('#open').click();
        input().value = 'r';
        input().dispatchEvent(new window.Event('input', { bubbles: true }));
        input().value = 'ri';
        input().dispatchEvent(new window.Event('input', { bubbles: true }));
        await type('riv');
        assert.deepEqual(requests.filter((url) => url.includes('q=')), ['/en/search/results?q=riv'], 'debounced: one request');
        assert.equal($('[data-site-search-target="empty"]').hidden, true);
        assert.equal($('[data-site-search-target="results"]').hidden, false);
        assert.equal($('[data-site-search-target="status"]').textContent, 'Results: 2');
        assert.equal(input().getAttribute('aria-expanded'), 'true', 'the results are the open popup');
        assert.equal($('[data-site-search-target="results"]').getAttribute('role'), 'listbox');

        key(input(), { key: 'ArrowDown' });
        const first = $('[data-site-search-target="results"] a');
        assert.equal(input().getAttribute('aria-activedescendant'), first.id);
        assert.equal(first.getAttribute('aria-selected'), 'true');
        key(input(), { key: 'ArrowDown' });
        key(input(), { key: 'ArrowUp' });
        key(input(), { key: 'ArrowUp' });
        assert.equal(input().hasAttribute('aria-activedescendant'), false, 'back in the field');
        assert.equal(document.activeElement, input(), 'the focus never left the field');

        key(input(), { key: 'ArrowDown' });
        // A browser fires `change` on Enter before the submit: the option stays
        input().dispatchEvent(new window.Event('change', { bubbles: true }));
        let opened = null;
        first.addEventListener('click', (event) => { opened = first.getAttribute('href'); event.preventDefault(); });
        key(input(), { key: 'Enter' });
        assert.equal(opened, '/en/puzzle/1');
        assert.deepEqual(JSON.parse(window.localStorage.getItem(KEY)), ['riv']);
        app.stop();
    },
    'recent searches: text only, picked, removed, cleared': async () => {
        const app = await page({ recent: JSON.stringify(['<img src=x onerror=alert(1)>', 'sarah']) });
        assert.equal($('[data-site-search-target="recent"]').hidden, false);
        const items = document.querySelectorAll('[data-site-search-target="recentList"] li');
        assert.equal(items.length, 2);
        assert.equal(document.querySelector('[data-site-search-target="recentList"] img'), null, 'never markup');
        assert.equal(items[0].querySelector('[data-text]').textContent, '<img src=x onerror=alert(1)>');
        assert.equal(items[1].querySelector('.ss-recent-x').getAttribute('aria-label'), 'Remove “sarah”');

        items[1].querySelector('.ss-recent-go').click();
        assert.equal(input().value, 'sarah');
        assert.equal(JSON.parse(window.localStorage.getItem(KEY))[0], 'sarah', 'a picked one comes first');
        // Stimulus binds the re-rendered rows' actions after the mutation
        await tick();

        document.querySelector('[data-site-search-target="recentList"] li .ss-recent-x').click();
        assert.equal(JSON.parse(window.localStorage.getItem(KEY)).length, 1);
        await tick();
        $('#clear-all').click();
        assert.equal(window.localStorage.getItem(KEY), null);
        assert.equal($('[data-site-search-target="recent"]').hidden, true);
        app.stop();
    },
    'typing alone stores nothing': async () => {
        const app = await page();
        $('#open').click();
        await type('lighthouse');
        assert.equal(window.localStorage.getItem(KEY), null);
        app.stop();
    },
    'closing clears the text': async () => {
        const app = await page();
        $('#open').click();
        await type('abc');
        key(input(), { key: 'Escape' });
        await wait(OverlayController.CLOSE_MS + 20);
        assert.equal(input().value, '');
        assert.equal($('[data-site-search-target="empty"]').hidden, false);
        app.stop();
    },
    'the scan row taps the panel\'s own scan control (members: the camera, anybody else: the gate)': async () => {
        const app = await page();
        let scans = 0;
        $('#scan').addEventListener('click', () => { scans += 1; });
        $('#scan-row').click();
        assert.equal(scans, 1);
        app.stop();
    },

    'the popup: expanded only while options show - not for the empty state or "No matches"': async () => {
        const app = await page();
        $('#open').click();
        assert.equal(input().getAttribute('aria-expanded'), 'false', 'the empty state is no popup');
        key(input(), { key: 'ArrowDown' });
        assert.equal(input().hasAttribute('aria-activedescendant'), false, 'arrow keys move through results only');
        await type('zzq');
        assert.equal(input().getAttribute('aria-expanded'), 'false');
        assert.equal($('[data-site-search-target="results"]').hasAttribute('role'), false);
        assert.equal($('[data-site-search-target="status"]').textContent, 'No matches for “zz”');
        await type('riv');
        assert.equal(input().getAttribute('aria-expanded'), 'true');
        app.stop();
    },
    'an input method composing owns Enter and Esc (Safari: keyCode 229)': async () => {
        const app = await page();
        $('#open').click();
        await type('riv');
        key(input(), { key: 'ArrowDown' });
        let opened = 0;
        $('[data-site-search-target="results"] a').addEventListener('click', (event) => { opened += 1; event.preventDefault(); });
        imeKey(input(), 'Enter', { keyCode: 229 });
        imeKey(input(), 'Enter', { isComposing: true });
        assert.equal(opened, 0, 'the conversion is committed, nothing opens');
        imeKey(input(), 'Escape', { keyCode: 229 });
        imeKey(input(), 'Escape', { isComposing: true });
        assert.equal($('.ss-overlay').classList.contains('is-open'), true, 'the conversion is cancelled, the search stays');
        key(input(), { key: 'Enter' });
        assert.equal(opened, 1, 'a plain Enter opens the marked option');
        app.stop();
    },
    'the search page: Enter keeps ?q= in the address, the overlay never touches it': async () => {
        const app = await page({ mode: 'page' });
        window.history.replaceState({ turbo: { restorationIdentifier: 'x' } }, '', '/en/search');
        input().focus();
        await type('lighth');
        key(input(), { key: 'Enter' });
        assert.equal(window.location.search, '?q=lighth');
        assert.deepEqual(window.history.state, { turbo: { restorationIdentifier: 'x' } }, "Turbo's history state is kept");
        input().value = '';
        input().dispatchEvent(new window.Event('input', { bubbles: true }));
        key(input(), { key: 'Enter' });
        assert.equal(window.location.search, '');
        app.stop();

        const overlay = await page();
        window.history.replaceState(null, '', '/en/faq');
        $('#open').click();
        await type('lighth');
        key(input(), { key: 'Enter' });
        assert.equal(window.location.pathname + window.location.search, '/en/faq');
        overlay.stop();
    },
    'a phone: Search without a marked option puts the keyboard away': async () => {
        const app = await page();
        window.matchMedia = (query) => ({ matches: query === '(pointer: coarse)' });
        try {
            $('#open').click();
            await type('riv');
            key(input(), { key: 'Enter' });
            assert.notEqual(document.activeElement, input(), 'blurred');
            assert.deepEqual(JSON.parse(window.localStorage.getItem(KEY)), ['riv'], 'and kept as a recent search');
        } finally {
            delete window.matchMedia;
        }
        const desktop = await page();
        $('#open').click();
        await type('riv');
        key(input(), { key: 'Enter' });
        assert.equal(document.activeElement, input(), 'a desktop keeps the focus');
        desktop.stop();
        app.stop();
    },

    // --- an answer that does not come ---
    'another text that does not load: nothing of the text before stays, the words stand outside the listbox': async () => {
        for (const how of [{ lost: true }, { status: 503 }]) {
            const app = await page();
            $('#open').click();
            await ask('riv');
            ends = how;
            await ask('rivers');
            assert.deepEqual(shown(), { rows: 0, words: 'This did not load.Try again', chips: [], popup: 'false' });
            assert.equal($('.ls-words').nextElementSibling, $('[data-site-search-target="results"]'));
            assert.equal(document.activeElement, input(), 'typing goes on');

            const line = $('.ls-words');
            $('.ls-again').focus();
            $('.ls-again').click();
            await turns();
            assert.equal($('.ls-words'), line, 'again in vain: the line does not blink');
            assert.equal(document.activeElement, $('.ls-again'));

            ends = null;
            $('.ls-again').click();
            await turns();
            assert.deepEqual(shown(), { rows: 2, words: null, chips: ['all'], popup: 'true' });
            assert.equal(requests.at(-1), '/en/search/results?q=rivers');
            assert.equal(document.activeElement, input(), 'the arrow keys go through what came');
            app.stop();
        }
    },
    'a chip that does not load: it stays chosen, the other type\'s results go, and back to a good one': async () => {
        const app = await page();
        $('#open').click();
        await ask('riv');
        ends = { lost: true };
        $('[data-type="players"].ss-filter').click();
        await turns();
        assert.deepEqual(shown(), { rows: 0, words: 'This did not load.Try again', chips: ['players'], popup: 'false' });
        ends = null;
        $('[data-type="puzzles"].ss-filter').click();
        await turns();
        assert.deepEqual(shown(), { rows: 2, words: null, chips: ['puzzles'], popup: 'true' });
        app.stop();
    },
    'the latest question wins, and an empty field has no words': async () => {
        const app = await page();
        $('#open').click();
        ends = { waits: true };
        waiting.length = 0;
        await ask('riv');
        await ask('rivers');
        waiting[1]('comes');
        await turns();
        waiting[0]('lost');
        await turns();
        assert.deepEqual(shown(), { rows: 2, words: null, chips: ['all'], popup: 'true' });
        ends = { lost: true };
        await ask('lake');
        assert.notEqual(shown().words, null);
        input().value = '';
        input().dispatchEvent(new window.Event('input', { bubbles: true }));
        assert.deepEqual(shown(), { rows: 0, words: null, chips: [], popup: 'false' });
        ends = null;
        app.stop();
    },
    'no answer within 15 seconds: the old results go, unless the field is back at their text': async () => {
        const app = await page();
        // The 15 seconds are not waited for: the scenario says when they are over
        const limits = [];
        const timer = globalThis.setTimeout;
        globalThis.setTimeout = (callback, ms, ...more) => (ms === 15000 ? limits.push(callback) : timer(callback, ms, ...more));
        try {
            $('#open').click();
            await ask('riv');
            ends = { waits: true };
            await ask('rivers');
            assert.equal(shown().words, null, 'still time');
            limits.at(-1)();
            await turns();
            assert.deepEqual(shown(), { rows: 0, words: 'This did not load.Try again', chips: [], popup: 'false' });
            assert.equal($('.ss').hasAttribute('aria-busy'), false);

            ends = null;
            $('.ls-again').click();
            await turns();
            assert.deepEqual(shown(), { rows: 2, words: null, chips: ['all'], popup: 'true' });

            ends = { waits: true };
            await ask('riverside');
            input().value = 'rivers';
            input().dispatchEvent(new window.Event('input', { bubbles: true }));
            limits.at(-1)();
            await turns();
            assert.deepEqual(shown(), { rows: 2, words: null, chips: ['all'], popup: 'true' }, 'these are the results of what is typed');
        } finally {
            globalThis.setTimeout = timer;
            ends = null;
        }
        app.stop();
    },
    'a copy of the page kept for Back asks again, a good one does not': async () => {
        const app = await page({ mode: 'page' });
        const comesBack = async () => {
            const panel = $('.ss');
            panel.replaceWith(panel.cloneNode(true));
            await turns();
        };
        await ask('riv');
        const asked = requests.length;
        await comesBack();
        assert.deepEqual([requests.length, shown().rows], [asked, 2]);
        ends = { lost: true };
        await ask('rivers');
        ends = null;
        await comesBack();
        assert.deepEqual([requests.at(-1), shown()], ['/en/search/results?q=rivers', { rows: 2, words: null, chips: ['all'], popup: 'true' }]);
        app.stop();
    },

    // --- the filter chips ---
    'repair: the line has its place above the listbox, is read out, and goes with the next answer': async () => {
        const app = await page();
        $('#open').click();
        const repair = () => $('[data-site-search-target="repair"]');
        await type('rep');
        assert.equal(repair().hidden, false);
        assert.equal(repair().textContent, 'No matches. Showing results for river.');
        assert.equal($('[data-site-search-target="results"] [data-site-search-repair]'), null, 'never inside the listbox');
        assert.equal($('[data-site-search-target="status"]').textContent, 'No matches. Showing results for river. Results: 2');

        await type('riv');
        assert.equal(repair().hidden, true, 'found as typed');
        assert.equal($('[data-site-search-target="status"]').textContent, 'Results: 2');

        await type('rep');
        await type('');
        assert.equal(repair().hidden, true, 'nothing over the empty state');
        assert.equal(repair().childNodes.length, 0);
        app.stop();
    },

    'chips: above the listbox, a chip asks for its type at once, typing keeps it, the server\'s type wins, clearing is All': async () => {
        const app = await page();
        $('#open').click();
        await type('riv');
        const filters = () => $('[data-site-search-target="filters"]');
        assert.equal(filters().hidden, false);
        assert.equal(filters().querySelectorAll('button').length, 3);
        assert.equal($('[data-site-search-target="results"] [data-site-search-filters]'), null, 'never inside the listbox');
        assert.equal($('[data-site-search-target="results"]').getAttribute('role'), 'listbox');

        requests.length = 0;
        filters().querySelector('[data-type="puzzles"]').click();
        await tick();
        await tick();
        assert.deepEqual(requests, ['/en/search/results?q=riv&type=puzzles'], 'at once, no pause');
        assert.equal(filters().querySelector('[data-type="puzzles"]').getAttribute('aria-pressed'), 'true');
        assert.equal(filters().querySelector('[data-type="all"]').getAttribute('aria-pressed'), 'false');
        assert.equal($('[data-site-search-target="status"]').textContent, 'Puzzles – Results: 2', 'the type is announced');

        // The arrow keys still move through the results
        key(input(), { key: 'ArrowDown' });
        assert.equal(input().getAttribute('aria-activedescendant'), $('[data-site-search-target="results"] a').id);

        requests.length = 0;
        await type('river');
        assert.deepEqual(requests, ['/en/search/results?q=river&type=puzzles'], 'the chip stays while typing');

        await type('allx');
        assert.equal(filters().dataset.type, 'all', 'no puzzles for this text: All');
        assert.equal(filters().querySelector('[data-type="all"]').getAttribute('aria-pressed'), 'true');
        requests.length = 0;
        await type('allxy');
        assert.deepEqual(requests, ['/en/search/results?q=allxy'], 'and All it stays');

        filters().querySelector('[data-type="players"]').click();
        await tick();
        await tick();
        input().value = '';
        input().dispatchEvent(new window.Event('input', { bubbles: true }));
        assert.equal(filters().hidden, true, 'no chips over the empty state');
        requests.length = 0;
        await type('riv');
        assert.deepEqual(requests, ['/en/search/results?q=riv'], 'a new search starts from All');
        app.stop();
    },
    'chips: a mouse click leaves the focus in the field, a key press keeps it on the chip': async () => {
        const app = await page();
        $('#open').click();
        await type('riv');
        const players = () => $('[data-site-search-target="filters"] [data-type="players"]');

        const down = new window.MouseEvent('pointerdown', { bubbles: true, cancelable: true });
        Object.defineProperty(down, 'pointerType', { value: 'mouse' });
        players().dispatchEvent(down);
        assert.equal(down.defaultPrevented, true, 'the field keeps the focus');

        const touch = new window.MouseEvent('pointerdown', { bubbles: true, cancelable: true });
        Object.defineProperty(touch, 'pointerType', { value: 'touch' });
        players().dispatchEvent(touch);
        assert.equal(touch.defaultPrevented, false, 'a tap lets the keyboard go');

        players().focus();
        // Enter / Space on a button: a click with detail 0
        players().dispatchEvent(new window.MouseEvent('click', { bubbles: true, cancelable: true, detail: 0 }));
        await tick();
        await tick();
        assert.equal(document.activeElement, players(), 'the new chip has the focus');
        assert.equal(players().getAttribute('aria-pressed'), 'true');
        app.stop();
    },
    'the search page: a chip keeps ?type= in the address and its submit never leaves the page': async () => {
        const app = await page({ mode: 'page' });
        window.history.replaceState(null, '', '/en/search?q=riv');
        input().focus();
        await type('riv');
        const click = new window.MouseEvent('click', { bubbles: true, cancelable: true, detail: 1 });
        $('[data-site-search-target="filters"] [data-type="players"]').dispatchEvent(click);
        assert.equal(click.defaultPrevented, true);
        assert.equal(window.location.search, '?q=riv&type=players');
        await tick();
        await tick();
        await type('allx');
        assert.equal(window.location.search, '?q=riv', 'a type that fell back to All leaves the address');
        app.stop();
    },

    // --- the scroll lock (no sideways jump) ---
    'scroll lock: a classic scrollbar\'s width goes to the body, the fixed and sticky bars; all given back': () => {
        document.body.innerHTML = '<header class="sticky-top" style="margin-right: 4px">h</header><div class="fixed-bottom">f</div><div class="fixed-top" id="narrow">n</div>';
        document.body.setAttribute('style', 'padding-right: 3px');
        const sizes = new Map([[document.querySelector('header'), 985], [document.querySelector('.fixed-bottom'), 1000], [document.querySelector('#narrow'), 200]]);
        for (const [element, width] of sizes) {
            Object.defineProperty(element, 'clientWidth', { value: width, configurable: true });
        }
        Object.defineProperty(document.documentElement, 'clientWidth', { value: 985, configurable: true });
        const win = { document, innerWidth: 1000, getComputedStyle: (element) => window.getComputedStyle(element) };
        try {
            const unlock = rules.lockPageScroll(win);
            assert.equal(document.body.style.paddingRight, '18px', '3 px of its own + 15');
            assert.equal(document.body.style.overflow, 'hidden');
            assert.equal(document.querySelector('header').style.marginRight, '-11px', 'the sticky header still reaches the edge');
            assert.equal(document.querySelector('header').style.paddingRight, '15px');
            assert.equal(document.querySelector('.fixed-bottom').style.paddingRight, '15px');
            assert.equal(document.querySelector('#narrow').style.paddingRight, '', 'not as wide as the screen: untouched');
            unlock();
            assert.equal(document.body.getAttribute('style'), 'padding-right: 3px;');
            assert.equal(document.querySelector('header').getAttribute('style'), 'margin-right: 4px;');
            assert.equal(document.querySelector('.fixed-bottom').getAttribute('style') ?? '', '');

            // An overlay scrollbar (macOS "when scrolling", phones) takes no room: only the overflow changes
            const overlayScrollbar = rules.lockPageScroll({ ...win, innerWidth: 985 });
            assert.equal(document.body.style.paddingRight, '3px');
            assert.equal(document.body.style.overflow, 'hidden');
            overlayScrollbar();
            assert.equal(document.body.style.overflow, '');
        } finally {
            delete document.documentElement.clientWidth;
            document.body.removeAttribute('style');
        }
    },
    'scroll lock: the overlay holds it until the fade has ended, never twice when opened again meanwhile': async () => {
        const app = await page();
        $('#open').click();
        assert.equal(document.body.style.overflow, 'hidden');
        key(input(), { key: 'Escape' });
        assert.equal(document.body.style.overflow, 'hidden', 'still locked while it fades');
        $('#open').click();
        key(input(), { key: 'Escape' });
        await wait(OverlayController.CLOSE_MS + 20);
        assert.equal(document.body.getAttribute('style') ?? '', '', 'every inline style given back');
        app.stop();
    },

    'a modal over the overlay: its Esc closes only the modal; a lock it gives back is released after it': async () => {
        const app = await page();
        $('#open').click();
        // Bootstrap handles Esc on the modal first (preventDefault) and takes `.show` away at once; `modal-open` stays
        document.body.classList.add('modal-open');
        const escape = new window.KeyboardEvent('keydown', { key: 'Escape', bubbles: true, cancelable: true });
        escape.preventDefault();
        input().dispatchEvent(escape);
        assert.equal($('.ss-overlay').classList.contains('is-open'), true, 'the overlay stays');

        // Closed while the modal is still closing (a visit): the modal restores the lock it found when it is hidden -
        // the page is given back after that
        $('#cancel').click();
        await wait(OverlayController.CLOSE_MS + 20);
        assert.equal(document.body.style.overflow, 'hidden', 'not yet: the modal is still there');
        document.body.classList.remove('modal-open');
        document.dispatchEvent(new window.Event('hidden.bs.modal', { bubbles: true }));
        assert.equal(document.body.getAttribute('style') ?? '', '');
        app.stop();
    },

    // --- the native screen's side (native_search_controller.js calls these) ---
    'native: the shell\'s text is not echoed back; a picked recent search and a scan are': async () => {
        const app = await page({ mode: 'native', recent: JSON.stringify(['ravensburger']) });
        const fills = [];
        $('.ss').addEventListener('site-search:fill', (event) => fills.push(event.detail.query));
        const panel = app.getControllerForElementAndIdentifier($('.ss'), 'site-search');

        panel.setQuery('trefl', { fromNative: true });
        await wait(rules.DEBOUNCE_MS + 30);
        assert.deepEqual(fills, []);
        assert.ok(requests.includes('/en/search/results?q=trefl'));
        assert.equal(input().type, 'hidden');

        panel.setQuery('', { fromNative: true });
        document.querySelector('.ss-recent-go').click();
        assert.deepEqual(fills, ['ravensburger']);

        input().value = '4005556123456';
        $('.ss').dispatchEvent(new window.CustomEvent('barcode-scanner:scanned', { detail: { code: '4005556123456' } }));
        assert.deepEqual(fills, ['ravensburger', '4005556123456'], 'the scanned code goes into the native field');
        assert.equal(JSON.parse(window.localStorage.getItem(KEY))[0], '4005556123456', 'and is a recent search');
        app.stop();
    },
    'native from the Community page: starts on Players, a cleared search goes back to it, an answer without chips keeps it': async () => {
        const app = await page({ mode: 'native', type: 'players' });
        const panel = app.getControllerForElementAndIdentifier($('.ss'), 'site-search');

        panel.setQuery('ann', { fromNative: true });
        await wait(rules.DEBOUNCE_MS + 30);
        assert.ok(requests.includes('/en/search/results?q=ann&type=players'), JSON.stringify(requests));

        // A chip picked, then the field cleared: the next search starts on Players again
        $('.ss-filter[data-type="all"]').click();
        await wait(rules.DEBOUNCE_MS + 30);
        panel.setQuery('', { fromNative: true });
        requests.length = 0;
        panel.setQuery('bob', { fromNative: true });
        await wait(rules.DEBOUNCE_MS + 30);
        assert.ok(requests.includes('/en/search/results?q=bob&type=players'), JSON.stringify(requests));

        // Only players came back (no chips row): the next text still asks for Players
        answerWithoutChips = true;
        try {
            panel.setQuery('carl', { fromNative: true });
            await wait(rules.DEBOUNCE_MS + 30);
            panel.setQuery('carla', { fromNative: true });
            await wait(rules.DEBOUNCE_MS + 30);
            assert.ok(requests.includes('/en/search/results?q=carla&type=players'), JSON.stringify(requests));
        } finally {
            answerWithoutChips = false;
        }
        app.stop();
    },
};

const results = {};
for (const [name, run] of Object.entries(scenarios)) {
    try {
        await run();
        results[name] = 'ok';
    } catch (error) {
        results[name] = String(error && error.stack ? error.stack : error);
    }
}

process.stdout.write(JSON.stringify({ scenarios: results }));
process.exit(0);
