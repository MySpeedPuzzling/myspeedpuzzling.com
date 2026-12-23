import { Controller } from '@hotwired/stimulus';
import { scrollBehavior } from '../reduced_motion.js';

// No answer after this long (the connection broke off): the button works again
const GIVE_UP_MS = 20000;
const PARTNER = '[data-online-join-target="partner"]';

function partnersIn(team) {
    return [...(team?.querySelectorAll(PARTNER) ?? [])]
        .map((field) => ({ name: field.querySelector('input[type="text"]').value.trim(), pick: field.querySelector('select')?.value ?? '' }))
        .filter((partner) => partner.name !== '' || partner.pick !== '');
}

/**
 * The online venue's check-in form (templates/online_venue/page.html.twig, docs/features/online-competitions/venue.md §3
 * and "As built: A1") goes out once: a second tap does nothing while the first one is on its way, and the button says it
 * is working. It works again after the browser's Back, and when no answer came. The server knows a second request of the
 * same form anyway (VenueCheckInRepeat) - this only spares the guest the doubt.
 * **Two steps, one form**: the check-in step's button ("Check in", or "Puzzle as …") sends it; for somebody who plays in a
 * pair or team round the server answers with the partner step ("Who is your partner?" + Check in + "I'll tell the
 * organiser later", only for their rounds), the check-in step's fields kept out of sight. The event's name above the
 * partner step goes back: the check-in step again, its next POST a check-in step's own again - the typed partners go
 * along only to be filled in again. Without this script the server's page shows the partner step alone.
 * A name typed for one round can be taken for a later one of the same size ("Same partner as in Pairs A").
 * Turnstile's own controller decides when the check-in step's button may be pressed at all; its token is used up once
 * sent, so a form that works again asks for a new one. Its widget stays with the form under the partner step: a partner
 * step the server just asked (`data-venue-pass-held`, VenuePartnerStepPass) may be answered at once, the pass being good
 * for that one answer - shown again (a refusal), after Back or once a tap went out, its buttons wait for the widget too.
 * A refusal about the check-in step's own fields opens on that step, the partner step's answers along out of sight.
 */
export default class extends Controller {
    static targets = ['submit', 'label', 'busy', 'teams', 'same', 'checkIn', 'partnerStep', 'back', 'match'];

    connect() {
        this.sent = false;
        // A guest's robot check: nothing goes out before it passed (turnstile:passed) - also from a partner step a page
        // opens on (an answer about a partner) while the new check runs in the check-in step
        this.unchecked = this.element.querySelector('[data-turnstile-target="widget"]') !== null;
        // The server just left a pass for the partner step's answer: its buttons need not wait for the widget (once)
        this.held = this.hasPartnerStepTarget && this.partnerStepTarget.hasAttribute('data-venue-pass-held');
        this.submitter = null;
        this.onPageShow = () => this.unlock();
        window.addEventListener('pageshow', this.onPageShow);
        this.onTyped = () => this.paintTeams();
        // A co-puzzler picked fills the name in a listener further in (online_join_controller.js) - both events pass here after it
        ['input', 'change'].forEach((type) => this.element.addEventListener(type, this.onTyped));
        this.paintTeams();

        if (this.hasMatchTarget) {
            // "Is this you?": the steps before it are answered - they go along out of sight
            this.show('match', false);
        } else if (this.hasPartnerStepTarget && !this.partnerStepTarget.hidden) {
            // The server's answer to the check-in step: the check-in step's fields go along out of sight
            this.show('partners', false);
        }

        if (this.unchecked) {
            this.paint();
        }
    }

    disconnect() {
        window.removeEventListener('pageshow', this.onPageShow);
        ['input', 'change'].forEach((type) => this.element.removeEventListener(type, this.onTyped));
        clearTimeout(this.timer);
    }

    /** The check-in step's first field the browser finds missing - said there before anything goes out */
    missingInCheckIn() {
        const missing = [...this.checkInTarget.querySelectorAll('input:not([type="hidden"]), select, textarea')]
            .find((field) => !field.disabled && !field.checkValidity());

        if (missing) {
            missing.reportValidity();
            missing.focus();
        }

        return missing !== undefined;
    }

