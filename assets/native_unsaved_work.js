// Would leaving this page lose something? (docs/features/mobile-apps/native-chrome.md "Me always opens the menu"). The Me
// tab goes back to its menu when the player left it for another tab - except over work that is not saved yet. The shells
// ask `window.mspHasUnsavedWork()` of Me's page in front as the player leaves the tab (MeTab.swift, MeTab.kt); a website
// without it answers nothing, which counts as no.
//
// Yes when
// - a page's own leave guard (its `beforeunload` listener: unsent results, a running upload, the competitor's round) would
//   ask before leaving. The question is a `beforeunload` event of ours, marked ASKED_ONLY: nothing is being left;
// - the player did something in a form and a field of it differs from what the server sent, or a file is chosen. Scripts
//   fill fields too (date pickers, Live Components), so a form the player never touched does not count;
// - the last save was refused (a 422 renders the typed values as the server's own).
// Not: a search, a filter (a GET form).

import { isTouched, WIDGETS } from './native_page_cache.js';

/** On our own `beforeunload`: a listener that takes the event as "the page is going" must not (data_import_reload_guard.js) */
export const ASKED_ONLY = 'mspAskedOnly';
/** The server's mark of a page with a typed form, a chat or a live entry (base.html.twig native_keeps_page()) */
const FORM_PAGE = 'meta[name="msp-language"][data-keeps-page]';
// What a player does in a form; a picker's list hangs on <body>, outside it
const ACTIONS = ['pointerdown', 'keydown', 'input', 'change'];
const FORM_PARTS = `form, input, textarea, select, ${WIDGETS}`;
// Closed without saving: given up by the player
const CLOSED = '.modal:not(.show)';

export function installNativeUnsavedWork(win = window) {
    const doc = win.document;
    let touched = false;
    // Where the last save was refused: a frame, or the page (<html>: the answer brings a new <body>)
    let refusedIn = null;

    ACTIONS.forEach((name) => doc.addEventListener(name, (event) => {
        if (event.target.closest?.(FORM_PARTS)) {
            touched = true;
        }
    }, { capture: true, passive: true }));
    doc.addEventListener('turbo:load', () => {
        touched = false;
        refusedIn = null;
    });
    doc.addEventListener('turbo:submit-end', (event) => {
        if (isFilter(event.target)) {
            return;
        }
        if (event.detail?.success === true) {
            touched = false;
            refusedIn = null;
        } else {
            refusedIn = event.target.closest('turbo-frame') ?? doc.documentElement;
        }
    });

    win.mspHasUnsavedWork = () => guardAsks(win)
        || (refusedIn?.isConnected === true && refusedIn.querySelector('form') !== null && refusedIn.closest(CLOSED) === null)
        || (touched && hasUnsavedField(doc));
}

function guardAsks(win) {
    const question = new win.Event('beforeunload', { cancelable: true });
    question[ASKED_ONLY] = true;

    return !win.dispatchEvent(question);
}

function hasUnsavedField(doc) {
    const formPage = doc.querySelector(FORM_PAGE) !== null;

    return [...doc.body.querySelectorAll('input:not([type="search"]), textarea, select')].some((field) => {
        // A form without a method is sent by a script: a typed form on a form page, elsewhere a filter
        const counts = methodOf(field.form) === 'post' || (formPage && !isFilter(field.form));

        return counts && field.closest(`${WIDGETS}, ${CLOSED}`) === null && (field.files?.length > 0 || isTouched(field));
    });
}

const methodOf = (form) => form?.getAttribute?.('method')?.toLowerCase();
const isFilter = (form) => methodOf(form) === 'get';
