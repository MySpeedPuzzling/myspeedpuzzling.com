// Runs the real Turbo (the project's node_modules, Turbo 8.0.23) in jsdom with an adapter that drives visits the way
// both Hotwire Native adapters do (iOS 1.3.1 / Android 1.4.1 turbo.js: visitStarted → issueRequest, changeHistory,
// loadCachedSnapshot; a completed request → loadResponse), with or without assets/native_page_cache.js, and prints what
// happened as JSON. tests/Controller/Native/NativePageCacheScriptTest.php runs it with `--serve`
// (tests/harness-serve.mjs): one scenario per line on stdin, one JSON answer per line. By hand: one scenario on stdin,
// JSON back - echo '{"scenario":"back","cacheControl":"no-preview","module":true}' | node tests/native-page-cache-harness.mjs
//
// Turbo is a singleton that defines custom elements: every scenario gets a fresh jsdom window and fresh copies of Turbo
// and the module (a `generation` query on their URLs), on a virtual clock (tests/harness-clock.mjs) that drops what the
// previous scenario left behind - as tests/native-page-refresh-harness.mjs.
//
// Input: {scenario, cacheControl: 'no-preview'|'cache'|'no-cache', module: bool}

import { existsSync, readFileSync, realpathSync } from 'node:fs';
import { createRequire, registerHooks } from 'node:module';
import { fileURLToPath, pathToFileURL } from 'node:url';
import { createVirtualClock, installVirtualClock } from './harness-clock.mjs';
import { serve } from './harness-serve.mjs';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
// A directory as Node resolves a module inside it: the real path (a symlinked node_modules resolves to its target)
const realPrefix = (path) => {
    const directory = fileURLToPath(new URL(path, import.meta.url)).replace(/\/$/, '');

    return `${pathToFileURL(existsSync(directory) ? realpathSync(directory) : directory).href}/`;
};
// What each scenario imports afresh: Turbo and the app's module
const freshModules = ['../assets/', '../node_modules/@hotwired/'].map(realPrefix);
let generation = 0;
registerHooks({
    resolve(specifier, context, nextResolve) {
        const resolved = nextResolve(specifier, context);
        if (resolved.url.startsWith('file:') && !resolved.url.includes('?') && freshModules.some((prefix) => resolved.url.startsWith(prefix))) {
            return { ...resolved, url: `${resolved.url}?generation=${generation}` };
        }

        return resolved;
    },
});

const clock = createVirtualClock();
installVirtualClock(clock);
// The window's own names the globals take over (those node has none of), found on the first window
let windowKeys = null;
let previousWindow = null;

