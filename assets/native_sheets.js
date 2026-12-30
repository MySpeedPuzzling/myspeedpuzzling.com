/**
 * Bootstrap's windows as sheets, in the apps on a phone: a handle on top, a pull closes them, they come up from below and go
 * down again, and the page's dim comes and goes with them (docs/design-system/windows.md "The sheet in the apps").
 *
 * A window asks for it with `data-sheet` (a window from the server beside its `data-modal-size`, dynamic_modal_controller.js):
 * `look` - nothing to send in it, so no × either. Without the word a window is as before, the exceptions too. How it looks and
 * moves: _sheet.scss.
 */
import { PHONE, SheetPull, sheetHandle } from './sheet_pull.js';

// The one window whose content comes from the server: what it holds next may be a sheet
const SHARED = '#dynamic-modal-container';
const prepared = new WeakSet();

export function installNativeSheets(Modal, win = window) {
    const doc = win.document;
    const phone = win.matchMedia(PHONE);
    const isSheet = (modal) => phone.matches && modal.hasAttribute('data-sheet');
    // Bootstrap keeps the element of a window's dim and puts the same one into the page next time
    let leaving = [];
    const settle = () => {
        doc.body.classList.remove('sheet-coming');
        leaving.forEach((dim) => dim.classList.remove('is-leaving'));
        leaving = [];
    };

    doc.addEventListener('show.bs.modal', ({ target, defaultPrevented }) => {
        settle();

        if (defaultPrevented || !target.matches(`[data-sheet], ${SHARED}`)) {
            return;
        }

        prepare(target, Modal, () => isSheet(target) && target.classList.contains('show'), win);
        // Its dim comes together with it, not before it
        doc.body.classList.toggle('sheet-coming', isSheet(target));
    });

    doc.addEventListener('shown.bs.modal', () => doc.body.classList.remove('sheet-coming'));

    doc.addEventListener('hide.bs.modal', ({ target, defaultPrevented }) => {
        // Over another window the page stays dimmed
        if (!defaultPrevented && isSheet(target) && doc.querySelectorAll('.modal.show').length === 1) {
            leaving = [...doc.querySelectorAll('body > .modal-backdrop')];
            leaving.forEach((dim) => dim.classList.add('is-leaving'));
        }
    });

    doc.addEventListener('hidden.bs.modal', settle);
}

function prepare(modal, Modal, active, win) {
    const content = modal.querySelector(':scope > .modal-dialog > .modal-content');

    if (content === null || prepared.has(content)) {
        return;
    }

    prepared.add(content);

    // Back may bring a copy of the page that has one already
    if (content.querySelector(':scope > .sheet-handle') === null) {
        const handle = sheetHandle(win.document);

        if (handle !== null) {
            handle.setAttribute('data-bs-dismiss', 'modal');
            content.prepend(handle);
        }
    }

    // Android: a pull on the sheet never loads the page behind it again. Not on an ordinary window, which the shared one may be next
    const holdThePage = () => content.toggleAttribute('data-native-prevent-pull-to-refresh', modal.hasAttribute('data-sheet'));
    holdThePage();
    new win.MutationObserver(holdThePage).observe(modal, { attributes: true, attributeFilter: ['data-sheet'] });

    new SheetPull(content, {
        win,
        active,
        scroller: () => (modal.querySelector(':scope > .modal-dialog-scrollable') !== null && content.querySelector('.modal-body')) || modal,
        // Over another window or a player's card the page stays dark
        dim: () => (win.document.querySelectorAll('.modal.show').length === 1 && win.document.querySelector('.players-card-layer:not([hidden])') === null
            ? win.document.querySelector('body > .modal-backdrop') : null),
        // Bootstrap says nothing when the window stays
        close: () => {
            Modal.getOrCreateInstance(modal).hide();

            return !modal.classList.contains('show');
        },
    });
}
