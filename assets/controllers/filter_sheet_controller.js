import { Controller } from '@hotwired/stimulus';
import { Modal, Offcanvas } from 'bootstrap';
import { getComponent } from '@symfony/ux-live-component';
import { CLOSE_DISTANCE, FLICK_MIN, SheetDim, isFlick, slideOf } from '../sheet_pull.js';

// Where `.offcanvas-lg` is no sheet any more
const WIDE = '(min-width: 992px)';
const PANEL_GAP = 8;
// So much (px) of the first filter that no longer fits is seen at the panel's lower edge
const PEEK = 30;
// What the site's header covers while a page is scrolled, and a little air
const HEADER_ROOM = 140;

// Which filter a pill of the row is about: several chosen values of one are pills with the same key
const pillKey = (pill) => (pill.matches('[data-filter-opens]') ? pill : pill.querySelector('[data-filter-opens]'))?.dataset.filterOpens ?? pill.id;

const dropEmptyStyle = (element) => {
    if (element.getAttribute('style') === '') {
        element.removeAttribute('style');
    }
};

/**
 * Undoes Bootstrap's ScrollBarHelper.hide() (body overflow hidden, the scrollbar's width as padding on the body and the
 * fixed bars) the way its reset() does: each style back from the `data-bs-*` copy it kept. Not while a modal or another
 * sheet still holds the lock.
 */
function releaseScrollLock(except) {
    if ([...document.querySelectorAll('.modal.show, .offcanvas.show, .offcanvas-lg.show')].some((element) => element !== except)) {
        return;
    }

    [['data-bs-overflow', 'overflow'], ['data-bs-padding-right', 'padding-right'], ['data-bs-margin-right', 'margin-right']].forEach(([attribute, property]) => {
        document.querySelectorAll(`[${attribute}]`).forEach((element) => {
            const value = element.getAttribute(attribute);

            if (value === null || value === '') {
                element.style.removeProperty(property);
            } else {
                element.style.setProperty(property, value);
            }

            element.removeAttribute(attribute);
        });
    });
}

/**
 * The filters above a list (templates/filters/_bar + _sheet.html.twig, docs/design-system/filters.md): one element holds
 * every filter once. "Filters" opens all of them, a pill (`data-filter-opens`) only its own part (`data-filter-part`).
 *
 * As a sheet from the bottom (below `lg`, in the apps at every width) it is Bootstrap's Offcanvas:
 *
 * - ×, "Show N puzzles", Escape, the backdrop, a pull down on the handle and - where the browser has one - the Android back
 *   gesture (CloseWatcher, no history entry) close it. Focus goes into the sheet (Bootstrap's focus trap) and back to what
 *   opened it; `aria-expanded` follows. The focus ring there shows only when the sheet was used from the keyboard: after a
 *   tap, a pull or Android Back the button gets `is-quiet-focus` (_filters.scss) until the next key or blur. No keyboard
 *   comes up by itself.
 * - Bootstrap locks the page's scroll with the scrollbar's width as padding (no jump). Leaving the page while it is open
 *   disposes it without the animated hide and releases the lock at once (disposeSheet()).
 * - The live component re-renders under an open sheet with every change: Live keeps what JavaScript changed on its
 *   elements (Bootstrap's classes and attributes) and the backdrop it added, so the sheet stays open and "Show N"
 *   counts along. Bootstrap's own `.offcanvas-backdrop` tells native_page_cache.js not to keep the page while it is
 *   open - Back never shows it open.
 *
 * On a computer (from `lg`, web) the same element is a small panel under the pill (`is-panel-open`), without Bootstrap: no
 * backdrop, no scroll lock. A picker opened from its own pill has the cursor at once. Escape, a click outside, the pill
 * again and focus going elsewhere close it. The panel hangs under its pill, so the pills keep their places while one is open;
 * what was chosen moves to the front once it is closed.
 *
 * A pill's × or "Clear all" empties a filter on the server; the TomSelect pickers sit in data-live-ignore and would keep
 * showing the old pick - after every render a picker whose <select> Live emptied is cleared too (silently: no change
 * event, no second request).
 */
export default class extends Controller {
    static targets = ['sheet', 'bar', 'title', 'handle'];

