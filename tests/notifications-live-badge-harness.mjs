// The live bell in the browser (assets/controllers/notifications_dropdown_controller.js, the real Stimulus in jsdom) for
// tests/NotificationsLiveBadgeScriptTest.php - docs/features/notifications.md "Live badge": the page's own count is
// never redrawn on connect; what the Mercure stream puts in place (the hidden <data> replaced, as Turbo's `replace`
// does) redraws the badge - a number, a dot or nothing - and the bell's label; every
// opening loads the list, what was seen loses its marks, "Show new" and missed pushes. Prints the observed facts as JSON.

import { createRequire, registerHooks } from 'node:module';
import path from 'node:path';
import { pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const stimulusUrl = pathToFileURL(path.join(path.dirname(require.resolve('@hotwired/stimulus/package.json')), 'dist/stimulus.js')).href;

registerHooks({
    resolve(specifier, context, nextResolve) {
        if (specifier === '@hotwired/stimulus') {
            return { url: stimulusUrl, format: 'module', shortCircuit: true };
        }

        return nextResolve(specifier, context);
    },
});

// The bell as base.html.twig renders it for a signed-in player - the hidden count says 7 while the badge was drawn
// with 3, so a redraw on connect would show
const unread = (count, finishes = false) => `<data hidden id="notifications-unread-count" value="${count}"${finishes ? ' data-finishes' : ''} data-notifications-dropdown-target="unread"></data>`;
const html = '<!doctype html><html><body>'
    + '<div class="navbar-tool dropdown" data-controller="notifications-dropdown" data-notifications-dropdown-src-value="/en/notifications-dropdown" data-notifications-dropdown-counts-url-value="/native/unread-counts" data-notifications-dropdown-labels-value="{&quot;none&quot;:&quot;Notifications&quot;,&quot;finishes&quot;:&quot;Notifications, new finishes&quot;,&quot;about_you&quot;:&quot;Notifications, new for you: __COUNT__&quot;}">'
    + unread(7)
    + '<a class="navbar-tool" href="/en/notifications" aria-label="Notifications, new for you: 3" data-notifications-dropdown-target="toggle">'
    + '<div class="navbar-tool-icon-box bg-secondary" data-notifications-dropdown-target="box">'
    + '<span class="navbar-tool-label " aria-hidden="true" data-notifications-dropdown-target="count">3</span>'
    + '</div></a>'
    + '<div class="dropdown-menu"><button data-notifications-dropdown-target="fresh" data-action="notifications-dropdown#showNew" hidden>Show new</button><turbo-frame id="notifications-dropdown" data-notifications-dropdown-target="frame"></turbo-frame><a href="/en/notifications" data-notifications-dropdown-target="all">Show all</a></div>'
    + '</div></body></html>';
const dom = new JSDOM(html, { url: 'https://msp.test/en/hub', pretendToBeVisual: true });
const { window } = dom;
for (const name of ['window', 'document', 'MutationObserver', 'Element', 'HTMLElement', 'Node', 'Event', 'CustomEvent', 'MouseEvent', 'KeyboardEvent']) {
    globalThis[name] = name === 'window' ? window : window[name];
}

const { Application } = await import('@hotwired/stimulus');
const { default: NotificationsDropdownController } = await import('../assets/controllers/notifications_dropdown_controller.js');
const application = Application.start(window.document.documentElement);
application.register('notifications-dropdown', NotificationsDropdownController);

const wait = (ms) => new Promise((resolve) => setTimeout(resolve, ms));
const $ = (selector) => window.document.querySelector(selector);
const frame = () => $('turbo-frame#notifications-dropdown');
const state = () => ({
    text: $('[data-notifications-dropdown-target="count"]').textContent,
    badgeHidden: $('[data-notifications-dropdown-target="count"]').hidden,
    countClasses: ['bg-secondary', 'text-dark', 'navbar-tool-label-wide', 'navbar-tool-label-dot'].filter((name) => $('[data-notifications-dropdown-target="count"]').classList.contains(name)),
    boxHighlighted: $('[data-notifications-dropdown-target="box"]').classList.contains('bg-secondary'),
    label: $('[data-notifications-dropdown-target="toggle"]').getAttribute('aria-label'),
    frameSrc: frame().getAttribute('src'),
});
// What Turbo's <turbo-stream action="replace" target="notifications-unread-count"> does
const push = async (count, finishes = false) => {
    const template = window.document.createElement('template');
    template.innerHTML = unread(count, finishes);
    $('#notifications-unread-count').replaceWith(template.content.firstElementChild);
    await wait(20);

    return state();
};

// Turbo, as far as the controller sees it: a new `src` is a request; its answer puts the rows in and says frame-load
let loads = 0;
const setAttribute = frame().setAttribute.bind(frame());
frame().setAttribute = (name, value) => {
    loads += name === 'src' ? 1 : 0;
    setAttribute(name, value);
};
const requests = () => loads;
const answer = async (newRows, lookedAt) => {
    frame().innerHTML = `<data hidden data-looked-at="${lookedAt}" data-all="Show all, 14 more new" data-all-url="/en/notifications?since=${lookedAt}"></data>`
        + (newRows > 0 ? '<h2 class="ntf-heading is-new" data-new-heading="For you">New for you</h2><h2 class="ntf-heading is-new" data-only-new>New times</h2><a class="ntf-times-line is-new" data-new><span data-new-word>New: </span><b data-new-heading="Times from people you follow">7 new times</b><small data-only-new>From people you follow</small></a>' : '')
        + '<h2 class="ntf-heading">Today</h2><ul class="ntf-list">'
        + '<li class="ntf-row is-new" data-new></li>'.repeat(newRows) + '<li class="ntf-row"></li></ul>';
    frame().dispatchEvent(new window.Event('turbo:frame-load', { bubbles: true }));
    await wait(20);

    return list();
};
const list = () => ({
    bell: $('[data-notifications-dropdown-target="count"]').textContent,
    marked: frame().querySelectorAll('li.is-new[data-new]').length,
    showNew: !$('[data-notifications-dropdown-target="fresh"]').hidden,
    requests: requests(),
    src: frame().getAttribute('src'),
});
const around = () => ({
    headings: [...frame().querySelectorAll('.ntf-heading')].map((heading) => heading.textContent + (heading.classList.contains('is-new') ? ' *' : '')),
    times: [frame().querySelector('.ntf-times-line').textContent, frame().querySelector('.ntf-times-line').matches('.is-new, [data-new]')],
    all: [$('[data-notifications-dropdown-target="all"]').textContent, $('[data-notifications-dropdown-target="all"]').getAttribute('href')],
});
const bell = async (name) => {
    $('[data-notifications-dropdown-target="toggle"]').dispatchEvent(new window.Event(`${name}.bs.dropdown`, { bubbles: true }));
    await wait(20);

    return list();
};

await wait(20);
const result = { onConnect: state() };

result.pushedFive = await push(5);
result.pushedZero = await push(0);
result.pushedMany = await push(120);
result.pushedFinishes = await push(0, true);
await push(120);

// Opening, closing, reopening: every opening asks, what was seen is no longer marked
result.opening = await bell('show');
result.opened = await answer(2, 100);
result.openedAround = around();
result.closed = await bell('hidden');
result.closedAround = around();
result.reopening = await bell('show');
result.reopened = await answer(0, 200);

// Something arrives over the open list, "Show new" keeps the look (since)
await push(0, true);
result.finishArrivedOpen = list();
await push(1);
result.arrivedOpen = list();
$('[data-notifications-dropdown-target="fresh"]').click();
await wait(20);
result.showNew = list();
// ... and one more while that loads: the load is never dropped, only repeated
await push(1);
result.arrivedLoading = list();
result.loadedOnce = await answer(1, 200);
result.loadedTwice = await answer(2, 200);

// Closed before the list arrived: nobody saw it, so the next opening still marks it
await bell('hidden');
await bell('show');
await bell('hidden');
await answer(3, 300);
result.unseen = await bell('show');
await answer(3, 300);

// Closed while "Show new" loads: the rows of this look were seen already - and what is pushed meanwhile stays on the bell
await push(1);
$('[data-notifications-dropdown-target="fresh"]').click();
await wait(20);
await bell('hidden');
await push(2);
result.closedWhileShowingNew = await answer(1, 300);
result.openedAfterIt = await bell('show');
await answer(0, 350);

// A failed load keeps the rows and is tried again at the next opening
await bell('hidden');
await bell('show');
frame().dispatchEvent(new window.Event('turbo:fetch-request-error', { bubbles: true }));
result.failed = list();
await bell('hidden');
result.afterFailure = await bell('show');
await answer(0, 400);
await bell('hidden');

// The page shown again after a while asks for the count (a push can be missed), after a moment it does not
let asked = 0;
globalThis.fetch = async () => {
    asked++;

    return { status: 200, json: async () => ({ messages: 0, notifications: 0, newFinishes: true }) };
};
const realNow = Date.now;
const away = async (ms) => {
    Object.defineProperty(window.document, 'visibilityState', { value: 'hidden', configurable: true });
    window.document.dispatchEvent(new window.Event('visibilitychange'));
    const now = realNow() + ms;
    Date.now = () => now;
    Object.defineProperty(window.document, 'visibilityState', { value: 'visible', configurable: true });
    window.document.dispatchEvent(new window.Event('visibilitychange'));
    await wait(20);
    Date.now = realNow;

    return { asked, ...list() };
};
result.backAfterAMoment = await away(5000);
result.backAfterAWhile = { ...await away(60000), ...state() };

// Before the first list the frame is a loading place (loading_place_controller.js): asked to show its shapes, its "Try
// again" loads. With rows there the rows stay and "Show new" is the retry
await push(1);
frame().innerHTML = '<div class="ls"></div>';
let shapes = 0;
frame().addEventListener('loading-place:waiting', () => { shapes += 1; });
await bell('show');
result.firstLoading = { shapes, ...list() };
await push(1);
frame().dispatchEvent(new window.Event('turbo:fetch-request-error', { bubbles: true }));
result.firstFailed = list();
frame().dispatchEvent(new window.Event('loading-place:again'));
result.firstAgain = list();

// Signed out meanwhile: the answer has no frame, Turbo's own "Content missing" never shows
const missing = new window.CustomEvent('turbo:frame-missing', { bubbles: true, cancelable: true, detail: { response: { redirected: false } } });
frame().dispatchEvent(missing);
result.missing = { prevented: missing.defaultPrevented };

process.stdout.write(JSON.stringify(result));
