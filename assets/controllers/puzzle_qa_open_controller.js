import { Controller } from '@hotwired/stimulus';
import { scrollBehavior } from '../reduced_motion';

/**
 * The puzzle page's "Tips and questions" on phone web (docs/features/home-feed/phase-5-puzzle-qa.md "Phone web: the
 * third toggle"): folded under its toggle, so a visit to #puzzle-qa (the redirect after deleting an entry, the no-JS
 * answers) opens it before the browser's jump lands on nothing. From 992 px the section is always open (CSS).
 */
export default class extends Controller {
    connect() {
        this.openFromHash = this.openFromHash.bind(this);
        this.openFromHash();
        window.addEventListener('hashchange', this.openFromHash);
    }

    disconnect() {
        window.removeEventListener('hashchange', this.openFromHash);
    }

    openFromHash() {
        if (window.location.hash !== '#puzzle-qa' || this.element.classList.contains('show')) {
            return;
        }

        this.element.classList.add('show');
        document.querySelectorAll(`[aria-controls="${this.element.id}"]`).forEach((button) => {
            button.classList.remove('collapsed');
            button.setAttribute('aria-expanded', 'true');
        });
        this.element.querySelector('#puzzle-qa')?.scrollIntoView({ behavior: scrollBehavior(), block: 'start' });
    }
}