    // Not connect(): a list with nothing to filter, or whose filters are for members, has a row without a sheet, and a Live
    // render can bring the sheet later (another tab of a puzzle's times)
    sheetTargetConnected(sheet) {
        this.sheet = sheet;
        this.offcanvas = Offcanvas.getOrCreateInstance(this.sheet);
        this.allTitle = this.titleTarget.textContent;
        this.wide = window.matchMedia(WIDE);
        this.closeWatcher = null;
        this.drag = null;
        this.dim = new SheetDim(() => document.querySelector('.offcanvas-backdrop'));
        this.component = null;
        this.lastInput = 'pointer';
        // The pill that opened it: its key, '' for "Filters", null while closed. Never the element - a render replaces it
        this.opener = null;
        // Which one of several with the same key (two difficulties chosen are two pills): its id
        this.openerPill = null;
        this.quiet = null;
        // A × or "Clear all" was pressed: with it gone the focus would fall out of the page
        this.pressedInRow = false;
        // The keys of the row's pills in the order the panel found them, null while the row may order itself
        this.places = null;
        this.chosen = this.chosenPills();

        this.sheet.addEventListener('show.bs.offcanvas', this.onShow);
        this.sheet.addEventListener('hidden.bs.offcanvas', this.onHidden);
        this.sheet.addEventListener('pointerdown', this.onSheetPointer, true);
        this.sheet.addEventListener('keydown', this.onSheetKey, true);
        this.sheet.addEventListener('focusin', this.onSheetFocus);
        this.wide.addEventListener('change', this.onWidth);
        this.element.addEventListener('click', this.onPress, true);
        window.visualViewport?.addEventListener('resize', this.onViewport);
        window.visualViewport?.addEventListener('scroll', this.onViewport);

        if (this.hasHandleTarget) {
            this.handleTarget.addEventListener('pointerdown', this.onDown);
        }

        this.watchRenders();
    }

    sheetTargetDisconnected() {
        this.sheet.removeEventListener('show.bs.offcanvas', this.onShow);
        this.sheet.removeEventListener('hidden.bs.offcanvas', this.onHidden);
        this.sheet.removeEventListener('pointerdown', this.onSheetPointer, true);
        this.sheet.removeEventListener('keydown', this.onSheetKey, true);
        this.sheet.removeEventListener('focusin', this.onSheetFocus);
        this.wide.removeEventListener('change', this.onWidth);
        this.element.removeEventListener('click', this.onPress, true);
        window.visualViewport?.removeEventListener('resize', this.onViewport);
        window.visualViewport?.removeEventListener('scroll', this.onViewport);
        window.clearTimeout(this.revealTimer);

        if (this.hasHandleTarget) {
            this.handleTarget.removeEventListener('pointerdown', this.onDown);
        }

        this.closePanel(false);
        document.removeEventListener('click', this.freePlaces);
        this.quietFocusOff();
        this.endDrag();
        this.dim.clear();
        this.unwatchClose();
        this.component?.off('render:finished', this.onRendered);
        this.component = null;

        this.disposeSheet();
    }

    /**
     * Left while the sheet is open (a Turbo visit swaps the body): no animated hide() - Bootstrap 5.2 runs its end
     * after the transition on an instance dispose() has emptied (a TypeError the apps' error beacon reported, and the
     * scroll lock stayed). dispose() takes the backdrop and the focus trap away at once; the scroll lock is undone here.
     * A transition still running (showing / hiding) ends first - its own callback must find the instance alive.
     */
    disposeSheet() {
        const offcanvas = this.offcanvas;
        const sheet = this.sheet;
        this.offcanvas = null;

        if (!offcanvas) {
            return;
        }

        const locked = sheet.classList.contains('show') || sheet.classList.contains('showing') || sheet.classList.contains('hiding');
        const finish = () => {
            offcanvas.dispose();

            if (locked) {
                releaseScrollLock(sheet);
            }
        };

        if (sheet.classList.contains('showing')) {
            sheet.addEventListener('shown.bs.offcanvas', finish, { once: true });
        } else if (sheet.classList.contains('hiding')) {
            sheet.addEventListener('hidden.bs.offcanvas', finish, { once: true });
        } else {
            finish();
        }
    }

