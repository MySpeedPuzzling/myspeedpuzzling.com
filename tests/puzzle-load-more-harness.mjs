// The puzzle list's "Show more" (assets/controllers/puzzle_load_more_controller.js, the real Stimulus in jsdom) for
// tests/PuzzleLoadMoreScriptTest.php: in the apps the list is a class B page - a copy kept for Back holds its appended pages
// (`data-msp-refresh-hold` = their number) and must not load them again; a fresh page with pages remembered loads them.
// Input on stdin: {scenario}; prints the observed facts as JSON.

import { readFileSync } from 'node:fs';
import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const input = JSON.parse(readFileSync(0, 'utf8'));
const stimulusUrl = pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href;

registerHooks({
    resolve(specifier, context, nextResolve) {
        if (specifier === '@hotwired/stimulus') {
            return { url: stimulusUrl, format: 'module', shortCircuit: true };
        }
        // Turbo's session: only the restoration identifier of this history entry
        if (specifier === '@hotwired/turbo') {
            return { url: 'data:text/javascript,export const session = { restorationIdentifier: "r1" };', format: 'module', shortCircuit: true };
        }

        // The live component library: getComponent() answers a fake whose hooks the scenario can run (globalThis.liveHooks)
        if (specifier === '@symfony/ux-live-component') {
            return { url: 'data:text/javascript,export const getComponent = async () => ({ set: (name, value) => globalThis.liveSet.push([name, value]), render: async () => { globalThis.liveSet.push(["render"]); }, on: (name, callback) => { (globalThis.liveHooks[name] ??= []).push(callback); }, off: () => {} });', format: 'module', shortCircuit: true };
        }

        return nextResolve(specifier, context);
    },
});

const hold = input.hold ? `<span hidden data-msp-refresh-hold="${input.hold}"></span>` : '';
// `midLoad`: the copy was taken while a page loaded - the button disabled, the spinner shown, the label hidden
const midLoad = input.midLoad === true;
// `quiet`: the background refresh re-renders the component (its root carries `data-msp-quiet-render`); `busy`: the library
// re-renders it (a filter: `aria-busy` on the root)
const quiet = input.quiet === true ? ' data-msp-quiet-render' : (input.busy === true ? ' aria-busy="true"' : '');
// Rows keyed like the list's own (`puzzle-list-item-<id>`)
const items = (from, count) => Array.from({ length: count }, (_, i) => `<div class="item" id="puzzle-list-item-${from + i}">puzzle ${from + i}</div>`).join('');
// The shared end of a list (templates/_show_more.html.twig)
const end = (page, busy = false) => `<div class="show-more"><button type="button" data-action="puzzle-load-more#load" data-puzzle-load-more-target="button" data-next-url="/en/puzzle-search-items?page=${page}"${busy ? ' disabled' : ''}>`
    + `<span data-show-more-label>Show 2 more</span><span data-show-more-wheel class="${busy ? '' : 'd-none'}"></span></button>`
    + `<p><span data-show-more-count>2 of 40</span><span data-show-more-all>. <button type="button" id="all" data-action="puzzle-load-more#loadAll" data-puzzle-load-more-target="all" data-next-url="/en/puzzle-search-items?page=${page}&all=1">Show all</button></span></p></div>`;
const dom = new JSDOM(`<!doctype html><html><body><div id="root" data-controller="live"${quiet}><div data-controller="puzzle-load-more">`
    + `<div data-puzzle-load-more-target="grid">${hold}${items(1, 2 + 2 * (Number(input.hold) || 0))}</div>`
    + `<div data-puzzle-load-more-target="footer">${end(2 + (Number(input.hold) || 0), midLoad)}</div>`
    // `kept`: a list Back asks the server for (the marketplace). It says so only once there is something to keep
    + (input.kept === true ? `<div hidden data-puzzle-load-more-target="kept">${input.asLastTime ? `<span data-kept-rows='{"of":"marketplace","list":"abc","rows":2,"asLastTime":true}'></span>` : ''}</div>` : '')
    + '</div></div></body></html>', { url: 'https://msp.test/en/puzzle' });
const { window } = dom;
for (const name of ['window', 'document', 'MutationObserver', 'Element', 'HTMLElement', 'Node', 'Event', 'CustomEvent', 'MouseEvent', 'KeyboardEvent', 'sessionStorage', 'location']) {
    globalThis[name] = name === 'window' ? window : window[name];
}
window.isNativeApp = input.app !== false;
window.scrollTo = () => {};

