import { Controller } from '@hotwired/stimulus';

/*
 * The lend window of an organization's collection (templates/organization_collection/lend_modal.html.twig): "Borrow it
 * myself" stands beside "Lend" only while nobody is picked - with somebody in the field it would ignore them.
 */
export default class extends Controller {
    static targets = ['borrower', 'myself'];

    connect() {
        this.update();
    }

    update() {
        if (this.hasMyselfTarget && this.hasBorrowerTarget) {
            this.myselfTarget.hidden = this.borrowerTarget.value !== '';
        }
    }
}