    open(event) {
        // A render took the sheet away and the pill is still there: nothing to open
        if (!this.hasSheetTarget) {
            return;
        }

        event.preventDefault();
        // A click from Enter / Space carries detail 0, a tap or a mouse click 1 or more
        this.lastInput = event.detail === 0 ? 'keyboard' : 'pointer';

        const key = event.currentTarget.dataset.filterOpens ?? '';
        const before = this.openerPill === null ? null : document.getElementById(this.openerPill);
        const pill = event.currentTarget.closest('.filter-pill');
        this.openerPill = pill?.id ?? null;

        if (this.isSheet()) {
            this.opener = key;
            this.showPart(key);
            this.offcanvas?.show();

            return;
        }

        // Two own fields that filter are two pills of one part: from one to the other the panel moves
        if (this.opener === key && (before === null || before === pill)) {
            this.closePanel();

            return;
        }

        // A button in a menu that closes with the press: the panel hangs under what opened the menu
        const under = event.currentTarget.dataset.filterUnder;
        this.openPanel(key, (under && this.element.querySelector(under)) || event.currentTarget);
    }

    close(event) {
        event?.preventDefault();

        if (this.isSheet()) {
            this.offcanvas?.hide();
        } else {
            this.closePanel();
        }
    }

    /**
     * The sheet is a form (the filters are the page's address) and it was sent: it closes, the next page comes
     */
    sent() {
        if (this.isSheet()) {
            this.offcanvas?.hide();
        } else {
            this.closePanel(false);
        }
    }

    /**
     * A choice under one pill needs no second tap: it sends the form. With every filter open it waits for the button
     */
    sendAlone(event) {
        // The search box of a picker is no field of the form
        if (!event.target.name) {
            return;
        }

        if (this.sheet.classList.contains('is-one-part') && event.target.closest('[data-filter-waits]') === null) {
            event.currentTarget.requestSubmit();
        }
    }

    /**
     * The browser refuses a number: it can point at the field only where it is seen, so its line opens
     */
    showInvalid(event) {
        const part = event.target.closest('[data-filter-part]');

        if (part === null || event.target.offsetParent !== null) {
            return;
        }

        if (this.sheet.classList.contains('is-one-part') && !part.classList.contains('is-only')) {
            this.showPart('');
        }

        part.querySelector(':scope > .filter-line')?.setAttribute('aria-expanded', 'true');
    }

    /**
     * A line that opens a window (members only): a window lies under the sheet, so the sheet closes first
     */
    openWindow(event) {
        const selector = event.currentTarget.dataset.bsTarget;
        const show = () => {
            const element = document.querySelector(selector);

            if (element !== null) {
                Modal.getOrCreateInstance(element).show(this.openerElement('') ?? undefined);
            }
        };

        if (this.isSheet()) {
            this.sheet.addEventListener('hidden.bs.offcanvas', show, { once: true });
            this.offcanvas?.hide();
        } else {
            this.closePanel();
            show();
        }
    }

    /**
     * A long filter's line opens its picker under it
     */
    toggleLine(event) {
        const line = event.currentTarget;
        const open = line.getAttribute('aria-expanded') !== 'true';

        line.setAttribute('aria-expanded', open ? 'true' : 'false');

        if (open) {
            this.load(line.parentElement);
        }

        if (open && !this.isSheet()) {
            this.focusPicker(line.parentElement);
        }
    }

    // ---- One part or all of them ----

    showPart(key) {
        let only = null;

        this.parts().forEach((part) => {
            const mine = key !== '' && part.dataset.filterPart === key;
            part.classList.toggle('is-only', mine);
            only = mine ? part : only;
        });

        this.sheet.querySelectorAll('.filter-line[aria-expanded]').forEach((line) => line.setAttribute('aria-expanded', 'false'));
        this.sheet.classList.toggle('is-one-part', only !== null);
        this.titleTarget.textContent = only === null ? this.allTitle : only.dataset.filterName;
        this.bodyElement().scrollTop = 0;
        this.load(only);

        return only;
    }

    /**
     * A part whose choices cost a question to the server (own fields) has a button that asks for them, pressed when it opens
     */
    load(part) {
        part?.querySelector('[data-filter-loads]')?.click();
    }

    parts() {
        return [...this.sheet.querySelectorAll('[data-filter-part]')];
    }

    bodyElement() {
        return this.sheet.querySelector('.filter-sheet-body');
    }

