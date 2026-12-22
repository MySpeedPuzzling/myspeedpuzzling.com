import { Controller } from '@hotwired/stimulus';

// No answer after this long (the connection broke off): the button works again
const GIVE_UP_MS = 20000;
const PARTNER = '[data-online-join-target="partner"]';

function partnersIn(team) {
    return [...(team?.querySelectorAll(PARTNER) ?? [])]
        .map((field) => ({ name: field.querySelector('input[type="text"]').value.trim(), pick: field.querySelector('select')?.value ?? '' }))
        .filter((partner) => partner.name !== '' || partner.pick !== '');
}

/**
 * The online venue's check-in form (templates/online_venue/page.html.twig, docs/features/online-competitions/venue.md §3)
 * goes out once: a second tap on "Check in" does nothing while the first one is on its way, and the button says it is
 * working. It works again after the browser's Back, and when no answer came. The server knows a second request of the
 * same form anyway (VenueCheckInRepeat) - this only spares the guest the doubt.
 * With several competitions open it shows the partner questions of the chosen one (venue-parts.md §9).
 * A name typed for one round can be taken for a later one of the same size ("Same partner as in Pairs A"), and "I don't
 * know yet" goes while a name stands there: the name is the answer.
 * Turnstile's own controller decides when the button may be pressed at all; its token is used up once sent, so a form
 * that works again asks for a new one.
 */
export default class extends Controller {
    static targets = ['submit', 'label', 'busy', 'teams', 'later', 'same', 'passcode'];

    connect() {
        this.sent = false;
        this.onPageShow = () => this.unlock();
        window.addEventListener('pageshow', this.onPageShow);
        this.onTyped = () => this.paintTeams();
        // A co-puzzler picked fills the name in a listener further in (online_join_controller.js) - both events pass here after it
        ['input', 'change'].forEach((type) => this.element.addEventListener(type, this.onTyped));
        this.paintTeams();
    }

    disconnect() {
        window.removeEventListener('pageshow', this.onPageShow);
        ['input', 'change'].forEach((type) => this.element.removeEventListener(type, this.onTyped));
        clearTimeout(this.timer);
    }

    chooseEvent(event) {
        this.teamsTargets.forEach((teams) => {
            teams.hidden = teams.dataset.venueTeams !== event.target.value;
        });

        // Each event's door decides whether it asks this person for the passcode (VenueDoor) - the server decides again
        if (this.hasPasscodeTarget) {
            const asks = this.passcodeTarget.dataset.passcodeEvents.split(' ').includes(event.target.value);
            const field = this.passcodeTarget.querySelector('input');
            this.passcodeTarget.hidden = !asks;
            field.disabled = !asks;
            field.required = asks;
        }
    }

    paintTeams() {
        this.laterTargets.forEach((later) => {
            const named = partnersIn(later.closest('[data-venue-team]')).length > 0;
            later.hidden = named;

            if (named) {
                later.querySelector('input').checked = false;
            }
        });

        this.sameTargets.forEach((button) => {
            const from = this.namedBefore(button);
            button.hidden = from === null || partnersIn(this.team(button.dataset.into)).length > 0;

            if (from !== null) {
                button.textContent = button.dataset.label.replace('%round%', () => from.dataset.roundName);
            }
        });
    }

    useSame(event) {
        const button = event.currentTarget;
        const from = this.namedBefore(button);
        const into = this.team(button.dataset.into);

        if (from === null || !into) {
            return;
        }

        into.open = true;
        const fields = [...into.querySelectorAll(PARTNER)];

        partnersIn(from).forEach((partner, index) => {
            const field = fields[index];

            if (!field) {
                return;
            }

            const pick = field.querySelector('select');
            field.hidden = false;
            field.querySelector('input[type="text"]').value = partner.name;

            if (pick && partner.pick !== '') {
                // TomSelect tells the join form's controller itself
                if (pick.tomselect) {
                    pick.tomselect.setValue(partner.pick);
                } else {
                    pick.value = partner.pick;
                    pick.dispatchEvent(new Event('change', { bubbles: true }));
                }
            }
        });

        const summary = into.querySelector('summary');
        this.paintTeams();
        // The button is gone: the keyboard goes on where the names are now
        summary?.focus();
    }

    /** The nearest earlier question of the same size that has a name */
    namedBefore(button) {
        return button.dataset.from.split(' ').map((id) => this.team(id)).filter((team) => team && partnersIn(team).length > 0).pop() ?? null;
    }

    team(id) {
        return this.element.querySelector(`[data-venue-team="${id}"]`);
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
