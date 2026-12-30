// "Remember my filters" on a page whose address is its filters: assets/remembered_lists.js and remembered_page_controller.js with the real
// Stimulus in jsdom, for tests/RememberedPagesScriptTest.php. Turbo's visits are faked. Prints the observed facts as JSON.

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
const KEY = `msp-filters:${PLAYER}:records`;
const BOARD = '/en/ladder/solo/500-pieces';
const PAIRS = '/en/ladder/pairs/500-pieces';
const PLACES = `/en/records ${BOARD} ${PAIRS}`;
const w = new JSDOM('<body></body>', { url: `https://msp.test${BOARD}`, pretendToBeVisual: true }).window;

for (const key of ['window', 'document', 'Element', 'HTMLElement', 'Node', 'MutationObserver', 'Event', 'CustomEvent', 'KeyboardEvent', 'MouseEvent']) {
    globalThis[key] = key === 'window' ? w : w[key];
}

const { session } = await import('@hotwired/turbo');
const { Application } = await import('@hotwired/stimulus');
const { installRememberedLists } = await import('../assets/remembered_lists.js');
const { default: LeaderboardsNav } = await import('../assets/controllers/leaderboards_nav_controller.js');
const { default: RememberedPage } = await import('../assets/controllers/remembered_page_controller.js');

let loadedAs = 'navigate';
w.performance.getEntriesByType = () => [{ type: loadedAs }];
w.setTimeout = (run) => { w.giveUp = run; return 1; };
w.clearTimeout = () => {};
w.isNativeApp = true;
const visits = [];
w.Turbo = { visit: (href, { action }) => visits.push([href.replace('https://msp.test', ''), action]) };
const settle = () => new Promise((done) => { setImmediate(() => setImmediate(done)); });
const keep = (chosen) => {
    w.localStorage.clear();
    if (chosen !== null) w.localStorage.setItem(KEY, JSON.stringify({ path: PLACES, private: null, seen: { newest: '', rows: 0 }, chosen, v: 1, at: 1 }));
};
const kept = () => {
    const { chosen, path } = JSON.parse(w.localStorage.getItem(KEY) ?? '{}');

    return chosen === undefined ? null : { chosen, isEverywhere: path === PLACES };
};

const application = Application.start(w.document.documentElement);
application.register('remembered-page', RememberedPage);
application.register('leaderboards-nav', LeaderboardsNav);
installRememberedLists(session, w);

const attribute = (value) => JSON.stringify(value).replaceAll('"', '&quot;');
let player = PLAYER;
const topics = () => `<div data-mercure-hub-topics-value="${attribute([`/unread-count/${player}`])}"></div>`;

// The page's request as Turbo makes it: what the server is told
const asks = (address, action = 'advance') => {
    session.navigator.currentVisit = { action };
    const fetchOptions = { headers: {} };
    w.document.documentElement.dispatchEvent(new w.CustomEvent('turbo:before-fetch-request', { bubbles: true, detail: { url: new URL(address, 'https://msp.test'), fetchOptions } }));
    const header = fetchOptions.headers['X-Kept-Rows'];

    return header === undefined ? null : JSON.parse(decodeURIComponent(header))[0].opens.chosen;
};