    focusPicker(part) {
        const select = part?.querySelector('select');

        if (!select?.tomselect) {
            return false;
        }

        select.tomselect.focus();

        return true;
    }

    // ---- The panel under a pill (a computer) ----

    openPanel(key, pill) {
        const only = this.showPart(key);
        const sheet = this.sheet;
        const box = (pill.closest('.filter-pill') ?? pill).getBoundingClientRect();

        this.opener = key;
        this.places ??= [...new Set(this.pills().map(pillKey))];
        sheet.classList.add('is-panel-open');
        sheet.setAttribute('role', 'dialog');
        // As high as the screen below the pill, but never less than a few filters: then the page moves up (intoView())
        sheet.style.setProperty('--filter-panel-room', `${Math.max(320, Math.round(window.innerHeight - box.bottom - PANEL_GAP * 3))}px`);
        this.letTheNextPeek(sheet);
        this.hang(box);
        this.syncExpanded();

        document.addEventListener('pointerdown', this.onOutside, true);
        document.addEventListener('focusin', this.onOutside);
        document.addEventListener('keydown', this.onEscape);

        if (!this.focusPicker(only)) {
            sheet.focus({ preventScroll: true });
        }

        this.intoView(sheet, box);
    }

    // More filters than fit: the lower edge goes through one of them, never between two, so it is seen that more follow
    letTheNextPeek(sheet) {
        const body = this.bodyElement();

        if (!body || body.scrollHeight <= body.clientHeight + 1) {
            return;
        }

        const edge = body.getBoundingClientRect().bottom;
        const cuts = [...body.querySelectorAll('.filter-part-name, .filter-line, .form-option-label, .form-control')]
            .map((row) => row.getBoundingClientRect())
            .filter((row) => row.height > 0)
            .map((row) => row.top + Math.min(row.height, PEEK))
            .filter((cut) => cut <= edge);

        if (cuts.length > 0) {
            sheet.style.setProperty('--filter-panel-room', `${Math.floor(sheet.offsetHeight - (edge - Math.max(...cuts)))}px`);
        }
    }

    // The panel under its pill
    hang(box) {
        const place = this.element.getBoundingClientRect();
        this.sheet.style.top = `${Math.round(box.bottom - place.top + PANEL_GAP)}px`;
        this.sheet.style.left = `${Math.round(Math.max(0, Math.min(box.left - place.left, place.width - this.sheet.offsetWidth)))}px`;
    }

    pills() {
        return this.hasBarTarget ? [...this.barTarget.querySelectorAll(':scope > .filter-pill')] : [];
    }

    /**
     * The row was drawn again under an open panel, what was chosen first: every pill goes back to its place, and the panel
     * after its pill where a longer name moved it to the next line
     */
    keepPlaces() {
        if (this.places === null || this.opener === null) {
            return;
        }

        const last = this.places.length;

        [...this.barTarget.children].forEach((child) => {
            const place = child.matches('.filter-pill') ? this.places.indexOf(pillKey(child)) : -1;
            child.style.order = place === -1 ? last : place;
        });

        const pill = this.openerElement(this.opener)?.closest('.filter-pill');

        if (pill && pillKey(pill) === this.opener && this.sheet.classList.contains('is-panel-open')) {
            this.hang(pill.getBoundingClientRect());
        }
    }

    freePlaces = () => {
        document.removeEventListener('click', this.freePlaces);

        if (this.opener !== null) {
            return;
        }

        this.places = null;

        if (this.hasBarTarget) {
            [...this.barTarget.children].forEach((child) => {
                child.style.removeProperty('order');
                dropEmptyStyle(child);
            });
        }
    };

