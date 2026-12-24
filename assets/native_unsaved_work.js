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
/** A script saved these fields itself (settings_autosave_controller.js) or guessed a value (the profile's time zone, country) */
export const SETTLED_EVENT = 'msp:settled';
/** The server's mark of a page with a typed form, a chat or a live entry (base.html.twig native_keeps_page()) */
const FORM_PAGE = 'meta[name="msp-language"][data-keeps-page]';
// Both come before a value can change: a finger anywhere on the page, a field reached by the keyboard
const ACTIONS = ['pointerdown', 'focusin'];
const FIELDS = 'input:not([type="search"]):not([type="hidden"]), textarea, select';
// Closed without saving: given up by the player
const CLOSED = '.modal:not(.show, dialog[open])';

export function installNativeUnsavedWork(win = window) {
    const doc = win.document;
    // Field → its value before the player did anything, or as last saved
    let known = new WeakMap();
    // The form whose last save was refused and where: a frame, or the page (<html>: the answer brings a new <body>)
    let refused = null;

    // Only these fields: something may be typed in another form
    const settled = (part) => part.querySelectorAll(FIELDS).forEach((field) => known.set(field, valueOf(field)));

    ACTIONS.forEach((name) => doc.addEventListener(name, () => {
        doc.body.querySelectorAll(FIELDS).forEach((field) => {
            if (!known.has(field)) {
                known.set(field, valueOf(field));
            }
        });
    }, { capture: true, passive: true }));
    doc.addEventListener('turbo:load', () => {
        known = new WeakMap();
        refused = null;
    });
    doc.addEventListener('turbo:submit-end', (event) => {
        // A form gone from the page meanwhile: Turbo tells <html>
        if (event.target.tagName !== 'FORM' || isFilter(event.target)) {
            return;
        }
        // The answer brings the form anew: told by its name, not by its element
        const form = event.target.id || event.target.getAttribute('action');
        if (event.detail?.success !== true) {
            refused = { form, place: event.target.closest('turbo-frame') ?? doc.documentElement };
            return;
        }
        settled(event.target);
        refused = refused?.form === form ? null : refused;
    });
    doc.addEventListener(SETTLED_EVENT, (event) => settled(event.target));

    win.mspHasUnsavedWork = () => guardAsks(win)
        || (refused !== null && refused.place.isConnected && refused.place.querySelector('form') !== null && refused.place.closest(CLOSED) === null)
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
