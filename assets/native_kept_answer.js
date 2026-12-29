// The page a form leads to stays in the page, in the Android app (docs/features/mobile-apps/native-chrome.md "The answer
// stays in the page"). Turbo follows a redirect itself and holds the new page as text when it asks the app to open it.
// Hotwire Android sends that text to the app and back, as JSON inside JSON, on the app's main thread - and never reads it.
// A collection of 1,600 puzzles (21 MB of text) filled the app's memory: "isn't responding", then the app ended.
//
// So the app is asked without the text - what crosses is the same few words for every page - and the one visit it starts for
// that address gets the text back here. Whatever goes wrong (too late, a very long page, another address, another person, the
// app started anew), the visit has no answer and Turbo loads the page as for any link; the form is never sent again.
//
// The message of the form ("Saved") is in that answer only. It is said once: by the answer when it is shown, else on the page
// the app opens instead, or goes back to. The iPhone reads the text and needs it: there native_handed_message.js says it.

import { cacheKeyOf, VIEWER_KEY } from './native_page_cache.js';
import { messagesOf, sameList, sayMessages } from './native_handed_message.js';

/** The app starts the visit at once. Counted while the page can be seen: whoever saves and leaves the app finds the page later */
export const KEPT_MS = 10 * 1000;

/** Characters. A longer page is loaded again rather than held twice */
export const KEPT_LENGTH = 5 * 1000 * 1000;

/** What a late visit still gets is the message - as long as a kept copy of a page may be old */
export const MESSAGES_MS = 10 * 60 * 1000;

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
    let toSay = null;

    // Whose page was loaded last in any of the app's web views (native_page_cache.js)
    const viewer = () => {
        try {
            return win.localStorage.getItem(VIEWER_KEY);
        } catch {
            return null;
        }
    };

    const onlyTheMessages = (answer) => {
        if (answer.response !== null) {
            answer.messages = messagesOf(answer.response.responseHTML, win);
            answer.response = null;
        }
    };

    const tooLate = (answer) => {
        if (kept !== answer) {
            return;
        }

        if (doc.visibilityState === 'hidden') {
            doc.addEventListener('visibilitychange', () => win.setTimeout(() => tooLate(answer), KEPT_MS), { once: true });
            return;
        }

        answer.isFresh = false;
        onlyTheMessages(answer);
    };

    const keep = (location, { statusCode, responseHTML }) => {
        const address = cacheKeyOf(location);
        // What the app gave back until now: the status and the text, nothing else
        const answer = { address, isFormsAnswer: address === formLedTo, viewer: viewer(), since: Date.now(), isFresh: true, response: { statusCode, responseHTML }, messages: null };

        if (responseHTML.length > KEPT_LENGTH) {
            onlyTheMessages(answer);
        }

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
        toSay = null;

        if (answer === null || options?.response || viewer() !== answer.viewer || Date.now() - answer.since > MESSAGES_MS) {
            return startVisit.call(this, location, entry, options, ...rest);
        }

        if (options?.action === 'restore') {
            // Back to the screen the form was opened from: that page is loaded again, the answer thrown away
            if (answer.isFresh && answer.isFormsAnswer && sameList(location, answer.address)) {
                onlyTheMessages(answer);
                toSay = answer.messages;
            }
        } else if (cacheKeyOf(location) === answer.address) {
            given = answer.response;
            toSay = answer.messages;
        }

        return startVisit.call(this, location, entry, given === null ? options : { ...options, response: given }, ...rest);
    };

    doc.addEventListener('turbo:load', () => {
        // The app's adapter holds on to the visit, and that to its answer, until the next one
        if (given !== null) {
            given.responseHTML = '';
            given = null;
        }

        sayMessages(toSay, doc);
        toSay = null;
    });
}