const fetched = [];
globalThis.liveHooks = {};
globalThis.liveSet = [];
// The controller reads `ok` and `json()` of the puzzle_search_items answer; `lastPage`: a popular window's last page -
// no more, the footer's "Browse all puzzles" in `endHtml`
globalThis.fetch = async (url, { headers } = {}) => {
    fetched.push(String(url));
    globalThis.liveHeader = headers?.['X-Kept-Rows'] ?? null;

    // Signed out in another tab: the server has another list
    if (input.otherList === true) {
        return { ok: false, status: 409, json: async () => ({ grown: { page: 2 } }) };
    }

    // `newOnTop` offers came in above since the page was opened: 40 are there, every place has moved down by as many
    if (input.newOnTop) {
        const offset = Number(new URL(String(url), 'https://msp.test').searchParams.get('offset'));
        const next = offset + 2;

        return { ok: true, json: async () => ({ html: items(offset + 1 - input.newOnTop, 2), hasMore: next < 40, nextUrl: `/en/marketplace-offers?offset=${next}`, allUrl: null, buttonLabel: 'Show 2 more', countLabel: `${next} of 40`, keptRows: '{"of":"marketplace","list":"abc","rows":21}', grown: { page: next / 2 } }) };
    }

    const page = Number(new URL(String(url), 'https://msp.test').searchParams.get('page'));

    // An event's divider comes in every answer with an offer to ask for
    if (input.kept === true) {
        const divider = '<div class="item" role="separator" id="divider">not packed yet</div>';

        return { ok: true, json: async () => ({ html: divider + items(page * 2 - 1, 2), hasMore: true, nextUrl: `/en/marketplace-offers?page=${page + 1}`, allUrl: null, buttonLabel: 'Show 2 more', countLabel: `${page * 2} of 40`, keptRows: '{"of":"marketplace","list":"abc","rows":21}', grown: { page } }) };
    }

    // `overlap`: the page starts one row early (the read-time guard left a puzzle of an earlier page out) - its first row
    // is the grid's last one
    if (input.overlap === true) {
        return { ok: true, json: async () => ({ html: items(page * 2 - 2, 3), hasMore: true, nextUrl: `/en/puzzle-search-items?page=${page + 1}`, allUrl: page > 3 ? null : `/en/puzzle-search-items?page=${page + 1}&all=1`, buttonLabel: 'Show 1 more', countLabel: `${page * 2} of 40` }) };
    }

    if (new URL(String(url), 'https://msp.test').searchParams.get('all') === '1') {
        return { ok: true, json: async () => ({ html: items(page * 2 - 1, 10), hasMore: false, nextUrl: null }) };
    }

    if (input.lastPage === true) {
        return { ok: true, json: async () => ({ html: items(page * 2 - 1, 2), hasMore: false, nextUrl: null, endHtml: '<a data-testid="popular-browse-all" href="/en/puzzle?period=all-time">Browse all puzzles</a>' }) };
    }

    return { ok: true, json: async () => ({ html: items(page * 2 - 1, 2), hasMore: true, nextUrl: `/en/puzzle-search-items?page=${page + 1}`, allUrl: page > 3 ? null : `/en/puzzle-search-items?page=${page + 1}&all=1`, buttonLabel: 'Show 1 more', countLabel: `${page * 2} of 40` }) };
};

// What the list remembered for this history entry (Back after "Show more" twice, scrolled)
if (input.remembered) {
    window.sessionStorage.setItem('msp-load-more:r1:/en/puzzle', JSON.stringify({ pages: input.remembered, all: input.rememberedAll === true, y: 900 }));
}

const { Application } = await import('@hotwired/stimulus');
const { default: LoadMore } = await import('../assets/controllers/puzzle_load_more_controller.js');
const application = Application.start(window.document.documentElement);
application.register('puzzle-load-more', LoadMore);
const settle = () => new Promise((resolve) => setTimeout(resolve, 50));
await settle();

const grid = () => window.document.querySelector('[data-puzzle-load-more-target="grid"]');
const items_ = () => grid().querySelectorAll('.item').length;
// The mark of the appended pages: a hidden child of the grid
const hold_ = () => grid().querySelector('[data-msp-refresh-hold]')?.getAttribute('data-msp-refresh-hold') ?? null;
const button = () => window.document.querySelector('button');
const buttonState = () => ({
    disabled: button()?.disabled ?? null,
    wheel: window.document.querySelector('[data-show-more-wheel]')?.classList.contains('d-none') === false,
    busy: button()?.getAttribute('aria-busy') ?? null,
});
const out = { fetchedAtConnect: [...fetched], itemsAtConnect: items_(), holdAtConnect: hold_(), gridAttribute: grid().hasAttribute('data-msp-refresh-hold'), buttonAtConnect: buttonState() };

// While a page loads the footer is busy (a page in that state is not kept for Back)
if (input.busyWhileLoading) {
    let release;
    const gate = new Promise((resolve) => {
        release = resolve;
    });
    const real = globalThis.fetch;
    globalThis.fetch = async (url) => {
        await gate;
        return real(url);
    };
    button().dispatchEvent(new window.MouseEvent('click', { bubbles: true }));
    await settle();
    out.whileLoading = buttonState();
    release();
    await settle();
    out.afterLoading = buttonState();
}

