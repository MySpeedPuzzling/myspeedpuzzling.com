// Runs assets/native_new_page_at_top.js in jsdom for tests/NativeNewPageAtTopScriptTest.php: where the page stands after every
// step of a visit. Turbo is not loaded - its events are dispatched, and it scrolls, the way Turbo does. The scenarios come on
// stdin as a JSON list; for each the place after every step is printed, whether the browser's own calls were given back, how
// many listeners there are, and what the last step saw.
//
// By hand: echo '[{"steps":[["visit"],["render"],["late",1080]]}]' | node tests/native-new-page-at-top-harness.mjs

import { readFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');

const moduleUrl = pathToFileURL(path.join(path.dirname(new URL(import.meta.url).pathname), '../assets/native_new_page_at_top.js')).href;
const { installNativeNewPageAtTop } = await import(moduleUrl);

const SCREEN = 660;

const results = JSON.parse(readFileSync(0, 'utf8')).map(({ body = '', stands = 1163, platform = 'ios', steps }) => {
    const { window: win } = new JSDOM(`<!doctype html><html><body class="${body}"><div id="box"></div><button>Send</button></body></html>`, { url: 'https://example.test/en/puzzle-add' });
    const doc = win.document;
    const { Element, HTMLElement } = win;
    let place = stands;
    let height = 1823;
    let timers = [];
    let visibility = 'visible';
    let listeners = 0;
    let seen = null;
    const told = [];

    win.setTimeout = (callback) => timers.push(callback);
    win.clearTimeout = (timer) => { timers[timer - 1] = null; };

    // jsdom lays nothing out: a page of this height, moved by the browser's own calls
    const goTo = (y) => { place = Math.max(0, Math.min(y, height - SCREEN)); };
    const topOf = (first, second) => (typeof first === 'object' ? first.top : second) ?? 0;
    Object.defineProperty(win, 'scrollY', { get: () => place });
    Object.defineProperty(win, 'innerHeight', { value: SCREEN });
    Object.defineProperty(doc.documentElement, 'scrollHeight', { get: () => height });
    const own = { configurable: true, writable: true };
    Object.defineProperty(win, 'scrollTo', { ...own, value: (...where) => (where[0]?.behavior === 'smooth' ? undefined : goTo(topOf(...where))) });
    Object.defineProperty(win, 'scrollBy', { ...own, value(...way) { goTo(place + topOf(...way)); told.push([this, ...way]); return 'answer'; } });
    Object.defineProperty(Element.prototype, 'scrollIntoView', { ...own, value(...how) { how[0] === false || goTo(height); told.push([this, ...how]); return 'answer'; } });
    Object.defineProperty(Element.prototype, 'scrollTop', { configurable: true, get: () => 0, set(y) { this === doc.documentElement && goTo(y); } });
    Object.defineProperty(HTMLElement.prototype, 'focus', { ...own, value: (options) => { options?.preventScroll || goTo(height); } });
    const calls = () => [win.scrollTo, win.scrollBy, Element.prototype.scrollIntoView, Object.getOwnPropertyDescriptor(Element.prototype, 'scrollTop').set, HTMLElement.prototype.focus];
    const before = calls();

    // How often another script's own call over the browser's was asked, and what it got back
    const others = { before: 0, after: 0 };
    const over = (when) => {
        const original = win.scrollTo;
        win.scrollTo = function (...values) { others[when]++; return original.apply(this, values); };
    };

    win.nativePlatform = platform;
    Object.defineProperty(doc, 'visibilityState', { get: () => visibility });
    for (const target of [win, doc]) {
        const listen = target.addEventListener;
        target.addEventListener = function (...values) { listeners++; return listen.apply(this, values); };
    }

    const session = { navigator: { currentVisit: null }, view: { shouldPreserveScrollPosition: (visit) => visit.preserve === true } };
    installNativeNewPageAtTop({ session }, win);

    const say = (type) => doc.documentElement.dispatchEvent(new win.Event(type, { bubbles: true }));
    const scrolled = () => win.dispatchEvent(new win.Event('scroll'));
    const does = {
        visit: ({ action = 'advance', address = '/en/puzzle', preserve = false } = {}) => {
            session.navigator.currentVisit = { action, preserve, location: new URL(address, 'https://example.test') };
            say('turbo:visit');
        },
        render: ({ body: classes = '', height: next = 1220, to = 0 } = {}) => {
            doc.body.className = classes;
            height = next;
            goTo(place);
            say('turbo:render');
            win.scrollTo(0, to);
            scrolled();
        },
        // The word of iOS: no call, only an event. It is not held to the page's end, which can have changed meanwhile
        late: (y) => { place = y; scrolled(); },
        shorter: (next) => { height = next; goTo(place); scrolled(); },
        // The new page changes its height, and nothing is told
        height: (next) => { height = next; },
        script: (way) => {
            ({
                scrollTo: () => win.scrollTo(0, height),
                scrollBy: () => win.scrollBy({ top: height }),
                scrollIntoView: () => doc.querySelector('button').scrollIntoView(),
                scrollTop: () => { doc.documentElement.scrollTop = height; },
                focus: () => doc.querySelector('button').focus(),
                glide: () => win.scrollTo({ top: height, behavior: 'smooth' }),
                box: () => { doc.querySelector('#box').scrollTop = 300; },
                quietFocus: () => doc.querySelector('button').focus({ preventScroll: true }),
            })[way]();
            scrolled();
        },
        person: (type) => {
            const button = doc.querySelector('button');
            button.addEventListener(type, (event) => event.stopPropagation());
            button.dispatchEvent(new win.Event(type, { bubbles: true }));
        },
        hidden: () => { visibility = 'hidden'; doc.dispatchEvent(new win.Event('visibilitychange')); },
        // One of the browser's calls fails, as with a value it does not know
        error: () => {
            try {
                win.scrollBy({ get top() { throw new win.Error('unknown'); } });
            } catch {
                seen = 'thrown on';
            }
        },
        // The same call on the same thing, with the same values in it, and the same answer
        call: () => {
            const way = { top: 0 };
            const button = doc.querySelector('button');
            const answers = [win.scrollBy(way), button.scrollIntoView(false)];
            seen = answers.every((answer) => answer === 'answer') && told[0][0] === win && told[0][1] === way && told[1][0] === button && told[1][1] === false;
        },
        otherBefore: () => over('before'),
        otherAfter: () => over('after'),
        asked: () => { others.before = 0; others.after = 0; win.scrollTo(0, 0); seen = { ...others }; },
        time: () => {
            const now = timers;
            timers = [];
            now.forEach((callback) => callback?.());
        },
    };

    const places = steps.map(([step, value]) => { does[step](value); return place; });

    return { places, givenBack: calls().every((call, i) => call === before[i]), listeners, seen };
});

process.stdout.write(JSON.stringify(results));
