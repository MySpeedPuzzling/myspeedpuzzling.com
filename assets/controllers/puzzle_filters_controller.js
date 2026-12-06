import { Controller } from '@hotwired/stimulus';
import { Offcanvas } from 'bootstrap';
import { getComponent } from '@symfony/ux-live-component';

// A pull this far (px), or a flick this fast (px/ms) after at least FLICK_MIN px, closes the sheet
const CLOSE_DISTANCE = 96;
const FLICK_VELOCITY = 0.6;
const FLICK_MIN = 24;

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
 * The puzzle database's filter sheet (components/PuzzleSearch.html.twig, docs/features/puzzle-search-filters.md) -
 * Bootstrap's Offcanvas on the one element that holds every filter (`.offcanvas-lg` on the web: a bottom sheet below
 * `lg`, the inline filters from `lg`; `.offcanvas` in the apps):
 *
 * - "Filters" opens it, ×, "Show N puzzles", Escape, the backdrop, a pull down on the handle and - where the browser
 *   has one - the Android back gesture (CloseWatcher, no history entry) close it. Focus goes into the sheet (Bootstrap's
 *   focus trap) and back to "Filters" when it closes; `aria-expanded` follows. The focus ring on "Filters" shows only
 *   when the sheet was used from the keyboard: after a tap, a pull or Android Back the button gets `is-quiet-focus`
 *   (no ring, no grey - _puzzle-search.scss) until the next key or blur.
 * - Bootstrap locks the page's scroll with the scrollbar's width as padding (no jump). Leaving the page while it is open
 *   disposes it without the animated hide and releases the lock at once (disposeSheet()).
 * - The live component re-renders under an open sheet with every change: Live keeps what JavaScript changed on its
 *   elements (Bootstrap's classes and attributes) and the backdrop it added, so the sheet stays open and "Show N"
 *   counts along. Bootstrap's own `.offcanvas-backdrop` tells native_page_cache.js not to keep the page while it is
 *   open - Back never shows it open.
 * - A chip's × or "Clear all" empties a filter on the server; the TomSelect pickers sit in data-live-ignore and would
 *   keep showing the old pick - after every render a picker whose <select> Live emptied is cleared too (silently: no
 *   change event, no second request).
 */
export default class extends Controller {
    static targets = ['sheet', 'toggle', 'handle'];

    connect() {
        this.offcanvas = Offcanvas.getOrCreateInstance(this.sheetTarget);
        this.closeWatcher = null;
        this.drag = null;
        this.component = null;
        this.lastInput = 'pointer';

        this.sheetTarget.addEventListener('show.bs.offcanvas', this.onShow);
        this.sheetTarget.addEventListener('hidden.bs.offcanvas', this.onHidden);
        this.sheetTarget.addEventListener('pointerdown', this.onSheetPointer, true);
        this.sheetTarget.addEventListener('keydown', this.onSheetKey, true);
        this.sheetTarget.addEventListener('focusin', this.onSheetFocus);
        window.visualViewport?.addEventListener('resize', this.onViewport);
        window.visualViewport?.addEventListener('scroll', this.onViewport);

        if (this.hasHandleTarget) {
            this.handleTarget.addEventListener('pointerdown', this.onDown);
        }

        this.watchRenders();
    }

    disconnect() {
        this.sheetTarget.removeEventListener('show.bs.offcanvas', this.onShow);
        this.sheetTarget.removeEventListener('hidden.bs.offcanvas', this.onHidden);
        this.sheetTarget.removeEventListener('pointerdown', this.onSheetPointer, true);
        this.sheetTarget.removeEventListener('keydown', this.onSheetKey, true);
        this.sheetTarget.removeEventListener('focusin', this.onSheetFocus);
        window.visualViewport?.removeEventListener('resize', this.onViewport);
        window.visualViewport?.removeEventListener('scroll', this.onViewport);
        window.clearTimeout(this.revealTimer);

        if (this.hasHandleTarget) {
            this.handleTarget.removeEventListener('pointerdown', this.onDown);
        }

        this.quietFocusOff();
        this.endDrag();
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
        const sheet = this.sheetTarget;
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
        event?.preventDefault();
        // A click from Enter / Space carries detail 0, a tap or a mouse click 1 or more
        this.lastInput = event && event.detail === 0 ? 'keyboard' : 'pointer';
        this.offcanvas?.show(this.hasToggleTarget ? this.toggleTarget : undefined);
    }

    close(event) {
        event?.preventDefault();
        this.offcanvas?.hide();
    }

    onShow = () => {
        if (this.hasToggleTarget) {
            this.toggleTarget.setAttribute('aria-expanded', 'true');
        }

        this.watchClose();
    };

    onHidden = () => {
        this.endDrag();
        this.unwatchClose();
        this.fitAboveKeyboard();

        if (this.hasToggleTarget) {
            this.toggleTarget.setAttribute('aria-expanded', 'false');

            // Back to where the player opened it (hidden from `lg` on the web, where the sheet is inline)
            if (this.toggleTarget.offsetParent !== null) {
                if (this.lastInput !== 'keyboard') {
                    this.quietFocusOn();
                }

                this.toggleTarget.focus({ preventScroll: true });
            }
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
    // the sheet also stands on top of it (`--puzzle-filters-keyboard`), is no taller than what is left
    // (`--puzzle-filters-viewport`), its foot steps aside and its body gets room below the last picker (`is-typing`).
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
        if (picker !== null && this.sheetTarget.contains(picker) && this.isSheet()) {
            this.revealPicker(picker);
        }
    };

    fitAboveKeyboard() {
        const sheet = this.sheetTarget;
        const viewport = window.visualViewport;
        const open = sheet.classList.contains('show') && this.isSheet();
        const inset = open && viewport ? Math.max(0, Math.round(window.innerHeight - viewport.height - viewport.offsetTop)) : 0;
        const keyboard = inset > 80;

        sheet.classList.toggle('is-typing', keyboard);

        if (keyboard) {
            sheet.style.setProperty('--puzzle-filters-keyboard', `${inset}px`);
            sheet.style.setProperty('--puzzle-filters-viewport', `${Math.round(viewport.height)}px`);
        } else {
            sheet.style.removeProperty('--puzzle-filters-keyboard');
            sheet.style.removeProperty('--puzzle-filters-viewport');
        }

        if (sheet.getAttribute('style') === '') {
            sheet.removeAttribute('style');
        }
    }

    revealPicker(picker) {
        const body = picker.closest('.puzzle-filters-sheet-body');

        if (body === null) {
            return;
        }

        const offset = picker.getBoundingClientRect().top - body.getBoundingClientRect().top;
        if (Math.abs(offset - 8) > 2) {
            body.scrollTo({ top: Math.max(0, body.scrollTop + offset - 8) });
        }
    }

    quietFocusOn() {
        this.quietFocusOff();
        this.toggleTarget.classList.add('is-quiet-focus');
        this.toggleTarget.addEventListener('keydown', this.quietFocusOff);
        this.toggleTarget.addEventListener('blur', this.quietFocusOff);
    }

    quietFocusOff = () => {
        if (!this.hasToggleTarget) {
            return;
        }

        this.toggleTarget.classList.remove('is-quiet-focus');
        this.toggleTarget.removeEventListener('keydown', this.quietFocusOff);
        this.toggleTarget.removeEventListener('blur', this.quietFocusOff);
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
        } catch {
            // Without the component there is no re-render to follow
        }
    }

    onRendered = () => {
        this.sheetTarget.querySelectorAll('select.tomselected').forEach((select) => {
            const tomSelect = select.tomselect;

            if (tomSelect && select.value === '' && tomSelect.getValue() !== '') {
                tomSelect.clear(true);
            }
        });
    };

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
        return window.getComputedStyle(this.sheetTarget).position === 'fixed';
    }

    onDown = (event) => {
        if (this.drag !== null || event.button > 0 || !this.isSheet()) {
            return;
        }

        // The × stays a tap
        if (event.target instanceof Element && event.target.closest('button, a, input, select, textarea')) {
            return;
        }

        this.drag = { pointerId: event.pointerId, startY: event.clientY, lastY: event.clientY, lastTime: event.timeStamp, velocity: 0 };
        this.sheetTarget.classList.add('is-dragging');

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

        const elapsed = event.timeStamp - this.drag.lastTime;
        if (elapsed > 0) {
            this.drag.velocity = (event.clientY - this.drag.lastY) / elapsed;
        }

        this.drag.lastY = event.clientY;
        this.drag.lastTime = event.timeStamp;

        const offset = Math.max(0, event.clientY - this.drag.startY);
        this.sheetTarget.style.transform = `translateY(${offset}px)`;
    };

    onUp = (event) => {
        if (this.drag === null || event.pointerId !== this.drag.pointerId) {
            return;
        }

        const offset = Math.max(0, event.clientY - this.drag.startY);
        const flicked = this.drag.velocity > FLICK_VELOCITY && offset > FLICK_MIN;

        this.endDrag();

        if (offset > CLOSE_DISTANCE || flicked) {
            this.offcanvas?.hide();
        }
    };

    onCancel = (event) => {
        if (this.drag !== null && event.pointerId === this.drag.pointerId) {
            this.endDrag();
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
        this.sheetTarget.classList.remove('is-dragging');
        // Springs back (or slides out with hide()) through the sheet's own transition
        this.sheetTarget.style.removeProperty('transform');

        if (this.sheetTarget.getAttribute('style') === '') {
            this.sheetTarget.removeAttribute('style');
        }
    }
}
