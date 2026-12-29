// The page a form leads to stays in the page, in the Android app (docs/features/mobile-apps/native-chrome.md "The answer
// stays in the page"). Turbo follows a redirect itself and holds the new page as text when it asks the app to open it.
// Hotwire Android sends that text to the app and back, as JSON inside JSON, on the app's main thread - and never reads it.
// A collection of 1,600 puzzles (21 MB of text) filled the app's memory: "isn't responding", then the app ended.
//
// So the app is asked without the text - what crosses is the same few words for every page - and the one visit it starts for
// that address gets the text back here. Whatever goes wrong (too late, a very long page, another address, another person, the
// app started anew), the visit has no answer and Turbo loads the page as for any link; the form is never sent again.
//
// The message of the form ("Saved") is in that answer only, and whoever sees nothing saves twice. So its words - never the
// page - are kept for a minute where every web view of the app finds them: the app may show another screen first, or open the
// page in another tab than the form's. They are said once, on the page of that address, for the person they were meant for.
// The iPhone reads the text and needs it: there native_handed_message.js says the message.

import { cacheKeyOf, VIEWER_KEY } from './native_page_cache.js';
import { messagesOf, sameList, sayMessages } from './native_handed_message.js';

/** The app starts the visit at once. Counted while the page can be seen: whoever saves and leaves the app finds the page later */
export const KEPT_MS = 10 * 1000;

/** Characters. A longer page is loaded again rather than held twice */
export const KEPT_LENGTH = 5 * 1000 * 1000;

/** The words of the message, for a visit without the text */
export const MESSAGE_MS = 60 * 1000;
export const MESSAGE_KEY = 'msp-form-message';

export function installNativeKeptAnswer(Turbo, win = window) {
    const doc = win.document;
    const session = Turbo && Turbo.session;
    const navigator = Turbo && Turbo.navigator;

    if (!session?.adapter || typeof navigator?.startVisit !== 'function') {
        return;
    }

    let formLedTo = null;
    let kept = null;
    let given = null;
    let goesBack = false;

    // Whose page was loaded last in any of the app's web views (native_page_cache.js)
    const viewer = () => {
        try {
            return win.localStorage.getItem(VIEWER_KEY);
        } catch {
            return null;
        }
    };

    const waitingMessage = () => {
        try {
            return JSON.parse(win.localStorage.getItem(MESSAGE_KEY));
        } catch {
            return null;
        }
    };

    const forgetMessage = () => {
        try {
            win.localStorage.removeItem(MESSAGE_KEY);
        } catch {
            // Nothing was kept then
        }
    };

    // True once the words wait for whichever page says them
    const keepMessage = (address, responseHTML) => {
        const messages = messagesOf(responseHTML, win);

        if (messages === null) {
            return false;
        }

        const words = (nodes) => nodes.map((node) => node.outerHTML).join('');

        try {
            win.localStorage.setItem(MESSAGE_KEY, JSON.stringify({
                address,
                isFormsAnswer: address === formLedTo,
                until: Date.now() + MESSAGE_MS,
                viewer: messages.viewer,
                notices: words(messages.notices),
                floating: words(messages.floating),
            }));
        } catch {
            return false;
        }

        return true;
    };

    const tooLate = (answer) => {
        if (kept !== answer) {
            return;
        }

        if (doc.visibilityState === 'hidden') {
            doc.addEventListener('visibilitychange', () => win.setTimeout(() => tooLate(answer), KEPT_MS), { once: true });
            return;
        }

        kept = null;
    };

    const keep = (location, { statusCode, responseHTML }) => {
        const address = cacheKeyOf(location);
        const messageWaits = keepMessage(address, responseHTML);

        if (responseHTML.length > KEPT_LENGTH) {
            return;
        }

        // What the app gave back until now: the status and the text, nothing else
        const answer = { address, messageWaits, viewer: viewer(), response: { statusCode, responseHTML } };
        kept = answer;
        win.setTimeout(() => tooLate(answer), KEPT_MS);
    };

    const asksWithoutTheText = (adapter) => {
        const propose = adapter?.visitProposedToLocation;

        if (typeof propose !== 'function') {
            return adapter;
        }

        adapter.visitProposedToLocation = function (location, options, ...rest) {
            kept = null;

            if (typeof options?.response?.responseHTML !== 'string') {
                return propose.call(this, location, options, ...rest);
            }

            const { response, ...others } = options;
            keep(location, response);

            return propose.call(this, location, others, ...rest);
        };

        return adapter;
    };

    // Hotwire registers its adapter once the page has loaded. Here, not at navigator.proposeVisit: a redirect Turbo follows
    // on an ordinary visit goes to the adapter directly
    let adapter = asksWithoutTheText(session.adapter);
    Object.defineProperty(session, 'adapter', {
        configurable: true,
        enumerable: true,
        get: () => adapter,
        set: (registered) => {
            adapter = registered === adapter ? adapter : asksWithoutTheText(registered);
        },
    });

    doc.addEventListener('turbo:before-fetch-response', ({ target, detail }) => {
        const response = detail?.fetchResponse;

        if (target instanceof win.HTMLFormElement) {
            formLedTo = response?.redirected && response.isHTML ? cacheKeyOf(response.location) : null;
        }
    });

    const startVisit = navigator.startVisit;
    navigator.startVisit = function (location, entry, options, ...rest) {
        const answer = kept;
        kept = null;
        given = null;
        goesBack = options?.action === 'restore';

        // Its message was said in another web view already: the page is loaded again, or it would say it twice
        const isSaid = answer?.messageWaits && waitingMessage() === null;

        if (answer !== null && !options?.response && !goesBack && !isSaid && cacheKeyOf(location) === answer.address && viewer() === answer.viewer) {
            given = answer.response;
        }

        return startVisit.call(this, location, entry, given === null ? options : { ...options, response: given }, ...rest);
    };

    doc.addEventListener('turbo:load', () => {
        const message = waitingMessage();
        // Back to the screen the form was opened from: a list comes with the search it was left with
        const isItsPage = message !== null
            && (cacheKeyOf(win.location) === message.address || (goesBack && message.isFormsAnswer && sameList(win.location, message.address)));

        if (isItsPage) {
            forgetMessage();
        }

        if (given !== null) {
            // The app's adapter holds on to the visit, and that to its answer, until the next one. The text said its message
            given.responseHTML = '';
            given = null;
        } else if (isItsPage && Date.now() < message.until) {
            const nodes = (words) => [...new win.DOMParser().parseFromString(words, 'text/html').body.children].map((node) => doc.importNode(node, true));
            sayMessages({ viewer: message.viewer, notices: nodes(message.notices), floating: nodes(message.floating) }, doc);
        }
    });
}
