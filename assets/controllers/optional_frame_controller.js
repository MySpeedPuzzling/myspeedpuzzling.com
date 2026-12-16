import { Controller } from '@hotwired/stimulus';

/**
 * A Turbo Frame with a nice-to-have part of a page (the result page's board and month, docs/features/result-page.md):
 * when it cannot be loaded - an error, no connection, an answer without the frame - it goes away quietly. The page
 * around it is complete without it, so no message and no "Content missing". Eager on purpose: a frame can fail before a
 * lazily loaded controller would be connected.
 */
export default class extends Controller {
    connect() {
        this.leave = this.leave.bind(this);
        this.element.addEventListener('turbo:frame-missing', this.leave);
        this.element.addEventListener('turbo:fetch-request-error', this.leave);
    }

    disconnect() {
        this.element.removeEventListener('turbo:frame-missing', this.leave);
        this.element.removeEventListener('turbo:fetch-request-error', this.leave);
    }

    leave(event) {
        event.preventDefault();
        this.element.hidden = true;
    }
}
