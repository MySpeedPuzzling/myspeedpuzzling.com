// Would leaving this page lose something? (docs/features/mobile-apps/native-chrome.md "Me always opens the menu"). The Me
// tab goes back to its menu when the player left it for another tab - except over work that is not saved yet. The shells
// ask `window.mspHasUnsavedWork()` of Me's page in front as the player leaves the tab (MeTab.swift, MeTab.kt); a website
// without it answers nothing, which counts as no.
//
// Yes when
// - a page's own leave guard (its `beforeunload` listener: unsent results, a running upload, the competitor's round) would
//   ask before leaving. The question is a `beforeunload` event of ours, marked ASKED_ONLY: nothing is being left;
// - a field differs from what the server sent, and the player changed it: scripts fill fields too (a guessed time zone, a
//   date picker, a Live Component), so every field's value is noted when the player first touches the page with that field
//   on it - a form only scrolled or looked at does not count. A chosen file counts the same way;
// - the last save was refused (a 422 renders the typed values as the server's own).
// Not: a search, a filter (a GET form).

import { isTouched, WIDGETS } from './native_page_cache.js';

/** On our own `beforeunload`: a listener that takes the event as "the page is going" must not (data_import_reload_guard.js) */
export const ASKED_ONLY = 'mspAskedOnly';
export const SAVED_EVENT = 'msp:saved';
/** The server's mark of a page with a typed form, a chat or a live entry (base.html.twig native_keeps_page()) */
const FORM_PAGE = 'meta[name="msp-language"][data-keeps-page]';
// Both come before a value can change: a finger anywhere on the page, a field reached by the keyboard
const ACTIONS = ['pointerdown', 'focusin'];
const FIELDS = 'input:not([type="search"]):not([type="hidden"]), textarea, select';
// Closed without saving: given up by the player
const CLOSED = '.modal:not(.show)';

export function installNativeUnsavedWork(win = window) {
    const doc = win.document;
    // Field → its value before the player did anything, or as last saved
    let known = new WeakMap();
    // Where the last save was refused: a frame, or the page (<html>: the answer brings a new <body>)
    let refusedIn = null;

    // Only this form: something may be typed in another one
    const saved = (form) => form.querySelectorAll(FIELDS).forEach((field) => known.set(field, valueOf(field)));

    ACTIONS.forEach((name) => doc.addEventListener(name, () => {
        doc.body.querySelectorAll(FIELDS).forEach((field) => {
            if (!known.has(field)) {
                known.set(field, valueOf(field));
            }
        });
    }, { capture: true, passive: true }));
    doc.addEventListener('turbo:load', () => {
        known = new WeakMap();
        refusedIn = null;
    });
    doc.addEventListener('turbo:submit-end', (event) => {
        if (isFilter(event.target)) {
            return;
        }
        const place = event.target.closest('turbo-frame') ?? doc.documentElement;
        if (event.detail?.success !== true) {
            refusedIn = place;
            return;
        }
        saved(event.target);
        refusedIn = refusedIn === place ? null : refusedIn;
    });
    // A form a script saves by itself says so (settings_autosave_controller.js)
    doc.addEventListener(SAVED_EVENT, (event) => saved(event.target));

    win.mspHasUnsavedWork = () => guardAsks(win)
        || (refusedIn?.isConnected === true && refusedIn.querySelector('form') !== null && refusedIn.closest(CLOSED) === null)
        || hasUnsavedField(doc, known);
}

function guardAsks(win) {
    const question = new win.Event('beforeunload', { cancelable: true });
    question[ASKED_ONLY] = true;

    return !win.dispatchEvent(question);
}

function hasUnsavedField(doc, known) {
    const formPage = doc.querySelector(FORM_PAGE) !== null;

    return [...doc.body.querySelectorAll(FIELDS)].some((field) => {
        // A form without a method is sent by a script: a typed form on a form page, elsewhere a filter
        const counts = methodOf(field.form) === 'post' || (formPage && !isFilter(field.form));

        return counts && known.has(field) && known.get(field) !== valueOf(field)
            && (field.type === 'file' || isTouched(field))
            && field.closest(`${WIDGETS}, ${CLOSED}`) === null;
    });
}

function valueOf(field) {
    if (field.tagName === 'SELECT') {
        return [...field.options].filter((option) => option.selected).map((option) => option.value).join('\n');
    }
    if (field.type === 'file') {
        return field.files?.length ?? 0;
    }

    return field.type === 'checkbox' || field.type === 'radio' ? field.checked : field.value;
}

const methodOf = (form) => form?.getAttribute?.('method')?.toLowerCase();
const isFilter = (form) => methodOf(form) === 'get';
