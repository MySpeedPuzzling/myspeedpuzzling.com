// Stage B of the apps' page cache (assets/native_page_refresh.js) on the real Turbo of node_modules (8.0.23) in jsdom,
// driven like both Hotwire Native adapters drive a visit (the same adapter as tests/native-page-cache-harness.mjs), with
// assets/native_page_cache.js installed too. tests/Controller/Native/NativePageRefreshScriptTest.php runs it with
// `--serve` (tests/harness-serve.mjs): one scenario per line on stdin, one JSON answer per line. By hand: one scenario
// on stdin, JSON back - echo '{"scenario":"back"}' | node tests/native-page-refresh-harness.mjs
//
// Every scenario starts from nothing: a fresh jsdom window, the globals pointing at it, and a fresh copy of every module
// it runs - Turbo is a singleton, so Turbo, Stimulus, the Live Component library and the app's modules are imported
// again for each scenario (a `generation` query the resolve hook puts on each of their URLs, nested imports included).
// Time is virtual (tests/harness-clock.mjs): setTimeout, requestAnimationFrame and Date.now run on a clock that moves
// only when the scenario waits (`settle`), so "hidden for 1.1 s" or "a render that hangs past the 2 s cap" take
// milliseconds - and the module's own thresholds (MIN_HIDDEN_MS, SHOWN_AGAIN_AFTER_MS...) run untouched. The clock drops
// the timers a scenario left behind before the next one starts.
//
// Input: {scenario, ...options}

import { existsSync, readFileSync, realpathSync } from 'node:fs';
import { createRequire, registerHooks } from 'node:module';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { createVirtualClock, installVirtualClock } from './harness-clock.mjs';
import { serve } from './harness-serve.mjs';
import { answer as timesAnswer, drawnAnew, inThePage as timesInThePage, page as timesPage } from './puzzle-times-page.mjs';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
// The app's own controllers (assets/controllers) import the bare `@hotwired/stimulus`: the same module the harness runs
const stimulusUrl = pathToFileURL(fileURLToPath(new URL('../node_modules/@hotwired/stimulus/dist/stimulus.js', import.meta.url))).href;
// A directory as Node resolves a module inside it: the real path (a symlinked node_modules resolves to its target)
const realPrefix = (path) => {
    const directory = fileURLToPath(new URL(path, import.meta.url)).replace(/\/$/, '');

    return `${pathToFileURL(existsSync(directory) ? realpathSync(directory) : directory).href}/`;
};
// What each scenario imports afresh: the app's modules, Turbo + Stimulus, the Live Component library
const freshModules = ['../assets/', '../node_modules/@hotwired/', '../vendor/symfony/ux-live-component/'].map(realPrefix);
let generation = 0;
registerHooks({
    resolve(specifier, context, nextResolve) {
        if (specifier === '@hotwired/stimulus') {
            return { url: `${stimulusUrl}?generation=${generation}`, format: 'module', shortCircuit: true };
        }

        // The one library of vendor/, for the app's own scripts too
        const resolved = nextResolve(specifier === '@symfony/ux-live-component' ? new URL('../vendor/symfony/ux-live-component/assets/dist/live_controller.js', import.meta.url).href : specifier, context);
        if (resolved.url.startsWith('file:') && !resolved.url.includes('?') && freshModules.some((prefix) => resolved.url.startsWith(prefix))) {
            return { ...resolved, url: `${resolved.url}?generation=${generation}` };
        }

        return resolved;
    },
});

const clock = createVirtualClock();
installVirtualClock(clock);
const nodeFormData = globalThis.FormData;
// The window's own names the globals take over (those node has none of), found on the first window
let windowKeys = null;
let previousWindow = null;

// The comparison launcher as _launcher.html.twig renders it (shortened): the pill's link, its chevron and the edge tab
const launcherMarkup = (label) => `<div class="comparison-launcher" data-controller="comparison-launcher" data-comparison-launcher-cookie-value="msp_compare_aside" data-nosnippet>`
    + `<a class="comparison-launcher-link" id="launcher" href="/en/compare" aria-label="${label}"><span class="comparison-launcher-text">${label}</span></a>`
    + `<button type="button" class="comparison-launcher-aside" data-action="comparison-launcher#putAside" aria-label="Put aside"><i class="bi bi-chevron-right"></i></button>`
    + `<button type="button" class="comparison-launcher-tab" data-action="comparison-launcher#bringBack" aria-label="Show"><i class="bi bi-chevron-left"></i></button>`
    + `</div>`;

// A class B page: the refresh meta, <main> with what the scenarios look at
// `notices`: the account notices' region (the e-mail banner), `flash`: a flash message, `launcher`: the comparison launcher
// outside <main> (the apps' layout)
// `hold`: the component holds what a script added (the puzzle list's appended pages - `data-msp-refresh-hold`)
// `pill`: the live event pill ([refresh key, words]) - its words follow the clock, its key says what it is
const pillMarkup = ([key, words]) => `<div class="live-event-pill" data-controller="live-event-pill" data-refresh-key="${key}"><a class="live-event-pill-link" id="pill" href="/en/events/x">${words}</a></div>`;
const bPage = (version, { viewer = 'p1', meta = true, rows = 1, extraMain = '', title = 'Puzzle', notices = null, flash = false, launcher = null, assets = '', hold = false, pill = null, floating = null } = {}) => `<!DOCTYPE html><html><head>`
    + assets
    + `<title>${title}</title>`
    + `<meta name="turbo-cache-control" content="no-preview">${meta ? '<meta name="msp-page-cache" content="refresh">' : ''}`
    + `<meta name="msp-rendered-at" content="${version}">`
    + `<meta name="msp-native-auth" content="in" data-msp-viewer="${viewer}"></head>`
    + `<body${launcher !== null ? ' class="has-comparison-launcher"' : ''}><div id="outside">outside ${version}</div><main>`
    + (flash ? `<div class="container mt-3" role="status" data-flash="success"><div class="notice" id="flash-text">Saved</div></div>` : '')
    + (notices !== null ? `<div id="msp-account-notices">${notices}</div>` : '')
    + `<p id="text">puzzle ${version}</p>`
    + `<details id="more"><summary>More</summary>more ${version}</details>`
    + `<div id="bar" class="compact-bar" data-controller="compact-bar" inert>bar ${version}</div>`
    + `<div class="collapse" id="answer">answer ${version}</div>`
    + `<div id="times" data-controller="live" data-live-name-value="PuzzleTimes"><p id="times-text">times ${version}</p>${hold ? '<div data-msp-refresh-hold="2">2 pages appended</div>' : ''}</div>`
    + `<div id="lazy" data-controller="live" data-live-name-value="RecentActivity" data-action="live:appear->live#$render" loading="lazy">placeholder</div>`
    + `<div id="search" data-controller="live" data-live-name-value="GlobalSearch"><input id="search-q" name="q" value=""></div>`
    + `<form id="note"><input id="note-q" name="q" value=""></form>`
    + `<div class="field"><select id="pick" class="form-select"><option value="">Any</option><option value="a">A</option></select></div>`
    + `<ul id="rows">${Array.from({ length: rows }, (_, i) => `<li>row ${i + 1} ${version}</li>`).join('')}</ul>`
    + extraMain
    + `</main>`
    + (launcher !== null ? `<div class="comparison-launcher-spacer" aria-hidden="true"></div>${launcherMarkup(launcher)}` : '')
    + (pill !== null ? pillMarkup(pill) : '')
    + `<div id="toast-container">${floating ?? ''}</div>`
    + `</body></html>`;

// The e-mail banner of an unverified address (_email_unverified_banner.html.twig, shortened)
const BANNER = '<div class="container mt-3"><div class="alert alert-warning" role="status" data-email-unverified>Please confirm your e-mail address</div></div>';

