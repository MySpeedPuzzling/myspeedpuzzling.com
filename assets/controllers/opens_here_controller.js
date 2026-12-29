import { Controller } from '@hotwired/stimulus';

/* stimulusFetch: 'lazy' */

/**
 * The field a long form opens at: what brought the person here asked for this one thing (puzzle/_improvement_hint.html.twig).
 * On the field's box - or on the answer at the top of a form that came back. In a window once it stands: before that there is nothing to scroll, and it takes the focus itself.
 */
export default class extends Controller {
    connect() {
        this.window = this.element.closest('.modal');
        this.window?.addEventListener('shown.bs.modal', this.show);

        // On a page, or in a window that was open already with its grey shapes
        if (this.window === null || this.window.classList.contains('show')) {
            this.timer = setTimeout(this.show);
        }
    }

    disconnect() {
        clearTimeout(this.timer);
        this.window?.removeEventListener('shown.bs.modal', this.show);
    }

    show = (event) => {
        if (event && event.target !== this.window) {
            return;
        }

        this.element.scrollIntoView({ block: 'center', behavior: 'instant' });
        this.element.querySelector('input[type="text"], .file-drop-btn')?.focus({ preventScroll: true });
    };
}
