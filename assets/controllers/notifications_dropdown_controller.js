import { Controller } from '@hotwired/stimulus';

/**
 * The bell's dropdown (docs/features/notifications.md "The dropdown"): every opening asks for the newest notifications
 * into their frame - the rows of the opening before stay visible meanwhile, without their marks, and they stay when the
 * load fails (the spinner only before the first list, a "Try again" when that one fails). Nothing loads on a page view that never opens it. The answer has
 * marked everything read, so the bell's count goes to 0.
 *
 * What is new is marked for as long as the list stays open: the answer says when it looked (`data-looked-at`), and a
 * load within the same opening sends it back (`?since=`), so "Show new" keeps the marks of the rows already there.
 * Closing the list is having seen it: the marks go.
 *
 * Live (docs/features/notifications.md "Live badge"): the Mercure stream of the player's own topic replaces the hidden
 * `unread` count (notifications/_unread_count.html.twig) whenever their unread count changes - here the badge, its
 * colours and the bell's label follow it. Over an open list it offers "Show new"; a count that comes while the list
 * loads never touches the load (dropping a frame's `src` cancels it) but asks once more afterwards. A push can be missed
 * (a sleeping laptop, a cut stream): a page shown again after a while asks for the count (the web only - the apps' top bar
 * asks for its own, native_nav_buttons_controller.js), and the next opening asks for the list whatever the bell says.
 */

// A page that was hidden for shorter than this keeps the count it has
export const ASK_AGAIN_AFTER_MS = 30000;

export default class extends Controller {
    static targets = ['frame', 'count', 'box', 'toggle', 'unread', 'fresh', 'failed'];

    static values = {
        src: String,
        countsUrl: String,
        label: String,
    };

    connect() {
        this.isOpen = false;
        this.loading = false;
        this.again = false;
        this.since = null;
        this.unseenSince = null;
        this.pushed = null;
        this.hiddenAt = null;

        this.listeners = [
            [this.element, 'show.bs.dropdown', () => this.opened()],
            [this.element, 'hidden.bs.dropdown', () => this.closed()],
            [this.frameTarget, 'turbo:frame-load', () => this.loaded()],
            [this.frameTarget, 'turbo:fetch-request-error', (event) => {
                // The frame's own load only - a form in a row (Reply, Not me) bubbles here too
                if (event.target === this.frameTarget) {
                    this.failed();
                }
            }],
            [this.frameTarget, 'turbo:frame-missing', (event) => {
                // Never Turbo's "Content missing" in the menu. Sent elsewhere = signed out meanwhile: the page itself
                // leads to the sign-in and back
                event.preventDefault();
                this.failed();
                if (event.detail?.response?.redirected) {
                    window.location.assign(this.toggleTarget.href);
                }
            }],
            [document, 'visibilitychange', () => this.visibilityChanged()],
        ];
        this.listeners.forEach(([target, name, listener]) => target.addEventListener(name, listener));

        // Stimulus reports the page's own count before connect(): it is drawn already
        this.live = true;
    }

    disconnect() {
        this.live = false;
        this.listeners.forEach(([target, name, listener]) => target.removeEventListener(name, listener));
    }

    opened() {
        this.isOpen = true;
        this.since = this.unseenSince;
        this.seen = false;
        this.unseenSince = null;
        this.load();
    }

    closed() {
        this.isOpen = false;
        this.offerNew(false);
        this.forgetMarks();
    }

    /** "Show new": what arrived while the list was open */
    showNew() {
        // The button goes: the keyboard stays in the menu, at the top of the list
        this.frameTarget.parentElement.focus({ preventScroll: true });
        this.load();
        this.frameTarget.parentElement.scrollTop = 0;
    }

    load() {
        if (this.loading) {
            this.again = true;
            return;
        }

        this.loading = true;
        this.again = false;
        this.pushed = null;
        this.offerNew(false);
        this.offerTryAgain(false);
        // The same address again loads nothing: without a src first, every time is a load
        this.frameTarget.removeAttribute('src');
        this.frameTarget.setAttribute('src', this.since === null ? this.srcValue : `${this.srcValue}?since=${this.since}`);
    }

    loaded() {
        this.loading = false;
        const seenBefore = this.since !== null && this.seen === true;
        this.since ??= this.frameTarget.querySelector('[data-looked-at]')?.dataset.lookedAt ?? null;
        this.show(0);

        if (this.isOpen === false) {
            // Closed before the first list of this look arrived: nobody saw its rows, so the next opening marks them
            // still. What was pushed meanwhile stays on the bell
            this.again = false;
            this.unseenSince = seenBefore ? null : this.since;
            this.show(this.pushed ?? 0);
        } else {
            this.seen = true;
            if (this.again) {
                this.load();
            }
        }
    }

    failed() {
        this.loading = false;
        this.again = false;
        this.frameTarget.removeAttribute('src');
        this.offerTryAgain(true);
        this.offerNew(this.isOpen && this.countTarget.hidden === false && this.hasFailedTarget === false);
    }

    /** A count pushed by the stream */
    unreadTargetConnected(element) {
        if (this.live !== true) {
            return;
        }

        const count = this.countOf(element);
        if (count !== null) {
            this.received(count);
        }
    }

    received(count) {
        if (this.loading) {
            // Counted before or after the list was read - only another look tells; 0 is the list's own "everything read"
            this.again ||= count > 0;
            this.pushed = count;
            return;
        }

        this.show(count);
        this.offerNew(this.isOpen && count > 0);
    }

    countOf(element) {
        const count = parseInt(element.getAttribute('value'), 10);

        return Number.isFinite(count) && count >= 0 ? count : null;
    }

    show(count) {
        const text = count > 99 ? '99+' : String(count);

        this.countTarget.textContent = text;
        // Nothing unread: no badge at all, never a grey "0"
        this.countTarget.hidden = count === 0;
        this.countTarget.classList.toggle('navbar-tool-label-wide', count > 99);
        this.boxTarget.classList.toggle('bg-secondary', count > 0);

        if (this.labelValue) {
            this.toggleTarget.setAttribute('aria-label', this.labelValue.replace('__COUNT__', text));
        }
    }

    offerNew(offered) {
        if (this.hasFreshTarget) {
            this.freshTarget.hidden = !offered;
        }
    }

    /** Only instead of the first list: rows already there say more than an error */
    offerTryAgain(offered) {
        if (this.hasFailedTarget) {
            this.failedTarget.hidden = !offered;
            this.failedTarget.previousElementSibling.hidden = offered;
        }
    }

    forgetMarks() {
        this.frameTarget.querySelectorAll('[data-new]').forEach((row) => {
            row.classList.remove('is-new');
            row.removeAttribute('data-new');
            row.querySelector('[data-new-word]')?.remove();
        });
    }

    close() {
        window.bootstrap?.Dropdown.getInstance(this.toggleTarget)?.hide();
    }

    async visibilityChanged() {
        if (document.visibilityState === 'hidden') {
            this.hiddenAt = Date.now();
            return;
        }

        const hiddenFor = this.hiddenAt === null ? 0 : Date.now() - this.hiddenAt;
        this.hiddenAt = null;
        if (hiddenFor < ASK_AGAIN_AFTER_MS || !this.countsUrlValue) {
            return;
        }

        try {
            const response = await fetch(this.countsUrlValue, { headers: { Accept: 'application/json' }, credentials: 'same-origin' });
            const count = response.status === 200 ? (await response.json()).notifications : null;
            if (this.live && Number.isInteger(count)) {
                this.received(count);
            }
        } catch {
            // Offline: the next page view or the stream is right
        }
    }
}
