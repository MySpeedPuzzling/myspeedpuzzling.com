import { Controller } from '@hotwired/stimulus';

/*
 * The last row of a card on an organization's collection (templates/organization_collection/_card_loan.html.twig), and what
 * is lent out but on no card any more (_lent_off_the_list.html.twig, no card then). After a
 * loan or a return a stream draws it again with `message`; this does what a reload did before, without losing the place:
 * - the card counts as lent out or free again for "All / Free now / Lent out", and the filters run once more;
 * - focus goes back to the card (its button was replaced), or to the next card when a filter hides this one now;
 * - the message is read out from #organization-collection-status.
 * Everything waits until the lend window has gone. On an ordinary page load there is no message and nothing happens.
 */
export default class extends Controller {
    static targets = ['focus'];

    static values = {
        message: String,
        lent: Boolean,
    };

    connect() {
        if (!this.hasMessageValue) {
            return;
        }

        this.message = this.messageValue;
        // Once: a page from Turbo's cache connects again
        this.element.removeAttribute(`data-${this.identifier}-message-value`);

        this.card = this.element.closest('[data-puzzle-id]');

        if (this.card) {
            this.card.dataset.lent = this.lentValue ? '1' : '0';
            this.card.firstElementChild?.classList.toggle('puzzle-lent', this.lentValue);
            this.filterController()?.filter();
            // The card of its box counts how many are lent out (collections/_box_card.html.twig)
            this.filterController()?.syncBoxes();
        }

        if (document.body.classList.contains('modal-open')) {
            document.addEventListener('hidden.bs.modal', this.settle, { once: true });
        } else {
            this.settle();
        }
    }

    disconnect() {
        document.removeEventListener('hidden.bs.modal', this.settle);
    }

    settle = () => {
        this.whereToGo()?.focus({ preventScroll: true });

        const status = document.getElementById('organization-collection-status');

        if (status) {
            status.textContent = this.message;
        }
    };

    whereToGo() {
        if (this.card && this.card.style.display === 'none') {
            const cards = Array.from(document.querySelectorAll('[data-collection-filter-target="item"]'));
            const at = cards.indexOf(this.card);
            const next = [...cards.slice(at + 1), ...cards.slice(0, at).reverse()].find((card) => card.style.display !== 'none' && !card.classList.contains('row-waits'));

            return next?.querySelector(`[data-${this.identifier}-target="focus"]`)
                ?? document.querySelector('[data-collection-filter-target="lentChip"]:checked');
        }

        // A row below the list has gone with its button, maybe the last one there: on to the nearest button before it
        const buttons = document.querySelectorAll(`[data-${this.identifier}-target="focus"]`);

        return this.hasFocusTarget ? this.focusTarget : Array.from(buttons).findLast((button) => button.offsetParent !== null);
    }

    filterController() {
        const list = this.element.closest('[data-controller~="collection-filter"]');

        return list ? this.application.getControllerForElementAndIdentifier(list, 'collection-filter') : null;
    }
}
