// The cookies of "Remember my filters": assets/remembered_cookie.js, remembered_lists.js and the controller with the real Stimulus and jsdom's
// cookie jar, for tests/RememberedCookieScriptTest.php. Prints the observed facts as JSON.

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
const SITE = 'https://msp.test';
const PATH = '/en/marketplace';
const dom = new JSDOM('<body></body>', { url: SITE + PATH, pretendToBeVisual: true });
const w = dom.window;

for (const key of ['window', 'document', 'Element', 'HTMLElement', 'Node', 'MutationObserver', 'Event', 'CustomEvent', 'KeyboardEvent', 'MouseEvent']) {
    globalThis[key] = key === 'window' ? w : w[key];
}

const { session } = await import('@hotwired/turbo');
const { Application } = await import('@hotwired/stimulus');
const { installRememberedLists } = await import('../assets/remembered_lists.js');
const { tellTheServer } = await import('../assets/remembered_cookie.js');
const { default: RememberedList } = await import('../assets/controllers/remembered_list_controller.js');

w.performance.getEntriesByType = () => [{ type: 'navigate' }];
let visibility = 'visible';
Object.defineProperty(w.document, 'visibilityState', { get: () => visibility });
const settle = () => new Promise((done) => { setImmediate(() => setImmediate(done)); });
const keyOf = (list) => `msp-filters:${PLAYER}:${list}`;
const keep = (list, path, chosen, more = {}) => w.localStorage.setItem(keyOf(list), JSON.stringify({ path, private: null, seen: { newest: '', rows: 0 }, chosen, ...more, v: 1, at: 1 }));

// What the browser would send to an address, by name
const sentTo = (path) => Object.fromEntries((dom.cookieJar.getCookieStringSync(SITE + path) || '').split('; ').filter(Boolean).map((cookie) => {
    const [name, value] = cookie.split('=');

    return [name, JSON.parse(decodeURIComponent(value))];
}));
// The jar holds on to one that was deleted until somebody asks for it
const all = () => dom.cookieJar.serializeSync().cookies.map(({ key, path }) => `${key} ${path}`).filter((one) => { const [name, path] = one.split(' '); return name in sentTo(`${path}/x`.replace('//', '/')); }).sort();
const tell = (list, places) => tellTheServer({ player: PLAYER, list }, places, { isOpen: false }, w);
const facts = {};

// --- Where it goes along
keep('puzzles', '/en/puzzle', 'pieces=500');
keep('times', '/en/puzzle/*', 'first_try=1');
keep('achievement-points', '/en/ladder/achievement-points', 'country=cz');
keep('records', '/en/records /en/ladder/solo/500-pieces', 'period=month');
tell('puzzles', ['/en/puzzle']);
tell('times', ['/en/puzzle/*']);
tell('achievement-points', ['/en/ladder/achievement-points']);
tell('records', ['/en/records', '/en/ladder/solo/500-pieces']);
facts.sent = Object.fromEntries(['/en/puzzle', '/en/puzzle/018d', '/en/puzzle-brands', '/en/ladder/achievement-points', '/en/ladder/solo/500-pieces', '/en/records', '/en/home'].map((path) => [path, Object.keys(sentTo(path))]));
facts.entry = sentTo('/en/records').msp_kept_records;
const [cookie] = dom.cookieJar.getCookiesSync(SITE + '/en/records');
facts.how = { days: Math.round(cookie.maxAge / 86400), secure: cookie.secure, sameSite: cookie.sameSite };

// --- What never stands in one, also when there was one before
const refuses = (list, path, chosen, more) => {
    keep(list, path, 'pieces=500');
    tell(list, [path]);
    const before = all().length;
    keep(list, path, chosen, more);
    tell(list, [path]);

    return before - all().length;
};
facts.refused = {
    collection: refuses('results', `/en/player-results/${PLAYER}`, 'sort=fastest', { private: { collection: 'none', own: {} } }),
    fromACollection: refuses('puzzles', '/en/puzzle', 'pieces=500&list=collection%3A018d'),
    tooLong: refuses('marketplace', PATH, `manufacturer=${'a'.repeat(1600)}`),
    cleared: refuses('marketplace', PATH, ''),
};
w.localStorage.removeItem(keyOf('records'));
tell('records', ['/en/records', '/en/ladder/solo/500-pieces']);
facts.refused.off = sentTo('/en/records');