// The page the server answered with: what is on, and whether that came from the browser
const arrives = async (address, { chosen = '', opened = false, says = address, visit = 'advance', type = 'navigate', preview = false } = {}) => {
    session.navigator.currentVisit = visit === null ? null : { action: visit, restorationIdentifier: address };
    loadedAs = type;
    visits.length = 0;
    w.document.documentElement.toggleAttribute('data-turbo-preview', preview);
    w.history.replaceState(null, '', address);
    const about = attribute({ player, list: 'records', seen: { newest: '', rows: 0 } });
    w.document.body.innerHTML = `${topics()}<div class="opens-later" data-controller="remembered-page" data-action="turbo:click->remembered-page#chooses turbo:submit-start->remembered-page#chooses"
        data-remembered-page-places-value="${PLACES}" data-remembered-page-address-value="${says}">
        <a class="clear" href="${BOARD}">Clear all</a><form class="sheet" data-turbo-frame="_top" action="/en/records"></form>
        <a class="pairs" href="${PAIRS}/country/cz?first_try=1">Pairs</a><a class="puzzler" href="/en/player-profile/ada">Ada</a><a class="own-row" href="#own-row">Your row</a>
        <span data-remembered-page-target="state" data-state="${attribute({ chosen, private: null, opened })}"></span>
        <p data-remembered-page-target="note" ${opened ? '' : 'hidden'}></p>
        <input type="checkbox" data-remembered-page-target="switch" data-action="remembered-page#remember" data-remembers="${about}">
        <form class="more" data-turbo-stream action="/en/ladder-rows/solo/500"></form><turbo-frame><a class="longer" href="${BOARD}?limit=48">Show more</a></turbo-frame></div>`;
    await settle();
    const facts = look();
    if (!preview) w.document.dispatchEvent(new w.Event('turbo:load'));

    return facts;
};
const page = () => w.document.querySelector('[data-controller]');
const look = () => ({
    waits: page().classList.contains('opens-later'),
    line: !page().querySelector('p').hidden,
    asked: visits.map(([address, action]) => `${action} ${address}`),
    address: w.location.pathname + w.location.search,
});
const taps = (selector, event = 'turbo:click') => page().querySelector(selector).dispatchEvent(new w.CustomEvent(event, { bubbles: true }));

const CZECH = 'country=cz&first_try=1';
const OPENED = { chosen: CZECH, opened: true, says: `${BOARD}/country/cz?first_try=1` };
const facts = {};

keep(CZECH);
w.document.body.innerHTML = topics();
facts.told = {
    board: asks(BOARD),
    pairs: asks(PAIRS),
    otherPieces: asks('/en/records?type=solo&pieces=750'),
    withAFilter: asks(`${BOARD}?unboxed=1`),
    countryInThePath: asks(`${BOARD}/country/de`),
    back: asks(BOARD, 'restore'),
    anotherPage: asks('/en/faq'),
};
facts.arrives = await arrives(BOARD, OPENED);
// The apps bring the page up to date after a pause: its address has the filters by now, the country in the path
const [ITS_ADDRESS, AS_KEPT] = [OPENED.says, { chosen: CZECH, visit: 'replace' }];
facts.afterAPause = await arrives(ITS_ADDRESS, AS_KEPT);
w.document.body.innerHTML = topics();
await settle();
w.history.replaceState(null, '', '/en/msp-rating');
w.document.dispatchEvent(new w.Event('turbo:load'));
facts.sameAddressFromATab = await arrives(ITS_ADDRESS, AS_KEPT);
facts.fromALink = await arrives(`${BOARD}?unboxed=1`, { chosen: 'unboxed=1' });
facts.keptByALink = kept();

// "Clear all" leads to the bare address: that is their choice, so nothing is added to it and it is kept
await arrives(BOARD, OPENED);
taps('.clear');
facts.cleared = { told: asks(BOARD), page: await arrives(BOARD), kept: kept() };
facts.nextVisit = asks(PAIRS);

// The sheet's form: Turbo fetches it as a form and the page arrives with the answer
keep(CZECH);
await arrives(BOARD, OPENED);
taps('.sheet', 'turbo:submit-start');
facts.sent = { page: await arrives(`${BOARD}?unboxed=1`, { chosen: 'unboxed=1' }), kept: kept() };
taps('.sheet', 'turbo:submit-start');
await arrives(BOARD, { chosen: '', preview: true });
facts.copyFirst = kept();
await arrives(`${BOARD}?period=this-year`, { chosen: 'period=this-year' });
facts.thenThePage = kept();

// More rows of the same board are no choice of a filter
keep(CZECH);
await arrives(BOARD, OPENED);
taps('.more', 'turbo:submit-start');
taps('.longer');
taps('.puzzler');
taps('.own-row');
facts.moreRows = asks(BOARD);

// Another type of the same board carries the filters in its link: they are still the ones from last time, until one of them changes
const ON_PAIRS = `${PAIRS}/country/cz?first_try=1`;
await arrives(BOARD, OPENED);
taps('.pairs');
facts.pairs = { page: await arrives(ON_PAIRS, { chosen: CZECH }), kept: kept() };
await arrives(`${BOARD}?unboxed=1`, { chosen: 'unboxed=1' });
taps('.pairs');
facts.pairsByHand = await arrives(ON_PAIRS, { chosen: CZECH });

