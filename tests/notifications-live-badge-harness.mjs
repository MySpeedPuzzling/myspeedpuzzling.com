// The live bell in the browser (assets/controllers/notifications_dropdown_controller.js, the real Stimulus in jsdom) for
// tests/NotificationsLiveBadgeScriptTest.php - docs/features/notifications.md "Live badge": the page's own count is
// never redrawn on connect; a count the Mercure stream puts in place (the hidden <data> replaced, as Turbo's `replace`
// does) redraws the badge, its colours and the bell's label; a count above 0 drops a loaded list's src (stale), a 0
// keeps it. Prints the observed facts as JSON.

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
const unread = (count) => `<data hidden id="notifications-unread-count" value="${count}" data-notifications-dropdown-target="unread"></data>`;
const html = '<!doctype html><html><body>'
    + '<div class="navbar-tool dropdown" data-controller="notifications-dropdown" data-notifications-dropdown-src-value="/en/notifications-dropdown" data-notifications-dropdown-label-value="Notifications (__COUNT__)">'
    + unread(7)
    + '<a class="navbar-tool" href="/en/notifications" aria-label="Notifications (3)" data-notifications-dropdown-target="toggle">'
    + '<div class="navbar-tool-icon-box bg-secondary" data-notifications-dropdown-target="box">'
    + '<span class="navbar-tool-label " aria-hidden="true" data-notifications-dropdown-target="count">3</span>'
    + '</div></a>'
    + '<div class="dropdown-menu"><turbo-frame id="notifications-dropdown" data-notifications-dropdown-target="frame"></turbo-frame></div>'
    + '</div></body></html>';
const dom = new JSDOM(html, { url: 'https://msp.test/en/hub', pretendToBeVisual: true });
const { window } = dom;
for (const name of ['window', 'document', 'MutationObserver', 'Element', 'HTMLElement', 'Node', 'Event', 'CustomEvent']) {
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
    countClasses: ['bg-secondary', 'text-dark', 'navbar-tool-label-wide'].filter((name) => $('[data-notifications-dropdown-target="count"]').classList.contains(name)),
    boxHighlighted: $('[data-notifications-dropdown-target="box"]').classList.contains('bg-secondary'),
    label: $('[data-notifications-dropdown-target="toggle"]').getAttribute('aria-label'),
    frameSrc: frame().getAttribute('src'),
});
// What Turbo's <turbo-stream action="replace" target="notifications-unread-count"> does
const push = async (count) => {
    const template = window.document.createElement('template');
    template.innerHTML = unread(count);
    $('#notifications-unread-count').replaceWith(template.content.firstElementChild);
    await wait(20);

    return state();
};

await wait(20);
const result = { onConnect: state() };

// The list was loaded before (the dropdown opened once)
frame().setAttribute('src', '/en/notifications-dropdown');
result.pushedFive = await push(5);

frame().setAttribute('src', '/en/notifications-dropdown');
result.pushedZero = await push(0);

result.pushedMany = await push(120);

process.stdout.write(JSON.stringify(result));
