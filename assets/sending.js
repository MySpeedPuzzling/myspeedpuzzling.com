import { hideRing, showRing } from './button_ring.js';
import { say } from './floating_message.js';
import { frameThatSaysLost, isQuestion } from './frame_lost.js';
import { announce } from './live_region.js';

// A second tap does nothing for this long. After it nobody waits for the first answer any more
const NO_SECOND_TAP_MS = 10000;
// A form the browser sends itself: the page goes when the answer is there, unless the answer is a file
const BROWSER_SENDS_MS = 20000;
// The answer led to another page: the apps open it as a screen of their own, which takes a moment more
const NEXT_PAGE_MS = 3000;
// How long the apps wait for the address of a page or a file that opens in the phone's browser (SystemBrowser.swift / .kt)
const PHONE_BROWSER_MS = { ios: 10000, android: 20000 };

// Used against the clock on an event's day: as they are until March 2027 (docs/TODO.md), some for good
const LEFT_ALONE = 'body.links-as-before, [data-controller~="results-desk"], [data-controller~="participants-sheet"], [data-controller~="round-stopwatch"]';
// Shows by itself that it works, and what went wrong: saving a result (submit_prevention_controller.js, the same ring), a switch that turns at
// once (puzzle_toggles_controller.js), the pale numbers under Solo / Pairs / Teams (puzzle_kind_switch_controller.js), a sheet
// being checked (results_import_check_controller.js)
const TELLS_ITSELF = '[data-controller~="submit-prevention"], [data-puzzle-toggle], .puzzle-category-form, [data-controller~="results-import-check"] form';

const TYPED = 'textarea, input:not([type]), input[type=text], input[type=email], input[type=number], input[type=url], input[type=tel]';

/**
 * What a sent form shows, one script for all of them (docs/design-system/buttons.md "While it works"):
 * - the tapped button turns a ring once the answer takes longer than a blink, and a second tap does nothing,
 * - a form that could not be sent says so at the bottom, and that the words are still there where they are.
 *
 * In the apps also a button that opens a page or a file in the phone's browser: the shell asks for its address first.
 */
