/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';

const FOLDED = 'details:not([open])';

/**
 * Where an organiser page takes its reader (docs/features/organizer-pages.md "After a save"): `target` is the id of what a
 * save has just changed, or of the panel a refused save came back with. It is scrolled to, opened, lit up for a moment and
 * takes the focus; the saved message, then above the screen, is repeated as a toast.
 * Without a target the "#id" of the address is one: a link from another page to a row that may stand in a fold.
 * `show` (a link to "#id") does the same on a click. The element is told ("organizer-landing:shown"), so a chip of
 * organizer_filter_controller.js can choose itself.
 */
export default class extends Controller {
    static values = { target: String };

    connect() {
        if (this.targetValue === '' && !this.element.hasAttribute('data-organizer-landed')) {
            this.targetValue = window.location.hash.slice(1);
        }

        if (this.targetValue === '') {
            return;
        }

        this.onLoad = () => this.land();
        // Turbo scrolls a page it brings to the top before it says "load" - a refused form (422) brings no load at all,
        // and this controller may come after it
        document.addEventListener('turbo:load', this.onLoad, { once: true });
        // Back brings the page as it was left - no second landing
        this.onCache = () => {
            this.targetValue = '';
            this.element.setAttribute('data-organizer-landed', '');
        };
        document.addEventListener('turbo:before-cache', this.onCache);
        this.frame = requestAnimationFrame(() => { this.frame = requestAnimationFrame(this.onLoad); });
    }

    disconnect() {
        document.removeEventListener('turbo:load', this.onLoad);
        document.removeEventListener('turbo:before-cache', this.onCache);
        cancelAnimationFrame(this.frame);
        clearTimeout(this.toastTimer);
        this.seen?.disconnect();
        this.toast?.remove();
    }

    land() {
        const element = document.getElementById(this.targetValue);

        if (!element) {
            return;
        }

        this.reveal(element, 'instant');

        const message = document.querySelector('.alert-success');

        if (!this.toast && message && message.getBoundingClientRect().bottom < 0) {
            this.toast = document.createElement('div');
            this.toast.className = 'mng-toast';
            this.toast.setAttribute('role', 'status');
            this.toast.textContent = message.textContent.trim();
            document.body.append(this.toast);
            this.toastTimer = setTimeout(() => this.toast?.remove(), 5000);
            // Said once: scrolled back to the message, its repeat goes
            this.seen = new IntersectionObserver(entries => entries.some(entry => entry.isIntersecting) && this.toast?.remove());
            this.seen.observe(message);
        }
    }

    show(event) {
        const element = document.getElementById(event.currentTarget.hash.slice(1));

        if (element) {
            event.preventDefault();
            this.reveal(element, window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'instant' : 'smooth');
            // A date asked for ("Set the day") opens its calendar at once - on a phone the device's own picker
            element.querySelector('.date-picker')?._flatpickr?.open();
        }
    }

    reveal(element, behavior) {
        for (let parent = element.parentElement?.closest(FOLDED); parent; parent = parent.parentElement?.closest(FOLDED)) {
            parent.open = true;
        }

        // A finished week's nights are folded by the <details> in its head
        element.parentElement?.closest('.mng-card')?.querySelector('.mng-fold:not([open])')?.setAttribute('open', '');

        element.scrollIntoView({ block: element.getBoundingClientRect().height < window.innerHeight / 2 ? 'center' : 'start', behavior });
        element.classList.remove('is-landed');
        // Read once more, so a second click lights it up again
        element.getBoundingClientRect();
        element.classList.add('is-landed');

        // A button or a field takes the focus as it is
        if (element.tabIndex < 0) {
            element.tabIndex = -1;
        }

        element.focus({ preventScroll: true });
        this.dispatch('shown', { target: element });
    }
}
