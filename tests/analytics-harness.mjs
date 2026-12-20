// What Google Analytics hears of a visitor's way through the site: the real analytics controller with the real Stimulus in
// jsdom, for tests/AnalyticsScriptTest.php. Prints `hits` - what would be sent, as `dl` / `dr` / `dt` - and which step of
// the visit each belongs to.
//
// Faked: Google's script (loadTag) and Turbo (visit, failedVisit, formShownAgain: the address, then the new <body>, then
// `turbo:load` - only after a visit that ended well). loadTag does what the real gtag.js does with the property's enhanced
// measurement (read 2026-12-20): it wraps history and dataLayer.push(), sends every address change as a page view whose
// addresses beat the ones given by `set`, and reads the page's own address, referrer and title where nobody gives any.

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

const SITE = 'https://example.test';
const ID = 'G-TESTING';
const dom = new JSDOM('<!DOCTYPE html><html><head><title>Events</title></head><body></body></html>', {
    url: `${SITE}/en/events?utm_source=qr_code&country=cz&gclid=Click1&code=S3cret&q=anna#list`,
    referrer: 'https://search.test/results?q=puzzles',
});
const { window } = dom;
const { document } = window;

for (const name of ['window', 'document', 'navigator', 'MutationObserver', 'Element', 'HTMLElement', 'Node', 'Event', 'CustomEvent']) {
    Object.defineProperty(globalThis, name, { value: name === 'window' ? window : window[name], configurable: true, writable: true });
}

const { Application } = await import('@hotwired/stimulus');
const { default: AnalyticsController } = await import('../assets/controllers/analytics_controller.js');
const { MEASURED_PARAMETERS, reportedAddress, reportedReferrer } = await import('../assets/analytics_address.js');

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
            case 'gtm.historyChange-v2': send('page_view', { page_location: entry['gtm.newUrl'], page_referrer: entry['gtm.oldUrl'] }); break;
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

    for (const method of ['pushState', 'replaceState']) {
        const original = history[method];
        history[method] = (...args) => {
            original.apply(history, args);
            dataLayer.push({ event: 'gtm.historyChange-v2', 'gtm.historyChangeSource': method, 'gtm.oldUrl': known, 'gtm.newUrl': window.location.href });
            known = window.location.href;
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

async function visit(address, title, analytics = true, action = 'advance') {
    window.history.pushState({}, '', address);
    document.dispatchEvent(new window.CustomEvent('turbo:visit', { detail: { url: address, action } }));
    await show(title, analytics);
    document.dispatchEvent(new window.Event('turbo:load'));
}

async function failedVisit(address, title) {
    window.history.pushState({}, '', address);
    await show(title, false);
}

const form = (address) => window.dataLayer.push({ event: 'gtm.formSubmit', 'gtm.elementUrl': address });
const link = (address) => window.dataLayer.push({ event: 'gtm.linkClick', 'gtm.elementUrl': address });
const scroll = () => window.dataLayer.push({ event: 'gtm.scrollDepth' });

await show('Events', true);
Application.start().register('analytics', AnalyticsController);
await settled();
document.dispatchEvent(new window.Event('turbo:load'));

step = 'the first page, after a touch';
document.dispatchEvent(new window.Event('touchstart'));
loadTag();

step = 'a Turbo visit';
await visit(`${SITE}/en/puzzle?return=/en/claim/S3cret&q=anna`, 'Puzzles');
scroll();

step = 'a filter in the address';
window.history.replaceState({}, '', `${SITE}/en/puzzle?q=jana`);

step = 'what the page and Google\'s script send themselves';
window.gtag('event', 'events_filter', { value: 'cz' });
form(`${SITE}/en/claim/S3cret`);
form('/en/claim/S3cret');
link('https://meet.test/room?pwd=S3cret&utm_source=us');
link('mailto:S3cret@example.test');

step = 'a personal link';
await visit(`${SITE}/en/claim/S3cret`, 'S3cret claim', false);
scroll();
form(`${SITE}/en/claim/S3cret`);

step = 'a public page after it';
await visit(`${SITE}/en/events`, 'Events');
scroll();

step = 'an error page';
await failedVisit(`${SITE}/en/claim/S3cret.`, 'Not found');
scroll();

step = 'Back, until the browser has loaded the page again';
await visit(`${SITE}/en/puzzle`, 'Puzzles', true, 'restore');
scroll();

step = 'a page with a token in its query';
await visit(`${SITE}/register/social?token=S3cret`, 'Finish');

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
