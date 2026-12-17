import { Controller } from '@hotwired/stimulus';

// These keep their own meaning inside a folded row: the puzzler's profile, and everything in the opened list
const OWN_MEANING = 'a, button, [data-notification-fold-target="list"]';

/**
 * One puzzler's finishes of one day folded into one notification (docs/features/notifications.md "Folding"): the whole
 * row opens and closes the list under it, the round button is the same for the keyboard and screen readers.
 */
export default class extends Controller {
    static targets = ['toggle', 'list'];

    tapped(event) {
        const selection = window.getSelection();
        if (event.target.closest(OWN_MEANING) || (selection && !selection.isCollapsed)) {
            return;
        }

        this.toggle();
    }

    toggle() {
        const open = this.listTarget.hidden;

        this.listTarget.hidden = !open;
        this.element.classList.toggle('is-open', open);
        this.toggleTarget.setAttribute('aria-expanded', String(open));
    }
}