// A page the browser loaded itself
const LOADED = { visit: null };
facts.loaded = await arrives(BOARD, LOADED);
facts.loadedTold = asks(BOARD, 'replace');
facts.loadedAnswer = await arrives(BOARD, { ...OPENED, visit: 'replace' });
await arrives(BOARD, LOADED);
facts.dropped = await arrives(BOARD, { visit: 'replace' });
await arrives(BOARD, LOADED);
w.giveUp();
facts.noAnswer = look();
// The visit of the page before is not this one's
await arrives('/en/faq');
facts.reloaded = await arrives(`${BOARD}?country=cz&first_try=1`, { chosen: CZECH, visit: null, type: 'reload' });
facts.loadedLink = await arrives(`${BOARD}?country=cz&first_try=1`, { chosen: CZECH, visit: null });
facts.loadedCountry = await arrives(`${BOARD}/country/de`, { chosen: 'country=de', visit: null });
w.sessionStorage.setItem('msp-last-page', BOARD);
facts.pulled = await arrives(BOARD, LOADED);
await arrives('/en/faq');
w.sessionStorage.clear();

// Back: with the line where it stood
await arrives(BOARD, OPENED);
facts.back = await arrives(BOARD, { chosen: CZECH, visit: 'restore' });
await arrives(`${BOARD}?unboxed=1`, { chosen: 'unboxed=1' });
facts.backToALink = await arrives(`${BOARD}?unboxed=1`, { chosen: 'unboxed=1', visit: 'restore' });

// Somebody else signs in on the same browser: the first one's filters neither open nor change, and are there when they come back
keep(CZECH);
player = '018d0000-0000-0000-0000-00000000be11';
w.document.body.innerHTML = topics();
facts.somebodyElse = { told: asks(BOARD) };
facts.somebodyElse.page = await arrives(BOARD);
taps('.sheet', 'turbo:submit-start');
await arrives(`${BOARD}?unboxed=1`, { chosen: 'unboxed=1' });
w.document.querySelector('[data-remembers]').click();
facts.somebodyElse.theirs = JSON.parse(w.localStorage.getItem(KEY.replace(PLAYER, player))).chosen;
facts.somebodyElse.toldTheirs = asks(BOARD);
facts.somebodyElse.first = kept();
player = PLAYER;
w.document.body.innerHTML = topics();
facts.somebodyElse.back = asks(BOARD);

// The tabs above the boards: a filter from last time stays with its board
const tab = async (line, isLive, search) => {
    w.history.replaceState(null, '', `/en/msp-rating${search}`);
    w.document.body.innerHTML = `<nav data-controller="leaderboards-nav" data-action="click->leaderboards-nav#carryFilters" data-leaderboards-nav-live-filters-value="${isLive}">
        <a class="leaderboards-nav-pill" href="/en/ladder/level?country=cz" data-base="/en/ladder/level" ${isLive ? 'data-country-param="country"' : ''}>Level</a></nav>
        <div ${line === 'hidden' ? 'hidden' : ''}>${line === null ? '' : '<p data-testid="remembered-note"></p>'}</div>`;
    await settle();
    const link = w.document.querySelector('a');
    link.addEventListener('click', (event) => event.preventDefault());
    link.click();

    return link.getAttribute('href');
};
facts.tabs = {
    fromLastTime: await tab('seen', false, ''),
    chosenNow: await tab('hidden', false, ''),
    ratingFromLastTime: await tab('seen', true, '?country=cz'),
    ratingChosenNow: await tab(null, true, '?country=de'),
};

keep(null);
facts.off = { told: asks(BOARD), page: await arrives(BOARD, LOADED), on: page().querySelector('input').checked };
await arrives(`${BOARD}?unboxed=1`, { chosen: 'unboxed=1' });
page().querySelector('input').click();
facts.switchedOn = kept();
page().querySelector('input').click();
facts.switchedOff = kept();

console.log(JSON.stringify(facts));
process.exit(0);
