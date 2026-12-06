import { Controller } from '@hotwired/stimulus';
import { Offcanvas } from 'bootstrap';
import { getComponent } from '@symfony/ux-live-component';

// A pull this far (px), or a flick this fast (px/ms) after at least FLICK_MIN px, closes the sheet
const CLOSE_DISTANCE = 96;
const FLICK_VELOCITY = 0.6;
const FLICK_MIN = 24;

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
 * - Bootstrap locks the page's scroll with the scrollbar's width as padding (no jump). A Turbo visit while it is open
 *   (the page's body is swapped) disposes it; the lock lived on the old body.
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

        if (this.hasHandleTarget) {
            this.handleTarget.removeEventListener('pointerdown', this.onDown);
        }

        this.quietFocusOff();
        this.endDrag();
        this.unwatchClose();
        this.component?.off('render:finished', this.onRendered);
        this.component = null;

        // Left while open (a Turbo visit): Bootstrap's hide() runs its cleanup after the transition, also off-page
        if (this.sheetTarget.classList.contains('show') || this.sheetTarget.classList.contains('showing')) {
            this.offcanvas?.hide();
        }

        this.offcanvas?.dispose();
        this.offcanvas = null;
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

    // Escape is a key too; Android Back (CloseWatcher) is neither and keeps the last one
    onSheetKey = () => {
        this.lastInput = 'keyboard';
    };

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