    /**
     * Back to the check-in step: what was typed there may change, so its button sends a check-in step again - the
     * partner step's own fields stay out of it (the server asks again for whom it is then), the typed partners go along
     * with `partners_back` only to be filled in again on the partner step it may answer with
     */
    back() {
        this.partnerStepTarget.querySelectorAll('[data-venue-partner-field], button[type="submit"]').forEach((field) => {
            field.disabled = true;
        });
        this.partnerStepTarget.querySelectorAll('[data-venue-partners-back]').forEach((field) => {
            field.disabled = false;
        });
        this.show('check-in', true);
    }

    /**
     * The robot check ran out (or failed) - Turnstile's controller says so (`turnstile:expired`): nothing may go out with
     * the used token until the widget passed again. What they typed stays.
     */
    checkLost() {
        this.unchecked = true;
        this.paint();
    }

    checkPassed() {
        this.unchecked = false;
        this.paint();
    }

    show(step, moveFocus) {
        const partners = step === 'partners';
        this.checkInTarget.hidden = step !== 'check-in';

        if (this.hasPartnerStepTarget) {
            this.partnerStepTarget.hidden = !partners;
        }

        if (this.hasBackTarget) {
            this.backTarget.hidden = !partners;
        }

        // "Other options" under the form belong to the check-in step, and so does "Sign in with MySpeedPuzzling" above it
        document.querySelectorAll('[data-venue-check-in-only]').forEach((element) => {
            element.hidden = step !== 'check-in';
        });

        this.element.dataset.venueShownStep = step;

        if (moveFocus) {
            const first = partners
                ? this.partnerStepTarget.querySelector('.online-venue-team input[type="text"]:not([disabled])')
                : this.checkInTarget.querySelector('input:not([type="hidden"]):not([disabled])') ?? this.submitTarget;
            first?.focus({ preventScroll: true });
            this.element.scrollIntoView?.({ block: 'start', behavior: scrollBehavior() });
        }
    }

    paintTeams() {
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

        this.paintTeams();
        // The button is gone: the keyboard goes on where the names are now
        fields[0]?.querySelector('input[type="text"]')?.focus();
    }

    /** The nearest earlier question of the same size that has a name */
    namedBefore(button) {
        return button.dataset.from.split(' ').map((id) => this.team(id)).filter((team) => team && partnersIn(team).length > 0).pop() ?? null;
    }

    team(id) {
        return this.element.querySelector(`[data-venue-team="${id}"]`);
    }

    lock(event) {
        // The form is novalidate (the server says it too): from the check-in step the browser says what is missing first
        if (!this.sent && this.element.dataset.venueShownStep !== 'partners' && this.element.dataset.venueShownStep !== 'match' && this.missingInCheckIn()) {
            event.preventDefault();

            return;
        }

        if (this.sent) {
            event.preventDefault();

            return;
        }

        this.sent = true;
        this.submitter = event.submitter ?? null;
        // After the browser has read the form: a button disabled now would leave its own value out ("I'll tell the organiser later")
        setTimeout(() => this.paint(), 0);
        this.timer = setTimeout(() => this.unlock(), GIVE_UP_MS);
    }

    unlock() {
        clearTimeout(this.timer);

        if (!this.sent) {
            return;
        }

        this.sent = false;
        this.submitter = null;
        // The tap may have reached the server and used the pass up: from now on the widget counts
        this.held = false;
        this.paint();

        if (this.element.querySelector('[data-turnstile-target="widget"]') && window.turnstile) {
            // Used up: nothing goes out again before the new check passed (turnstile:passed)
            this.unchecked = true;
            this.paint();
            window.turnstile.reset();
        }
    }

    paint() {
        this.submitTarget.disabled = this.sent || this.unchecked;
        this.submitTarget.setAttribute('aria-busy', this.sent ? 'true' : 'false');
        this.labelTarget.hidden = this.sent;
        this.busyTarget.hidden = !this.sent;

        this.element.querySelectorAll('[data-venue-busy-button]').forEach((button) => {
            const working = this.sent && button === this.submitter;
            const spared = this.held && button.closest('[data-venue-partner-step]') !== null;
            button.disabled = this.sent || (this.unchecked && !spared);
            button.setAttribute('aria-busy', working ? 'true' : 'false');
            button.querySelector('[data-venue-busy-label]').hidden = working;
            button.querySelector('[data-venue-busy]').hidden = !working;
        });
    }
}
