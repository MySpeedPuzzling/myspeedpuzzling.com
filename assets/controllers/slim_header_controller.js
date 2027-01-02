import { Controller } from '@hotwired/stimulus';

const COMPUTER = '(min-width: 992px)';

// As in _player-header-slim.scss: a phone held sideways and one with very large letters let the row scroll away
const HIGH_ENOUGH = '(min-height: 26em)';

// An iPad's app goes on in the row's colour above it (native_window_strips.js)
const CHANGED_EVENT = 'msp:page-bar-changed';

/**
 * The small header of the player pages (components/PlayerHeader.html.twig, _player-header-slim.scss) while the page
 * scrolls. It is in the page once, so there is one ⋯ and one row of tabs to reach.
 *
 * - Below 992 px CSS alone keeps it under the site's header. `is-stuck` only says that it stands there: the Android app's bar
 *   and what is docked under it turn grey together (_native-app.scss). In a low window nothing stays and the height is 0.
 * - From 992 px it becomes the thin bar once it has scrolled away: `is-thin` beside `is-stuck`. It keeps its height in the page,
 *   so nothing under it moves; going back it takes its own place when that place is as low as the bar, so there is no moment
 *   without either. `is-thin` comes and goes only with that height: a tablet turned on its side has the wide styles before the
 *   script hears of it, and the row, stuck upright, left the page 110 px shorter.
 * - While a window is open it stays or scrolls away as it did before (`is-kept`): in the Android app the keyboard makes the
 *   page lower than 26em, and the header behind the window went and came back with every tap into a field.
 *
 * `--compact-bar-height` on <html> is the height of what stands there, as compact_bar_controller.js publishes it: "Jump to me",
 * anchors and the lists' own sticky parts land below it.
 */
export default class extends Controller {
    static targets = ['start', 'row'];

    connect() {
        this.computer = window.matchMedia(COMPUTER);
        this.highEnough = window.matchMedia(HIGH_ENOUGH);
        this.arrange = () => this.watch();
        this.arrived = () => this.element.classList.remove('is-arriving');
        this.kept = null;
        this.keep = () => {
            this.kept ??= this.highEnough.matches;
            this.element.classList.toggle('is-kept', this.kept);
        };
        this.letGo = () => {
            if (document.querySelector('.modal.show') === null) {
                this.kept = null;
                this.element.classList.remove('is-kept');
                this.arrange();
            }
        };

        this.arrived();
        this.rowTarget.addEventListener('animationend', this.arrived);
        window.addEventListener('resize', this.arrange, { passive: true });
        // A tablet that is turned: WebKit often sends `resize` while the query still has its old answer, and no other one after it
        this.computer.addEventListener?.('change', this.arrange);
        this.highEnough.addEventListener?.('change', this.arrange);
        document.addEventListener('show.bs.modal', this.keep);
        document.addEventListener('hidden.bs.modal', this.letGo);

        if (typeof ResizeObserver !== 'undefined') {
            // The letters may arrive later, or grow with the browser's own setting
            this.sizes = new ResizeObserver(() => this.publishHeight());
            this.sizes.observe(this.rowTarget);
        }

        this.watch();

        // A page kept for Back brings the class along, so nothing changes any more
        if (this.isStuck()) {
            this.tell();
        }
    }

    disconnect() {
        this.forget();
        this.sizes?.disconnect();
        this.rowTarget.removeEventListener('animationend', this.arrived);
        window.removeEventListener('resize', this.arrange);
        this.computer.removeEventListener?.('change', this.arrange);
        this.highEnough.removeEventListener?.('change', this.arrange);
        document.removeEventListener('show.bs.modal', this.keep);
        document.removeEventListener('hidden.bs.modal', this.letGo);
        this.element.classList.remove('is-kept');

        // Turbo keeps <html> between pages - the next one may have no header
        document.documentElement.style.removeProperty('--compact-bar-height');

        // The row has left the page already
        if (this.isStuck()) {
            this.tell();
        }
    }