// --- The page writes it with the entry
const application = Application.start(w.document.documentElement);
application.register('remembered-list', RememberedList);
const about = JSON.stringify({ player: PLAYER, list: 'marketplace', seen: { newest: '', rows: 0 } }).replaceAll('"', '&quot;');
const html = (chosen, opened) => `<span data-remembered-list-target="state" data-state="${JSON.stringify({ chosen, private: null, opened, typed: false }).replaceAll('"', '&quot;')}"></span>
    <input type="checkbox" data-remembered-list-target="switch" data-action="change->remembered-list#remember" data-remembers="${about}">`;
const listeners = {};
const component = { on: (name, run) => { listeners[name] = run; }, off: () => {}, set: () => {}, element: null };
const now = () => {
    const { chosen, again } = sentTo(PATH).msp_kept_marketplace ?? {};

    return chosen === undefined ? null : [chosen, again];
};
const chooses = async (chosen) => {
    component.element.innerHTML = html(chosen, false);
    listeners['render:finished']();
    await settle();

    return now();
};
keep('marketplace', PATH, 'condition=new');
w.document.body.innerHTML = `<div data-controller="remembered-list"><div data-controller="live">${html('condition=new', true)}</div></div>`;
await settle();
component.element = w.document.querySelector('[data-controller="live"]');
component.element.dispatchEvent(new w.CustomEvent('live:connect', { bubbles: true, detail: { component } }));
facts.page = { open: now(), changed: await chooses('condition=like_new'), cleared: await chooses(''), again: await chooses('sort=price_asc') };
visibility = 'hidden';
w.document.dispatchEvent(new w.Event('visibilitychange'));
facts.page.inTheBackground = now();
visibility = 'visible';
w.document.dispatchEvent(new w.Event('visibilitychange'));
facts.page.back = now();
w.dispatchEvent(new w.Event('pagehide'));
facts.page.left = now();
const box = () => w.document.querySelector('input');
box().checked = false;
box().dispatchEvent(new w.Event('change', { bubbles: true }));
facts.page.off = now();
box().checked = true;
box().dispatchEvent(new w.Event('change', { bubbles: true }));
facts.page.on = now();

// Another language: the page of the old one has nothing any more
keep('marketplace', '/de/marketplace', 'condition=new');
tell('marketplace', ['/de/marketplace']);
w.document.body.innerHTML = '';
await settle();
w.document.body.innerHTML = `<div data-controller="remembered-list"><div data-controller="live">${html('condition=new', true)}</div></div>`;
await settle();
facts.page.language = [Object.keys(sentTo('/de/marketplace')), now()];
w.document.body.innerHTML = '';
await settle();

// --- Signing out: the next page is a guest's
installRememberedLists(session, w);
const arrives = (topics) => {
    w.document.body.innerHTML = topics;
    w.document.dispatchEvent(new w.Event('turbo:load'));
};
keep('times', '/en/puzzle/*', 'first_try=1');
tell('times', ['/en/puzzle/*']);
w.localStorage.setItem(`msp-filters:${PLAYER}:wishlist`, JSON.stringify({ chosen: 'q=1', seen: { newest: '', rows: 0 }, v: 1, at: 1 }));
arrives(`<div data-mercure-hub-topics-value='["/unread-count/${PLAYER}"]'></div>`);
facts.signedIn = all();
const entries = w.localStorage.length;
arrives('<p>Welcome</p>');
facts.signedOut = { cookies: all(), entriesStay: w.localStorage.length === entries };

console.log(JSON.stringify(facts));
process.exit(0);