    // Filters low on the screen (under a profile's head): as far up as the panel needs, its pill never under the header
    intoView(sheet, pill) {
        const missing = Math.ceil(sheet.getBoundingClientRect().bottom + PANEL_GAP * 2 - window.innerHeight);
        const top = Math.min(missing, Math.floor(pill.top - HEADER_ROOM));

        if (top > 0) {
            window.scrollBy({ top, behavior: window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth' });
        }
    }

    closePanel(focus = true, pressed = false) {
        const sheet = this.sheet;

        if (!sheet.classList.contains('is-panel-open')) {
            return;
        }

        const key = this.opener;
        this.opener = null;
        document.removeEventListener('pointerdown', this.onOutside, true);
        document.removeEventListener('focusin', this.onOutside);
        document.removeEventListener('keydown', this.onEscape);
        sheet.classList.remove('is-panel-open');
        sheet.removeAttribute('role');
        sheet.style.removeProperty('--filter-panel-room');
        sheet.style.removeProperty('top');
        sheet.style.removeProperty('left');
        dropEmptyStyle(sheet);
        this.syncExpanded();

        if (pressed) {
            // Closed by a press on something: nothing may move away under the finger before it is a click
            document.addEventListener('click', this.freePlaces);
        } else {
            this.freePlaces();
        }

        if (focus) {
            this.focusOpener(key);
        }
    }

    onOutside = (event) => {
        const target = event.target;

        if (!(target instanceof Element) || this.sheet.contains(target)) {
            return;
        }

        // The calendar of a date field in the panel lies on the page's body
        if (target.closest('.flatpickr-calendar') !== null) {
            return;
        }

        // A pill with a part of its own: its click closes the panel or moves it there. Any other tap in the row (a yes or no
        // pill, a ×, "Clear all") changes the list, so it closes the panel like a tap beside it
        if (this.hasBarTarget && this.barTarget.contains(target) && target.closest('[data-filter-opens]') !== null) {
            return;
        }

        this.closePanel(false, event.type === 'pointerdown');
    };

    onEscape = (event) => {
        if (event.key === 'Escape' && !event.defaultPrevented) {
            this.lastInput = 'keyboard';
            this.closePanel();
        }
    };

    // The window got narrow under an open panel, or wide under an open sheet (Bootstrap closes that one itself)
    onWidth = () => {
        this.closePanel(false);
    };

    // ---- What opened it ----

    openerElement(key) {
        if (key === null || !this.hasBarTarget) {
            return null;
        }

        const openers = [...this.barTarget.querySelectorAll('[data-filter-opens]:not([hidden])')];

        const same = openers.filter((element) => element.dataset.filterOpens === key);

        return same.find((element) => element.closest('.filter-pill')?.id === this.openerPill) ?? same[0] ?? openers[0] ?? null;
    }

    focusOpener(key) {
        const element = this.openerElement(key);

        if (element === null || element.offsetParent === null) {
            return;
        }

        if (this.lastInput !== 'keyboard') {
            this.quietFocusOn(element);
        }

        element.focus({ preventScroll: true });
    }

    syncExpanded() {
        if (!this.hasBarTarget) {
            return;
        }

        this.barTarget.querySelectorAll('[data-filter-opens]').forEach((element) => {
            element.setAttribute('aria-expanded', element.dataset.filterOpens === this.opener ? 'true' : 'false');
        });
    }

    chosenPills() {
        return this.hasBarTarget ? [...this.barTarget.querySelectorAll('.filter-pill--chosen, .filter-pill[aria-pressed="true"]')].map((pill) => pill.id).join(' ') : '';
    }

    onShow = () => {
        this.syncExpanded();
        this.watchClose();
    };

    onHidden = () => {
        const key = this.opener;
        this.opener = null;
        this.endDrag();
        this.unwatchClose();
        this.fitAboveKeyboard();
        this.syncExpanded();
        this.focusOpener(key);
    };

    onPress = (event) => {
        const button = event.target instanceof Element ? event.target.closest('.filter-pill-remove, .filter-clear') : null;

        if (button !== null) {
            this.pressedInRow = true;
            this.lastInput = event.detail === 0 ? 'keyboard' : 'pointer';
        }
    };

    onSheetPointer = () => {
        this.lastInput = 'pointer';
    };

    // Moving around by keys (Tab, Escape, Enter / Space on a control) - typing a brand's name on a phone is not
    onSheetKey = (event) => {
        const typing = event.target instanceof Element && event.target.matches('input[type="text"], input[type="search"], input:not([type]), textarea');

        if (['Tab', 'Escape'].includes(event.key) || (!typing && ['Enter', ' '].includes(event.key))) {
            this.lastInput = 'keyboard';
        }
    };

    // ---- The on-screen keyboard over the sheet (a picker's search) ----
    //
    // A phone's keyboard covers the lower half of the sheet: a picker low in it (event, my list) would open its options
    // under the keyboard. The focused picker is scrolled towards the top of the sheet's body, so its options open into
    // the space above the keyboard. Where the browser reports the keyboard through the visual viewport (Safari, Chrome)
    // the sheet also stands on top of it (`--filter-sheet-keyboard`), is no taller than what is left
    // (`--filter-sheet-viewport`), its foot steps aside and its body gets room below the last picker (`is-typing`).
    // The apps' iOS web view reports nothing and pans the page to the focused field itself (walked on iOS 26.1) - no
    // room is added there, or its pan would carry the sheet's top under the bar.

    onSheetFocus = (event) => {
        const picker = event.target instanceof Element ? event.target.closest('.ts-wrapper') : null;

        if (picker === null || !this.isSheet() || !window.matchMedia('(pointer: coarse)').matches) {
            return;
        }

        window.clearTimeout(this.revealTimer);
        // Once now, once the keyboard has slid in (and the browser has panned)
        this.revealPicker(picker);
        this.revealTimer = window.setTimeout(() => this.revealPicker(picker), 350);
    };

    onViewport = () => {
        this.fitAboveKeyboard();

        const active = document.activeElement;
        const picker = active instanceof Element ? active.closest('.ts-wrapper') : null;
        if (picker !== null && this.sheet.contains(picker) && this.isSheet()) {
            this.revealPicker(picker);
        }
    };

    fitAboveKeyboard() {
        const sheet = this.sheet;
        const viewport = window.visualViewport;
        const open = sheet.classList.contains('show') && this.isSheet();
        const inset = open && viewport ? Math.max(0, Math.round(window.innerHeight - viewport.height - viewport.offsetTop)) : 0;
        const keyboard = inset > 80;

        sheet.classList.toggle('is-typing', keyboard);

        if (keyboard) {
            sheet.style.setProperty('--filter-sheet-keyboard', `${inset}px`);
            sheet.style.setProperty('--filter-sheet-viewport', `${Math.round(viewport.height)}px`);
        } else {
            sheet.style.removeProperty('--filter-sheet-keyboard');
            sheet.style.removeProperty('--filter-sheet-viewport');
        }

        dropEmptyStyle(sheet);
    }

    revealPicker(picker) {
        const body = picker.closest('.filter-sheet-body');

        if (body === null) {
            return;
        }

        const offset = picker.getBoundingClientRect().top - body.getBoundingClientRect().top;
        if (Math.abs(offset - 8) > 2) {
            body.scrollTo({ top: Math.max(0, body.scrollTop + offset - 8) });
        }
    }

    quietFocusOn(element) {
        this.quietFocusOff();
        this.quiet = element;
        element.classList.add('is-quiet-focus');
        element.addEventListener('keydown', this.quietFocusOff);
        element.addEventListener('blur', this.quietFocusOff);
    }

    quietFocusOff = () => {
        const element = this.quiet;
        this.quiet = null;
        element?.classList.remove('is-quiet-focus');
        element?.removeEventListener('keydown', this.quietFocusOff);
        element?.removeEventListener('blur', this.quietFocusOff);
    };

    async watchRenders() {
        const root = this.element.closest('[data-controller~="live"]');

        if (root === null) {
            return;
        }

        try {
            const component = await getComponent(root);

            if (this.offcanvas === null) {
                return;
            }

            this.component = component;
            this.component.on('render:finished', this.onRendered);
            this.markAny();
        } catch {
            // Without the component there is no re-render to follow
        }
    }

    /**
     * "All" / "Any" of a filter whose empty value is null: Live compares it with the radio's '' and takes the mark away.
     * Not where another one is marked: tapped while an earlier answer was on its way, it goes out with the next request
     */
    markAny() {
        this.sheet.querySelectorAll('input[type="radio"][value=""]').forEach((radio) => {
            const marked = this.sheet.querySelector(`input[type="radio"][name="${CSS.escape(radio.name)}"]:checked`);

            if (radio.defaultChecked && marked === null) {
                radio.checked = true;
            }
        });
    }

    onRendered = () => {
        this.sheet.querySelectorAll('select.tomselected').forEach((select) => {
            const tomSelect = select.tomselect;

            if (tomSelect && select.multiple) {
                // One of several was taken away
                const chosen = [...select.selectedOptions].map((option) => option.value);
                tomSelect.items.filter((item) => !chosen.includes(item)).forEach((item) => tomSelect.removeItem(item, true));

                return;
            }

            if (tomSelect && select.value === '' && tomSelect.getValue() !== '') {
                // Not clear(): a picker with a row of its own for "any" shows that row
                tomSelect.setValue('', true);
            }
        });

        this.markAny();
        this.redrawn();
    };

    /**
     * The row was drawn again: by the server, or by the script of a list filtered in the browser (list_filter_pills.js)
     */
    redrawn() {
        this.syncExpanded();
        this.keepPlaces();

        const chosen = this.chosenPills();

        if (chosen === this.chosen) {
            return;
        }

        this.chosen = chosen;

        // What was just chosen stands first: a row slid to the side shows it
        if (this.hasBarTarget) {
            this.barTarget.scrollLeft = 0;
        }

        // The × that was pressed left with its pill: the focus stays in the row
        const active = document.activeElement;

        if (this.opener === null && this.pressedInRow && (active === null || active === document.body || active.getClientRects().length === 0)) {
            this.focusOpener('');
        }

        this.pressedInRow = false;
    }

    watchClose() {
        if (typeof window.CloseWatcher !== 'function' || this.closeWatcher !== null) {
            return;
        }

        try {
            this.closeWatcher = new window.CloseWatcher();
            this.closeWatcher.onclose = () => {
                this.closeWatcher = null;
                this.offcanvas?.hide();
            };
        } catch {
            this.closeWatcher = null;
        }
    }

    unwatchClose() {
        const watcher = this.closeWatcher;
        this.closeWatcher = null;
        watcher?.destroy();
    }

    // ---- A pull down on the handle / title area closes it (pointer events) ----

    isSheet() {
        return window.getComputedStyle(this.sheet).position === 'fixed';
    }

    onDown = (event) => {
        if (this.drag !== null || event.button > 0 || !this.isSheet()) {
            return;
        }

        // The × stays a tap
        if (event.target instanceof Element && event.target.closest('button, a, input, select, textarea')) {
            return;
        }

        this.drag = { pointerId: event.pointerId, startY: event.clientY, way: [[event.clientY, event.timeStamp]] };
        this.sheet.classList.add('is-dragging');
        this.dim.starts(this.sheet);

        try {
            this.handleTarget.setPointerCapture(event.pointerId);
        } catch {
            // Capture is a nicety: the window listeners below follow the pointer anyway
        }

        window.addEventListener('pointermove', this.onMove);
        window.addEventListener('pointerup', this.onUp);
        window.addEventListener('pointercancel', this.onCancel);
    };

    onMove = (event) => {
        if (this.drag === null || event.pointerId !== this.drag.pointerId) {
            return;
        }

        this.drag.way.push([event.clientY, event.timeStamp]);

        const offset = Math.max(0, event.clientY - this.drag.startY);
        this.sheet.style.transform = `translateY(${offset}px)`;
        this.dim.pulled(offset);
    };

    onUp = (event) => {
        if (this.drag === null || event.pointerId !== this.drag.pointerId) {
            return;
        }

        const offset = Math.max(0, event.clientY - this.drag.startY);
        const flicked = offset > FLICK_MIN && isFlick(this.drag.way, event.timeStamp);

        this.endDrag();

        if (offset > CLOSE_DISTANCE || flicked) {
            // First: Bootstrap reads at once how long the dark takes
            this.dim.leaves(slideOf(this.sheet), { holds: true });
            this.offcanvas?.hide();
        } else {
            this.dim.back(slideOf(this.sheet));
        }
    };

    onCancel = (event) => {
        if (this.drag !== null && event.pointerId === this.drag.pointerId) {
            this.endDrag();
            this.dim.back(slideOf(this.sheet));
        }
    };

    endDrag() {
        window.removeEventListener('pointermove', this.onMove);
        window.removeEventListener('pointerup', this.onUp);
        window.removeEventListener('pointercancel', this.onCancel);

        if (this.drag === null) {
            return;
        }

        this.drag = null;
        this.sheet.classList.remove('is-dragging');
        // Springs back (or slides out with hide()) through the sheet's own transition
        this.sheet.style.removeProperty('transform');
        dropEmptyStyle(this.sheet);
    }
}
