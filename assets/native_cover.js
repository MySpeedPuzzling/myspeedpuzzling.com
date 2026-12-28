/**
 * What the page has open over itself, in the one word the apps need for their bars (`cover` of the bridge component
 * `overlay`, docs/features/mobile-apps/native-chrome.md "The bars and an open window"):
 *
 * - `card`: comes from the bottom over the whole width. The app takes its bottom bar away and darkens the top one
 * - `question`: a small window in the middle. The app only darkens its bars
 * - `null`: nothing that dims the page. A photo at its full size is no window: it keeps its own black as it was
 *
 * A question over a card is still a card: the bottom bar must not come back under it.
 *
 * It says what is on its way, not what has arrived: a window that leaves counts no more from its first frame on.
 */
import { DIM_AS_BEFORE } from './native_window_dim.js';

// <html> of an app that darkens its bars itself (NativeCoveredBars: the name `bars` in its user agent, and the switch)
export const APP_COVERS_BARS = 'native-cover';
// <html> while the app's bars are away with a sheet, and while a sheet opened without an answer of the app (native_bars.js)
export const BARS_AWAY = 'bars-away';
export const BARS_STAY = 'bars-stay';
// A window that is no Bootstrap one opened or closed (the scanner's sheets, the organisers' ⋯)
export const COVER_CHANGED = 'msp:cover-changed';

// Every window from the bottom, word for word what the style sheets hand to the mixin `sheet-behind-the-menu`, with the
// width up to which it is one: BottomSheetEdgeTest compares the two. `leaving`: still seen, already on its way out
export const CARDS = [
    { open: '.modal.show > .modal-dialog:not(.modal-question)', upTo: '575.98px' },
    { open: '.filter-sheet.offcanvas:is(.showing, .show:not(.hiding))' },
    { open: '.filter-sheet.offcanvas-lg:is(.showing, .show:not(.hiding))', upTo: '991.98px' },
    { open: '.action-list[popover]:not([data-closing])' },
    { open: '.multiscan-sheet:not(.d-none)', upTo: '767.98px' },
    { open: '.ev-menu-layer.is-sheet:not([hidden])' },
    { open: '.players-card-layer.is-sheet:not([hidden])', leaving: '.is-leaving' },
];
// The same window in a <dialog>
const DIALOG_CARD = { open: 'dialog.modal[open] > .modal-dialog:not(.modal-question)', upTo: '575.98px' };
// Whatever else dims the page: in the middle of it
const QUESTIONS = '.modal.show, dialog.modal[open], dialog.question[open], .multiscan-sheet:not(.d-none)';

/** @param {Element} [coming] a Bootstrap window that begins to open: its dim comes first, the class `show` only after it */
export function coverOf(doc = document, coming = undefined) {
    const { classList } = doc.documentElement;

    // The pages of online events keep their bars and strips until March 2027 (native_window_dim.js)
    if (classList.contains(DIM_AS_BEFORE) || classList.contains(BARS_STAY)) {
        return null;
    }

    const fits = (upTo) => upTo === undefined || doc.defaultView.matchMedia(`(max-width: ${upTo})`).matches;
    const isCard = ({ open, upTo, leaving }) => fits(upTo)
        && [...doc.querySelectorAll(open)].some((element) => leaving === undefined || !element.matches(leaving));

    if ([...CARDS, DIALOG_CARD].some(isCard) || (coming && fits(CARDS[0].upTo) && !isQuestion(coming))) {
        return 'card';
    }

    return coming || doc.querySelector(QUESTIONS) !== null ? 'question' : null;
}

const isQuestion = (modal) => modal.querySelector('.modal-dialog')?.matches('.modal-question') === true;
