/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { visit } from '@hotwired/turbo';

// The code lets somebody in for half an hour (StopwatchJoinCode::VALID_MINUTES): shown, it is always good for a while
const AGAIN_AFTER_MS = 20 * 60_000;
const LOOK_EVERY_MS = 60_000;

/**
 * The code for the others (templates/stopwatch_people/_code.html.twig): asks for it as soon as it is on the page, and again while
 * somebody looks at it. Showing it again shows the same one. Without an answer the button is there, and a tap tries once more.
 * The sign-in page is no answer either, nor is an old token: the button, and a tap on it loads the page anew, which asks for both
 */
export default class extends Controller {
    static targets = ['form', 'frame', 'button'];

    connect() {
        this.askedAt = 0;
        // Turbo would write "Content missing" over a code that is still good
        this.onMissing = (event) => event.preventDefault();
        // A refusal draws an empty place
        this.onDrawn = () => this.showButton();
        this.frameTarget.addEventListener('turbo:frame-missing', this.onMissing);
        this.frameTarget.addEventListener('turbo:frame-render', this.onDrawn);
        this.look = () => {
            if (document.visibilityState !== 'hidden' && navigator.onLine !== false && Date.now() - this.askedAt > AGAIN_AFTER_MS) {
                this.askedAt = Date.now();
                this.formTarget.requestSubmit();
            }
        };
        this.timer = window.setInterval(this.look, LOOK_EVERY_MS);
        document.addEventListener('visibilitychange', this.look);
        document.addEventListener('msp:shown-again', this.look);
        window.addEventListener('online', this.look);
        this.look();
        this.buttonTarget.classList.toggle('d-none', this.askedAt > 0);
    }

    disconnect() {
        window.clearInterval(this.timer);
        document.removeEventListener('visibilitychange', this.look);
        document.removeEventListener('msp:shown-again', this.look);
        window.removeEventListener('online', this.look);
        this.frameTarget.removeEventListener('turbo:frame-missing', this.onMissing);
        this.frameTarget.removeEventListener('turbo:frame-render', this.onDrawn);
    }

    answered(event) {
        const { success, fetchResponse, formSubmission } = event.detail;
        const isSignIn = fetchResponse?.redirected === true;

        if (success && !isSignIn) {
            this.buttonTarget.classList.add('d-none');

            return;
        }

        this.askedAt = 0;
        this.showButton();

        // By itself it asks without a button
        if (formSubmission?.submitter && (isSignIn || fetchResponse?.statusCode === 422)) {
            visit(window.location.href);
        }
    }

    // One that is shown already stays: it is the same one
    showButton() {
        this.buttonTarget.classList.toggle('d-none', this.frameTarget.childElementCount > 0);
    }
}
