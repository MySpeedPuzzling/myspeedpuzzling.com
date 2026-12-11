/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { Modal } from 'bootstrap';

/**
 * The web's line-up sheet (templates/insights/line_up/_sheet.html.twig, docs/features/pair-team-predictions/README.md):
 * a trigger (the card's "with Anna ▾" chip, "Choose people…", a list's "Estimates for" control) loads its url into the
 * sheet's frame and opens it - a popover anchored under the trigger from 576 px, Bootstrap's bottom sheet below. The
 * same controller sits on the sheet itself: a row calls `chosen` and the sheet closes while the card's frame (or the
 * page) updates behind it. The skeleton shows only when the answer is slow (CSS delay) - no blip for a fast one.
 * The apps never get here: their triggers are links to native sheets.
 */
export default class extends Controller {
    static values = {
        url: String,
        frame: { type: String, default: 'line-up-chooser' },
    };

    connect() {
        // On the sheet itself: an "Estimates for" row posts - close at once, the page refreshes behind it
        if (this.element.id === 'line-up-sheet') {
            this.element.addEventListener('submit', () => this.chosen());
        }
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
                sheet.classList.add('lu-sheet--loading');
                frame.addEventListener('turbo:frame-load', () => sheet.classList.remove('lu-sheet--loading'), { once: true });

                if (frame.getAttribute('src') === this.urlValue) {
                    frame.reload();
                } else {
                    frame.innerHTML = '';
                    frame.setAttribute('src', this.urlValue);
                }
            }
        });

        this.anchor(sheet);
        sheet.addEventListener('hidden.bs.modal', () => {
            if (this.element.isConnected) {
                this.element.focus();
            }
        }, { once: true });
        Modal.getOrCreateInstance(sheet).show(this.element);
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

    /**
     * From 576 px the sheet is a popover under (or above, when there is no room) what opened it
     */
    anchor(sheet) {
        const wide = window.matchMedia('(min-width: 576px)').matches;
        sheet.classList.toggle('lu-sheet--popover', wide);

        if (!wide) {
            return;
        }

        const rect = this.element.getBoundingClientRect();
        const width = Math.min(380, window.innerWidth - 16);
        const left = Math.max(8, Math.min(rect.left, window.innerWidth - width - 8));
        const below = window.innerHeight - rect.bottom;
        sheet.style.setProperty('--lu-left', `${left}px`);
        sheet.style.setProperty('--lu-width', `${width}px`);

        if (below >= 320 || below >= rect.top) {
            sheet.style.setProperty('--lu-top', `${rect.bottom + 6}px`);
            sheet.style.setProperty('--lu-max-height', `${below - 18}px`);
            sheet.style.removeProperty('--lu-bottom');
        } else {
            sheet.style.setProperty('--lu-bottom', `${window.innerHeight - rect.top + 6}px`);
            sheet.style.setProperty('--lu-max-height', `${rect.top - 18}px`);
            sheet.style.removeProperty('--lu-top');
        }
    }
}
