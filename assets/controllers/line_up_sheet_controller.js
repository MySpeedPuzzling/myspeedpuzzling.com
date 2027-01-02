/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { Modal } from 'bootstrap';
import { Turn, pageWidth } from '../after_turn.js';
import { giveFocus } from '../give_focus.js';

// _estimates.scss: from here on it is a popover
const POPOVER_MEDIA = '(min-width: 576px)';
// To the window's edge at least, and to what opened it
const EDGE = 8;
const GAP = 6;

/**
 * The web's line-up sheet (templates/insights/line_up/_sheet.html.twig, docs/features/pair-team-predictions/README.md):
 * a trigger (the card's "with Anna ▾" chip, "Choose people…", a list's "Estimates for" control) loads its url into the
 * sheet's frame and opens it - a popover anchored under the trigger from 576 px, Bootstrap's bottom sheet below. The
 * same controller sits on the sheet itself: a row calls `chosen` and the sheet closes while the card's frame (or the
 * page) updates behind it. Grey shapes stand in the frame until its answer is there; one that takes long or fails says so
 * with "Try again" (loading_place_controller.js). The same list opened again keeps its rows meanwhile.
 * The apps never get here: their triggers are links to native sheets.
 */
export default class extends Controller {
    static values = {
        url: String,
        frame: { type: String, default: 'line-up-chooser' },
        // The window's title until the answer says its own
        title: String,
    };

    connect() {
        // On the sheet itself: an "Estimates for" row posts - close at once, the page refreshes behind it
        if (this.element.id === 'line-up-sheet') {
            this.element.addEventListener('submit', () => this.chosen());
            // "Choose people…" and Back swap what is in the window, its title goes with it
            this.element.addEventListener('turbo:frame-load', (event) => {
                this.name(this.element, event.target.querySelector('[data-line-up-sheet-title]')?.textContent.trim());
            });
            // Rows already there stay when they cannot be loaded anew - never Turbo's "Content missing" over them
            this.element.addEventListener('turbo:frame-missing', (event) => event.preventDefault());
        }
    }

    disconnect() {
        this.stopFollowing?.();
    }

    open(event) {
        event.preventDefault();

        const sheet = document.getElementById('line-up-sheet');

        if (sheet === null) {
            return;
        }

        sheet.querySelectorAll('[data-line-up-sheet-frame]').forEach((frame) => {
            const active = frame.id === this.frameValue;
            frame.hidden = !active;

            if (active) {
                if (frame.getAttribute('src') === this.urlValue && frame.querySelector('.lu-chooser') !== null) {
                    frame.reload();
                } else {
                    frame.replaceChildren(sheet.querySelector('[data-line-up-sheet-waiting]').content.cloneNode(true));
                    // An address that did not load before loads only when it is set anew
                    frame.removeAttribute('src');
                    frame.setAttribute('src', this.urlValue);
                }
            }
        });

        this.name(sheet, this.titleValue);
        this.anchor(sheet);
        this.follow(sheet);
        sheet.addEventListener('hidden.bs.modal', () => {
            this.stopFollowing?.();

            if (this.element.isConnected) {
                giveFocus(this.element);
            }
        }, { once: true });
        Modal.getOrCreateInstance(sheet).show(this.element);
    }

    name(sheet, title) {
        if (title) {
            sheet.querySelector('.modal-title').textContent = title;
        }
    }

    /**
     * A row was chosen: close the sheet - the card's frame (or the page's refresh) updates behind it
     */
    chosen() {
        const sheet = this.element.closest('#line-up-sheet') ?? document.getElementById('line-up-sheet');

        if (sheet !== null) {
            Modal.getInstance(sheet)?.hide();
        }
    }

    /** Turned while it is open: what opened it stands elsewhere now. A keyboard that comes up changes only the height */
    follow(sheet) {
        this.stopFollowing?.();

        const media = window.matchMedia(POPOVER_MEDIA);
        const turn = new Turn({ grows: () => this.anchor(sheet) });
        const moved = () => turn.goesOn() && this.anchor(sheet);
        const changed = () => {
            turn.goesOn();
            this.anchor(sheet);
        };

        window.addEventListener('resize', moved);
        window.addEventListener('scroll', moved, { passive: true });
        // WebKit often sends `resize` before a media query has its new answer, and no other one after it
        media.addEventListener?.('change', changed);
        this.stopFollowing = () => {
            turn.stop();
            window.removeEventListener('resize', moved);
            window.removeEventListener('scroll', moved);
            media.removeEventListener?.('change', changed);
            this.stopFollowing = null;
        };
    }

    /** What it stands at: its opener, or the button of the menu ("Display") whose line that is - the menu has closed meanwhile */
    opener() {
        const button = this.element.closest('.dropdown-menu')?.parentElement.querySelector(':scope > [data-bs-toggle="dropdown"]');

        return [this.element, button].find((element) => element?.getClientRects().length > 0) ?? null;
    }

    /**
     * From 576 px the sheet is a popover under (or above, when there is no room) what opened it, always whole in the window. In its
     * middle when that is not on the page any more
     */
    anchor(sheet) {
        const wide = window.matchMedia(POPOVER_MEDIA).matches;
        sheet.classList.toggle('lu-sheet--popover', wide);

        if (!wide) {
            return;
        }

        const rect = this.opener()?.getBoundingClientRect();
        const pageHeight = window.innerHeight;
        const width = Math.min(380, pageWidth() - 2 * EDGE);
        const place = { left: (pageWidth() - width) / 2, width, 'max-height': pageHeight - 2 * EDGE, top: null, bottom: null };
        sheet.classList.toggle('lu-sheet--middle', rect === undefined);

        if (rect !== undefined) {
            // What opened it may be scrolled out of the window
            const top = Math.min(rect.top, pageHeight + GAP - EDGE);
            const bottom = Math.max(rect.bottom, EDGE - GAP);
            const below = pageHeight - bottom;
            const isUnder = below >= 320 || below >= top;
            place.left = Math.max(EDGE, Math.min(rect.left, pageWidth() - width - EDGE));
            place['max-height'] = (isUnder ? below : top) - 18;
            place[isUnder ? 'top' : 'bottom'] = isUnder ? bottom + GAP : pageHeight - top + GAP;
        }

        Object.entries(place).forEach(([name, value]) => {
            value === null ? sheet.style.removeProperty(`--lu-${name}`) : sheet.style.setProperty(`--lu-${name}`, `${value}px`);
        });
    }
}
