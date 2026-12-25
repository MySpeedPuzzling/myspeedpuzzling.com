import { Controller } from '@hotwired/stimulus';
import { keepForBack, keptForBack } from '../kept_for_back.js';

/**
 * On the list of Bootstrap's own tabs (role="tablist", a `_seg_switch.html.twig` whose panels are all in the page): Back
 * shows the tab the reader had open, not the first one. Kept for the history entry (kept_for_back.js), so a link always
 * opens the tab the server chose, and the rows are the ones of the page just loaded.
 *
 * The kept tab is set as Bootstrap leaves it, but not through it: its show() fades, and Back would blink.
 */
export default class extends Controller {
    connect() {
        const kept = keptForBack(this.keptAs);
        const tab = this.tabs.find(({ id }) => id === kept);

        if (tab !== undefined) {
            this.tabs.forEach((other) => this.set(other, other === tab));
        }
    }

    keep({ target }) {
        keepForBack(this.keptAs, target.id);
    }

    set(tab, open) {
        tab.classList.toggle('active', open);
        tab.setAttribute('aria-selected', String(open));
        open ? tab.removeAttribute('tabindex') : tab.setAttribute('tabindex', '-1');

        const panel = document.querySelector(tab.dataset.bsTarget);
        panel?.classList.toggle('active', open);
        panel?.classList.toggle('show', open);
    }

    get tabs() {
        return [...this.element.querySelectorAll('[role="tab"]')];
    }

    get keptAs() {
        return `tab:${this.tabs[0]?.id}`;
    }
}