// A class C page (a form, the puzzle list...): kept for no Back, never fetched again - only its account notices
const cPage = (notices) => `<!DOCTYPE html><html><head><meta name="turbo-cache-control" content="no-cache">`
    + `<meta name="msp-native-auth" content="in" data-msp-viewer="p1"></head><body><main>`
    + (notices !== null ? `<div id="msp-account-notices">${notices}</div>` : '')
    + `<p id="text">list v1</p><form id="note"><input id="note-q" name="q" value=""></form></main></body></html>`;

// A class B page with a real Live Component (scenarios with `real`: the library of vendor/, run by Stimulus) - what the
// player can open inside it: Bootstrap's collapse, an expanded list, <details>, a static "show more" list, tabs
// `list`: rows of a list inside the component (the row-identity scenario); `grid`: a part the library replaces as a whole
// (`data-skip-morph`, the puzzle list's grid) with a lazy picture
const liveRoot = (version, { props = '{"category":"solo","@checksum":"c1"}', picker = false, grown = false, list = '', grid = false } = {}) => `<div id="live-1" data-controller="live" `
    + `data-live-name-value="PuzzleTimes" data-live-url-value="/en/_components/PuzzleTimes" data-live-props-value='${props}'>`
    + `<p id="times-text">times ${version}</p>`
    + `<button id="tog" type="button" class="collapsed" data-bs-toggle="collapse" aria-expanded="false">All my times</button>`
    + `<div id="col" class="collapse">mine ${version}</div>`
    + `<div id="list" class="ra-list">rows ${version}</div>`
    + `<details id="det"><summary>s</summary>d ${version}</details>`
    + `<div id="sm" data-controller="show-more"><table><tbody><tr><td>1</td></tr><tr id="row2" class="d-none"><td>2</td></tr></tbody></table>`
    + `<button id="smb" type="button">more</button></div>`
    + `<span id="spin" class="d-none" data-loading="removeClass(d-none)"></span>`
    + (picker ? `<select id="pick" class="form-select" data-controller="picker"><option value="">All</option></select>` : '')
    + (grown ? `<div class="grown">a row that came</div>` : '')
    + list
    + (grid ? `<div id="grid" data-skip-morph><img id="grid-pic" class="lazy-img" loading="lazy" src="data:image/gif;base64,R0lGODlhAQABAAAAACw=" onload="this.classList.add('loaded')"><span>completed ${version}</span></div>` : '')
    + `<img id="pic" class="lazy-img" loading="lazy" src="data:image/gif;base64,R0lGODlhAQABAAAAACw=" onload="this.classList.add('loaded')">`
    + `</div>`;
// A list whose "Show more" puts the next rows in by script and tells the component its size (a player's results)
const growingList = (version, limit, kind = 'solo') => `<div data-controller="puzzle-load-more"><table><tbody data-puzzle-load-more-target="grid">`
    + `${growingRows(version, 1, limit, kind)}</tbody></table><div data-skip-morph data-puzzle-load-more-target="footer">`
    + `<button type="button" id="grow" data-action="puzzle-load-more#load" data-puzzle-load-more-target="button" data-next-url="/en/rows?list=${kind}">`
    + `<span data-show-more-label>Show 2 more</span></button><span data-show-more-count>${limit} of 40</span></div>`
    + `<div hidden data-skip-morph data-puzzle-load-more-target="kept"></div></div>`;
const growingRows = (version, from, to, kind = 'solo') => Array.from({ length: to - from + 1 }, (_, i) => `<tr id="${kind}-${from + i}"><td>${from + i} ${version}</td></tr>`).join('');
const growingProps = (limit, kind = 'solo') => `{"category":"${kind}","limit":${limit},"@checksum":"${kind}${limit}"}`;
const livePage = (version, options = {}) => `<!DOCTYPE html><html><head><title>Puzzle</title>`
    + `<meta name="turbo-cache-control" content="no-preview"><meta name="msp-page-cache" content="refresh">`
    + `<meta name="msp-native-auth" content="in" data-msp-viewer="p1"></head>`
    + `<body><main><p id="text">puzzle ${version}</p>${liveRoot(version, options)}`
    // A second component re-rendered beside the first (the profile has four): it starts while the first one's picker
    // is still the plain field
    + (options.second ? `<div id="live-2" data-controller="live" data-live-name-value="RecentActivity" `
        + `data-live-url-value="/en/_components/RecentActivity" data-live-props-value='{"@checksum":"c9"}'><p id="second">second ${version}</p></div>` : '')
    + `<p id="anchor">rows below</p></main></body></html>`;

// A full Times board (LadderTable with fullBoard, the real times_board_controller.js): two rows, the gap row (its form asks
// LadderRowsController for rows 3-8 by a Turbo Stream), row 9, "Show more" with the window and the announcer
const boardRows = (version, ranks) => ranks.map((rank) => `<tr id="row-${rank - 1}"><td>${rank} ${version}</td></tr>`).join('');
const boardShowMore = (limit) => `<div id="times-board-more"><form method="get" action="/en/ladder-rows" data-turbo-stream>`
    + `<input type="hidden" name="step" value="more"><input type="hidden" name="limit" value="${limit}"><button id="more-button" type="submit">Show more</button></form></div>`;
const boardRoot = (version) => `<div id="board" data-controller="live" data-live-name-value="LadderTable" `
    + `data-live-url-value="/en/_components/LadderTable" data-live-props-value='{"type":"solo","fullBoard":true,"@checksum":"b1"}'>`
    + `<p id="board-text">board ${version}</p>`
    + `<table data-controller="times-board" data-times-board-nothing-more-value="Nothing more"><tbody id="times-board-rows">${boardRows(version, [1, 2])}`
    + `<tr id="times-board-gap" class="lb-gap-row"><td><form method="get" action="/en/ladder-rows" data-turbo-stream>`
    + `<input type="hidden" name="step" value="down"><button id="gap-down" type="submit">6 more</button></form></td></tr>`
    + `${boardRows(version, [9])}</tbody></table>${boardShowMore(2)}<div id="times-board-announcer"></div></div>`;
const boardPage = (version) => `<!DOCTYPE html><html><head><title>Board</title>`
    + `<meta name="turbo-cache-control" content="no-preview"><meta name="msp-page-cache" content="refresh">`
    + `<meta name="msp-native-auth" content="in" data-msp-viewer="p1"></head>`
    + `<body><main><p id="text">puzzle ${version}</p>${boardRoot(version)}<p id="anchor">rows below</p></main></body></html>`;
// LadderRowsController's answer to the gap row: rows 3-8 before it, the gap row gone, "Show more" with the new window, the
// announcer (focus the first new row)
const revealStream = `<turbo-stream action="before" target="times-board-gap"><template>${boardRows('v1', [3, 4, 5, 6, 7, 8])}</template></turbo-stream>`
    + `<turbo-stream action="remove" target="times-board-gap"></turbo-stream>`
    + `<turbo-stream action="replace" target="times-board-more"><template>${boardShowMore(8)}</template></turbo-stream>`
    + `<turbo-stream action="update" target="times-board-announcer"><template><div hidden data-controller="leaderboard-window" `
    + `data-leaderboard-window-focus-value="row-2" data-leaderboard-window-announce-value="Rows 3 to 8"></div></template></turbo-stream>`;

const otherPage = (text, cacheControl = 'no-cache') => `<!DOCTYPE html><html><head><meta name="turbo-cache-control" content="${cacheControl}">`
    + `<meta name="msp-native-auth" content="in" data-msp-viewer="p1"></head><body><main><p id="text">${text}</p></main></body></html>`;