    /** Anew after every change of the window: the site's header may have another height, the row another form */
    watch() {
        this.forget();

        // Turned from one form into the other (a tablet on its side): the next look decides anew
        if (this.asComputer !== undefined && this.asComputer !== this.computer.matches) {
            this.element.classList.remove('is-arriving');
            this.letScroll();
        }

        this.asComputer = this.computer.matches;
        this.publishHeight();

        if (!this.stays()) {
            this.letScroll();

            return;
        }

        if (typeof IntersectionObserver === 'undefined') {
            return;
        }

        const header = this.headerHeight();

        if (this.computer.matches) {
            this.look(this.element, header, (entry) => entry.isIntersecting === false && entry.boundingClientRect.top < header && this.stick(true));
            this.look(this.element, header + this.height, (entry) => entry.isIntersecting && this.stick(false));

            return;
        }

        // The row reaches 1 px under the site's header
        const line = Math.max(0, header - 1);
        this.look(this.startTarget, line, (entry) => this.stick(entry.isIntersecting === false && entry.boundingClientRect.top < line));
    }

    stays() {
        return this.computer.matches || (this.kept ?? this.highEnough.matches);
    }

    look(element, line, tell) {
        const observer = new IntersectionObserver((entries) => tell(entries[entries.length - 1]), { rootMargin: `-${line}px 0px 0px 0px` });

        observer.observe(element);
        this.observers.push(observer);
    }

    forget() {
        this.observers?.forEach((observer) => observer.disconnect());
        this.observers = [];
    }

    isStuck() {
        return this.element.classList.contains('is-stuck');
    }

    /** Both forms: a page kept for Back may come from a wide window into a low one, where nobody watches the row */
    letScroll() {
        const { classList } = this.element;

        if (classList.contains('is-stuck') || classList.contains('is-thin')) {
            this.beThin(false);
            classList.remove('is-stuck');
            this.tell();
        }
    }

    /** The thin bar, and its place in the page as high as the row was */
    beThin(thin) {
        this.element.style.height = thin ? `${this.element.getBoundingClientRect().height}px` : '';
        this.element.classList.toggle('is-thin', thin);
    }

    /** Never from heightOfTheBar(), where the class comes and goes unseen */
    tell() {
        document.dispatchEvent(new CustomEvent(CHANGED_EVENT));
    }

    stick(stuck) {
        const thin = stuck && this.computer.matches;

        // A copy for Back may have been taken in the other form
        if (this.isStuck() === stuck && this.element.classList.contains('is-thin') === thin) {
            return;
        }

        if (this.computer.matches) {
            // Its list opened in the other form would stand beside its button
            this.element.querySelectorAll('[data-bs-toggle="dropdown"]').forEach((toggle) => {
                window.bootstrap?.Dropdown.getInstance(toggle)?.hide();
            });
            this.element.classList.toggle('is-arriving', stuck);
        }

        this.beThin(thin);
        this.element.classList.toggle('is-stuck', stuck);
        this.tell();
    }

    /** The height of the row while it stays, also before it does */
    publishHeight() {
        if (!this.stays()) {
            this.height = 0;
            document.documentElement.style.setProperty('--compact-bar-height', '0px');

            return;
        }

        this.height = this.computer.matches ? this.heightOfTheBar() : this.rowTarget.offsetHeight - (this.headerHeight() > 0 ? 1 : 0);

        if (this.height > 0) {
            document.documentElement.style.setProperty('--compact-bar-height', `${this.height}px`);
        }
    }

    // Read in one go, so nobody sees it
    heightOfTheBar() {
        const isThin = this.element.classList.contains('is-thin');

        if (!isThin) {
            this.beThin(true);
        }

        const height = this.rowTarget.offsetHeight;

        if (!isThin) {
            this.beThin(false);
        }

        return height;
    }

    headerHeight() {
        return Number.parseFloat(getComputedStyle(document.documentElement).getPropertyValue('--header-height')) || 0;
    }
}
