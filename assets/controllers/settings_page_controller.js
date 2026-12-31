import { Controller } from '@hotwired/stimulus';

/*
 * Every settings page (settings/_layout.html.twig, docs/features/settings.md):
 * - ⓘ opens the long explanation of a row;
 * - a link from another page ends with the id of a row ("Change in settings" → `#feature-ranking`): the row is shown
 *   highlighted. `:target` would not do - Turbo changes the address without a navigation. A whole list (`data-unmarked`) is
 *   only shown: everything marked marks nothing;
 * - Edit profile: the addresses of what moved away from it (`#danger-zone`, ... - `moved`) go to where it is now. A
 *   fragment never reaches the server, so no redirect could do it.
 */
export default class extends Controller {
    static values = { moved: { type: Object, default: {} } };

    connect() {
        const id = decodeURIComponent(window.location.hash.slice(1));

        if (id === '') {
            return;
        }

        if (Object.prototype.hasOwnProperty.call(this.movedValue, id)) {
            window.Turbo.visit(this.movedValue[id], { action: 'replace' });

            return;
        }

        const target = document.getElementById(id);

        if (target !== null && this.element.contains(target) && !('unmarked' in target.dataset)) {
            (target.closest('.ns-row, .set-field') ?? target).classList.add('is-linked');
        }
    }

    toggleMore(event) {
        const button = event.currentTarget;
        const more = document.getElementById(button.getAttribute('aria-controls'));

        if (more === null) {
            return;
        }

        more.hidden = !more.hidden;
        button.setAttribute('aria-expanded', String(!more.hidden));
    }
}
