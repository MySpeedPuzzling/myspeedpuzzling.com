import { Controller } from '@hotwired/stimulus';

const EDGE = 12;
// Between the button and its list (.375rem, _organizer.scss)
const GAP = 6;
// A list squeezed between the button and the edge still shows a few items; the page scrolls to the rest of it
const MIN_HEIGHT = 180;

/**
 * The ⋯ menu and the "6 puzzles" list of the organiser pages (templates/organizer/_menu.html.twig, .mng-pop): a <details> that opens without JavaScript;
 * this closes it on a tap outside, Escape or a chosen item, and keeps its list inside the window: it opens upwards
 * (`is-up`) where there is more room above, and where it is longer than the room on both sides it scrolls on its own.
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
        list.style.maxHeight = '';
        list.scrollTop = 0;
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

        const button = this.element.querySelector('summary').getBoundingClientRect();
        // The site's own bar stays on top of the page (the apps have none)
        const bar = document.querySelector('header.sticky-top')?.getBoundingClientRect().bottom ?? 0;
        const below = document.documentElement.clientHeight - EDGE - button.bottom - GAP;
        const above = button.top - GAP - EDGE - Math.max(0, bar);
        const height = list.offsetHeight;

        if (height <= below) {
            return;
        }

        const isUp = above > below;
        this.element.classList.toggle('is-up', isUp);

        if (height > Math.max(above, below)) {
            list.style.maxHeight = `${Math.floor(Math.max(above, below, MIN_HEIGHT))}px`;
            list.scrollIntoView({ block: 'nearest' });
        }
    }

    release() {
        document.removeEventListener('click', this.onOutside);
        document.removeEventListener('keydown', this.onKeydown);
    }
}
