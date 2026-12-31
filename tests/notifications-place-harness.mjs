// The notifications page's place and open lines (assets/controllers/notifications_place_controller.js) with the real
// Stimulus in jsdom, for tests/NotificationsPlaceScriptTest.php, with the offer card above the list (the real
// native_push_controller.js, a phone that answers when told). jsdom has no layout: every row is 80 high, an open fold
// 200, the offer 182, the list begins at 300. Prints {scenario: "ok" | error}.

import assert from 'node:assert/strict';
import { createRequire, registerHooks } from 'node:module';
import { fileURLToPath, pathToFileURL } from 'node:url';

const require = createRequire(import.meta.url);
const { JSDOM } = require('jsdom');
const stimulusUrl = pathToFileURL(fileURLToPath(new URL('../node_modules/@hotwired/stimulus/dist/stimulus.js', import.meta.url))).href;
registerHooks({
    resolve(specifier, context, nextResolve) {
        if (specifier === '@hotwired/stimulus') {
            return { url: stimulusUrl, format: 'module', shortCircuit: true };
        }

        if (specifier === '@hotwired/hotwire-native-bridge') {
            return { url: 'data:text/javascript,export const BridgeComponent = globalThis.ThePhone;', format: 'module', shortCircuit: true };
        }

        if (specifier === 'bootstrap') {
            return { url: 'data:text/javascript,export const Modal = {};export const Tooltip = {};export const Popover = {};export const Dropdown = {};export const Offcanvas = {};export const Collapse = {};', format: 'module', shortCircuit: true };
        }

        return specifier === '@hotwired/turbo'
            ? { url: 'data:text/javascript,export const session = { navigator: globalThis.theNavigator };', format: 'module', shortCircuit: true }
            : nextResolve(specifier, context);
    },
});

const { window } = new JSDOM('<main></main>', { url: 'https://msp.test/en/notifications', pretendToBeVisual: true });

for (const name of ['document', 'localStorage', 'Element', 'HTMLElement', 'Node', 'Event', 'CustomEvent', 'MouseEvent', 'KeyboardEvent', 'MutationObserver', 'AbortController', 'AbortSignal']) {
    globalThis[name] = window[name];
}
globalThis.window = window;
globalThis.theNavigator = { currentVisit: null };
window.CSS = { escape: (value) => value };

let scrollY = 0;
Object.defineProperty(window, 'scrollY', { get: () => scrollY });
window.scrollBy = ({ top, behavior }) => {
    assert.equal(behavior, 'instant', 'the site glides otherwise');
    scrollY = Math.max(0, scrollY + top);
};
const height = (row) => (row.matches('.is-open') ? 200 : 80);
window.HTMLElement.prototype.getBoundingClientRect = function () {
    const rows = [...window.document.querySelectorAll('.ntf-row')];
    const offer = window.document.querySelector('[data-native-push-mode-value="card"]');
    const top = 300 + (offer?.hidden === false ? 182 : 0) - scrollY + rows.slice(0, rows.indexOf(this)).reduce((sum, row) => sum + height(row), 0);

    return { top, bottom: top + height(this) };
};

const { Application, Controller } = await import(stimulusUrl);
let answer = null;
globalThis.ThePhone = class extends Controller {
    enabled = true;

    send(event, data, reply) {
        answer = (permission) => reply({ data: { permission } });
    }
};
const { default: Push } = await import('../assets/controllers/native_push_controller.js');
const { default: Place } = await import('../assets/controllers/notifications_place_controller.js');
const { default: Fold } = await import('../assets/controllers/notification_fold_controller.js');
const app = Application.start(window.document.documentElement);
let failed = null;
app.handleError = (error) => {
    failed ??= error;
};
app.register('notifications-place', Place);
app.register('notification-fold', Fold);
app.register('native-push', Push);

const $ = (selector) => window.document.querySelector(selector);
const settle = () => new Promise((resolve) => { setTimeout(resolve, 5); });
const row = (id) => (Array.isArray(id)
    ? `<li class="ntf-row ntf-fold" data-ntf="${id[0]}" data-controller="notification-fold"><button data-notification-fold-target="toggle" data-action="notification-fold#toggle" aria-expanded="false"></button>
        <ul data-notification-fold-target="list" hidden>${id.map((one) => `<li data-ntf="${one}"></li>`).join('')}</ul></li>`
    : id.startsWith('<') ? id : `<li class="ntf-row" data-ntf="${id}"></li>`);
const lines = (from, to) => Array.from({ length: to - from + 1 }, (_, i) => `n${from + i}`);

