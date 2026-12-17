import { Controller } from '@hotwired/stimulus';

const EDGE = 12;
// The site's own bar stays on top of the page
const TOP = 80;

/**
 * The ⋯ menu and the "6 puzzles" list of the organiser pages (templates/organizer/_menu.html.twig, .mng-pop): a <details> that opens without JavaScript;
 * this closes it on a tap outside, Escape or a chosen item, and keeps its list inside the window: it opens upwards
 * (`is-up`) where there is no room under it, and the page scrolls to it where there is none above either.
 */
export default class extends Controller {
    connect() {
        this.onToggle = () => this.toggled();
        this.onOutside = event => {
            if (!this.element.contains(event.target)) {
                this.element.open = false;
            }
        };
        this.onKeydown = event => {
            if (event.key === 'Escape') {
                this.element.open = false;
                this.element.querySelector('summary').focus();
            }
        };
        this.onItem = event => {
            // `data-mng-menu-stays`: it opens its own form inside the menu
            if (event.target.closest('.mng-menu-item:not([data-mng-menu-stays])')) {
                this.element.open = false;
            }
        };
        this.element.addEventListener('toggle', this.onToggle);
        this.element.addEventListener('click', this.onItem);
    }

    disconnect() {
        this.element.open = false;
        this.element.removeEventListener('toggle', this.onToggle);
        this.element.removeEventListener('click', this.onItem);
        this.release();
    }

    toggled() {
        this.release();

        const list = this.element.querySelector('.mng-menu-list');
        list.style.translate = '';
        this.element.classList.remove('is-up');

        if (!this.element.open) {
            return;
        }

        document.addEventListener('click', this.onOutside);
        document.addEventListener('keydown', this.onKeydown);

        const { left, right } = list.getBoundingClientRect();
        const over = Math.max(0, right - (document.documentElement.clientWidth - EDGE));
        const shift = left - over < EDGE ? EDGE - left : -over;

        if (shift !== 0) {
            list.style.translate = `${Math.round(shift)}px 0`;
        }

        const { bottom, height } = list.getBoundingClientRect();

        if (bottom > document.documentElement.clientHeight - EDGE) {
            if (this.element.getBoundingClientRect().top - height > TOP) {
                this.element.classList.add('is-up');
            } else {
                list.scrollIntoView({ block: 'nearest' });
            }
        }
    }

    release() {
        document.removeEventListener('click', this.onOutside);
        document.removeEventListener('keydown', this.onKeydown);
    }
}
