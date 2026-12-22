/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';

/**
 * The venue's door for a guest (templates/online_venue/page.html.twig, venue.md "As built: A1"): one solid button -
 * "Sign in with MySpeedPuzzling" - and the guest's way an outline "Check in as a guest" under it, which opens the
 * passcode + name form in place. The robot check (Turnstile) starts only then: its controller is put on the form at that
 * moment, never under a hidden form. Without this script the button is a link to the same form (?form=1). Once open,
 * the form's own button is the one solid button: "Sign in" becomes the outline one, as the page renders an open form.
 */
export default class extends Controller {
    static targets = ['open', 'form', 'instead', 'signIn'];

    open(event) {
        if (!this.hasFormTarget) {
            return;
        }

        event.preventDefault();
        this.openTarget.hidden = true;
        this.formTarget.hidden = false;
        this.signInTargets.forEach((button) => {
            button.classList.replace('btn-primary', 'btn-outline-primary');
        });
        // "I'm playing instead of …" under Other options is a field of this form: it comes with it
        this.insteadTargets.forEach((field) => {
            field.hidden = false;
        });

        const form = this.formTarget.querySelector('form');

        if (form?.hasAttribute('data-venue-turnstile-later')) {
            form.removeAttribute('data-venue-turnstile-later');
            form.dataset.controller = `${form.dataset.controller} turnstile`;
        }

        const first = form?.querySelector('input:not([type="hidden"]):not([disabled])');
        first?.focus({ preventScroll: true });
        this.formTarget.scrollIntoView?.({ block: 'nearest' });
    }
}
