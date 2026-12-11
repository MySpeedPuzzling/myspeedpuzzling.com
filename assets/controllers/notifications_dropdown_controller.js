import { Controller } from '@hotwired/stimulus';

/**
 * The bell's dropdown: the newest notifications load into their frame the first time it opens (nothing on page views
 * that never open it). The answer has marked everything read, so the bell's count goes to 0 - like on the
 * notifications page. A failed load is tried again on the next open.
 *
 * Live (docs/features/notifications.md "Live badge"): the Mercure stream of the player's own topic replaces the hidden
 * `unread` count (notifications/_unread_count.html.twig) whenever their unread count changes - here the badge, its
 * colours and the bell's label follow it. A count above 0 means something new: a list loaded before is stale, so the
 * next open loads it again (a 0 - the dropdown's own "everything read" - keeps it).
 */
export default class extends Controller {
    static targets = ['frame', 'count', 'box', 'toggle', 'unread'];

    static values = {
        src: String,
        label: String,
    };

    connect() {
        this.onShow = this.load.bind(this);
        this.onLoaded = this.loaded.bind(this);
        this.onFailed = this.failed.bind(this);

        this.element.addEventListener('show.bs.dropdown', this.onShow);
        this.frameTarget.addEventListener('turbo:frame-load', this.onLoaded);
        this.frameTarget.addEventListener('turbo:fetch-request-error', this.onFailed);
        this.frameTarget.addEventListener('turbo:frame-missing', this.onFailed);

        // Stimulus reports the page's own count before connect(): it is drawn already
        this.live = true;
    }

    disconnect() {
        this.live = false;
        this.element.removeEventListener('show.bs.dropdown', this.onShow);
        this.frameTarget.removeEventListener('turbo:frame-load', this.onLoaded);
        this.frameTarget.removeEventListener('turbo:fetch-request-error', this.onFailed);
        this.frameTarget.removeEventListener('turbo:frame-missing', this.onFailed);
    }

    load() {
        if (this.frameTarget.getAttribute('src') !== null) {
            return;
        }

        this.frameTarget.setAttribute('src', this.srcValue);
    }

    loaded() {
        this.show(0);
    }

    /** A count pushed by the stream */
    unreadTargetConnected(element) {
        if (this.live !== true) {
            return;
        }

        const count = parseInt(element.getAttribute('value'), 10);
        if (!Number.isFinite(count) || count < 0) {
            return;
        }

        this.show(count);

        if (count > 0) {
            this.frameTarget.removeAttribute('src');
        }
    }

    show(count) {
        const text = count > 99 ? '99+' : String(count);

        this.countTarget.textContent = text;
        this.countTarget.classList.toggle('bg-secondary', count === 0);
        this.countTarget.classList.toggle('text-dark', count === 0);
        this.countTarget.classList.toggle('navbar-tool-label-wide', count > 99);
        this.boxTarget.classList.toggle('bg-secondary', count > 0);

        if (this.labelValue) {
            this.toggleTarget.setAttribute('aria-label', this.labelValue.replace('__COUNT__', text));
        }
    }

    close() {
        window.bootstrap?.Dropdown.getInstance(this.toggleTarget)?.hide();
    }

    failed(event) {
        // Never Turbo's "Content missing" in the menu: keep the spinner, ask again next time
        if (event.type === 'turbo:frame-missing') {
            event.preventDefault();
        }

        this.frameTarget.removeAttribute('src');
    }
}
