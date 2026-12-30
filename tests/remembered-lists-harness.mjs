// "Remember my filters" on the lists the server filters: assets/remembered_lists.js and its controller with the real Stimulus in jsdom,
// for tests/RememberedListsScriptTest.php. Turbo's visit and the Live component are faked. Prints the observed facts as JSON.

import { readFileSync } from 'node:fs';
import { createRequire, registerHooks } from 'node:module';
import { dirname, join } from 'node:path';
import { pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const LIBRARIES = {
    '@hotwired/stimulus': pathToFileURL(join(dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href,
    '@hotwired/turbo': 'data:text/javascript,export const session = { navigator: { currentVisit: null } };',
};

registerHooks({
    resolve(specifier, context, nextResolve) {
        return LIBRARIES[specifier] ? { url: LIBRARIES[specifier], format: 'module', shortCircuit: true } : nextResolve(specifier, context);
    },
});

const PLAYER = '018d0000-0000-0000-0000-00000000ada1';
const PATH = `/en/player-results/${PLAYER}`;
const KEY = `msp-filters:${PLAYER}:results`;
const w = new JSDOM('<body></body>', { url: `https://msp.test${PATH}`, pretendToBeVisual: true }).window;

for (const key of ['window', 'document', 'Element', 'HTMLElement', 'Node', 'MutationObserver', 'Event', 'CustomEvent', 'KeyboardEvent', 'MouseEvent']) {
    globalThis[key] = key === 'window' ? w : w[key];
}

const { session } = await import('@hotwired/turbo');
const { Application } = await import('@hotwired/stimulus');
const { installRememberedLists, withFilters } = await import('../assets/remembered_lists.js');
const { default: RememberedList } = await import('../assets/controllers/remembered_list_controller.js');

let loadedAs = 'navigate';
w.performance.getEntriesByType = () => [{ type: loadedAs }];
const timers = [];
w.setTimeout = (run, after) => timers.push({ run, after });
w.clearTimeout = (id) => { if (id) timers[id - 1] = null; };

w.isNativeApp = true;
const settle = () => new Promise((done) => { setImmediate(() => setImmediate(done)); });
const seen = (rows = 40) => ({ newest: '2026-12-20T10:00:00', rows });
const PRIVATE = { collection: 'none', own: {} };
const keep = (entry) => {
    w.localStorage.clear();
    if (entry !== null) w.localStorage.setItem(KEY, JSON.stringify({ path: PATH, private: null, seen: seen(), ...entry, v: 1, at: 1 }));
};
const kept = () => {
    const entry = JSON.parse(w.localStorage.getItem(KEY) ?? 'null');

    return entry && { chosen: entry.chosen, private: entry.private, rows: entry.seen.rows };
};
const state = (chosen = '', opened = false, ofTheOwner = null) => ({ chosen, private: ofTheOwner, opened });

const facts = {};
const application = Application.start(w.document.documentElement);
application.register('remembered-list', RememberedList);

// --- The request of the page
installRememberedLists(session, w);
const asks = (visit, { url = `https://msp.test${PATH}`, target = w.document.documentElement } = {}) => {
    session.navigator.currentVisit = visit;
    const fetchOptions = { headers: {} };
    target.dispatchEvent(new w.CustomEvent('turbo:before-fetch-request', { bubbles: true, detail: { url: new URL(url), fetchOptions } }));
    const header = fetchOptions.headers['X-Kept-Rows'];

    return header === undefined ? null : JSON.parse(decodeURIComponent(header));
};
const link = { action: 'advance' };
keep({ chosen: 'brand=Quillfish', private: PRIVATE });
facts.request = {
    link: asks(link),
    withReturn: asks(link, { url: `https://msp.test${PATH}?return=%2Fen%2Fhome` }) !== null,
    withAFilter: asks(link, { url: `https://msp.test${PATH}?difficulty%5B%5D=2` }),
    back: asks({ action: 'restore' }),
    refreshInPlace: asks({ action: 'replace', refresh: { scroll: 'preserve' } }),
    afterAPause: asks({ action: 'replace' }),
    frame: asks(link, { target: w.document.body }),
    somebodyElse: asks(link, { url: 'https://msp.test/en/player-results/018d0000-0000-0000-0000-00000000eeee' }),
    anotherPage: asks(link, { url: 'https://msp.test/en/marketplace' }),
};
keep({ chosen: 'brand=Quillfish', path: `/cs/vysledky/${PLAYER}` });
facts.request.inAnotherLanguage = asks(link);
keep({ chosen: '' });
facts.request.cleared = asks(link);
keep(null);
facts.request.off = asks(link);
facts.address = withFilters('results', `https://msp.test${PATH}?return=%2Fen%2Fhome&brand=Old&difficulty%5B0%5D=1`, 'pieces=1000&difficulty%5B0%5D=2');

// The marketplace and the puzzle database say nothing of a player in their address: the page the person comes from does
const keepFor = (list, path, chosen, player = PLAYER) => w.localStorage.setItem(`msp-filters:${player}:${list}`, JSON.stringify({ path, private: null, seen: { newest: '', rows: 0 }, chosen, v: 1, at: 1 }));
// As templates/base.html.twig writes it
const signedIn = (player) => `<div data-controller="mercure-hub" data-mercure-hub-topics-value='${JSON.stringify([`/conversations/${player}`, `/unread-count/${player}`]).replaceAll('/', '\\/')}'></div>`;
const goes = (address) => asks(link, { url: `https://msp.test${address}` });
w.localStorage.clear();
keepFor('marketplace', '/en/marketplace', 'condition=new');
keepFor('puzzles', '/en/puzzle', 'period=month');
facts.everybodys = { guest: goes('/en/marketplace') };
w.document.body.innerHTML = signedIn('018d0000-0000-0000-0000-00000000eeee');
facts.everybodys.anotherPlayer = goes('/en/marketplace');
w.document.body.innerHTML = signedIn(PLAYER);
Object.assign(facts.everybodys, {
    marketplace: goes('/en/marketplace'),
    puzzles: goes('/en/puzzle'),
    event: goes('/en/marketplace?event=x'),
    search: goes('/en/puzzle?search=cat'),
    onePuzzle: goes('/en/marketplace/puzzle/018d0002-0000-0000-0000-000000000001'),
});

// --- The list
const remembers = (rows) => JSON.stringify({ player: PLAYER, list: 'results', seen: seen(rows) }).replaceAll('"', '&quot;');
const inside = (said, rows = 40) => `<span data-remembered-list-target="state" data-state="${JSON.stringify(said).replaceAll('"', '&quot;')}"></span>
    <input type="checkbox" data-remembered-list-target="switch" data-action="change->remembered-list#remember" data-remembers="${remembers(rows)}">`;
const component = () => {
    const hooks = {};

    return {
        element: list().firstElementChild,
        sent: [],
        on(name, run) { hooks[name] = run; },
        off(name) { delete hooks[name]; },
        set(model, value) { this.sent.push([model, JSON.parse(value)]); },
        says: (name) => hooks[name]?.(),
        hooks,
    };
};
const list = () => w.document.querySelector('[data-controller]');
const opens = async (said, { visit = link, type = 'navigate', search = '', rows = 40 } = {}) => {
    session.navigator.currentVisit = visit;
    loadedAs = type;
    timers.length = 0;
    w.history.replaceState(null, '', PATH + search);
    w.document.body.innerHTML = `<div data-controller="remembered-list"${visit === null ? ' class="opens-later"' : ''}><div data-controller="live">${inside(said, rows)}</div></div>`;
    await settle();
    const live = component();
    list().firstElementChild.dispatchEvent(new w.CustomEvent('live:connect', { bubbles: true, detail: { component: live } }));

    return live;
};
const render = async (live, said) => {
    list().firstElementChild.innerHTML = inside(said);
    live.says('render:finished');
    await settle();
};
const look = (live) => ({ waits: list().classList.contains('opens-later'), sent: live.sent, search: w.location.search, on: w.document.querySelector('input').checked });

keep({ chosen: 'brand=Quillfish', private: PRIVATE });
let live = await opens(state('brand=Quillfish', true, PRIVATE), { search: '?return=%2Fen%2Fhome' });
facts.opened = { ...look(live), history: JSON.stringify(w.history.state) };
await render(live, state('brand=Quillfish', true, PRIVATE));
facts.showMore = kept();
// The apps ask for the list again behind the scenes, and a collection is gone meanwhile
live.element.setAttribute('data-msp-quiet-render', '');
await render(live, state('brand=Quillfish'));
facts.quiet = kept();
live.element.removeAttribute('data-msp-quiet-render');
await render(live, state('pieces=500'));
facts.changed = { ...look(live), kept: kept() };
await render(live, state(''));
facts.cleared = { on: look(live).on, kept: kept() };

keep({ chosen: 'brand=Quillfish', path: `/cs/vysledky/${PLAYER}` });
await opens(state('', false));
facts.path = JSON.parse(w.localStorage.getItem(KEY)).path === PATH;

// A brand that is gone for now is not forgotten
keep({ chosen: 'brand=Gone&sort=fastest' });
live = await opens(state('sort=fastest', true));
facts.gone = { search: look(live).search, kept: kept() };

keep({ chosen: 'brand=Quillfish', private: PRIVATE });
live = await opens(state(), { visit: null });
facts.fullLoad = { ...look(live), waitsFor: timers.find(Boolean).after };
await render(live, state('brand=Quillfish', true, PRIVATE));
facts.fullLoadAnswered = { ...look(live), kept: kept() };
live = await opens(state(), { visit: null });
live.says('response:error');
facts.failed = look(live).waits;
live = await opens(state(), { visit: null });
timers.find(Boolean).run();
facts.noAnswer = look(live).waits;
await render(live, state('brand=Quillfish', true, PRIVATE));
facts.lateAnswer = kept();

live = await opens(state('brand=Quillfish'), { visit: null, type: 'reload', search: '?brand=Quillfish' });
facts.reloaded = look(live);
// Pulled to refresh in the apps: a full load like a new one, at the address the page was opened with. The page before says which it was
const leaves = (path) => {
    w.history.replaceState(null, '', path);
    w.dispatchEvent(new w.Event('pagehide'));
};
leaves(PATH);
facts.pulled = look(await opens(state(), { visit: null }));
facts.pulledWithTheAddress = look(await opens(state('brand=Quillfish'), { visit: null, search: '?brand=Quillfish' }));
facts.linkAfterAPull = asks(link);
leaves('/en/faq');
facts.fromAnotherPage = look(await opens(state(), { visit: null }));
w.sessionStorage.clear();
// The apps bring the page up to date after a pause: its request has the private ones, but for an address with a filter
const pause = { action: 'replace' };
keep({ chosen: '', private: PRIVATE });
facts.afterAPausePrivate = look(await opens(state('', false, PRIVATE), { visit: pause }));
keep({ chosen: 'brand=Quillfish', private: PRIVATE });
facts.afterAPauseWithTheAddress = look(await opens(state('brand=Quillfish'), { visit: pause, search: '?brand=Quillfish' }));
live = await opens(state('pieces=500'), { visit: null, type: 'reload', search: '?pieces=500' });
facts.reloadedElse = look(live);
live = await opens(state(), { visit: { action: 'restore' } });
facts.back = look(live);
live = await opens(state('pieces=500'), { search: '?pieces=500' });
facts.linkWithAFilter = { ...look(live), kept: kept() };
live = await opens(state(), { visit: null, rows: 41 });
facts.added = { ...look(live), kept: kept() };

// The page's own line before the rows, while the browser loads it: do the rows wait, and with room for the line about last time?
const [, line] = /<script>([\s\S]*?)<\/script>/.exec(readFileSync(new URL('../templates/filters/_remembered_rows.html.twig', import.meta.url), 'utf8'));
const loads = ({ type = 'navigate', search = '', rows = 40, said = '', left = '/en/faq' } = {}) => {
    w.document.body.innerHTML = `<div data-controller="collection-filter"><span data-state="${JSON.stringify(state(said)).replaceAll('"', '&quot;')}"></span><div></div></div>`;
    const shapes = list().lastElementChild;
    Object.assign(shapes.dataset, { kept: KEY, seen: JSON.stringify(seen(rows)) });
    new Function('document', 'localStorage', 'sessionStorage', 'location', 'performance', 'setTimeout', line)(
        { readyState: 'loading', currentScript: { previousElementSibling: shapes } }, w.localStorage, { getItem: (key) => (key === 'msp-last-page' ? left : null) }, { search, pathname: PATH }, { getEntriesByType: () => [{ type }] }, () => {},
    );

    return [...list().classList].join(' ');
};
keep({ chosen: 'brand=Quillfish&sort=fastest' });
facts.room = {
    filters: loads(),
    reload: loads({ type: 'reload' }),
    pulled: loads({ left: PATH }),
    address: loads({ search: '?return=x' }),
    added: loads({ rows: 41 }),
};
keep({ chosen: '', private: PRIVATE });
facts.room.private = loads();
keep({ chosen: 'category=duo&sort=fastest' });
facts.room.order = loads();
keep({ chosen: 'period=month&sortBy=a-z' });
facts.room.database = loads();
keep({ chosen: '' });
facts.room.cleared = loads();
keep(null);
facts.room.off = loads();

// --- The puzzle database: its window is picked without a wheel, a search takes the window away, and an address with filters brings the
// list only after the page
const PUZZLES = JSON.stringify({ player: PLAYER, list: 'puzzles', seen: { newest: '', rows: 0 } }).replaceAll('"', '&quot;');
const searched = (chosen, typed = false) => `<span data-remembered-list-target="state" data-state="${JSON.stringify({ ...state(chosen), typed }).replaceAll('"', '&quot;')}"></span>
    <input type="checkbox" data-remembered-list-target="switch" data-remembers="${PUZZLES}">`;
const database = async (html, search = '') => {
    session.navigator.currentVisit = link;
    w.history.replaceState(null, '', `/en/puzzle${search}`);
    w.document.body.innerHTML = `<div data-controller="remembered-list"><div data-controller="live">${html}</div></div>`;
    await settle();
    const puzzles = component();
    list().firstElementChild.dispatchEvent(new w.CustomEvent('live:connect', { bubbles: true, detail: { component: puzzles } }));

    return puzzles;
};
const answers = async (puzzles, html, quiet = null) => {
    if (quiet !== null) puzzles.element.setAttribute('data-msp-quiet-render', quiet);
    puzzles.element.innerHTML = html;
    puzzles.says('render:finished');
    puzzles.element.removeAttribute('data-msp-quiet-render');
    await settle();

    return JSON.parse(w.localStorage.getItem(`msp-filters:${PLAYER}:puzzles`)).chosen;
};
w.localStorage.clear();
keepFor('puzzles', '/en/puzzle', '');
let puzzles = await database(searched(''));
facts.database = {
    windowPicked: await answers(puzzles, searched('period=month'), 'tapped'),
    appsRefresh: await answers(puzzles, searched(''), ''),
};
await answers(puzzles, searched('period=month'), 'tapped');
facts.database.searched = await answers(puzzles, searched('', true));
facts.database.filterWhileSearched = await answers(puzzles, searched('pieces=500', true));

keepFor('puzzles', '/en/puzzle', 'brand=Quillfish');
puzzles = await database('', '?pieces=1000');
facts.database.lateList = { kept: await answers(puzzles, searched('pieces=1000')), sent: puzzles.sent, on: w.document.querySelector('input').checked };
puzzles = await database('', '?campaign=x');
facts.database.lateAsks = { kept: await answers(puzzles, searched('')), sent: puzzles.sent };

// The switch
keep(null);
live = await opens(state('pieces=500'), { search: '?pieces=500' });
await render(live, state('pieces=1000'));
facts.off = { on: look(live).on, kept: kept() };
const flip = () => {
    const input = w.document.querySelector('input');
    input.checked = !input.checked;
    input.dispatchEvent(new w.Event('change', { bubbles: true }));
};
flip();
facts.switchedOn = { on: look(live).on, kept: kept() };
flip();
facts.switchedOff = { on: look(live).on, kept: kept() };

w.document.body.innerHTML = '';
await settle();
facts.left = Object.keys(live.hooks).length;

console.log(JSON.stringify(facts));
process.exit(0);
