/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { showFirstWrongField } from '../first_wrong_field.js';
import { say } from '../floating_message.js';

const FOLDED = 'details:not([open])';
const REFUSED = '[data-organizer-refused]';

/**
 * Where an organiser page takes its reader (docs/features/organizer-pages.md "After a save"): `target` is the id of what a
 * save has just changed, or of the panel a refused save came back with. It is scrolled to, opened, lit up for a moment and
 * takes the focus; the saved message, then above the screen, floats once.
 * A refused form ([data-organizer-refused], mostly the notice above it: event_manage/_refused.html.twig) goes on to its first
 * wrong field, which takes the focus; without a marked field to the target, else to the notice itself.
 * Without a target the "#id" of the address is one: a link from another page to a row that may stand in a fold.
 * `show` (a link to "#id") does the same on a click. The element is told ("organizer-landing:shown"), so a chip of
 * organizer_filter_controller.js can choose itself.
 */
export default class extends Controller {
    static values = { target: String };

    connect() {
        const landed = this.element.hasAttribute('data-organizer-landed');
        this.refused = landed ? null : this.element.querySelector(REFUSED);

        if (this.targetValue === '' && !landed) {
            this.targetValue = window.location.hash.slice(1);
        }

        if (this.targetValue === '' && !this.refused) {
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
    }

    land() {
        if (this.refused && showFirstWrongField(this.element, { shut: true, notice: this.refused.matches('form') ? null : this.refused })) {
            return;
        }

        const element = document.getElementById(this.targetValue) ?? this.refused;

        if (!element) {
            return;
        }

        this.reveal(element, 'instant');

        // A short message floats by itself; one that stands above the content is said again when it is above the screen
        const message = document.querySelector('main > [data-flash][role="status"]');

        if (!this.said && message && message.getBoundingClientRect().bottom < 0) {
            this.said = true;
            say(message.textContent.trim());
        }
    }

    show(event) {
        const element = document.getElementById(event.currentTarget.hash.slice(1));

        if (element) {
            const behavior = window.matchMedia('(prefers-reduced-motion: reduce)').matches ? 'instant' : 'smooth';
            event.preventDefault();

            if (event.currentTarget.closest(REFUSED) && showFirstWrongField(this.element, { shut: true, behavior })) {
                return;
            }

            this.reveal(element, behavior);
            // A date asked for ("Set the day") opens its calendar at once - on a phone the device's own picker
            element.querySelector('.date-picker')?._flatpickr?.open();
        }
    }

    reveal(element, behavior) {
        for (let parent = element.parentElement?.closest(FOLDED); parent; parent = parent.parentElement?.closest(FOLDED)) {
            parent.open = true;
        }

        // A row that is a fold itself (a team): who follows a link to it wants to see what is in it
        if (element.matches('details.fold')) {
            element.open = true;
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
