// Runs the real Turbo in jsdom with an adapter that drives visits as both Hotwire Native adapters do, and
// assets/native_visit_limit.js, against a server that answers late, stops in the middle or never answers. Prints what
// happened as JSON. tests/Controller/Native/NativeVisitLimitScriptTest.php runs it with `--serve`; the fresh window, fresh
// Turbo and virtual clock per scenario are explained in tests/native-page-cache-harness.mjs.
//
// Input: {answerAfter: ms|null (never), bodyAfter: ms|null after the answer, health: ms|null (never, the default), healthAnswer: what
//         the health address says, healthStatus, random: 0..1 (the spread of the question), textLost: the app gives a form's answer
//         back without its text, later: a page opened this long after the form, kind: 'visit'|'form-redirected'|'preview'|'back-to-a-copy'|'back-without-a-copy'|'after-a-save'|'refresh'|'filter'|'filter-twice'|'filter-and-back'|'refresh-of-filtered'|'refresh-address-put-back'|'with-response'|'form'|'superseded'|'at-once',
//         hidden: [from, to] ms, wait: ms}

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

    const page = (text) => `<!DOCTYPE html><html><head><title>t</title></head><body><main><p id="text">${text}</p>`
        + '<form id="form" method="post" action="/en/save"><button>Save</button></form></main></body></html>';
    const dom = new JSDOM(page('first'), { url: 'https://msp.test/en/faq', pretendToBeVisual: true });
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
    for (const key of ['Event', 'CustomEvent', 'EventTarget', 'DOMException', 'FormData']) {
        globalThis[key] = w[key];
    }
    for (const key of ['addEventListener', 'removeEventListener', 'dispatchEvent', 'requestAnimationFrame', 'cancelAnimationFrame', 'getComputedStyle']) {
        globalThis[key] = w[key].bind(w);
    }
    installVirtualClock(clock, [w]);
    w.scrollTo = () => {};
    globalThis.scrollTo = () => {};
    globalThis.window = w;
    globalThis.document = w.document;

    let visibility = 'visible';
    Object.defineProperty(w.document, 'visibilityState', { configurable: true, get: () => visibility });

    const started = Date.now();
    const at = () => Date.now() - started;
    const log = [];
    const requests = [];
    const questions = [];
    const beacons = [];
    let answerAfter = input.answerAfter;
    Object.defineProperty(w.navigator, 'sendBeacon', { configurable: true, value: (url, body) => url === '/native/visit-error' && beacons.push({ path: JSON.parse(body).url, kind: JSON.parse(body).kind }) });

    // The server's smallest address: counted apart from the pages
    const askServer = (options) => new Promise((resolve, reject) => {
        const question = { at: at(), cache: options.cache, credentials: options.credentials, abortedAt: null };
        questions.push(question);
        let answered = false;
        options.signal.addEventListener('abort', () => {
            question.abortedAt = answered ? null : at();
            reject(new w.DOMException('aborted', 'AbortError'));
        });
        if (input.health != null) {
            setTimeout(() => {
                answered = true;
                resolve(new Response(input.healthAnswer ?? '{"status":"ok","time":1}', { status: input.healthStatus ?? 200 }));
            }, input.health);
        }
    });
    const fetchStub = (url, options = {}) => new Promise((resolve, reject) => {
        if (String(url.url ?? url) === '/-/health-check/liveness') {
            resolve(askServer(options));
            return;
        }
        const request = { method: options.method ?? 'GET', path: new URL(String(url.url ?? url)).pathname, aborted: false };
        requests.push(request);
        let stream = null;
        options.signal?.addEventListener('abort', () => {
            request.aborted = true;
            const error = new w.DOMException('aborted', 'AbortError');
            stream?.error(error);
            reject(error);
        });
        if (answerAfter === null && !(request.method === 'POST' && input.saveAfter !== undefined)) {
            return;
        }
        setTimeout(() => {
            const bytes = new TextEncoder().encode(page('fetched'));
            const body = new ReadableStream({
                start(controller) {
                    stream = controller;
                    controller.enqueue(bytes.slice(0, 20));
                    if (input.bodyAfter !== null) {
                        setTimeout(() => {
                            if (!request.aborted) {
                                controller.enqueue(bytes.slice(20));
                                controller.close();
                            }
                        }, input.bodyAfter ?? 0);
                    }
                },
            });
            const response = new Response(body, { status: 200, headers: { 'Content-Type': 'text/html; charset=utf-8' } });
            if (request.method === 'POST' && input.saveAfter !== undefined) {
                // The browser followed the form's redirect by itself
                Object.defineProperty(response, 'redirected', { value: true });
                Object.defineProperty(response, 'url', { value: 'https://msp.test/en/saved' });
            }
            resolve(response);
        }, (request.method === 'POST' ? input.saveAfter : undefined) ?? answerAfter ?? 0);
    });
    globalThis.fetch = fetchStub;
    w.fetch = fetchStub;

    const Turbo = await import('../node_modules/@hotwired/turbo/dist/turbo.es2017-esm.js');
    Turbo.registerAdapter({
        // The shells hand the options back as they came, a form's answer among them
        visitProposedToLocation(location, options) {
            const { response, ...others } = JSON.parse(JSON.stringify(options));
            setTimeout(() => visit(location, input.textLost ? others : { ...others, response }), input.later ?? 0);
        },
        // At once, as both shells' turbo.js: the address changes before Turbo says `turbo:visit`
        visitStarted(visit) {
            visit.issueRequest();
            visit.changeHistory();
            visit.loadCachedSnapshot();
        },
        visitRequestStarted() {},
        visitRequestCompleted(visit) {
            visit.loadResponse();
        },
        visitRequestFailedWithStatusCode(visit, statusCode) {
            log.push({ event: 'failed', path: visit.location.pathname, statusCode, at: at() });
        },
        visitRequestFinished() {},
        visitRendered() {},
        visitCompleted(visit) {
            log.push({ event: 'completed', path: visit.location.pathname, at: at() });
        },
        visitFailed() {},
        formSubmissionStarted() {
            log.push({ event: 'form started', at: at() });
        },
        formSubmissionFinished() {
            log.push({ event: 'form finished', at: at() });
        },
        pageInvalidated() {},
        linkPrefetchingIsEnabledForLocation() {
            return false;
        },
    });
    const { installNativeVisitLimit, rememberSave } = await import('../assets/native_visit_limit.js');
    installNativeVisitLimit(Turbo, w, () => input.random ?? 0);

    const visit = (path, options = {}) => Turbo.navigator.startVisit(new URL(path, 'https://msp.test'), path, { action: 'advance', ...options });
    if (input.hidden) {
        setTimeout(() => { visibility = 'hidden'; }, input.hidden[0]);
        setTimeout(() => { visibility = 'visible'; }, input.hidden[1]);
    }

    switch (input.kind ?? 'visit') {
        case 'visit':
            visit('/en/puzzle');
            break;
        // The page on screen asks for itself again (the app back after a while, a saved edit's `refresh` stream)
        case 'refresh':
            visit('/en/faq', { action: 'replace' });
            break;
        // The same page at another address: a filter, "Show more"
        case 'filter':
            visit('/en/faq?brand=1', { action: 'replace' });
            break;
        // Tapped again while the first visit still hangs
        case 'filter-twice':
            visit('/en/faq?brand=1', { action: 'replace' });
            setTimeout(() => visit('/en/faq?brand=1', { action: 'replace' }), 5000);
            break;
        // Another filter, then the first one again while that hangs
        case 'filter-and-back':
            visit('/en/faq?brand=1', { action: 'replace' });
            setTimeout(() => visit('/en/faq', { action: 'replace' }), 5000);
            break;
        // A late answer of a Live Component put another address into the window; the page refreshes with Turbo's own
        case 'refresh-address-put-back':
            w.history.replaceState(w.history.state, '', '/en/faq?brand=1');
            visit('/en/faq', { action: 'replace' });
            break;
        // A Live Component wrote its filter into the address, then the page asks for itself
        case 'refresh-of-filtered':
            w.history.replaceState(w.history.state, '', '/en/faq?brand=1');
            visit('/en/faq?brand=1', { action: 'replace' });
            break;
        // The answer of a form comes along with the visit: nothing is requested
        case 'with-response':
            visit('/en/puzzle', { response: { statusCode: 200, responseHTML: page('answer'), redirected: false } });
            break;
        case 'form':
            Turbo.navigator.submitForm(w.document.getElementById('form'));
            break;
        case 'form-redirected':
            Turbo.navigator.submitForm(w.document.getElementById('form'));
            break;
        // Turbo shows the copy it has while it asks for the page (no page of the apps allows it: turbo-cache-control)
        case 'preview':
        // Back to a page kept whole
        case 'back-to-a-copy':
        case 'back-without-a-copy':
            answerAfter = 0;
            visit('/en/puzzle');
            await clock.advance(1000);
            log.length = requests.length = 0;
            answerAfter = input.answerAfter;
            if (input.kind === 'preview') {
                answerAfter = 0;
                visit('/en/hub');
                await clock.advance(1000);
                log.length = requests.length = 0;
                answerAfter = input.answerAfter;
                visit('/en/puzzle');
            } else {
                if (input.kind === 'back-without-a-copy') {
                    Turbo.cache.clear();
                }
                visit('/en/faq', { action: 'restore' });
            }
            break;
        // A script saved by itself and opens a page (puzzle chess, a store purchase)
        case 'after-a-save':
            rememberSave(w);
            visit('/en/puzzle');
            break;
        case 'superseded':
            visit('/en/puzzle');
            setTimeout(() => visit('/en/hub'), 8000);
            break;
        // Two visits in one go (a link tapped twice, a redirect)
        case 'at-once':
            visit('/en/puzzle');
            visit('/en/hub');
            break;
        default:
            throw new Error(`unknown kind ${input.kind}`);
    }

    await clock.advance(input.wait ?? 90000);
    if (clock.errors.length > 0) {
        throw clock.errors[0];
    }

    return { log, requests, questions, beacons, text: w.document.getElementById('text')?.textContent ?? null };
}

if (process.argv.includes('--serve')) {
    // A body cancelled half-way rejects a promise inside Turbo nobody waits for, as in the browsers
    await serve(run, { tolerate: (input, error) => input.bodyAfter === null && error?.name === 'AbortError' });
} else {
    process.stdout.write(JSON.stringify(await run(JSON.parse(readFileSync(0, 'utf8')))));
    process.exit(0);
}
