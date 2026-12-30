/**
 * The iOS app: a composer's field AND its button above the keyboard (docs/features/mobile-apps/keyboard.md "Composers
 * under the accessory bar"). WebKit scrolls only the caret's line above the keyboard and its floating accessory bar; on
 * a short pushed page (a result's comments, a question's answer) the rest of the field and Post / Save / Answer stayed
 * under the bar, and the page was too short to be scrolled there by hand. The decisions only - the controller
 * (native_keyboard_fields_controller.js) measures and scrolls.
 */

// The forms whose field and button belong together: the comment composer and its in-place edit, the answer composer,
// the ask / tip / edit form (classes the templates already carry: the web output stays byte-identical). Any other short
// form at the end of a page of its own gets the class `keyboard-keep` (the admin pages' second factor)
export const KEEP_FORMS = '.rc-composer, .qa-composer, .qa-form, .keyboard-keep';

// A web modal scrolls its own box (and iOS keeps its field in view there); scrolling the window would move the page
// behind it (keyboard.md "Fix"). The multiscan tray's own bottom sheets too ("Puzzle not found" with its catalogue
// search and quick add): fixed to the page's bottom like a modal sheet, not a Bootstrap modal (keyboard.md
// "The scanner's not-found sheet"), and the participants sheet's person on a phone
export const OWN_SCROLLER = '.modal, .multiscan-sheet, .sheet-person.is-modal';

// What stands on the keyboard by itself: a docked bar (_native-app.scss) and a conversation's message field
const STANDS_ITSELF = '[data-native-keyboard-dock], .conversation-input';

// Tom Select: its field and list are fitted together (native_keyboard_fields_controller.js `fit()`)
const PICKER = '.ts-wrapper';

const TEXT_INPUTS = ['text', 'search', 'email', 'url', 'tel', 'number', 'password'];

// Space kept between the button and the top of the accessory bar (what the visual viewport leaves, measured: it ends
// at the bar - keyboard.md)
export const MARGIN = 8;

// The visual viewport is this much shorter than the layout viewport: the keyboard is up
export const KEYBOARD_UP = 80;

export function isTextField(element) {
    return element.tagName === 'TEXTAREA'
        || (element.tagName === 'INPUT' && TEXT_INPUTS.includes((element.getAttribute('type') || 'text').toLowerCase()));
}

/** The open web modal a focused text field is typed in (a picker's field has its own care), else null */
export function sheetOfField(element) {
    if (!element || typeof element.closest !== 'function' || !isTextField(element) || element.closest(PICKER) !== null) {
        return null;
    }

    return element.closest(OWN_SCROLLER);
}

/**
 * How far to scroll a sheet's box so the field in it is in view: 0 when it is. Down (positive) when it ends under the
 * box, never past the field's top - with a field taller than the box its top wins; up (negative) when it starts above.
 *
 * @param {{top: number, bottom: number}} field
 * @param {{top: number, bottom: number}} box  the visible part of the scrolling box
 */
export function sheetDelta(field, box, margin = MARGIN) {
    const above = field.top - (box.top + margin);

    if (above < -0.5) {
        return Math.floor(above);
    }

    const below = field.bottom - (box.bottom - margin);

    return below > 0.5 ? Math.ceil(Math.min(below, above)) : 0;
}

/**
 * The box of a field with the room it asks for under it (`scroll-margin-bottom`): the results of a search, the sentence under a
 * field that is wrong (_window.scss)
 */
export function boxWithRoom(field) {
    const { top, bottom } = field.getBoundingClientRect();

    return { top, bottom: bottom + (parseFloat(getComputedStyle(field).scrollMarginBottom) || 0) };
}

/**
 * The box of a field with what is said under it: its help or, after a refusal, what is wrong with it (`aria-describedby`,
 * templates/form/_help.html.twig, _error.html.twig). The accessory bar cut that sentence in half
 */
export function boxWithWords(field) {
    const { top, bottom } = field.getBoundingClientRect();
    const ends = (field.getAttribute('aria-describedby') || '').split(/\s+/)
        .map((id) => (id === '' ? null : field.ownerDocument.getElementById(id))?.getBoundingClientRect())
        .filter((words) => words && words.bottom > words.top)
        .map((words) => words.bottom);

    return { top, bottom: Math.max(bottom, ...ends) };
}

/**
 * The focused field of a kept form: {field, submit} (submit = the form's first visible submit button, or null), else
 * null. In any other form a field is kept too, by itself. A text of several lines: WebKit brings up only the caret's line,
 * the field's lower edge stayed under the accessory bar ("Additional info" of a result). A field of one line: WebKit brings
 * it up unless the page ends too early (`onlyAtPageEnd`), and then only is it moved here
 */