// Tapped while the background refresh re-renders the component: the load waits for that render (it puts page one's grid
// and button in place), then loads from the button it left
if (input.quiet || input.busy) {
    button().dispatchEvent(new window.MouseEvent('click', { bubbles: true }));
    await settle();
    out.fetchedWhileQuiet = [...fetched];
    // The render's answer: page one's grid and button
    grid().innerHTML = items(1, 2);
    window.document.querySelector('[data-puzzle-load-more-target="footer"]').innerHTML = end(2);
    window.document.getElementById('root').removeAttribute('data-msp-quiet-render');
    window.document.getElementById('root').removeAttribute('aria-busy');
    await settle();
    await settle();
    out.afterQuiet = { fetched: [...fetched], items: items_(), hold: hold_() };
}

// Another filter is chosen while the next page is on its way: the list is another one when the answer comes
if (input.filterMeanwhile) {
    const real = globalThis.fetch;
    let release;
    const gate = new Promise((resolve) => {
        release = resolve;
    });
    globalThis.fetch = async (url) => {
        await gate;
        return real(url);
    };
    button().dispatchEvent(new window.MouseEvent('click', { bubbles: true }));
    await settle();
    grid().innerHTML = items(50, 2);
    window.document.querySelector('[data-puzzle-load-more-target="footer"]').innerHTML = end('2&brand=x');
    release();
    await settle();
    out.filteredMeanwhile = { ids: [...grid().querySelectorAll('.item')].map((row) => row.id), button: buttonState(), set: globalThis.liveSet };
}

if (input.newOnTop || input.otherList) {
    for (let tap = 0; tap < (input.taps ?? 1); tap++) {
        button().dispatchEvent(new window.MouseEvent('click', { bubbles: true }));
        await settle();
    }

    out.tapped = {
        ids: [...grid().querySelectorAll('.item')].map((row) => Number(row.id.replace('puzzle-list-item-', ''))),
        fetched: fetched.map((url) => new URL(url, 'https://msp.test').searchParams.get('offset')),
        said: window.document.querySelector('[data-kept-rows]')?.dataset.keptRows ?? null,
        header: globalThis.liveHeader === null ? null : decodeURIComponent(globalThis.liveHeader),
        button: buttonState(),
        set: globalThis.liveSet,
    };
} else if (input.kept && !input.filterMeanwhile) {
    const load = async () => {
        button().dispatchEvent(new window.MouseEvent('click', { bubbles: true }));
        await settle();
    };
    const rows = () => [...grid().querySelectorAll('.item')].map((row) => row.id.replace('puzzle-list-item-', ''));
    const said = () => window.document.querySelector('[data-kept-rows]')?.dataset.keptRows ?? null;
    await load();
    out.first = { rows: rows(), said: said() };
    // One was sold here, another reserved: a stream takes the first away and puts a new element in the second one's place
    window.document.getElementById('puzzle-list-item-1').remove();
    window.document.getElementById('puzzle-list-item-4').outerHTML = '<div class="item" id="puzzle-list-item-4">reserved</div>';
    await load();
    out.second = { rows: rows(), said: said(), fetched: [...fetched], set: globalThis.liveSet, hold: hold_(), stored: window.sessionStorage.length };
    globalThis.liveHooks['render:started'].forEach((callback) => callback());
    out.rendered = rows();
}

if (input.thenLoad || input.thenAll) {
    window.document.querySelector(input.thenAll ? '#all' : 'button').dispatchEvent(new window.MouseEvent('click', { bubbles: true }));
    await settle();
    out.afterLoad = {
        items: items_(),
        hold: hold_(),
        fetched: [...fetched],
        hidden: grid().querySelector('[data-msp-refresh-hold]')?.hidden ?? null,
        appended: grid().querySelectorAll('.item[data-msp-appended]').length,
        ids: [...grid().querySelectorAll('.item')].map((row) => row.id),
        footer: window.document.querySelector('[data-puzzle-load-more-target="footer"]').innerHTML,
        label: window.document.querySelector('[data-show-more-label]')?.textContent ?? null,
        count: window.document.querySelector('[data-show-more-count]')?.textContent ?? null,
        allUrl: window.document.querySelector('[data-show-more-all]:not([hidden]) button')?.dataset.nextUrl ?? null,
        kept: window.sessionStorage.getItem('msp-load-more:r1:/en/puzzle'),
    };
}

// The component re-renders (a window switch, a filter): the library's `render:started` - the appended rows go first
if (input.thenRender) {
    (globalThis.liveHooks['render:started'] ?? []).forEach((callback) => callback());
    out.afterRender = { items: items_(), appended: grid().querySelectorAll('[data-msp-appended]').length };
}

if (input.thenFilter) {
    // A filter change: the library replaces the footer with page one's button
    window.document.querySelector('[data-puzzle-load-more-target="footer"]').innerHTML = end('2&brand=x');
    await settle();
    out.afterFilter = { hold: hold_() };
}

process.stdout.write(JSON.stringify(out));
process.exit(0);
