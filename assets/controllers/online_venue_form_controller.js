import { Controller } from '@hotwired/stimulus';

// No answer after this long (the connection broke off): the button works again
const GIVE_UP_MS = 20000;

/**
 * The online venue's check-in form (templates/online_venue/page.html.twig, docs/features/online-competitions/venue.md §3)
 * goes out once: a second tap on "Check in" does nothing while the first one is on its way, and the button says it is
 * working. It works again after the browser's Back, and when no answer came. The server knows a second request of the
 * same form anyway (VenueCheckInRepeat) - this only spares the guest the doubt.
 * With several competitions open it shows the partner questions of the chosen one (venue-parts.md §9).
 * Turnstile's own controller decides when the button may be pressed at all; its token is used up once sent, so a form
 * that works again asks for a new one.
 */
export default class extends Controller {
    static targets = ['submit', 'label', 'busy', 'teams'];

    connect() {
        this.sent = false;
        this.onPageShow = () => this.unlock();
        window.addEventListener('pageshow', this.onPageShow);
    }

    disconnect() {
        window.removeEventListener('pageshow', this.onPageShow);
        clearTimeout(this.timer);
    }

    chooseEvent(event) {
        this.teamsTargets.forEach((teams) => {
            teams.hidden = teams.dataset.venueTeams !== event.target.value;
        });
    }

    lock(event) {
        if (this.sent) {
            event.preventDefault();

            return;
        }

        this.sent = true;
        this.paint();
        this.timer = setTimeout(() => this.unlock(), GIVE_UP_MS);
    }

    unlock() {
        clearTimeout(this.timer);

        if (!this.sent) {
            return;
        }

        this.sent = false;
        this.paint();

        if (this.element.querySelector('[data-turnstile-target="widget"]') && window.turnstile) {
            this.submitTarget.disabled = true;
            window.turnstile.reset();
        }
    }

    paint() {
        this.submitTarget.disabled = this.sent;
        this.submitTarget.setAttribute('aria-busy', this.sent ? 'true' : 'false');
        this.labelTarget.hidden = this.sent;
        this.busyTarget.hidden = !this.sent;
    }
}
