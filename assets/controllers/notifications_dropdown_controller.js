import { Controller } from '@hotwired/stimulus';

/**
 * The bell's dropdown (docs/features/notifications.md "The dropdown"): every opening asks for the newest notifications
 * into their frame - the rows of the opening before stay visible meanwhile, without their marks, and they stay when the
 * load fails. Before the first list grey shapes stand there, and "Try again" when it takes long or fails
 * (loading_place_controller.js on the frame). Nothing loads on a page view that never opens it. The answer has marked
 * everything read, so the bell goes out.
 *
 * The bell (docs/features/notifications.md "The bell's count"): a number = news about the reader, a small dot = only new
 * finishes of puzzlers they follow, nothing = nothing new.
 *
 * What is new is marked for as long as the list stays open: the answer says when it looked (`data-looked-at`), and a
 * load within the same opening sends it back (`?since=`), so "Show new" keeps the marks of the rows already there.
 * Closing the list is having seen it: the marks go. While it is open "Show all" says how much more is new and takes the
 * look to the page (`data-all`, `data-all-url` of the answer).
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

const NOTHING_NEW = { aboutYou: 0, finishes: false };
const isLit = (bell) => bell.aboutYou > 0 || bell.finishes;

export default class extends Controller {
    static targets = ['frame', 'count', 'box', 'toggle', 'unread', 'fresh', 'all'];

    static values = {
        src: String,
        countsUrl: String,
        labels: Object,
    };

    connect() {
        this.isOpen = false;
        this.loading = false;
        this.again = false;
        this.since = null;
        this.unseenSince = null;
        this.pushed = null;
        this.hiddenAt = null;
        this.plainAll = this.hasAllTarget ? { text: this.allTarget.textContent, url: this.allTarget.getAttribute('href') } : null;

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
            [this.frameTarget, 'loading-place:again', () => this.load()],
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
        this.showAll(null);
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
        this.frameTarget.dispatchEvent(new CustomEvent('loading-place:waiting'));
        // The same address again loads nothing: without a src first, every time is a load
        this.frameTarget.removeAttribute('src');
        this.frameTarget.setAttribute('src', this.since === null ? this.srcValue : `${this.srcValue}?since=${this.since}`);
    }

    loaded() {
        this.loading = false;
        const seenBefore = this.since !== null && this.seen === true;
        const look = this.frameTarget.querySelector('[data-looked-at]')?.dataset ?? null;
        this.since ??= look?.lookedAt ?? null;
        this.show(NOTHING_NEW);

        if (this.isOpen === false) {
            // Closed before the first list of this look arrived: nobody saw its rows, so the next opening marks them
            // still. What was pushed meanwhile stays on the bell
            this.again = false;
            this.unseenSince = seenBefore ? null : this.since;
            this.show(this.pushed ?? NOTHING_NEW);
        } else {
            this.seen = true;
            this.showAll(look);
            if (this.again) {
                this.load();
            }
        }
    }

    failed() {
        this.loading = false;
        this.again = false;
        this.frameTarget.removeAttribute('src');
        // Rows already there say more than an error; without them "Try again" stands in their place
        const hasRows = this.frameTarget.querySelector('.ls, .ls-words') === null;
        this.offerNew(this.isOpen && this.countTarget.hidden === false && hasRows);
    }

    /** What the stream pushed */
    unreadTargetConnected(element) {
        if (this.live !== true) {
            return;
        }

        const aboutYou = parseInt(element.getAttribute('value'), 10);
        if (Number.isFinite(aboutYou) && aboutYou >= 0) {
            this.received({ aboutYou, finishes: element.hasAttribute('data-finishes') });
        }
    }

    received(bell) {
        if (this.loading) {
            // Counted before or after the list was read - only another look tells; nothing new is the list's own
            // "everything read"
            this.again ||= isLit(bell);
            this.pushed = bell;
            return;
        }

        this.show(bell);
        this.offerNew(this.isOpen && isLit(bell));
    }

    show(bell) {
        const text = bell.aboutYou > 99 ? '99+' : String(bell.aboutYou);

        this.countTarget.textContent = bell.aboutYou > 0 ? text : '';
        // Nothing new: no badge at all, never a grey "0"
        this.countTarget.hidden = !isLit(bell);
        this.countTarget.classList.toggle('navbar-tool-label-wide', bell.aboutYou > 99);
        this.countTarget.classList.toggle('navbar-tool-label-dot', bell.aboutYou === 0);
        this.boxTarget.classList.toggle('bg-secondary', isLit(bell));

        const { none, finishes, about_you: aboutYou } = this.labelsValue;
        const label = bell.aboutYou > 0 ? aboutYou?.replace('__COUNT__', text) : (bell.finishes ? finishes : none);
        if (label) {
            this.toggleTarget.setAttribute('aria-label', label);
        }
    }

    /** "Show all, 14 more new" with the address that keeps this look, or the plain one again */
    showAll(look) {
        if (this.plainAll === null) {
            return;
        }

        this.allTarget.textContent = look?.all ?? this.plainAll.text;
        this.allTarget.setAttribute('href', look?.allUrl ?? this.plainAll.url);
    }

    offerNew(offered) {
        if (this.hasFreshTarget) {
            this.freshTarget.hidden = !offered;
        }
    }

    forgetMarks() {
        this.frameTarget.querySelectorAll('[data-new]').forEach((row) => {
            row.classList.remove('is-new');
            row.removeAttribute('data-new');
            row.querySelector('[data-new-word]')?.remove();
        });
        // "New for you" is "For you" from now on, "New finishes" is the day of its newest one
        this.frameTarget.querySelectorAll('[data-new-heading]').forEach((heading) => {
            heading.textContent = heading.dataset.newHeading;
            heading.classList.remove('is-new');
            heading.removeAttribute('data-new-heading');
        });
        // ... and the same day is not said twice
        let before = null;
        this.frameTarget.querySelectorAll('.ntf-heading').forEach((heading) => {
            if (heading.textContent === before) {
                heading.remove();
            }
            before = heading.textContent;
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
            const counts = response.status === 200 ? await response.json() : null;
            if (this.live && Number.isInteger(counts?.notifications)) {
                this.received({ aboutYou: counts.notifications, finishes: counts.newFinishes === true });
            }
        } catch {
            // Offline: the next page view or the stream is right
        }
    }
}
