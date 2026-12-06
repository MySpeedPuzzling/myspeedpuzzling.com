// The Messages list's optimistic read (assets/controllers/conversation_list_controller.js readOnTap, the real Stimulus in
// jsdom) for tests/ConversationListReadScriptTest.php: in the apps the tapped conversation shows as read before the visit
// starts, so the copy Turbo keeps for Back (the list is class B) already has it read. Prints the observed facts as JSON.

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

// The row as _conversation_list_item.html.twig renders it in the apps (unread), and a read one
const row = (id, unread) => `<div id="conversation-${id}" class="list-group-item position-relative${unread ? ' conversation-unread' : ''}">`
    + `<a href="/en/messages/${id}" class="stretched-link" data-action="conversation-list#readOnTap"></a>`
    + `<span class="fw-bold${unread ? ' text-dark' : ''}"${unread ? ' data-unread="text-dark"' : ''}>Alice</span>`
    + `<div class="small text-truncate ${unread ? 'text-body fw-semibold' : 'text-muted'}"${unread ? ' data-unread="text-body fw-semibold" data-read="text-muted"' : ''}>Hi</div>`
    + (unread ? '<span class="badge bg-primary" data-unread-badge></span>' : '')
    + '</div>';

const dom = new JSDOM(`<!doctype html><html><body><div data-controller="conversation-list"><div data-conversation-list-target="tabContent">${row('a', true)}${row('b', false)}${row('c', true)}${row('d', true)}</div></div></body></html>`, { url: 'https://msp.test/en/messages' });
const { window } = dom;
for (const name of ['window', 'document', 'MutationObserver', 'Element', 'HTMLElement', 'Node', 'Event', 'CustomEvent', 'MouseEvent', 'KeyboardEvent']) {
    globalThis[name] = name === 'window' ? window : window[name];
}

const { Application } = await import('@hotwired/stimulus');
const { default: ConversationListController } = await import('../assets/controllers/conversation_list_controller.js');
const application = Application.start(window.document.documentElement);
application.register('conversation-list', ConversationListController);
await new Promise((resolve) => setTimeout(resolve, 20));

// What a link click looks like to a visit observer listening on the document, as Turbo's does: the row as it is then
let atVisit = null;
const state = (id) => {
    const element = window.document.getElementById(`conversation-${id}`);

    return {
        unread: element.classList.contains('conversation-unread'),
        name: element.querySelector('span').className,
        preview: element.querySelector('div').className,
        badge: element.querySelector('[data-unread-badge]') !== null,
    };
};
window.document.addEventListener('click', (event) => {
    event.preventDefault();
    atVisit = state('a');
});

window.document.querySelector('#conversation-a a').dispatchEvent(new window.MouseEvent('click', { bubbles: true, cancelable: true }));
window.document.querySelector('#conversation-b a').dispatchEvent(new window.MouseEvent('click', { bubbles: true, cancelable: true }));
// The visit asked for is finished: nothing is undone any more
window.document.dispatchEvent(new window.Event('turbo:load'));
window.document.dispatchEvent(new window.Event('turbo:fetch-request-error'));
const afterLoad = state('a');

// The visit's request fails (no connection after all): the tapped conversation is unread again
window.document.querySelector('#conversation-c a').dispatchEvent(new window.MouseEvent('click', { bubbles: true, cancelable: true }));
const tapped = state('c');
window.document.dispatchEvent(new window.Event('turbo:fetch-request-error'));
await new Promise((resolve) => setTimeout(resolve, 20));
const failed = state('c');

// Offline: nothing is marked (the thread cannot be read on the server)
// (the controller reads the global `navigator` - the window's in a browser, node's own here)
Object.defineProperty(globalThis, 'navigator', { value: { onLine: false }, configurable: true });
window.document.querySelector('#conversation-d a').dispatchEvent(new window.MouseEvent('click', { bubbles: true, cancelable: true }));
const offline = state('d');

process.stdout.write(JSON.stringify({ atVisit, read: state('b'), afterLoad, tapped, failed, offline }));
process.exit(0);