async function run(input) {
    generation++;
    clock.reset();
    previousWindow?.close();

    const START = input.start ?? 'b';
    const pageOptions = { notices: input.notices ?? null, flash: input.flash ?? false, launcher: input.launcher ?? null, hold: input.hold ?? false, pill: input.pill ?? null };
    const firstPage = { times: () => `<!DOCTYPE html><html><head><title>Times</title></head><body><main>${timesPage()}</main></body></html>`, board: () => boardPage('v1'), a: () => (input.notices !== undefined ? otherPage('faq v1', 'no-preview').replace('<main>', `<main><div id="msp-account-notices">${input.notices}</div>`) : otherPage('faq v1', 'no-preview')), c: () => cPage(input.notices ?? null), live: () => (input.scenario === 'grown-list' ? livePage('v1', { props: growingProps(2), list: growingList('v1', 2) }) : livePage('v1', { picker: input.picker ?? false, second: input.second ?? false, list: input.list ?? '', grid: input.grid ?? false })) }[START] ?? (() => bPage('v1', { extraMain: input.extraMain ?? '', ...pageOptions }));
    const dom = new JSDOM(firstPage(), { url: 'https://msp.test/en/puzzle/1', pretendToBeVisual: true });
    const w = dom.window;
    previousWindow = w;
    windowKeys ??= Object.getOwnPropertyNames(w).filter((key) => !(key in globalThis));
    for (const key of windowKeys) {
        try {
            globalThis[key] = w[key];
        } catch {
            // read-only in node
        }
    }
    for (const key of ['Event', 'CustomEvent', 'EventTarget', 'DOMException', 'Node', 'Element', 'HTMLElement', 'MutationObserver']) {
        globalThis[key] = w[key];
    }
    // A real Turbo form submission (the board's reveal) builds the form's data with jsdom's FormData, as a browser would
    globalThis.FormData = ['board', 'times'].includes(START) ? w.FormData : nodeFormData;
    for (const key of ['addEventListener', 'removeEventListener', 'dispatchEvent', 'requestAnimationFrame', 'cancelAnimationFrame', 'getComputedStyle', 'scrollTo']) {
        globalThis[key] = w[key].bind(w);
    }
    // The timers and the frames - of the node global and of the window - on the virtual clock
    installVirtualClock(clock, [w]);
    w.scrollTo = () => {};
    // jsdom has none (Turbo frames and lazy Live Components ask for one)
    class NoIntersectionObserver {
        observe() {}
        unobserve() {}
        disconnect() {}
    }
    w.IntersectionObserver = NoIntersectionObserver;
    globalThis.IntersectionObserver = NoIntersectionObserver;
    globalThis.scrollTo = () => {};
    w.scrollBy = () => {};
    globalThis.window = w;
    globalThis.document = w.document;
    // The Android shell with `shown-again` (bridge components as the adapter puts them on <html>, native_bridge.js)
    if (input.shell === 'android') {
        w.isNativeApp = true;
        w.document.documentElement.dataset.bridgeComponents = 'button top-bar nav-badges shown-again';
    }

    // Every request: the path, how (a Turbo visit asks for turbo-stream too, the refresh only for HTML), and the answer
    const requests = [];
    // The Live Components' own requests (as the library sends them: with the page's URL in `X-Live-Url`)
    const componentRequests = [];
    const freshOptions = { notices: input.freshNotices !== undefined ? input.freshNotices : (input.notices ?? null), launcher: input.freshLauncher !== undefined ? input.freshLauncher : (input.launcher ?? null), pill: input.freshPill !== undefined ? input.freshPill : (input.pill ?? null), floating: input.freshFloating ?? null };
    // `freshStatus`: the page's answer has another status; `freshAssetsChanged`: a deploy changed the tracked assets
    let answer = (path) => (path === '/en/ladder-rows' ? {
        // `rowsStatus`: 204 - nothing to reveal (the board changed since the page loaded)
        status: input.rowsStatus ?? 200,
        body: (input.rowsStatus ?? 200) === 204 ? null : revealStream,
        type: 'text/vnd.turbo-stream.html; charset=utf-8',
    } : {
        status: path === '/en/puzzle/1' ? (input.freshStatus ?? 200) : 200,
        body: path === '/en/puzzle/1'
            ? (START === 'board' ? boardPage('v2') : START === 'live' ? livePage('v2', { list: input.freshList ?? input.list ?? '', grid: input.grid ?? false }) : bPage('v2', { rows: 2, extraMain: input.freshExtraMain ?? input.extraMain ?? '', ...freshOptions, assets: input.freshAssetsChanged ? '<script src="/build/app.2.js" data-turbo-track="reload"></script>' : '' }))
            : otherPage(`${path} fetched`),
    });
    // The account notices alone (native_account_notices): the region with what the server has now
    const noticeRequests = [];
    // A component's own request: the server's render of it (v3), or what a scenario says
    let componentAnswer = () => ({ status: 200, body: START === 'board' ? boardRoot('v3') : liveRoot('v3') });
    let componentsOffline = false;
    // One puzzle's times (tests/puzzle-times-page.mjs): what its scenarios say of the server
    const timesServer = { wait: 0, fails: false };
    const fetchStub = async (url, options = {}) => {
        const target = new URL(String(url.url ?? url), 'https://msp.test');
        const headers = url.headers ?? options.headers ?? {};
        const accept = typeof headers.get === 'function' ? headers.get('Accept') : headers.Accept;
        if (target.pathname.startsWith('/en/_components/')) {
            const sent = options.body && typeof options.body.get === 'function' ? String(options.body.get('data')) : decodeURIComponent(String(options.body ?? target.search));
            const updates = sent.match(/"updated":(\{[^}]+\})/);
            componentRequests.push({ path: target.pathname, liveUrl: headers['X-Live-Url'] ?? null, updates: updates ? updates[1] : null });
            // `componentDelayMs`: the server's render takes a while (the library keeps the root `aria-busy` meanwhile)
            if (input.componentDelayMs) {
                await new Promise((resolve) => setTimeout(resolve, input.componentDelayMs));
            }
            if (componentsOffline) {
                throw new TypeError('Failed to fetch');
            }
            if (START === 'times') {
                return new Response(drawnAnew(target.pathname, sent), { status: 200, headers: { 'Content-Type': 'application/vnd.live-component+html' } });
            }
            const { status, body } = componentAnswer(sent);
            return new Response(body, { status, headers: { 'Content-Type': status === 200 ? 'application/vnd.live-component+html' : 'text/html' } });
        }
        if (/^\/native\/[a-z]{2}\/account-notices$/.test(target.pathname)) {
            noticeRequests.push({ path: target.pathname, return: target.searchParams.get('return') });
            return new Response(`<div id="msp-account-notices">${input.freshNotices ?? ''}</div>`, { status: 200, headers: { 'Content-Type': 'text/html; charset=utf-8' } });
        }
        requests.push({ path: target.pathname, accept: String(accept ?? '') });
        if (target.pathname === '/times-rows') {
            await new Promise((resolve) => setTimeout(resolve, timesServer.wait));
            if (timesServer.fails) {
                throw new TypeError('Failed to fetch');
            }
            return new Response(timesAnswer(target.searchParams), { status: 200, headers: { 'Content-Type': 'text/vnd.turbo-stream.html; charset=utf-8' } });
        }
        // The board's reveal: `rowsOffline` - no connection; `rowsDelayMs` - the answer takes a while (Turbo may cancel it)
        if (target.pathname === '/en/ladder-rows') {
            if (input.rowsOffline) {
                throw new TypeError('Failed to fetch');
            }
            if (input.rowsDelayMs) {
                await new Promise((resolve, reject) => {
                    const timer = setTimeout(resolve, input.rowsDelayMs);
                    options.signal?.addEventListener('abort', () => {
                        clearTimeout(timer);
                        reject(new DOMException('The operation was aborted.', 'AbortError'));
                    });
                });
            }
        }
        // The player taps the board's gap row while the refresh's GET runs
        if (input.tapDuringGet && target.pathname === '/en/puzzle/1' && !String(accept ?? '').includes('turbo-stream')) {
            w.document.getElementById('gap-down')?.click();
        }
        if (input.holdDuringGet && target.pathname === '/en/puzzle/1' && !String(accept ?? '').includes('turbo-stream')) {
            w.document.getElementById('times')?.insertAdjacentHTML('beforeend', '<span hidden data-msp-refresh-hold="1"></span>');
        }
        const { status, body, redirected = false, type = 'text/html; charset=utf-8' } = answer(target.pathname, target.searchParams);
        const response = new Response(body, { status, headers: { 'Content-Type': type } });
        if (redirected) {
            Object.defineProperty(response, 'redirected', { value: true });
        }

        return response;
    };
    w.fetch = fetchStub;
    // jsdom has no Fetch API classes: Node's, as a browser's window has them
    w.Response = Response;
    // One fetch, as in a browser (window is the global object there): the library calls the bare `fetch`
    globalThis.fetch = (...args) => w.fetch(...args);

    const Turbo = await import('../node_modules/@hotwired/turbo/dist/turbo.es2017-esm.js');

    const log = [];
    const text = (id = 'text') => w.document.getElementById(id)?.textContent ?? null;
    let restoration = 0;
    Turbo.registerAdapter({
        visitProposedToLocation(location, options) {
            log.push({ event: 'proposed', path: location.pathname, action: options && options.action });
            setTimeout(() => Turbo.navigator.startVisit(location, `r${++restoration}`, options), 0);
        },
        visitStarted(visit) {
            log.push({ event: 'started', path: visit.location.pathname, action: visit.action, hasCachedSnapshot: visit.hasCachedSnapshot() });
            visit.issueRequest();
            visit.changeHistory();
            visit.loadCachedSnapshot();
        },
        visitRequestStarted() {},
        visitRequestCompleted(visit) {
            visit.loadResponse();
        },
        visitRequestFailedWithStatusCode(visit, statusCode) {
            log.push({ event: 'failed', path: visit.location.pathname, statusCode });
        },
        visitRequestFinished() {},
        visitRendered(visit) {
            log.push({ event: 'rendered', path: visit.location.pathname, text: text(), restored: w.document.body.hasAttribute('data-msp-snapshot') });
        },
        visitCompleted(visit) {
            log.push({ event: 'completed', path: visit.location.pathname, text: text() });
        },
        visitFailed() {},
        formSubmissionStarted() {},
        formSubmissionFinished() {},
        pageInvalidated() {},
        linkPrefetchingIsEnabledForLocation() {
            return false;
        },
    });

    const cache = await import('../assets/native_page_cache.js');
    cache.installNativePageCache(Turbo, w);
    const refresh = await import('../assets/native_page_refresh.js');

    // Live Components: each re-render is recorded and sends the request the library sends (window.fetch, `X-Live-Url`) -
    // and whether the component was marked quiet meanwhile (no loading state for a background re-render) - the component
    // only, never the whole page (`quietPageWide`: <html> or <main> marked)
    // `dirty`: the component has a change of the player's waiting for its debounce (a typed search)
    const rendered = [];
    const quietDuringRender = [];
    const quietPageWide = [];
    const liveComponentOf = (element) => Promise.resolve({
        backendRequest: null,
        valueStore: input.dirty ? { getDirtyProps: () => input.dirty, getOriginalProps: () => ({ query: null, brand: null }) } : undefined,
        pendingActions: [],
        on() {},
        off() {},
        render() {
            const name = element.getAttribute('data-live-name-value');
            rendered.push(name);
            quietDuringRender.push(element.hasAttribute('data-msp-quiet-render'));
            quietPageWide.push(w.document.documentElement.hasAttribute('data-msp-quiet-render') || ($('main')?.hasAttribute('data-msp-quiet-render') ?? false));
            // A re-render whose answer never comes (the player went on meanwhile)
            if (input.renderHangs) {
                return new Promise(() => {});
            }
            return w.fetch(`https://msp.test/en/_components/${name}`, {
                method: 'POST',
                headers: { Accept: 'application/vnd.live-component+html', 'X-Live-Url': w.location.pathname },
            });
        },
    });
    let live = null;
    if (input.real) {
        const { Application } = await import('../node_modules/@hotwired/stimulus/dist/stimulus.js');
        live = await import('../vendor/symfony/ux-live-component/assets/dist/live_controller.js');
        const application = Application.start();
        application.register('live', live.default);
        application.register('puzzle-load-more', (await import('../assets/controllers/puzzle_load_more_controller.js')).default);
        if (START === 'board' || START === 'times') {
            // `app: false`: the web (no hold - the web has no page cache)
            w.isNativeApp = input.app !== false;
            application.register('times-board', (await import('../assets/controllers/times_board_controller.js')).default);
            application.register('leaderboard-window', (await import('../assets/controllers/leaderboard_window_controller.js')).default);
        }
        // A picker its controller builds (TomSelect, ux-autocomplete): when a re-render puts the server's plain field back,
        // the controller's own MutationObserver builds the picker again - a microtask later, so for that moment the page is
        // taller (F16: the profile chart's brand picker, 64 px instead of 32)
        const { Controller } = await import('../node_modules/@hotwired/stimulus/dist/stimulus.js');
        application.register('picker', class extends Controller {
            connect() {
                this.build();
                this.observer = new w.MutationObserver(() => this.build());
                this.observer.observe(this.element, { attributes: true });
            }
            disconnect() {
                this.observer.disconnect();
            }
            build() {
                if (!this.element.hasAttribute('data-built')) {
                    this.element.setAttribute('data-built', '');
                }
            }
        });
    }
    const installed = refresh.installNativePageRefresh(Turbo, w, live ? live.getComponent : liveComponentOf, { quietCapMs: input.quietCapMs ?? 10000 });

    const settle = (ms = 120) => clock.advance(ms);
    const until = async (done, cap = 3000) => {
        const start = Date.now();
        while (!done() && Date.now() - start < cap) {
            await settle(10);
        }
        await settle(80);
    };
    const ended = (from) => () => log.slice(from).some((entry) => entry.event === 'completed' || entry.event === 'failed');
    const visit = async (path, options = {}) => {
        const from = log.length;
        Turbo.navigator.startVisit(new URL(path, 'https://msp.test'), `r${++restoration}`, { action: 'advance', ...options });
        await until(ended(from));
    };
    const response = (html) => ({ statusCode: 200, responseHTML: html, redirected: false });
    const leave = () => visit('/en/faq', { response: response(otherPage('faq')) });
    const back = async () => {
        await visit(START === 'a' ? '/en/puzzle/1' : '/en/puzzle/1', { action: 'restore' });
        // The refresh's own fetch and morph
        await settle(250);
    };
    const $ = (selector) => w.document.querySelector(selector);
    // The launcher element a scenario marked before the refresh
    let launcherBefore = null;
    let pillBefore = null;
    const state = () => ({
        text: text(),
        rows: w.document.querySelectorAll('#rows li').length,
        times: text('times-text'),
        outside: text('outside'),
        detailsOpen: $('#more')?.hasAttribute('open') ?? null,
        more: text('more'),
        barVisible: $('#bar')?.classList.contains('is-visible') ?? null,
        barInert: $('#bar')?.hasAttribute('inert') ?? null,
        answerShown: $('#answer')?.classList.contains('show') ?? null,
        note: $('#note-q')?.value ?? null,
        restored: w.document.body.hasAttribute('data-msp-snapshot'),
        fetchedAt: w.document.body.getAttribute('data-msp-fetched-at'),
        renderedAt: w.document.querySelector('meta[name="msp-rendered-at"]')?.getAttribute('content') ?? null,
        title: w.document.title,
        banner: $('[data-email-unverified]') !== null,
        flash: text('flash-text'),
        floating: text('toast-container'),
        launcher: text('launcher'),
        launcherClass: w.document.body.classList.contains('has-comparison-launcher'),
        spacers: w.document.querySelectorAll('body > .comparison-launcher-spacer').length,
        launcherAway: $('.comparison-launcher')?.classList.contains('is-away') ?? null,
        // The card above the feed, as its markup is after the refresh
        card: $('#card-slot')?.innerHTML ?? null,
        // The very element that was there before the refresh (null when the scenario did not mark one)
        launcherKept: launcherBefore !== null ? $('.comparison-launcher') === launcherBefore : null,
        pill: text('pill'),
        pillKept: pillBefore !== null ? $('.live-event-pill') === pillBefore : null,
    });

    const out = { installed, log, requests, rendered, componentRequests, noticeRequests, quietDuringRender, quietPageWide };

    await settle();

    // The player opened things on the page before leaving it
    const openThings = () => {
        $('#more').setAttribute('open', '');
        $('#bar').classList.add('is-visible');
        $('#bar').removeAttribute('inert');
        $('#answer').classList.add('show');
    };

    switch (input.scenario) {
        // Back to a class B page: the copy at once, then the fresh <main> morphed in with what the player opened kept
        case 'back': {
            openThings();
            out.quietBefore = w.document.querySelector('[data-msp-quiet-render]') !== null;
            const fetchedBefore = w.document.body.getAttribute('data-msp-fetched-at');
            await leave();
            log.length = 0;
            requests.length = 0;
            // What the copy showed when Back rendered it
            let atRender = null;
            w.document.addEventListener('turbo:load', () => {
                atRender = atRender ?? state();
            });
            await back();
            out.atRender = atRender;
            out.after = state();
            out.fetchedBefore = fetchedBefore;
            out.quietAfter = w.document.querySelector('[data-msp-quiet-render]') !== null;
            break;
        }
        // A class A page (no refresh meta) restored: nothing is fetched
        case 'class-a': {
            if (input.age !== undefined) {
                w.document.body.setAttribute('data-msp-fetched-at', String(Date.now() - input.age));
            }
            await leave();
            requests.length = 0;
            log.length = 0;
            await back();
            out.after = state();
            break;
        }
        // The fresh answer is not what the copy can be morphed with: Turbo's own same-URL replace visit instead
        case 'fallback': {
            const kinds = {
                status: () => ({ status: 404, body: otherPage('gone') }),
                redirect: () => ({ status: 200, body: bPage('v2'), redirected: true }),
                viewer: () => ({ status: 200, body: bPage('v2', { viewer: 'p2' }) }),
                'not-b': () => ({ status: 200, body: bPage('v2', { meta: false }) }),
            };
            await leave();
            answer = (path) => (path === '/en/puzzle/1' ? kinds[input.kind]() : { status: 200, body: otherPage(`${path} fetched`) });
            log.length = 0;
            requests.length = 0;
            await back();
            await until(() => log.some((entry) => entry.event === 'proposed') && ended(0)());
            out.after = state();
            break;
        }
        // Offline: the copy stays as it is
        case 'offline': {
            await leave();
            const failing = async () => {
                throw new TypeError('Failed to fetch');
            };
            globalThis.fetch = failing;
            w.fetch = failing;
            log.length = 0;
            await back();
            out.after = state();
            break;
        }
        // Something typed into a field after Back (or the field in focus): that form keeps what was typed
        case 'typing': {
            await leave();
            log.length = 0;
            requests.length = 0;
            // Typed while the refresh is on its way
            const original = answer;
            answer = (path) => {
                if (path === '/en/puzzle/1') {
                    w.document.getElementById('note-q').value = 'typed';
                }
                return original(path);
            };
            await back();
            out.after = state();
            break;
        }
        // The player went on before the fresh page came: it is not morphed into the next page
        case 'left-before-answer': {
            await leave();
            let release;
            const gate = new Promise((resolve) => {
                release = resolve;
            });
            const original = w.fetch;
            const slow = async (url, options) => {
                if (new URL(String(url.url ?? url)).pathname === '/en/puzzle/1' && !(url instanceof Request)) {
                    await gate;
                }
                return original(url, options);
            };
            globalThis.fetch = slow;
            w.fetch = slow;
            await visit('/en/puzzle/1', { action: 'restore' });
            await settle(50);
            await visit('/en/guides', { response: response(otherPage('guides')) });
            release();
            await settle(250);
            out.after = state();
            break;
        }
        // A TomSelect picker on the page left: the copy keeps the plain field (the controller builds the picker again)
        case 'tomselect-copy': {
            // The shells also ask for a copy when the screen only disappears (a tab switch): the live page keeps its picker
            Turbo.session.view.cacheSnapshot();
            await settle();
            out.livePageWrappers = w.document.querySelectorAll('.ts-wrapper').length;
            out.livePageTomselected = w.document.querySelectorAll('.tomselected').length;
            const copy = Turbo.session.view.snapshotCache.entries['https://msp.test/en/puzzle/1'];
            out.cached = copy !== undefined;
            if (copy) {
                out.wrappers = copy.element.querySelectorAll('.ts-wrapper').length;
                out.tomselected = copy.element.querySelectorAll('.tomselected').length;
                out.selectTabindex = copy.element.querySelector('#ts').getAttribute('tabindex');
                out.calendars = copy.element.querySelectorAll('.flatpickr-calendar').length;
            }
            break;
        }
        // A field a Live Component's model changed (the filters it keeps) does not keep a class B page from being kept - the
        // component re-renders from its props at once; a field outside a component that the player changed does
        case 'changed-field': {
            if (input.where === 'live') {
                $('#times').insertAdjacentHTML('beforeend', '<input type="radio" name="r" id="r1" value="a" checked><input type="radio" name="r" id="r2" value="b">');
                $('#r2').checked = true;
            } else {
                $('#note-q').value = 'typed';
            }
            await leave();
            out.cached = Turbo.session.view.snapshotCache.entries['https://msp.test/en/puzzle/1'] !== undefined;
            break;
        }
        // A 429 or a 5xx: the copy stays, no visit
        case 'keep-copy': {
            await leave();
            answer = (path) => (path === '/en/puzzle/1' ? { status: input.status, body: otherPage('error') } : { status: 200, body: otherPage(`${path} fetched`) });
            log.length = 0;
            await back();
            await settle(200);
            out.after = state();
            break;
        }
        // Tabs a controller switched (players-tabs: aria-selected, tabindex, `hidden` on panels without a controller)
        case 'tabs': {
            $('#t1').setAttribute('aria-selected', 'false');
            $('#t1').setAttribute('tabindex', '-1');
            $('#t2').setAttribute('aria-selected', 'true');
            $('#t2').setAttribute('tabindex', '0');
            $('#p1').hidden = true;
            $('#p2').hidden = false;
            await leave();
            await back();
            out.tabs = {
                t2Selected: $('#t2').getAttribute('aria-selected'),
                t2Tabindex: $('#t2').getAttribute('tabindex'),
                p1Hidden: $('#p1').hidden,
                p2Hidden: $('#p2').hidden,
                panelText: text('p2'),
            };
            out.after = state();
            break;
        }
        // A loaded frame or a data-live-ignore part the fresh page has no more goes (a profile turned private)
        case 'gone-parts': {
            await leave();
            answer = (path) => (path === '/en/puzzle/1' ? { status: 200, body: bPage('v2', { extraMain: input.freshExtraMain ?? '' }) } : { status: 200, body: otherPage(`${path} fetched`) });
            await back();
            out.frame = $('#rating')?.textContent ?? null;
            out.ignored = $('#ignored')?.textContent ?? null;
            out.after = state();
            break;
        }
        // The real Live Component: what the player opened inside it survives Back and the refresh
        case 'live-states': {
            await settle(50);
            const open = () => {
                $('#col').classList.add('show');
                $('#tog').classList.remove('collapsed');
                $('#tog').setAttribute('aria-expanded', 'true');
                $('#list').classList.add('is-expanded');
                $('#det').setAttribute('open', '');
                $('#sm').classList.add('is-expanded');
                $('#row2').classList.remove('d-none');
                $('#smb').remove();
            };
            open();
            if (input.propsDiffer) {
                answer = (path) => ({ status: 200, body: path === '/en/puzzle/1' ? livePage('v2', { props: '{"category":"pair","@checksum":"c2"}' }) : otherPage(`${path} fetched`) });
            }
            if (input.componentsOffline) {
                componentsOffline = true;
            }
            if (input.staleChecksum) {
                componentAnswer = () => ({ status: 400, body: 'stale' });
            }
            await leave();
            log.length = 0;
            await back();
            await settle(300);
            const root = $('#live-1');
            const component = await clock.runUntil(live.getComponent(root));
            const liveState = () => ({
                times: text('times-text'),
                colShown: $('#col').classList.contains('show'),
                togCollapsed: $('#tog').classList.contains('collapsed'),
                togExpanded: $('#tog').getAttribute('aria-expanded'),
                listExpanded: $('#list').classList.contains('is-expanded'),
                detailsOpen: $('#det').hasAttribute('open'),
                showMoreExpanded: $('#sm').classList.contains('is-expanded'),
                spinnerHidden: $('#spin').classList.contains('d-none'),
                busy: root.hasAttribute('aria-busy') || root.hasAttribute('data-live-is-loading') || component.backendRequest !== null,
            });
            out.live = liveState();
            // A later re-render that changes no prop (the feed's own 60 s refresh) keeps them too
            componentsOffline = false;
            componentAnswer = () => ({ status: 200, body: liveRoot('v4') });
            await clock.runUntil(component.render());
            await settle(100);
            out.later = liveState();
            out.after = state();
            break;
        }
        // The player changes a filter (a model, debounced) while the page's GET is on its way: the component's render carries
        // that change to the server - it is never swallowed by the answer from the fresh page's markup
        case 'unsent-model': {
            await settle(50);
            await leave();
            const original = w.fetch;
            w.fetch = async (url, options = {}) => {
                if (new URL(String(url.url ?? url), 'https://msp.test').pathname === '/en/puzzle/1') {
                    const component = await live.getComponent($('#live-1'));
                    component.set('category', 'pair', true, 300);
                }
                return original(url, options);
            };
            await back();
            await settle(800);
            const component = await clock.runUntil(live.getComponent($('#live-1')));
            out.unsent = {
                sentToServer: componentRequests.map((request) => request.updates).filter((updates) => updates !== null),
                category: component.valueStore.get('category'),
                dirty: Object.keys(component.valueStore.getDirtyProps()).length,
                times: text('times-text'),
            };
            break;
        }
        // Where the player left the page stays on the screen (WebKit has no scroll anchoring): a row that came above the
        // anchor moves the page by its height; a picker rebuilt a microtask after the re-render (taller for that moment)
        // moves it by nothing. A layout model: the anchor's top on the page grows with what is above it
        case 'anchor': {
            let y = 600;
            const scrolls = [];
            let transientSeen = 0;
            let flung = false;
            let touchedOnce = false;
            const above = () => 32 * w.document.querySelectorAll('[data-controller~="picker"]:not([data-built])').length
                + 40 * w.document.querySelectorAll('.grown').length;
            Object.defineProperty(w, 'scrollY', { get: () => y, configurable: true });
            Object.defineProperty(w, 'pageYOffset', { get: () => y, configurable: true });
            w.scrollBy = (x, dy) => {
                y += dy;
                scrolls.push(dy);
            };
            w.document.elementFromPoint = () => w.document.getElementById('anchor');
            w.Element.prototype.getClientRects = function () {
                return this.isConnected ? [{}] : [];
            };
            w.Element.prototype.getBoundingClientRect = function () {
                const top = this.id === 'anchor' ? 1000 + above() - y : -y;
                return { top, bottom: top + 20, left: 0, right: 100, width: 100, height: 20, x: 0, y: top };
            };
            // What the page looks like the moment a re-render is done (every listener of the hook sees the same DOM)
            w.document.addEventListener('live:connect', (event) => {
                live.getComponent(event.target).then((component) => component.on('render:finished', () => {
                    transientSeen = Math.max(transientSeen, 32 * w.document.querySelectorAll('[data-controller~="picker"]:not([data-built])').length);
                    // The player flings the page while the refresh runs: a scroll with no touch event of its own
                    if (input.fling && !flung) {
                        flung = true;
                        y += 200;
                    }
                    // The player puts a finger on the page while the refresh runs: from then on the scroll is theirs
                    if (input.touch && !touchedOnce) {
                        touchedOnce = true;
                        w.dispatchEvent(new w.Event('touchstart'));
                    }
                }));
            });
            await settle(50);
            $('#pic').classList.add('loaded');
            if (input.grown) {
                answer = (path) => ({ status: 200, body: path === '/en/puzzle/1' ? livePage('v2', { picker: true, grown: true, second: input.second ?? false }) : otherPage(`${path} fetched`) });
            } else {
                answer = (path) => ({ status: 200, body: path === '/en/puzzle/1' ? livePage('v2', { picker: true, second: input.second ?? false }) : otherPage(`${path} fetched`) });
            }
            await leave();
            y = 600;
            const topBefore = 1000 + above() - y;
            log.length = 0;
            await back();
            await settle(300);
            out.anchor = {
                topBefore,
                topAfter: w.document.getElementById('anchor').getBoundingClientRect().top,
                scrolled: scrolls.reduce((sum, dy) => sum + dy, 0),
                y,
                transientSeen,
                built: w.document.querySelectorAll('[data-controller~="picker"][data-built]').length,
                times: text('times-text'),
                second: text('second'),
                pictureShown: $('#pic')?.classList.contains('loaded') ?? null,
            };
            break;
        }
        // A page shown again (a tab switch, the app back in front): `visibilitychange` to visible on a live page fetched `age`
        // ms ago - brought up to date in the background (a page with the meta as a whole, any other page its account notices)
        case 'shown-again': {
            let visibility = 'visible';
            Object.defineProperty(w.document, 'visibilityState', { get: () => visibility, configurable: true });
            Object.defineProperty(w.document, 'hidden', { get: () => visibility === 'hidden', configurable: true });
            w.document.body.setAttribute('data-msp-fetched-at', String(Date.now() - (input.age ?? 60000)));
            if (input.overlay) {
                w.document.body.insertAdjacentHTML('beforeend', '<div class="modal-backdrop show"></div>');
            }
            if (input.typed) {
                $('#note-q').value = 'typed';
            }
            // The launcher slipped away while the page was scrolled (comparison_launcher_controller.js)
            if (input.launcherAway) {
                launcherBefore = $('.comparison-launcher');
                launcherBefore.classList.add('is-away');
            }
            // The pill's controller counted its words on ("in 1 min" → "Live") since the page was rendered
            if (input.pillCountedOn !== undefined) {
                pillBefore = $('.live-event-pill');
                $('#pill').textContent = input.pillCountedOn;
            }
            // An open menu (Popper's inline style the morph would take away)
            if (input.menu) {
                $('main').insertAdjacentHTML('beforeend', '<div class="dropdown"><ul class="dropdown-menu show" style="position: absolute; inset: 0 auto auto 0;"><li>Edit</li></ul></div>');
            }
            log.length = 0;
            requests.length = 0;
            for (let shown = 0; shown < (input.shows ?? 1); shown++) {
                // A link tapped: Turbo's visit proposed, then the shell moves the WebView to the next screen
                if (input.visitFirst) {
                    w.document.dispatchEvent(new w.CustomEvent('turbo:before-visit', { detail: { url: 'https://msp.test/en/faq' } }));
                }
                visibility = 'hidden';
                w.document.dispatchEvent(new w.Event('visibilitychange'));
                if (input.staysHidden) {
                    break;
                }
                // A tab switch or the background: seconds; a screen pushed or popped in the same tab: a moment
                await settle(input.hiddenFor ?? 1100);
                // The Android shell's word on the activity's start, before its WebView is visible again
                if (input.shellSaysWhileHidden) {
                    w.document.dispatchEvent(new w.Event('msp:shown-again'));
                    await settle(100);
                    out.whileHidden = requests.length;
                }
                visibility = 'visible';
                w.document.dispatchEvent(new w.Event('visibilitychange'));
                // The Android shell: its tab selected (the WebView's own visibility says nothing there)
                if (input.shellSays) {
                    await settle(300);
                    out.afterVisibilityOnly = requests.length + noticeRequests.length;
                    w.document.dispatchEvent(new w.Event('msp:shown-again'));
                }
                // pwa-lifecycle's reload after 15 minutes hidden: Turbo's own visit proposed by a listener of the same event
                if (input.visitProposed) {
                    w.document.dispatchEvent(new w.CustomEvent('turbo:before-visit', { detail: { url: w.location.href } }));
                }
                await settle(input.between ?? 300);
            }
            out.after = state();
            break;
        }
        // A full Times board (class B): the gap row's reveal by a real Turbo Stream answer (LadderRowsController, #624) with the
        // real times_board_controller.js, then Back to the copy or the page shown again. `reveal`: tap the gap row first;
        // `quiet`: the background refresh is re-rendering the board at the tap (it waits for that render); `rowsStatus` 204:
        // nothing came; `via`: `back` | `shown`
        case 'board': {
            let visibility = 'visible';
            Object.defineProperty(w.document, 'visibilityState', { get: () => visibility, configurable: true });
            const focused = [];
            const focus = w.HTMLElement.prototype.focus;
            w.HTMLElement.prototype.focus = function (...args) {
                if (this.id) {
                    focused.push(this.id);
                }
                return focus.apply(this, args);
            };
            const rowsNow = () => [...w.document.querySelectorAll('#times-board-rows tr')].map((row) => (row.id === 'times-board-gap' ? 'gap' : row.id));
            const held = () => w.document.querySelector('#board [data-msp-refresh-hold]') !== null;
            const rowRequests = () => requests.filter((request) => request.path === '/en/ladder-rows');
            await settle(150);
            const generation = w.localStorage.getItem('msp-page-cache-generation');
            if (input.quiet) {
                $('#board').setAttribute('data-msp-quiet-render', '');
            }
            if (input.reveal) {
                $('#gap-down').click();
                await settle(200);
                out.atTap = { requests: rowRequests().length, rows: rowsNow(), held: held(), disabled: $('#more-button')?.disabled ?? null };
                if (input.quiet) {
                    $('#board').removeAttribute('data-msp-quiet-render');
                    await settle(300);
                }
            }
            // The tap lands while the library re-renders the board from the server (`aria-busy` on its root, a real morph)
            if (input.liveRender) {
                const component = await clock.runUntil(live.getComponent($('#board')));
                const rendering = component.render();
                await settle(60);
                out.busyAtTap = $('#board').getAttribute('aria-busy');
                $('#gap-down').click();
                await settle(60);
                out.atTap = { requests: rowRequests().length, rows: rowsNow(), held: held(), disabled: $('#more-button')?.disabled ?? null };
                await clock.runUntil(rendering);
                await settle(500);
                out.rowTexts = [...w.document.querySelectorAll('#times-board-rows tr')].map((row) => row.textContent.trim());
                out.boardTextAfterRender = text('board-text');
            }
            out.revealed = rowsNow();
            out.rowRequests = rowRequests().map((request) => request.accept);
            out.heldAfterReveal = held();
            out.generationKept = w.localStorage.getItem('msp-page-cache-generation') === generation;
            out.focusedAtReveal = [...focused];
            out.buttonsReady = [...w.document.querySelectorAll('#board form button')].every((button) => !button.disabled && !button.hasAttribute('aria-disabled'));
            focused.length = 0;
            if (input.via === 'shown') {
                w.document.body.setAttribute('data-msp-fetched-at', String(Date.now() - 60000));
                visibility = 'hidden';
                w.document.dispatchEvent(new w.Event('visibilitychange'));
                await settle(1100);
                visibility = 'visible';
                w.document.dispatchEvent(new w.Event('visibilitychange'));
                await settle(800);
            } else if (input.via === 'back') {
                await leave();
                await back();
                await settle(600);
                out.backFromCopy = log.filter((entry) => entry.event === 'started' && entry.action === 'restore').map((entry) => entry.hasCachedSnapshot);
            }
            out.board = {
                rows: rowsNow(),
                limit: $('#times-board-more input[name="limit"]')?.getAttribute('value') ?? null,
                text: text('board-text'),
                held: held(),
            };
            out.page = text('text');
            out.focusedAfter = [...focused];
            break;
        }
        // One puzzle's times: the scenarios of tests/puzzle-times-page.mjs, each on a page of its own (`name`)
        case 'times':
            await settle(150);
            await clock.runUntil(timesInThePage({ server: timesServer, laysOut: false })[input.name]());
            out.done = true;
            out.held = $('[data-msp-refresh-hold]') !== null;
            break;
        // Rows keyed by id or not: a row that arrives above on a page shown again (outside a component Turbo's morph, inside
        // one the library's own) - does the node the player looked at keep its row, or is it rewritten by position?
        case 'row-identity': {
            let visibility = 'visible';
            Object.defineProperty(w.document, 'visibilityState', { get: () => visibility, configurable: true });
            await settle(100);
            const marked = new Map();
            w.document.querySelectorAll('[data-row]').forEach((row) => {
                row.__mark = row.getAttribute('data-row');
                marked.set(row.__mark, row);
            });
            w.document.body.setAttribute('data-msp-fetched-at', String(Date.now() - 60000));
            visibility = 'hidden';
            w.document.dispatchEvent(new w.Event('visibilitychange'));
            await settle(1100);
            visibility = 'visible';
            w.document.dispatchEvent(new w.Event('visibilitychange'));
            await settle(600);
            out.rows = [...marked.entries()].map(([mark, row]) => ({ mark, text: row.textContent.trim(), connected: row.isConnected }));
            out.order = [...w.document.querySelectorAll('[data-row]')].map((row) => row.textContent.trim());
            break;
        }
        // The fresh page has the component as a placeholder that loads itself (`loading="defer"`), under the copy's id or, as after a
        // deploy, under another one (`freshId`)
        case 'placeholder': {
            const withId = (html) => html.replace('id="live-1"', `id="${input.freshId}"`);
            answer = (path) => ({ status: 200, body: path === '/en/puzzle/1'
                ? livePage('v2').replace(/<div id="live-1".*(?=<p id="anchor">)/s, `<div id="${input.freshId}" data-controller="live" data-live-name-value="PuzzleTimes" `
                    + `data-live-url-value="/en/_components/PuzzleTimes" data-live-props-value='{"category":"solo","@checksum":"c1"}' data-action="live:connect->live#$render"></div>`)
                : otherPage(`${path} fetched`) });
            componentAnswer = () => ({ status: 200, body: withId(liveRoot('v3', { list: input.list })) });
            await settle(50);
            await leave();
            const counts = [];
            let copied = null;
            new w.MutationObserver(() => {
                if (text('text')?.startsWith('puzzle')) {
                    copied ??= w.document.querySelector('[data-row]');
                    counts.push(w.document.querySelectorAll('[data-row]').length);
                }
            }).observe(w.document.documentElement, { childList: true, subtree: true });
            await back();
            await settle(600);
            out.placeholder = {
                fewest: Math.min(...counts),
                rows: w.document.querySelectorAll('[data-row]').length,
                sameRow: copied !== null && copied === w.document.querySelector('[data-row]'),
                times: text('times-text'),
                page: text('text'),
                components: w.document.querySelectorAll('[data-live-name-value="PuzzleTimes"]').length,
            };
            break;
        }
        // The puzzle list's grid (`data-skip-morph`): the library replaces it as a whole on the refresh's re-render - its pictures
        // are new nodes of the same pictures, shown at once (`loaded` given back), never faded in again
        case 'grid-pictures': {
            await settle(50);
            const before = $('#grid-pic');
            before.classList.add('loaded');
            await leave();
            await back();
            await settle(300);
            const after = $('#grid-pic');
            out.grid = { replaced: after !== null && after !== before, loaded: after?.classList.contains('loaded') ?? null, text: $('#grid span')?.textContent ?? null };
            break;
        }
        // Rows put in by "Show more", then the same list drawn again, the page left and come back to, and another list
        case 'grown-list': {
            const said = [];
            const quiet = [];
            // What another tab did to the list meanwhile
            let elsewhere = false;
            componentAnswer = (sent) => {
                const { props, updated } = JSON.parse(sent);
                const { category, limit } = { ...props, ...updated };
                const shown = category === props.category ? limit : 2;
                said.push(updated);
                quiet.push($('#live-1').hasAttribute('data-msp-quiet-render'));
                let list = growingList('v3', shown, category);
                if (elsewhere) {
                    // The same number of rows: a new one on top, the last but one gone
                    const now = growingRows('v3', 0, shown).replace(growingRows('v3', shown - 1, shown - 1), '');
                    list = list.replace(growingRows('v3', 1, shown), now);
                }

                return { status: 200, body: liveRoot('v3', { props: growingProps(shown, category), list }) };
            };
            answer = (path, query) => {
                if (path !== '/en/rows') {
                    return { status: 200, body: path === '/en/puzzle/1' ? livePage('v2', { props: growingProps(2), list: growingList('v2', 2) }) : otherPage(`${path} fetched`) };
                }
                const from = Number(query.get('offset'));

                return { status: 200, type: 'application/json', body: JSON.stringify({
                    html: growingRows('v1', from + 1, from + 2),
                    hasMore: true,
                    nextUrl: '/en/rows?list=solo',
                    buttonLabel: 'Show 2 more',
                    countLabel: `${from + 2} of 40`,
                    keptRows: `{"of":"results","list":"solo","rows":${from + 2}}`,
                    grown: { limit: from + 2 },
                }) };
            };
            // 100 px a row, and a page cannot be scrolled further than it is long
            const rows = () => [...w.document.querySelectorAll('[data-puzzle-load-more-target="grid"] > tr')];
            let y = 0;
            const place = () => (y = Math.min(y, 1000 + 100 * rows().length - 700));
            Object.defineProperty(w, 'scrollY', { get: place, configurable: true });
            Object.defineProperty(w, 'pageYOffset', { get: place, configurable: true });
            w.scrollBy = (x, dy) => {
                y += dy;
            };
            w.document.elementFromPoint = () => w.document.getElementById('solo-5') ?? w.document.getElementById('solo-2');
            w.Element.prototype.getClientRects = function () {
                return this.isConnected ? [{}] : [];
            };
            w.Element.prototype.getBoundingClientRect = function () {
                const row = rows().indexOf(this);
                const top = row >= 0 || this.id === 'anchor' ? 900 + 100 * (row >= 0 ? row : rows().length) - place() : -place();
                return { top, bottom: top + 20, left: 0, right: 100, width: 100, height: 20, x: 0, y: top };
            };
            const look = () => ({ rows: rows().map((row) => row.textContent), sent: said.splice(0), y: place() });
            await settle(50);
            $('#grow').click();
            await settle(100);
            const grown = look();
            const component = await clock.runUntil(live.getComponent($('#live-1')));
            // Which rows a render leaves in the page as they are
            const render = async () => {
                const before = rows();
                await clock.runUntil(component.render());
                await settle(100);

                return { ...look(), same: rows().filter((row) => before.includes(row)).map((row) => row.id) };
            };
            const drawnAgain = await render();
            // Changed in another tab, this one is shown again
            $('#grow').click();
            await settle(100);
            elsewhere = true;
            const shownAgain = await render();
            elsewhere = false;
            await render();
            $('#det').setAttribute('open', '');
            $('#grow').click();
            await settle(100);
            said.splice(0);
            quiet.splice(0);
            await leave();
            y = 900;
            await back();
            await settle(300);
            const cameBack = { ...look(), quiet: [...quiet], open: $('#det').hasAttribute('open'), text: text() };
            // Once more, changed meanwhile: which rows are still the elements the copy came with
            $('#grow').click();
            await settle(100);
            said.splice(0);
            await leave();
            elsewhere = true;
            let ofTheCopy = [];
            w.document.addEventListener('turbo:render', () => {
                ofTheCopy = rows();
            }, { once: true });
            await back();
            await settle(300);
            const changed = { rows: rows().map((row) => row.textContent), sent: said.splice(0), copy: ofTheCopy.length, same: rows().filter((row) => ofTheCopy.includes(row)).map((row) => row.id) };
            elsewhere = false;
            const again = await clock.runUntil(live.getComponent($('#live-1')));
            $('#grow').click();
            await settle(100);
            said.splice(0);
            // A stream put another element in the place of an opened row: it is not in the other list either
            rows().at(-1).outerHTML = growingRows('stream', 12, 12);
            again.set('category', 'pair');
            await clock.runUntil(again.render());
            await settle(100);
            const filtered = look();
            out.growing = { grown, drawnAgain, shownAgain, cameBack, changed, filtered };
            break;
        }
        // The puzzle list's mark of appended pages is a child of the grid: any re-render of the component by the library (a
        // filter) replaces the grid's content and takes it away - an attribute of the grid would be laid back over it
        case 'grid-mark': {
            await settle(50);
            $('#grid').insertAdjacentHTML('afterbegin', '<span hidden data-msp-refresh-hold="2"></span>');
            componentAnswer = () => ({ status: 200, body: liveRoot('v3', { grid: true }) });
            const component = await clock.runUntil(live.getComponent($('#live-1')));
            await clock.runUntil(component.render());
            await settle(100);
            out.mark = { kept: $('#grid [data-msp-refresh-hold]') !== null, text: $('#grid span:not([hidden])')?.textContent ?? null };
            break;
        }
        // A background re-render still running when the player goes on: the next page is not left quiet
        case 'quiet-left': {
            await leave();
            await back();
            out.quietWhileHanging = w.document.querySelector('[data-msp-quiet-render]') !== null;
            await visit('/en/guides', { response: response(otherPage('guides')) });
            out.quietOnTheNextPage = w.document.querySelector('[data-msp-quiet-render]') !== null;
            break;
        }
        // A background re-render whose answer never comes: after the cap its component shows loading states again
        case 'quiet-cap': {
            await leave();
            await back();
            out.quietWhileHanging = w.document.querySelector('[data-msp-quiet-render]') !== null;
            await settle(input.quietCapMs + 200);
            out.quietAfterCap = w.document.querySelector('[data-msp-quiet-render]') !== null;
            break;
        }
        // Back while offline keeps the copy as it is; the connection back brings the refresh (a copy that shows something the
        // server never got - the Messages list's read on tap - is put right then)
        case 'back-online': {
            let online = false;
            Object.defineProperty(w.navigator, 'onLine', { get: () => online, configurable: true });
            w.document.body.setAttribute('data-msp-fetched-at', String(Date.now() - 60000));
            await leave();
            requests.length = 0;
            await back();
            out.offlineRequests = requests.length;
            out.offline = state();
            online = true;
            w.dispatchEvent(new w.Event('online'));
            await settle(400);
            out.after = state();
            break;
        }
        default:
            throw new Error(`unknown scenario ${input.scenario}`);
    }

    await settle();
    if (clock.errors.length > 0) {
        throw clock.errors[0];
    }

    return out;
}

// Turbo rethrows a failed request after handling it (a browser logs the unhandled rejection; node would stop there)
const expectedRejection = (input, error) => (input.rowsOffline === true || input.name === 'withoutAnAnswerTheButtonWorksAgain') && error instanceof TypeError;

if (process.argv.includes('--serve')) {
    await serve(run, { tolerate: expectedRejection });
} else {
    const input = JSON.parse(readFileSync(0, 'utf8'));
    process.on('unhandledRejection', (error) => {
        if (!expectedRejection(input, error)) {
            throw error;
        }
    });
    process.stdout.write(JSON.stringify(await run(input)));
    process.exit(0);
}