export function keptFieldOf(element) {
    if (!element || typeof element.closest !== 'function') {
        return null;
    }

    if (!isTextField(element) || element.closest(OWN_SCROLLER) !== null) {
        return null;
    }

    const form = element.closest(KEEP_FORMS);

    if (form === null) {
        // A picker's field has its own care, and the page behind a <dialog> is not what holds its field
        if (element.closest(`${STANDS_ITSELF}, ${PICKER}, dialog`) !== null) {
            return null;
        }

        return { field: element, submit: null, onlyAtPageEnd: element.tagName !== 'TEXTAREA' };
    }

    const submit = [...form.querySelectorAll('button[type="submit"], input[type="submit"]')]
        .find((button) => !button.hidden && button.closest('[hidden], .d-none') === null) ?? null;

    return { field: element, submit };
}

/**
 * How far to scroll the page down so the field and its button end above the keyboard: 0 when they already do. The
 * field's top never goes above the top of what is left - with a field taller than the room, its top wins (WebKit keeps
 * the caret in view itself).
 *
 * @param {{top: number, bottom: number}} field  the field's box (client coordinates)
 * @param {null|{top: number, bottom: number}} submit  the button's box, null without one
 * @param {number} visibleTop  the visual viewport's top (client coordinates: visualViewport.offsetTop)
 * @param {number} visibleBottom  its bottom (offsetTop + height)
 */
export function keepDelta(field, submit, visibleTop, visibleBottom, margin = MARGIN) {
    const bottom = Math.max(field.bottom, submit ? submit.bottom : field.bottom);
    const overflow = bottom - (visibleBottom - margin);

    if (overflow <= 0.5) {
        return 0;
    }

    const room = field.top - (visibleTop + margin);

    if (room <= 0.5) {
        return 0;
    }

    return Math.ceil(Math.min(overflow, room));
}

/**
 * Where the visible part starts, in the client coordinates `getBoundingClientRect()` uses. Not `visualViewport.offsetTop`
 * alone: once iOS has panned the page for the keyboard, WKWebView's boxes are measured from the window's scroll, which
 * already is the visual viewport's top (`scrollY === pageTop`) - while `offsetTop` still says how far it was panned. Added
 * on top, the composer counted as visible 246 px under the accessory bar (simulator, iOS 27.2: offsetTop 246, the field
 * 80 px under the bar, "nothing to do") - keyboard.md "After Post". Where boxes are measured from the layout viewport
 * (`pageTop = scrollY + offsetTop`) this is `offsetTop` again. Never above the window: right after a scroll of ours a busy phone
 * still told the old `pageTop`, and the next look scrolled the same way a second time (175 px, simulator).
 *
 * @param {{offsetTop: number, pageTop?: number}} viewport  window.visualViewport
 * @param {number} scrollY  window.scrollY
 */
export function visibleClientTop(viewport, scrollY) {
    if (typeof viewport.pageTop === 'number' && Number.isFinite(viewport.pageTop) && Number.isFinite(scrollY)) {
        return Math.max(0, viewport.pageTop - scrollY);
    }

    return viewport.offsetTop;
}

/**
 * How much of the page's room (native_keyboard_fields_controller.js `ensureRoom()`) is needed for the page to stand where it
 * is: 0 = it can go and nothing moves.
 *
 * @param {number} pageHeight  the page's height with the room
 * @param {number} roomHeight  the room's
 */
export function roomInUse(scrollY, layoutHeight, pageHeight, roomHeight) {
    return Math.max(0, Math.ceil(scrollY + layoutHeight - Math.max(layoutHeight, pageHeight - roomHeight)));
}

/** How much of the layout viewport the keyboard covers (0 = down): the visual viewport's height against the tallest */
export function keyboardOverlap(layoutHeight, visualHeight) {
    const overlap = Math.round(layoutHeight - visualHeight);

    return overlap >= KEYBOARD_UP ? overlap : 0;
}

/**
 * How high a list may be so that it ends inside a row and not at its edge: with half of the next one looking out, everybody sees
 * that it goes on. Only as much lower as that takes, the first row stays whole, and a list that fits is left alone.
 *
 * @param {number} room  as high as it may be at most
 * @param {{top: number, bottom: number, last: boolean}[]} rows  from the list's own top; `last` = "Add as a new …", whose words
 *     are seen even when its end is not
 */
export function listEnd(room, rows) {
    const at = rows.findIndex((row) => row.bottom > room);

    if (at < 1 || (at === rows.length - 1 && rows[at].last)) {
        return room;
    }

    const seen = (room - rows[at].top) / (rows[at].bottom - rows[at].top);
    const middle = (row) => Math.floor((row.top + row.bottom) / 2);

    if (seen > 0.75) {
        return middle(rows[at]);
    }

    return seen < 0.2 && at > 1 ? middle(rows[at - 1]) : room;
}