export function installSending(doc = document) {
    const win = doc.defaultView;
    /** form → {button, since, limit, isAnswered, submission} */
    const going = new Map();
    /** links that open the phone's browser */
    const opening = new Set();
    let leavesAt = null;

    const isLeftAlone = (element) => doc.querySelector(LEFT_ALONE) !== null
        || element.matches(TELLS_ITSELF)
        // The site's own question turns its own ring and says itself what went wrong (question.js)
        || doc.getElementById('question')?.open === true;

    const start = (form, submitter, { atMost = null, submission = null } = {}) => {
        stop(form);

        const button = submitter ?? mainButton(form);
        const sent = { button, since: Date.now(), limit: null, submission };
        going.set(form, sent);

        if (button !== null) {
            showRing(button, {
                onDrawn: () => announce(button.dataset.workingWords ?? doc.getElementById('toast-container')?.dataset.workingText ?? ''),
            });
        }

        if (atMost !== null) {
            sent.limit = setTimeout(() => stop(form), atMost);
        }
    };

    const stop = (form) => {
        const sent = going.get(form);

        if (sent !== undefined) {
            going.delete(form);
            clearTimeout(sent.limit);
            sent.button && hideRing(sent.button);
        }
    };

    const stopAll = () => {
        [...going.keys()].forEach(stop);
        opening.forEach(hideRing);
        opening.clear();
    };

    doc.addEventListener('turbo:submit-start', ({ target: form, detail }) => {
        if (!isLeftAlone(form)) {
            start(form, detail?.formSubmission?.submitter ?? null, { submission: detail?.formSubmission ?? null });
        }
    });

    // "Try again" under a leaderboard's button (show_more_late.js): the question is dropped with its answer, and Turbo tells its end like
    // any other - so the ring goes, the buttons work again (times_board_controller.js), and then the button is pressed once more
    doc.addEventListener('show-more:again', ({ target }) => going.get(target.form)?.submission?.stop());

    doc.addEventListener('turbo:submit-end', ({ target: form, detail }) => {
        const sent = going.get(form);

        if (sent === undefined) {
            return;
        }

        if (detail?.success === true && detail.fetchResponse?.redirected === true && !isInFrame(form)) {
            clearTimeout(sent.limit);
            sent.isAnswered = true;
            sent.limit = setTimeout(() => stop(form), NEXT_PAGE_MS);

            return;
        }

        stop(form);

        if (detail?.error !== undefined) {
            tell(form);
        }
    });

    const tell = (form) => {
        // Leaving cuts off what is on its way. A form that is gone, a window or a list that already says it, needs no more words
        if (leavesAt !== null || !form.isConnected || (isQuestion(form) && frameThatSaysLost(form) !== null) || doc.querySelector('[data-dynamic-modal-target~="error"]:not([hidden])') !== null) {
            return;
        }

        const { notSent, notSentWords, lostAction } = doc.getElementById('toast-container')?.dataset ?? {};
        const offline = win.navigator.onLine === false;
        const typed = [...form.elements].some((field) => field.matches(TYPED) && field.value.trim() !== '');

        // With a connection that dropped on the way nobody knows: it may have arrived
        say(offline ? (typed ? notSentWords : notSent) : lostAction, 'error');
    };

    // Without Turbo the browser sends it. Heard before Turbo's own listener, so what became of it is read afterwards
    win.addEventListener('submit', (event) => {
        const form = event.target;
        const submitter = event.submitter ?? null;

        setTimeout(() => {
            const target = submitter?.getAttribute('formtarget') ?? form.getAttribute('target') ?? '';

            if (!event.defaultPrevented && form.getAttribute('method') !== 'dialog' && target !== '_blank' && !isLeftAlone(form)) {
                start(form, submitter, { atMost: BROWSER_SENDS_MS });
            }
        }, 0);
    });

    // Turbo switches the tapped button off. Its neighbour in the same form would send it once more: "Save" and "Save and add
    // another". A form that only asks for a list may be sent again, the newest answer wins
    doc.addEventListener('click', (event) => {
        const pressed = event.target instanceof win.Element ? event.target.closest('button, input, a') : null;
        const sent = pressed?.form ? going.get(pressed.form) : undefined;
        const again = sent !== undefined
            && pressed.type === 'submit'
            && pressed.form.getAttribute('method')?.toLowerCase() === 'post'
            && Date.now() - sent.since < NO_SECOND_TAP_MS;

        if (again || opening.has(pressed)) {
            event.preventDefault();
            event.stopImmediatePropagation();
        }
    }, true);

    if (win.isNativeApp) {
        doc.addEventListener('click', (event) => {
            const link = event.target instanceof win.Element ? event.target.closest('a.btn[href]') : null;

            if (link === null || link.origin !== win.location.origin || isPlaceOnThisPage(link, win) || !opensOutside(link) || isLeftAlone(link)) {
                return;
            }

            // After every script of the page had its say (a share button keeps the tap for itself)
            setTimeout(() => {
                if (!event.defaultPrevented) {
                    opening.add(link);
                    showRing(link);
                    setTimeout(() => opening.delete(link) && hideRing(link), PHONE_BROWSER_MS[win.nativePlatform] ?? PHONE_BROWSER_MS.ios);
                }
            }, 0);
        });
        // The phone's browser is there
        doc.addEventListener('visibilitychange', () => {
            if (doc.hidden) {
                opening.forEach(hideRing);
                opening.clear();
            }
        });
    }

    // "Leave without saving?" (leave_question_controller.js): the page the answer leads to waits, or never comes. On the window,
    // after everybody on the document who may stop the visit. What is still on its way keeps its ring
    win.addEventListener('turbo:before-visit', (event) => {
        if (event.defaultPrevented) {
            [...going].forEach(([form, sent]) => sent.isAnswered === true && stop(form));
        }
    });

    // No copy of a page and no page that comes back ever turns a ring
    ['turbo:before-cache', 'turbo:before-render', 'turbo:load'].forEach((type) => doc.addEventListener(type, stopAll));
    ['beforeunload', 'pagehide'].forEach((type) => win.addEventListener(type, (event) => {
        leavesAt = Date.now();
        // The browser's own box asks, and never says what was chosen. Who leaves loses the ring too, and is asked again
        // before a second tap sends anything
        setTimeout(() => event.defaultPrevented && stopAll(), 0);
        // A page that stays after all (a file, "Stay on this page") tells again
        setTimeout(() => {
            leavesAt = null;
        }, NO_SECOND_TAP_MS);
    }));
    win.addEventListener('pageshow', () => {
        leavesAt = null;
        stopAll();
    });
}

/** A form sent by a script (the last digit of a code) has no tapped button: its main one, if it is seen */
function mainButton(form) {
    return [...form.elements].find((field) => field.type === 'submit' && field.matches('.btn') && field.getBoundingClientRect().width > 1) ?? null;
}

function isInFrame(form) {
    const frame = form.getAttribute('data-turbo-frame') ?? form.closest('turbo-frame')?.getAttribute('target') ?? null;

    return frame === null ? form.closest('turbo-frame') !== null : frame !== '_top';
}

// "Back to top"
const isPlaceOnThisPage = (link, win) => link.hash !== '' && link.pathname === win.location.pathname && link.search === win.location.search;

const opensOutside = (link) => link.hasAttribute('download')
    || link.getAttribute('target') === '_blank'
    || link.closest('[data-turbo]')?.getAttribute('data-turbo') === 'false';
