import { Controller } from '@hotwired/stimulus';

/**
 * A link to one puzzle question (docs/features/home-feed/phase-5-puzzle-qa.md "The question"): on the web at 992 px and
 * wider it opens in the site modal (modal-lg); on a phone and in the apps it stays an ordinary visit - a full page /
 * a pushed page. Without JS it is always the page.
 */
const WIDE = window.matchMedia('(min-width: 992px)');

export default class extends Controller {
    connect() {
        this.apply = this.apply.bind(this);
        this.apply();
        WIDE.addEventListener('change', this.apply);
    }

    disconnect() {
        WIDE.removeEventListener('change', this.apply);
    }

    apply() {
        if (window.isNativeApp !== true && WIDE.matches) {
            this.element.dataset.turboFrame = 'modal-frame';
        } else {
            delete this.element.dataset.turboFrame;
        }
    }
}
