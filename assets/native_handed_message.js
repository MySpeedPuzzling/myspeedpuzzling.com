// "Saved" after a form that leads back to the page before, in the apps (docs/features/mobile-apps/native-chrome.md "A
// message after a form"). Turbo follows the form's redirect itself, and that answer takes the flash message out of the
// session. When its address is the screen before, Android throws the answer away, goes back and loads the page again: the
// change is there, the message is not, and who sees nothing saves twice.
//
// iOS does the same in two steps: it first begins a visit with the answer, for a screen that never appears, and goes back in
// the same moment - a second visit, without it.
//
// The answer is still here, one web view serves the whole tab: a visit without an answer of its own to the very address
// the form led to gets the messages of the answer that was thrown away. A visit with it says them itself; once that one has
// loaded, only a visit right after it still gets them (iOS). Every other visit forgets them, and so do a few seconds, and a
// page rendered for somebody else.

import { cacheKeyOf, VIEWER } from './native_page_cache.js';

/** From the whole answer to the start of the visit back, which the shell begins at once; the page itself may take longer */
export const WAITS_MS = 5 * 1000;

/** From the load of the visit with the answer to the start of the visit back: iOS begins both at once */
export const RIGHT_AFTER_MS = 1000;

const NOTICES = 'main > [data-flash]';
const FLOATING = '#toast-container > *';
const viewerOf = (page) => page.querySelector(`meta[${VIEWER}]`)?.getAttribute(VIEWER) ?? null;

// Going back asks for a list as it was left, with its search and filters (iOS always, Android through native_back_address.js);
// the form leads to it without them. The same path is the same page then
const samePage = (location, address, back) => {
    const asked = cacheKeyOf(location);

    return asked === address || (back && asked.replace(/\?.*$/, '') === address.replace(/\?.*$/, ''));
};

export function installNativeHandedMessage(Turbo, win = window) {
    const doc = win.document;
    const navigator = Turbo && Turbo.navigator;

    if (!navigator || typeof navigator.startVisit !== 'function') {
        return;
    }

    let answer = null;
    let handedOver = null;

    doc.addEventListener('turbo:before-fetch-response', ({ target, detail }) => {
        const response = detail?.fetchResponse;

        if (target instanceof win.HTMLFormElement && response?.redirected && response.isHTML) {
            const arrived = { address: cacheKeyOf(response.location), until: Date.now() + WAITS_MS, html: response.responseHTML, given: false };
            // Only its head is here: the shell is asked once the page itself has arrived, on a slow network much later
            arrived.html.then(() => {
                arrived.until = Date.now() + WAITS_MS;
            }, () => {});
            answer = arrived;
        }
    });

    const startVisit = navigator.startVisit;
    navigator.startVisit = function (...args) {
        const [location, , options] = args;
        const led = answer !== null && samePage(location, answer.address, options?.action === 'restore') && Date.now() < answer.until ? answer : null;
        handedOver = led !== null && !options?.response ? led.html : null;
        answer = led !== null && options?.response ? led : null;

        if (answer !== null) {
            answer.given = true;
        }

        return startVisit.apply(this, args);
    };

    doc.addEventListener('turbo:load', async () => {
        const html = handedOver;
        const body = doc.body;
        handedOver = null;

        if (answer?.given) {
            answer.until = Math.min(answer.until, Date.now() + RIGHT_AFTER_MS);
        }

        if (html === null) {
            return;
        }

        const text = await html.catch(() => null);

        // Left in the meantime: it would stand on another page
        if (!text?.includes('data-flash') || doc.body !== body) {
            return;
        }

        const page = new win.DOMParser().parseFromString(text, 'text/html');

        // Signed out, or another account, in between
        if (viewerOf(page) === null || viewerOf(page) !== viewerOf(doc)) {
            return;
        }

        const copies = (selector) => [...page.querySelectorAll(selector)].map((message) => doc.importNode(message, true));
        doc.querySelector('main')?.prepend(...copies(NOTICES));
        doc.getElementById('toast-container')?.append(...copies(FLOATING));
    });
}
