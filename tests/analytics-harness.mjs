// What Google Analytics hears of a visitor's way through the site: the real analytics controller with the real Stimulus in
// jsdom, for tests/AnalyticsScriptTest.php. Prints `hits` - what would be sent, as `dl` / `dr` / `dt` - and which step of
// the visit each belongs to.
//
// Faked: Google's script (loadTag) and Turbo (visit, failedVisit, formShownAgain: the address, then the new <body>, then
// `turbo:load`, which ends a failed visit too). loadTag does what the real gtag.js does with the property's enhanced
// measurement (read 2026-12-20): it wraps history and dataLayer.push(), sends every address change as a page view whose
// addresses beat the ones given by `set` a second later, and reads the page's own address, referrer and title where nobody
// gives any. With the argument `renamed` its own events have names our filter does not know: then only the switch
// (`ga-disable-…`) keeps the addresses in. With `first-tap` the visitor's first touch is already a tap on a link.

import path from 'node:path';
import { createRequire, registerHooks } from 'node:module';
import { pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const stimulusUrl = pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href;
registerHooks({
    resolve: (specifier, context, next) => (specifier === '@hotwired/stimulus'
        ? { url: stimulusUrl, format: 'module', shortCircuit: true }
        : next(specifier, context)),
});

const RENAMED = process.argv[2] === 'renamed';
const HISTORY = RENAMED ? { event: 'google.address', from: 'before', to: 'after' } : { event: 'gtm.historyChange-v2', from: 'gtm.oldUrl', to: 'gtm.newUrl' };
const SITE = 'https://example.test';
const ID = 'G-TESTING';
const dom = new JSDOM('<!DOCTYPE html><html><head><title>Events</title></head><body></body></html>', {
    url: `${SITE}/en/events?utm_source=qr_code&country=cz&gclid=Click1&code=S3cret&q=anna#list`,
    referrer: 'https://search.test/results?q=puzzles',
});
const { window } = dom;
const { document } = window;
// With `back-loads-again` the switch of back_in_place.js is off
document.documentElement.toggleAttribute('data-back-in-place', process.argv[2] !== 'back-loads-again');

for (const name of ['window', 'document', 'navigator', 'MutationObserver', 'Element', 'HTMLElement', 'Node', 'Event', 'CustomEvent']) {
    Object.defineProperty(globalThis, name, { value: name === 'window' ? window : window[name], configurable: true, writable: true });
}

const { Application } = await import('@hotwired/stimulus');
const { default: AnalyticsController } = await import('../assets/controllers/analytics_controller.js');
const { MEASURED_PARAMETERS, reportedAddress, reportedReferrer } = await import('../assets/analytics_address.js');

// The browser's clock for the page and Google's script: pass() moves it
const timers = new Map();
let now = 0;
let timerId = 0;
window.setTimeout = (run, after = 0) => { timers.set(++timerId, { run, due: now + after }); return timerId; };
window.clearTimeout = (id) => { timers.delete(id); };
function pass(ms) {
    const end = now + ms;

    for (;;) {
        const next = [...timers].filter(([, { due }]) => due <= end).sort(([, a], [, b]) => a.due - b.due)[0];

        if (next === undefined) break;

        now = next[1].due;
        timers.delete(next[0]);
        next[1].run();
    }

    now = end;
}

const settled = () => new Promise((resolve) => { setTimeout(resolve, 0); });
const hits = {};
let step = '';

function loadTag() {
    const { dataLayer, history } = window;
    const set = {};
    const send = (name, params = {}) => {
        if (window[`ga-disable-${ID}`] === true) {
            return;
        }

        const { page_location: dl, page_referrer: dr, page_title: dt, ...rest } = {
            page_location: window.location.href, page_referrer: document.referrer, page_title: document.title, ...set, ...params,
        };
        (hits[step] ??= []).push({ name, dl, dr, dt, ...rest });
    };
    const hear = (entry) => {
        switch (entry.event ?? entry[0]) {
            case 'set': Object.assign(set, entry[1]); break;
            case 'event': send(entry[1], entry[2]); break;
            case 'config':
                // Site search, at once and once - only a `set` that came before is known by then
                new URL(window.location.href).searchParams.has('q') && send('view_search_results');
                entry[2]?.send_page_view === false || send('page_view', entry[2]);
                break;
            case HISTORY.event: send('page_view', { page_location: entry[HISTORY.to], page_referrer: entry[HISTORY.from] }); break;
            case 'gtm.formSubmit': send('form_submit', { form_destination: entry['gtm.elementUrl'] }); break;
            case 'gtm.linkClick': send('click', { link_url: entry['gtm.elementUrl'] }); break;
            case 'gtm.scrollDepth': send('scroll'); break;
        }
    };
    const push = dataLayer.push;
    dataLayer.forEach(hear);
    dataLayer.push = (...entries) => {
        push.apply(dataLayer, entries);
        entries.forEach(hear);

        return true;
    };

    let known = window.location.href;
    let change;

    for (const method of ['pushState', 'replaceState']) {
        const original = history[method];
        history[method] = (...args) => {
            original.apply(history, args);
            window.clearTimeout(change);
            change = window.setTimeout(() => {
                dataLayer.push({ event: HISTORY.event, [HISTORY.from]: known, [HISTORY.to]: window.location.href });
                known = window.location.href;
            }, 1000);
        };
    }

    // The browser fires `load` right after it ran the script
    document.querySelector('script[src^="https://www.googletagmanager.com/gtag/js?id="]').dispatchEvent(new window.Event('load'));
}

async function show(title, analytics) {
    const body = document.createElement('body');

    if (analytics) {
        body.setAttribute('data-controller', 'analytics');
        body.setAttribute('data-analytics-tracking-id-value', ID);
    }

    document.title = title;
    document.body.replaceWith(body);
    await settled();
}

function leave(address, action = 'advance') {
    window.history.pushState({}, '', address);
    document.dispatchEvent(new window.CustomEvent('turbo:visit', { detail: { url: address, action } }));
}

// `stay` - how long the visitor looks at it
async function visit(address, title, { analytics = true, action = 'advance', stay = 5000 } = {}) {
    leave(address, action);
    pass(300);
    await show(title, analytics);
    document.dispatchEvent(new window.Event('turbo:load'));
    pass(stay);
}

async function failedVisit(address, title) {
    leave(address);
    await show(title, false);
    document.dispatchEvent(new window.Event('turbo:load'));
    pass(5000);
}

const form = (address) => window.dataLayer.push({ event: 'gtm.formSubmit', 'gtm.elementUrl': address });
const link = (address) => window.dataLayer.push({ event: 'gtm.linkClick', 'gtm.elementUrl': address });
const scroll = () => window.dataLayer.push({ event: 'gtm.scrollDepth' });

await show('Events', true);
Application.start().register('analytics', AnalyticsController);
await settled();
document.dispatchEvent(new window.Event('turbo:load'));

if (process.argv[2] === 'first-tap') {
    step = 'a personal page, the script arriving meanwhile';
    document.dispatchEvent(new window.Event('touchstart'));
    leave(`${SITE}/en/claim/S3cret`);
    loadTag();
    await show('S3cret claim', false);
    document.dispatchEvent(new window.Event('turbo:load'));
    pass(5000);
    scroll();

    step = 'a public page after it';
    await visit(`${SITE}/en/puzzle`, 'Puzzles');

    process.stdout.write(JSON.stringify({ hits }));
    process.exit(0);
}

step = 'the first page, after a touch';
document.dispatchEvent(new window.Event('touchstart'));
loadTag();
pass(5000);

step = 'a Turbo visit';
await visit(`${SITE}/en/puzzle?return=/en/claim/S3cret&q=anna`, 'Puzzles');
scroll();

if (!RENAMED) {
    step = 'a filter in the address';
    window.history.replaceState({}, '', `${SITE}/en/puzzle?q=jana`);
    pass(5000);
}

step = 'what the page and Google\'s script send themselves';
window.gtag('event', 'events_filter', { value: 'cz' });
RENAMED || form(`${SITE}/en/claim/S3cret`);
RENAMED || form('/en/claim/S3cret');
RENAMED || link('https://meet.test/room?pwd=S3cret&utm_source=us');
RENAMED || link('mailto:S3cret@example.test');

step = 'a personal link';
await visit(`${SITE}/en/claim/S3cret`, 'S3cret claim', { analytics: false });
scroll();
form(`${SITE}/en/claim/S3cret`);

step = 'a public page between two personal ones, left at once';
await visit(`${SITE}/en/events`, 'Events', { stay: 900 });
scroll();
await visit(`${SITE}/en/claim/S3cret`, 'S3cret claim', { analytics: false, stay: 900 });

step = 'a public page after it';
await visit(`${SITE}/en/faq`, 'Questions');
scroll();

step = 'a refresh that keeps the page';
leave(`${SITE}/en/faq`, 'replace');
scroll();
document.dispatchEvent(new window.Event('turbo:load'));
pass(5000);
scroll();

step = 'a copy of the page shown until a personal one comes';
leave(`${SITE}/en/claim-voucher?code=S3cret`);
await show('Voucher', true);
scroll();
pass(5000);
await show('Voucher', false);
document.dispatchEvent(new window.Event('turbo:load'));
pass(5000);
scroll();

step = 'a download, the page stays';
await visit(`${SITE}/en/hub`, 'Hub');
document.dispatchEvent(new window.CustomEvent('turbo:visit', { detail: { url: `${SITE}/en/export/S3cret.csv`, action: 'advance' } }));
scroll();
document.dispatchEvent(new window.Event('turbo:load'));
pass(5000);
scroll();

step = 'an error page';
await failedVisit(`${SITE}/en/claim/S3cret.`, 'Not found');
scroll();

step = 'Back';
await visit(`${SITE}/en/puzzle`, 'Puzzles', { action: 'restore' });
scroll();

step = 'a page with a token in its query';
await visit(`${SITE}/register/social${RENAMED ? '' : '?token=S3cret'}`, 'Finish');

step = 'its form shown again';
await show('Finish', true);
scroll();

process.stdout.write(JSON.stringify({
    hits,
    measured: MEASURED_PARAMETERS,
    addresses: Object.fromEntries([
        `${SITE}/en/claim-voucher?code=S3cret`,
        `${SITE}/login?return=/en/claim/S3cret&utm_campaign=a%20b&utm_campaign=c#S3cret`,
        `${SITE}/de/%C3%BCber`,
    ].map((address) => [address, reportedAddress(address)])),
    referrers: Object.fromEntries([
        `${SITE}/en/claim/S3cret`,
        SITE,
        'https://example.test.other.test/page',
        'https://mail.test/read?url=https://example.test/en/claim/S3cret',
        '',
    ].map((referrer) => [referrer, reportedReferrer(referrer, SITE)])),
}));
process.exit(0);