/** What Turbo does: the next page, its scroll, `turbo:load` */
async function visit(action, rows, { since = 1, list = 'all', arrived = false, turboScroll = 0, offer = '' } = {}) {
    window.document.dispatchEvent(new window.Event('turbo:visit'));
    globalThis.theNavigator.currentVisit = { action, state: 'started' };
    // The shell's answers are kept per page, and a page is its <body>
    const main = window.document.createElement('main');
    const body = window.document.createElement('body');
    body.append(main);
    window.document.body.replaceWith(body);
    main.innerHTML = `${offer}<div data-controller="notifications-place" data-notifications-place-since-value="${since}" data-notifications-place-list-value="${list}"
        data-notifications-place-arrived-value="${arrived}">${rows.map(row).join('')}</div>`;
    await settle();
    scrollY = turboScroll;
    window.document.dispatchEvent(new window.Event('turbo:load'));
    globalThis.theNavigator.currentVisit.state = 'completed';
}
const away = async () => {
    window.document.dispatchEvent(new window.Event('turbo:visit'));
    $('main').innerHTML = '';
    await settle();
    scrollY = 0;
};
const top = (id) => $(`[data-ntf="${id}"]`).closest('.ntf-row').getBoundingClientRect().top;
const offer = (hidden = true) => `<div data-controller="native-push" data-native-push-mode-value="card"${hidden ? ' hidden' : ''}></div>`;
const offered = () => !$('[data-native-push-mode-value="card"]').hidden;
const fresh = async () => {
    // The page of the scenario before is gone first, or it would still keep its place
    $('main').innerHTML = '';
    await settle();
    window.localStorage.clear();
    scrollY = 0;
};