async function run(input) {
    generation++;
    clock.reset();
    previousWindow?.close();

    const clockJumps = (ms) => {
        const now = Date.now;
        Date.now = () => now() + ms;
        return 0;
    };
    const page = (text, { extraHead = '', body = '', viewer = 'p1' } = {}) => `<!DOCTYPE html><html><head>`
        + `<meta name="turbo-cache-control" content="${input.cacheControl}">`
        + `<meta name="msp-native-auth" content="in" data-msp-viewer="${viewer}">${extraHead}</head>`
        + `<body><main><p id="text">${text}</p>${body}</main></body></html>`;

    const dom = new JSDOM(page('faq v1', { body: input.firstBody ?? '' }), { url: 'https://msp.test/en/faq', pretendToBeVisual: true });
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
    // Node has its own events: Turbo's must be jsdom's, or jsdom refuses to dispatch them (FormData: node's knows no form)
    for (const key of ['Event', 'CustomEvent', 'EventTarget', 'DOMException', 'FormData']) {
        globalThis[key] = w[key];
    }
    for (const key of ['addEventListener', 'removeEventListener', 'dispatchEvent', 'requestAnimationFrame', 'cancelAnimationFrame', 'getComputedStyle', 'scrollTo']) {
        globalThis[key] = w[key].bind(w);
    }
    // The timers and the frames - of the node global and of the window - on the virtual clock
    installVirtualClock(clock, [w]);
    // jsdom does not scroll
    w.scrollTo = () => {};
    globalThis.scrollTo = () => {};
    globalThis.window = w;
    globalThis.document = w.document;

    // Requests Turbo makes (a visit without a response and without a usable copy): answered with a fresh page
    const requests = [];
    const fetchStub = async (url) => {
        const target = new URL(String(url.url ?? url));
        requests.push(target.pathname);
        // A form that saves: its redirect was followed, the answer is the page it leads to, with the message
        if (target.pathname === '/en/save') {
            const list = '<div>x</div>'.repeat(1000) + `<!--${'x'.repeat(input.answerLength ?? 0)}-->`;
            const answer = new Response(page('answer', { body: input.answerLength ? input.answerBody.replace('</div><', `</div>${list}<`) : input.answerBody, viewer: input.answerViewer ?? 'p1' }), { status: 200, headers: { 'Content-Type': 'text/html; charset=utf-8' } });
            // `slowBody`: the head is here, the page itself this much later
            const clone = answer.clone.bind(answer);
            const slow = (response) => {
                const text = response.text.bind(response);
                response.text = async () => {
                    const html = await text();
                    if (input.slowBody) {
                        input.slowBody = clockJumps(input.slowBody);
                    }
                    return html;
                };
                return response;
            };
            answer.clone = () => slow(clone());
            return Object.defineProperties(answer, { redirected: { value: true }, url: { value: `https://msp.test${input.leadsTo}` } });
        }
        return new Response(page(`${target.pathname} fetched`, { body: input.fetchedBody ?? '', viewer: input.anotherViewer ?? 'p1' }), { status: 200, headers: { 'Content-Type': 'text/html; charset=utf-8' } });
    };
    globalThis.fetch = fetchStub;
    w.fetch = fetchStub;

    const Turbo = await import('../node_modules/@hotwired/turbo/dist/turbo.es2017-esm.js');

    const out = {};
    const log = [];
    const text = () => w.document.getElementById('text')?.textContent ?? null;
    let restoration = 0;
    const adapter = {
        visitProposedToLocation(location, options) {
            log.push({ event: 'proposed', path: location.pathname, withResponse: Boolean(options && options.response), action: options && options.action });
            // Android: the options go to the app as JSON and come back with these three only
            if (input.throughTheApp) {
                const sent = JSON.stringify(options);
                out.sentLength = sent.length;
                const { action, snapshotHTML, response: carried } = JSON.parse(sent);
                options = { action: action ?? 'advance', ...(snapshotHTML ? { snapshotHTML } : {}), ...(carried ? { response: { statusCode: carried.statusCode, responseHTML: carried.responseHTML } } : {}) };
            }
            out.stored = w.localStorage.getItem('msp-form-message');
            if (input.neverStarts) {
                return;
            }
            // Another screen comes first: the one under a sheet that closes, or a page a notification opens
            if (input.first) {
                setTimeout(() => Turbo.navigator.startVisit(new URL(input.first, location), `r${++restoration}`, { action: 'restore' }), 0);
            }
            // The page opened in another web view meanwhile, and said the message there
            if (input.saidElsewhere) {
                w.localStorage.removeItem('msp-form-message');
            }
            // The shell routes the proposal back into this web view (a push or a replace). Android goes back to the screen
            // before when it has that address: the answer is thrown away, the page loaded again
            const goesBack = input.goesBackTo === location.pathname;
            // `wanders`: a tap elsewhere was quicker
            // `late`: the visit back begins only after this long
            if (input.late) {
                clockJumps(input.late);
            }
            const target = input.wanders ? new URL('/en/hub', location) : location;
            // `asksWithSearch`: iOS asks for the list with the search it was left with
            const asked = (visitOptions) => (visitOptions.action === 'restore' && input.asksWithSearch ? new URL(input.asksWithSearch, target) : target);
            const start = (visitOptions, after) => setTimeout(() => (input.appKeepsAnswer
                ? shell.visitLocationWithOptionsAndRestorationIdentifier(String(asked(visitOptions)), JSON.stringify(visitOptions), `r${++restoration}`)
                : Turbo.navigator.startVisit(asked(visitOptions), `r${++restoration}`, visitOptions)), after);
            // iOS begins with the answer, for a screen that never appears, and `iosPopsAfter` ms later goes back without it
            if (goesBack && input.iosPopsAfter !== undefined) {
                start(options, 0);
                start({ action: 'restore' }, input.iosPopsAfter);
            } else if (goesBack && input.searched) {
                setTimeout(() => Turbo.navigator.startVisit(target, 'list', { action: 'restore' }), 0);
            } else {
                // `startsAfter`: the app is slow, or was left for a while (`hiddenFor`)
                start(goesBack ? { action: 'restore' } : options, input.startsAfter ?? 0);
            }
            if (input.hiddenFor) {
                const isSeen = (state) => {
                    Object.defineProperty(w.document, 'visibilityState', { value: state, configurable: true });
                    w.document.dispatchEvent(new w.Event('visibilitychange'));
                };
                isSeen('hidden');
                setTimeout(() => isSeen('visible'), input.hiddenFor);
            }
            // Somebody else signed in in another tab
            if (input.anotherViewer) {
                w.localStorage.setItem('msp-page-cache-viewer', input.anotherViewer);
            }
        },
        visitStarted(visit) {
            this.currentVisit = visit;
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
    };
    // `appKeepsAnswer`: the Android app puts its own lines into Hotwire's script, which registers once the page has loaded. The
    // parts of Hotwire's class they change, as in Hotwire 1.4.1 (AnswerStaysInPageTest.kt compares them with the library)
    let shell = adapter;
    if (input.appKeepsAnswer) {
        class TurboNative {
            visitLocationWithOptionsAndRestorationIdentifier(location, optionsJSON, restorationIdentifier) {
                const options = JSON.parse(optionsJSON);
                Turbo.navigator.startVisit(location, restorationIdentifier, options);
            }
        }
        Object.assign(TurboNative.prototype, adapter, {
            visitProposedToLocation(location, options) {
                if (Turbo.navigator.location?.href !== location.href) {
                    adapter.visitProposedToLocation.call(this, location, options);
                    return;
                }
                // The page's own address: the app is only told
                out.sentLength = JSON.stringify(options).length;
                this.visitLocationWithOptionsAndRestorationIdentifier(location, JSON.stringify(options), Turbo.navigator.restorationIdentifier);
            },
        });
        shell = new TurboNative();
        w.turboNative = shell;
        globalThis.Turbo = Turbo;
        (0, eval)(readFileSync(new URL('../android/app/src/main/assets/js/answer_stays_in_page.js', import.meta.url), 'utf8'));
    } else if (!input.registersLater) {
        Turbo.registerAdapter(adapter);
    }

    let module = null;
    if (input.module) {
        module = await import('../assets/native_page_cache.js');
        module.installNativePageCache(Turbo, w);
    }
    if (input.address) {
        (await import('../assets/native_back_address.js')).installNativeBackAddress(Turbo.session, w);
    }
    if (input.handedMessage) {
        (await import('../assets/native_handed_message.js')).installNativeHandedMessage(Turbo, w);
    }
    if (input.keptAnswer) {
        (await import('../assets/native_kept_answer.js')).installNativeKeptAnswer(Turbo, w);
    }
    if (input.registersLater || input.appKeepsAnswer) {
        Turbo.registerAdapter(shell);
        Turbo.registerAdapter(shell);
    }

    const settle = (ms = 120) => clock.advance(ms);
    // Waits for the visit's end (a loaded machine may be slow) - up to a cap: a visit hit by #276 never completes. A timer
    // queued after the end fires after Turbo's own (the copy of the page left is stored one tick after its render starts)
    const until = async (done, cap = 3000) => {
        const start = Date.now();
        while (!done() && Date.now() - start < cap) {
            await settle(10);
        }
        await settle(50);
    };
    const ended = (from, path) => () => log.slice(from).some((entry) => (entry.event === 'completed' || entry.event === 'failed') && (path === undefined || entry.path === path));
    const response = (html, redirected = false) => ({ statusCode: 200, responseHTML: html, redirected });
    const visit = async (path, options = {}) => {
        const from = log.length;
        Turbo.navigator.startVisit(new URL(path, 'https://msp.test'), `r${++restoration}`, { action: 'advance', ...options });
        await until(ended(from), input.scenario === 'visit-with-response' && !input.module && input.cacheControl === 'cache' ? 1000 : 3000);
    };
    // Leaving the FAQ to another page (the answer of a link) - Turbo stores the FAQ's copy as it goes
    const leaveFaq = () => visit('/en/puzzle/1', { response: response(page('puzzle')) });
    const back = (path = '/en/faq') => visit(path, { action: 'restore' });
    const cachedPaths = () => Object.keys(Turbo.session.view.snapshotCache.entries).map((key) => new URL(key).pathname);

    Object.assign(out, { log, requests });

    await settle();

    switch (input.scenario) {
        // Hotwire iOS #276: a visit that carries a response (a GET form's answer) to a URL with a copy
        case 'visit-with-response': {
            await leaveFaq();
            out.cachedBefore = cachedPaths();
            log.length = 0;
            await visit('/en/faq', { response: response(page('faq v2')) });
            break;
        }
        // A form saves and leads to `leadsTo`; the message is in the answer only (native_handed_message.js)
        case 'saved': {
            if (input.picture) {
                await visit(input.leadsTo, { response: response(page('the picture', { body: '<div id="toast-container"></div>' })) });
            }
            // The list the form was opened from was searched: a script changed its address
            if (input.searched) {
                Turbo.navigator.startVisit(new URL(input.leadsTo, 'https://msp.test'), 'list', { action: 'advance' });
                await until(ended(0, input.leadsTo));
                w.history.replaceState(w.history.state, '', `${input.leadsTo}?search=x`);
            }
            await visit('/en/edit', { response: response(page('edit', { body: `<form method="${input.picture ? 'get' : 'post'}" action="/en/save"><button></button></form><div id="toast-container"></div>` })) });
            log.length = 0;
            w.document.querySelector('form').requestSubmit(w.document.querySelector('button'));
            await until(input.iosPopsAfter === undefined ? ended(0, input.first ? input.leadsTo : undefined) : () => text().endsWith('fetched'), 3000 + (input.startsAfter ?? 0));
            const messages = () => [...w.document.querySelectorAll('main > [data-flash], #toast-container > *')].map((message) => message.textContent);
            out.text = text();
            out.address = `${w.location.pathname}${w.location.search}`;
            out.messages = messages();
            out.requested = [...requests];
            out.heldAfterwards = shell.currentVisit?.response?.responseHTML;
            // The app opens the same page once more, by itself
            if (input.opensAgain) {
                await settle(input.neverStarts ?? 2000);
                await visit(input.leadsTo);
                out.textAgain = text();
                out.messagesAgain = messages();
            }
            await visit('/en/other', { response: response(page('other', { body: '<div id="toast-container"></div>' })) });
            await back(input.leadsTo);
            out.messagesLater = messages();
            break;
        }
        // The same through a redirect Turbo follows: the first visit's answer was redirected to the FAQ, the page just left
        case 'redirect-to-page-left': {
            Turbo.navigator.startVisit(new URL('/en/faq/', 'https://msp.test'), 'r-first', { action: 'advance', response: response(page('faq v2'), true) });
            // Turbo records where the answer came from only for a fetched answer: as the request delegate would
            Turbo.navigator.currentVisit.redirectedToLocation = new URL('https://msp.test/en/faq');
            await until(() => log.filter((entry) => entry.event === 'completed').length >= 2);
            break;
        }
        // Back to a page kept in the cache: shown from the copy, no request
        case 'back': {
            await leaveFaq();
            out.cachedBefore = cachedPaths();
            log.length = 0;
            await back();
            out.fetchedAt = w.document.body.getAttribute('data-msp-fetched-at') !== null;
            break;
        }
        // The same list opened twice, the second time searched (a script changes the address): the shell asks Back for the
        // address each screen was opened with, as Android does
        case 'back-to-a-searched-list': {
            const open = async (path, entry, action) => {
                const from = log.length;
                Turbo.navigator.startVisit(new URL(path, 'https://msp.test'), entry, { action });
                await until(ended(from));
            };
            await open('/en/list', 'first', 'advance');
            await open('/en/puzzle/1', 'puzzle', 'advance');
            await open('/en/list', 'second', 'advance');
            w.history.replaceState(w.history.state, '', '/en/list?search=x');
            w.document.body.classList.toggle('links-as-before', input.onlineEvent === true);
            w.document.getElementById('text').textContent = 'searched';
            await open('/en/puzzle/2', 'other', 'advance');
            requests.length = 0;
            const screens = w.history.length;
            out.seen = [];
            for (const [path, entry] of [['/en/list', 'second'], ['/en/puzzle/1', 'puzzle'], ['/en/list', 'first']]) {
                await open(path, entry, 'restore');
                out.seen.push(`${text()} at ${w.location.pathname}${w.location.search}`);
            }
            out.screensAdded = w.history.length - screens;
            break;
        }
        // A forward visit to a page with a copy: `no-preview` = never shown as a preview, the page is fetched
        case 'forward-revisit': {
            await leaveFaq();
            // What a form in another web view of the app left (localStorage is one for all)
            if (input.stored) {
                w.localStorage.setItem('msp-form-message', input.stored);
            }
            log.length = 0;
            if (input.first) {
                await visit(input.first);
                out.messagesFirst = [...w.document.querySelectorAll('main > [data-flash], #toast-container > *')].map((message) => message.textContent);
            }
            await visit('/en/faq');
            out.messages = [...w.document.querySelectorAll('main > [data-flash], #toast-container > *')].map((message) => message.textContent);
            out.storedAfterwards = w.localStorage.getItem('msp-form-message');
            break;
        }
        case 'age-cap': {
            await leaveFaq();
            const now = Date.now;
            Date.now = () => now() + module.MAX_AGE_MS + 1000;
            log.length = 0;
            await back();
            Date.now = now;
            break;
        }
        case 'age-under-cap': {
            await leaveFaq();
            const now = Date.now;
            Date.now = () => now() + module.MAX_AGE_MS - 60000;
            log.length = 0;
            await back();
            Date.now = now;
            break;
        }
        // Another WebView (another tab, the sheet) saw a form: its generation in localStorage
        case 'other-webview-generation': {
            await leaveFaq();
            w.localStorage.setItem(module.GENERATION_KEY, 'from-another-tab');
            log.length = 0;
            await back();
            break;
        }
        case 'submit-start': {
            await leaveFaq();
            const before = w.localStorage.getItem(module.GENERATION_KEY);
            // `submission`: what Turbo's FormSubmission carries - `stream-get` a GET form answered with a Turbo Stream (the full
            // Times boards' reveals), `stream-button` the same with `data-turbo-stream` on the button, `get` a plain GET form
            // (a visit), `stream-post` a POST asking for a stream
            const kind = input.submission ?? null;
            let detail = {};
            if (kind !== null) {
                const form = w.document.createElement('form');
                const button = w.document.createElement('button');
                form.appendChild(button);
                if (kind === 'stream-get' || kind === 'stream-post') {
                    form.setAttribute('data-turbo-stream', '');
                }
                if (kind === 'stream-button') {
                    button.setAttribute('data-turbo-stream', '');
                }
                detail = { formSubmission: { isSafe: kind !== 'stream-post', formElement: form, submitter: button } };
            }
            w.document.dispatchEvent(new w.CustomEvent('turbo:submit-start', { bubbles: true, detail }));
            out.generationChanged = w.localStorage.getItem(module.GENERATION_KEY) !== before;
            out.cachedAfter = cachedPaths();
            break;
        }
        // The page left while a redirected answer is on its way is not kept (the redirect may lead back to it)
        case 'leave-during-redirect': {
            w.document.dispatchEvent(new w.CustomEvent('turbo:before-fetch-response', { bubbles: true, detail: { fetchResponse: { redirected: true } } }));
            await leaveFaq();
            out.cachedDuring = cachedPaths();
            await back();
            await leaveFaq();
            out.cachedLater = cachedPaths();
            break;
        }
        case 'redirected-fetch': {
            await leaveFaq();
            w.document.dispatchEvent(new w.CustomEvent('turbo:before-fetch-response', { bubbles: true, detail: { fetchResponse: { redirected: true } } }));
            out.cachedAfter = cachedPaths();
            break;
        }
        case 'live-action': {
            await leaveFaq();
            const hooks = {};
            const component = { on: (name, callback) => { hooks[name] = callback; } };
            w.document.dispatchEvent(new w.CustomEvent('live:connect', { bubbles: true, detail: { component } }));
            hooks['request:started']({ actions: [] });
            out.cachedAfterRead = cachedPaths();
            hooks['request:started']({ actions: [{ name: 'save', args: {} }] });
            out.cachedAfterAction = cachedPaths();
            break;
        }
        // Another account (or membership) on a fresh page drops every copy
        case 'viewer-change': {
            await leaveFaq();
            out.cachedBefore = cachedPaths();
            await visit('/en/contact', { response: response(page('contact', { viewer: '' })) });
            out.cachedAfter = cachedPaths();
            out.viewer = w.localStorage.getItem(module.VIEWER_KEY);
            break;
        }
        // Something open over the page when it is left: not kept, Back fetches it
        case 'open-over-the-page': {
            const open = {
                modal: () => { w.document.body.classList.add('modal-open'); },
                search: () => { w.document.body.classList.add('global-search-shown'); },
                busy: () => { w.document.querySelector('main').setAttribute('aria-busy', 'true'); },
                'show-more': () => { w.document.querySelector('main').insertAdjacentHTML('beforeend', '<div class="show-more"><button>Show 50 more <span class="btn-ring show-more-ring"></span></button><p class="ls-words show-more-late">This takes longer than usual.</p></div>'); },
                // flatpickr showing the day in a second input (TomSelect pickers are taken back to the plain field instead)
                'date-picker': () => { w.document.querySelector('main').insertAdjacentHTML('beforeend', '<input type="hidden" class="flatpickr-input" value="2026-12-05"><input class="form-control" readonly>'); },
                typed: () => { w.document.querySelector('main').insertAdjacentHTML('beforeend', '<form><input name="q" value=""></form>'); w.document.querySelector('input[name="q"]').value = 'typed'; },
            };
            open[input.what]();
            await leaveFaq();
            out.cachedBefore = cachedPaths();
            log.length = 0;
            await back();
            break;
        }
        // The copy is cleaned, never the live page: dropdowns closed, flashes and toasts gone
        case 'cleaned-copy': {
            await leaveFaq();
            log.length = 0;
            await back();
            const menu = w.document.querySelector('.dropdown-menu');
            const toggle = w.document.querySelector('[data-bs-toggle="dropdown"]');
            out.menuOpen = menu.classList.contains('show');
            out.menuStyle = menu.getAttribute('style');
            out.menuPopper = menu.getAttribute('data-bs-popper');
            out.toggleExpanded = toggle.getAttribute('aria-expanded');
            out.flash = w.document.querySelector('[data-flash]') !== null;
            out.toasts = w.document.querySelectorAll('#toast-container > *').length;
            out.didNotLoad = w.document.querySelectorAll('.show-more-late').length;
            out.faqAnswerOpen = w.document.querySelector('#answer').classList.contains('show');
            out.playerCard = w.document.querySelectorAll('.players-card-layer').length;
            out.announcers = [
                w.document.querySelectorAll('[data-controller~="leaderboard-window"]').length,
                w.document.querySelectorAll('#leaderboard-window-live').length,
                w.document.getElementById('times-board-announcer') !== null,
            ];
            break;
        }
        // The shells ask Turbo for a copy when a screen merely disappears (a tab switch): the live page stays as it was
        case 'native-cache-of-live-page': {
            Turbo.session.view.cacheSnapshot();
            await settle();
            out.liveMenuOpen = w.document.querySelector('.dropdown-menu').classList.contains('show');
            out.liveFlash = w.document.querySelector('[data-flash]') !== null;
            out.liveAnnouncer = w.document.querySelector('[data-controller~="leaderboard-window"]') !== null;
            out.liveRestoredMark = w.document.body.hasAttribute('data-msp-snapshot');
            const copy = Turbo.session.view.snapshotCache.entries['https://msp.test/en/faq'];
            out.copyMenuOpen = copy.element.querySelector('.dropdown-menu').classList.contains('show');
            out.liveListParts = w.document.querySelectorAll('.action-list[popover], .action-list-head, .action-list-shade').length;
            out.copyListParts = copy.element.querySelectorAll('.action-list[popover], .action-list-head, .action-list-shade').length;
            out.copyRestoredMark = copy.element.hasAttribute('data-msp-snapshot');
            break;
        }
        // A restored copy left again keeps the age of the page it came from
        case 'age-kept-across-restores': {
            await leaveFaq();
            const firstFetchedAt = w.document.querySelector('main') && Turbo.session.view.snapshotCache.entries['https://msp.test/en/faq'].element.getAttribute('data-msp-fetched-at');
            await back();
            await leaveFaq();
            out.sameFetchedAt = Turbo.session.view.snapshotCache.entries['https://msp.test/en/faq'].element.getAttribute('data-msp-fetched-at') === firstFetchedAt;
            break;
        }
        // localStorage full: a write fails while reads still answer the old values - nothing is kept any more
        case 'storage-full': {
            await leaveFaq();
            await back();
            out.cachedBefore = cachedPaths();
            w.Storage.prototype.setItem = () => {
                throw new w.DOMException('The quota has been exceeded.', 'QuotaExceededError');
            };
            w.document.dispatchEvent(new w.CustomEvent('turbo:submit-start', { bubbles: true }));
            out.cachedAfterFailure = cachedPaths();
            await leaveFaq();
            out.cachedLater = cachedPaths();
            log.length = 0;
            await back();
            break;
        }
        // A Turbo without the hooks the rules need: no page is kept at all
        case 'refused-install': {
            const refused = await import('../assets/native_page_cache.js');
            out.installed = refused.installNativePageCache({ navigator: {}, session: Turbo.session, cache: Turbo.cache }, w);
            out.metaNow = w.document.querySelector('meta[name="turbo-cache-control"]').getAttribute('content');
            await leaveFaq();
            out.metaAfterVisit = w.document.querySelector('meta[name="turbo-cache-control"]').getAttribute('content');
            out.cachedAfter = cachedPaths();
            break;
        }
        // A select left as the browser set it up is no touched field; a changed one is
        case 'select': {
            if (input.change) {
                w.document.querySelector('select').selectedIndex = 1;
            }
            await leaveFaq();
            out.cachedAfter = cachedPaths();
            break;
        }
        // A copy that goes lets go of the viewport (left_page_release.js): Chromium keeps every picture whose srcset / sizes
        // depends on it - and with it the whole copy - for the document's life. A kept copy and the page on screen keep theirs
        case 'dropped-copy-releases-pictures': {
            await leaveFaq();
            const key = Object.keys(Turbo.session.view.snapshotCache.entries)[0];
            const copy = Turbo.session.view.snapshotCache.entries[key].element;
            await settle(700);
            out.keptCopy = copy.querySelector('img').hasAttribute('srcset');
            await back();
            await settle(700);
            out.restoredPage = w.document.querySelector('img') !== null && w.document.querySelector('img').hasAttribute('srcset');
            await leaveFaq();
            const second = Object.values(Turbo.session.view.snapshotCache.entries)[0].element;
            // Any form submission drops every copy
            w.document.dispatchEvent(new w.CustomEvent('turbo:submit-start', { detail: {} }));
            out.cachedAfterDrop = cachedPaths();
            await settle(700);
            out.droppedCopy = ['srcset', 'sizes'].filter((name) => second.querySelector('img').hasAttribute(name));
            out.droppedCopySrc = second.querySelector('img').getAttribute('src');
            break;
        }
        // Both releases together (app.js installs the left page's): Back, leave the restored page, wait them out, Back again -
        // the page on screen still has its pictures as they were
        case 'back-twice-with-left-page-release': {
            const { installLeftPageRelease } = await import('../assets/left_page_release.js');
            installLeftPageRelease(w.document, []);
            await leaveFaq();
            await back();
            await settle(700);
            await leaveFaq();
            await settle(700);
            log.length = 0;
            await back();
            await settle(700);
            out.text = text();
            out.picture = ['srcset', 'sizes'].filter((name) => w.document.querySelector('img')?.hasAttribute(name));
            out.pictureSrc = w.document.querySelector('img')?.getAttribute('src') ?? null;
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

if (process.argv.includes('--serve')) {
    await serve(run);
} else {
    process.stdout.write(JSON.stringify(await run(JSON.parse(readFileSync(0, 'utf8')))));
    process.exit(0);
}
