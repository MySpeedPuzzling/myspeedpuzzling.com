/**
 * One dim from the list behind ⋯ to the window its line opens (docs/design-system/action-lists.md). The list's dim used to fade at
 * the tap and the window's came once its content was there: the page got light in between and dark again. So the list's stays, and
 * in the frame the window opens in the window's is there in full (`dim-stays`, _action-list.scss) and the list's is gone.
 *
 * It never stays without a window: an answer that brings none, a page in the window's place and the limit let it fade.
 */
import { afterClosing, LATEST_MS } from './after_closing.js';

const STAYS = 'dim-stays';
const DIM = 'body > .modal-backdrop';

let kept = null;

/**
 * @param {HTMLElement} shade the list's dim
 * @param {number} fades how long it takes to go when no window comes
 * @returns {boolean} false: a window is open already, it has its own dim
 */
export function keepDim(shade, fades) {
    if (document.querySelector('.modal.show') !== null) {
        return false;
    }

    dropKeptDim();

    const over = new AbortController();
    const { signal } = over;
    const mine = { drop() { over.abort(); clearTimeout(limit); shade.remove(); } };
    const fade = () => {
        over.abort();
        clearTimeout(limit);
        shade.setAttribute('data-closing', '');
        afterClosing(() => shade.remove(), fades);
    };
    const limit = setTimeout(fade, LATEST_MS);
    kept = mine;

    // It lies in the page beside the list: a second tap is no tap on the row around it, and has no list to close any more
    shade.addEventListener('click', (event) => {
        event.preventDefault();
        event.stopImmediatePropagation();
    }, { signal, capture: true });

    document.addEventListener('show.bs.modal', () => {
        document.body.classList.add(STAYS);
        // After everybody else who hears it: the dim must not start a movement of its own at the end (_sheet.scss `sheet-coming`)
        document.addEventListener('shown.bs.modal', () => queueMicrotask(() => document.body.classList.remove(STAYS)), { once: true });
        // Bootstrap puts its dim into the page in this same step, unless somebody stops the window
        queueMicrotask(() => {
            if (document.querySelector(DIM) === null) {
                document.body.classList.remove(STAYS);
                fade();
            } else {
                mine.drop();
            }
        });
    }, { signal });
    document.addEventListener('turbo:before-fetch-response', ({ detail }) => {
        if (String(detail?.fetchResponse?.contentType ?? '').startsWith('text/vnd.turbo-stream.html')) {
            fade();
        }
    }, { signal });
    document.addEventListener('turbo:frame-missing', fade, { signal });

    return true;
}

/** Before the page is kept for Back */
export function dropKeptDim() {
    kept?.drop();
    kept = null;
    document.body.classList.remove(STAYS);
}
