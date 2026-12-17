import { Controller } from '@hotwired/stimulus';

const EDGE = 12;

/**
 * The ⋯ menu and the "6 puzzles" list of the organiser pages (templates/organizer/_menu.html.twig, .mng-pop): a <details> that opens without JavaScript;
 * this closes it on a tap outside, Escape or a chosen item, and keeps its list inside the window.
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
            if (event.target.closest('.mng-menu-item')) {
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
    }

    release() {
        document.removeEventListener('click', this.onOutside);
        document.removeEventListener('keydown', this.onKeydown);
    }
}
