// The notifications page's place and open lines (assets/controllers/notifications_place_controller.js) with the real
// Stimulus in jsdom, for tests/NotificationsPlaceScriptTest.php. jsdom has no layout: every row is 80 high, an open fold
// 200, the list begins at 300. Prints {scenario: "ok" | error}.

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
    const top = 300 - scrollY + rows.slice(0, rows.indexOf(this)).reduce((sum, row) => sum + height(row), 0);

    return { top, bottom: top + height(this) };
};

const { Application } = await import(stimulusUrl);
const { default: Place } = await import('../assets/controllers/notifications_place_controller.js');
const { default: Fold } = await import('../assets/controllers/notification_fold_controller.js');
const app = Application.start(window.document.documentElement);
let failed = null;
app.handleError = (error) => {
    failed ??= error;
};
app.register('notifications-place', Place);
app.register('notification-fold', Fold);

const $ = (selector) => window.document.querySelector(selector);
const settle = () => new Promise((resolve) => { setTimeout(resolve, 5); });
const row = (id) => (Array.isArray(id)
    ? `<li class="ntf-row ntf-fold" data-ntf="${id[0]}" data-controller="notification-fold"><button data-notification-fold-target="toggle" data-action="notification-fold#toggle" aria-expanded="false"></button>
        <ul data-notification-fold-target="list" hidden>${id.map((one) => `<li data-ntf="${one}"></li>`).join('')}</ul></li>`
    : `<li class="ntf-row" data-ntf="${id}"></li>`);
const lines = (from, to) => Array.from({ length: to - from + 1 }, (_, i) => `n${from + i}`);

/** What Turbo does: the next page, its scroll, `turbo:load` */
async function visit(action, rows, { since = 1, list = 'all', arrived = false, turboScroll = 0 } = {}) {
    window.document.dispatchEvent(new window.Event('turbo:visit'));
    globalThis.theNavigator.currentVisit = { action, state: 'started' };
    $('main').innerHTML = `<div data-controller="notifications-place" data-notifications-place-since-value="${since}" data-notifications-place-list-value="${list}"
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
const fresh = () => {
    window.localStorage.clear();
    scrollY = 0;
};

const scenarios = {
    async 'Back: the same line at the same height, although two came in above it'() {
        fresh();
        await visit('advance', lines(1, 40));
        scrollY = 1000;
        const was = top('n9');
        await away();
        await visit('restore', ['a', 'b', ...lines(1, 40)], { arrived: true, turboScroll: 1000 });
        assert.equal(top('n9'), was);
    },
    async 'the line is gone: the next one takes its place, never the top'() {
        fresh();
        await visit('advance', lines(1, 40));
        scrollY = 1000;
        const was = top('n9');
        await away();
        await visit('restore', [...lines(1, 8), ...lines(10, 40)], { turboScroll: 1000 });
        assert.equal(top('n10'), was);
    },
    async 'the bell on another tab: the same place when nothing came in'() {
        fresh();
        await visit('advance', lines(1, 40));
        scrollY = 1000;
        const was = top('n9');
        window.dispatchEvent(new window.Event('pagehide'));
        await visit('advance', lines(1, 40));
        assert.equal(top('n9'), was);
    },
    async 'the bell on another tab: the top when something came in'() {
        fresh();
        await visit('advance', lines(1, 40));
        scrollY = 1000;
        await away();
        await visit('advance', ['a', ...lines(1, 40)], { arrived: true });
        assert.equal(scrollY, 0);
    },
    async 'the website: the dropdown showed the news first, "Show all" starts at the top too'() {
        fresh();
        await visit('advance', lines(1, 40));
        scrollY = 1000;
        await away();
        await visit('advance', ['z', ...lines(1, 40)]);
        assert.equal(scrollY, 0);
    },
    async 'left at the very top: Back stays there, with what came in in sight'() {
        fresh();
        await visit('advance', lines(1, 40));
        await away();
        await visit('restore', ['a', ...lines(1, 40)], { arrived: true });
        assert.equal(scrollY, 0);
    },
    async 'an open line is open again, also when a new finish joined it'() {
        fresh();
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
        fresh();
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
    async 'only ids and one number are kept'() {
        fresh();
        await visit('advance', [['n1', 'n2', 'n3'], ...lines(4, 40)]);
        $('.ntf-fold button').click();
        scrollY = 1000;
        await away();
        const { since, lists } = JSON.parse(window.localStorage.getItem('msp-notifications-place'));
        assert.equal(since, 1);
        assert.deepEqual(Object.keys(lists), ['all']);
        assert.deepEqual(Object.keys(lists.all), ['open', 'at', 'newest']);
        assert.deepEqual(lists.all.open, ['n1']);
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
