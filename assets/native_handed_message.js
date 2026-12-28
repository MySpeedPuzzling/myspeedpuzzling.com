// "Saved" after a form that leads back to the page before, in the apps (docs/features/mobile-apps/native-chrome.md "A
// message after a form"). Turbo follows the form's redirect itself, and that answer takes the flash message out of the
// session. When its address is the screen before, Android throws the answer away, goes back and loads the page again: the
// change is there, the message is not, and who sees nothing saves twice.
//
// The answer is still here, one web view serves the whole tab: a visit without an answer of its own to the very address
// the form led to gets the messages of the answer that was thrown away. Every other visit forgets them - an answer that
// is shown says it itself (iOS goes back with it) - and so do a few seconds, and a page rendered for somebody else.

import { cacheKeyOf, VIEWER } from './native_page_cache.js';

/** From the whole answer to the start of the visit back, which the shell begins at once; the page itself may take longer */
export const WAITS_MS = 5 * 1000;

const NOTICES = 'main > [data-flash]';
const FLOATING = '#toast-container > *';
const viewerOf = (page) => page.querySelector(`meta[${VIEWER}]`)?.getAttribute(VIEWER) ?? null;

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
            const arrived = { address: cacheKeyOf(response.location), at: Date.now(), html: response.responseHTML };
            // Only its head is here: the shell is asked once the page itself has arrived, on a slow network much later
            arrived.html.then(() => {
                arrived.at = Date.now();
            }, () => {});
            answer = arrived;
        }
    });

    const startVisit = navigator.startVisit;
    navigator.startVisit = function (...args) {
        const [location, , options] = args;
        const isThrownAway = answer !== null && !options?.response && cacheKeyOf(location) === answer.address && Date.now() - answer.at < WAITS_MS;
        handedOver = isThrownAway ? answer.html : null;
        answer = null;

        return startVisit.apply(this, args);
    };

    doc.addEventListener('turbo:load', async () => {
        const html = handedOver;
        const body = doc.body;
        handedOver = null;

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