const scenarios = {
    async 'Back: the same line at the same height, although two came in above it'() {
        await fresh();
        await visit('advance', lines(1, 40));
        scrollY = 1000;
        const was = top('n9');
        await away();
        await visit('restore', ['a', 'b', ...lines(1, 40)], { arrived: true, turboScroll: 1000 });
        assert.equal(top('n9'), was);
    },
    async 'the line is gone: the next one takes its place, never the top'() {
        await fresh();
        await visit('advance', lines(1, 40));
        scrollY = 1000;
        const was = top('n9');
        await away();
        await visit('restore', [...lines(1, 8), ...lines(10, 40)], { turboScroll: 1000 });
        assert.equal(top('n10'), was);
    },
    async 'the bell on another tab: the same place when nothing came in'() {
        await fresh();
        await visit('advance', lines(1, 40));
        scrollY = 1000;
        const was = top('n9');
        window.dispatchEvent(new window.Event('pagehide'));
        await visit('advance', lines(1, 40));
        assert.equal(top('n9'), was);
    },
    async 'the bell on another tab: the top when something came in'() {
        await fresh();
        await visit('advance', lines(1, 40));
        scrollY = 1000;
        await away();
        await visit('advance', ['a', ...lines(1, 40)], { arrived: true });
        assert.equal(scrollY, 0);
    },
    async 'the website: the dropdown showed the news first, "Show all" starts at the top too'() {
        await fresh();
        await visit('advance', lines(1, 40));
        scrollY = 1000;
        await away();
        await visit('advance', ['z', ...lines(1, 40)]);
        assert.equal(scrollY, 0);
    },
    async 'left at the very top: Back stays there, with what came in in sight'() {
        await fresh();
        await visit('advance', lines(1, 40));
        await away();
        await visit('restore', ['a', ...lines(1, 40)], { arrived: true });
        assert.equal(scrollY, 0);
    },
    async 'an open line is open again, also when a new finish joined it'() {
        await fresh();
        await visit('advance', ['n1', ['n2', 'n3', 'n4'], ...lines(5, 40)]);
        $('.ntf-fold button').click();
        assert.equal($('.ntf-fold').classList.contains('is-open'), true);
        await away();
        await visit('restore', ['n1', ['a', 'n2', 'n3', 'n4'], ...lines(5, 40)]);
        assert.equal($('.ntf-fold').classList.contains('is-open'), true);
        assert.equal($('.ntf-fold ul').hidden, false);
        assert.equal($('.ntf-fold button').getAttribute('aria-expanded'), 'true');
    },
    async 'another sitting begins at the top, folded; the other list has its own place'() {
        await fresh();
        await visit('advance', [['n1', 'n2', 'n3'], ...lines(4, 40)]);
        $('.ntf-fold button').click();
        scrollY = 1000;
        await away();
        await visit('advance', lines(1, 40), { list: 'you' });
        assert.equal(scrollY, 0);
        await away();
        await visit('advance', [['n1', 'n2', 'n3'], ...lines(4, 40)], { since: 2 });
        assert.equal(scrollY, 0);
        assert.equal($('.ntf-fold').classList.contains('is-open'), false);
    },
    async 'the offer above the list stands there from the first picture on, its late answer moves nothing'() {
        await fresh();
        await visit('advance', lines(1, 40), { offer: offer() });
        assert.equal(offered(), false, 'the first time only the phone knows');
        answer('undetermined');
        assert.equal(offered(), true);
        scrollY = 1000;
        const was = top('n9');
        await away();
        await visit('restore', lines(1, 40), { offer: offer(), turboScroll: 1000 });
        assert.equal(offered(), true);
        assert.equal(top('n9'), was);
        answer('undetermined');
        assert.equal(top('n9'), was);
    },
    async 'the copy kept for Back has the offer as it stood'() {
        await fresh();
        await visit('advance', lines(1, 40), { offer: offer() });
        answer('undetermined');
        window.document.dispatchEvent(new window.Event('turbo:before-cache'));
        assert.equal(offered(), true);
    },
    async 'an answer that comes when the reader is further down waits for the next visit'() {
        await fresh();
        await visit('advance', lines(1, 40), { offer: offer() });
        scrollY = 1000;
        const was = top('n9');
        answer('undetermined');
        assert.deepEqual([offered(), top('n9')], [false, was]);
        await away();
        await visit('restore', lines(1, 40), { offer: offer(false), turboScroll: 1000 });
        const now = top('n9');
        answer('granted');
        assert.deepEqual([offered(), top('n9')], [true, now]);
        await away();
        await visit('advance', lines(1, 40), { offer: offer(false), since: 2 });
        answer('granted');
        assert.equal(offered(), false, 'at the top it goes');
    },
    async 'no offer after "Not now" on another tab'() {
        await fresh();
        await visit('advance', lines(1, 40), { offer: offer() });
        answer('undetermined');
        scrollY = 1000;
        await away();
        window.localStorage.setItem('msp-push-offer-dismissed', '1');
        await visit('restore', lines(1, 40), { offer: offer(), turboScroll: 1000 });
        assert.equal(offered(), false);
    },
    async 'a fold of applause is found by its own name, whatever stands first in it by now'() {
        const fold = (...ids) => `<li class="ntf-row ntf-fold" data-ntf="${ids[0]}" data-fold="applause-you-2026-12" data-controller="notification-fold"><button data-notification-fold-target="toggle" data-action="notification-fold#toggle" aria-expanded="false"></button>
        <ul data-notification-fold-target="list" hidden>${ids.map((one) => `<li data-ntf="${one}"></li>`).join('')}</ul></li>`;
        await fresh();
        await visit('advance', [fold('n1', 'n2'), ...lines(3, 40)]);
        $('.ntf-fold button').click();
        await away();
        const kept = JSON.parse(window.localStorage.getItem('msp-notifications-place')).lists.all;
        assert.deepEqual([kept.open, kept.newest], [['applause-you-2026-12'], 'n9'], 'the newest is a notification, never the fold');
        // Somebody applauded again meanwhile
        await visit('restore', [fold('n91', 'n1', 'n2'), ...lines(3, 40)]);
        assert.equal($('.ntf-fold').classList.contains('is-open'), true);
        assert.equal($('.ntf-fold ul').hidden, false);
    },
    async 'only ids, one number and whether the offer stood there are kept'() {
        await fresh();
        await visit('advance', [['n1', 'n2', 'n3'], ...lines(4, 40)]);
        $('.ntf-fold button').click();
        scrollY = 1000;
        await away();
        const { since, lists } = JSON.parse(window.localStorage.getItem('msp-notifications-place'));
        assert.equal(since, 1);
        assert.deepEqual(Object.keys(lists), ['all']);
        assert.deepEqual(Object.keys(lists.all), ['open', 'at', 'newest', 'offer']);
        assert.deepEqual(lists.all.open, ['n1']);
        assert.equal(lists.all.offer, false);
        assert.equal(lists.all.newest, 'n9');
        assert.deepEqual(Object.keys(lists.all.at), ['y', 'lines']);
        assert.equal(lists.all.at.lines.every((id) => /^n\d+$/.test(id)), true);
    },
};

const results = {};

for (const [name, run] of Object.entries(scenarios)) {
    failed = null;

    try {
        await run();
        results[name] = failed === null ? 'ok' : `in the controller: ${failed.message}`;
    } catch (error) {
        results[name] = String((failed ?? error)?.message);
    }
}

process.stdout.write(JSON.stringify(results), () => process.exit(0));
