import { askBeforeBack } from './back_question.js';

// Said on the document by the guard whose question was answered "no": nobody leaves, every form is guarded as before
const STAYS = 'organizer:stays';

/**
 * Asks before something typed on an organiser page is lost (docs/features/organizer-pages.md "Leaving"): a link (a Turbo
 * visit), Back and Forward, another form of the page, and - in the browser's own words - closing the tab, a reload and a
 * full page load. `isUnsaved()` decides, `question` is what is asked. Our shells ask the `beforeunload` listener as the
 * Me tab is left (native_unsaved_work.js). `otherQuestion` is asked instead when another long form of the page is saved:
 * "Leave anyway?" makes no sense to somebody who has just pressed Save.
 */
export class LeaveGuard {
    constructor(form, isUnsaved, question, win = window, otherQuestion = '') {
        this.form = form;
        this.isUnsaved = isUnsaved;
        this.question = question;
        this.otherQuestion = otherQuestion || question;
        this.win = win;
        // This form is on its way, or the reader said yes: asked once only
        this.leaving = false;
        // The address that takes along everything typed (carries())
        this.carrying = null;

        this.onBeforeUnload = event => {
            if (this.unsaved()) {
                event.preventDefault();
                event.returnValue = '';
            }
        };
        this.onBeforeVisit = event => {
            if (this.carrying !== null && event.detail?.url === this.carrying) {
                this.leaving = true;

                return;
            }

            if (!event.defaultPrevented && !this.samePage(event.detail?.url) && !this.mayLeave()) {
                event.preventDefault();
                this.sayStays();
            }
        };
        this.onSubmit = event => {
            if (event.target === form) {
                // Never read again later: Turbo prevents every submit it sends itself (another form's "no" is STAYS)
                this.leaving = !event.defaultPrevented;
            } else if (!event.defaultPrevented && !event.target.closest('turbo-frame') && !this.mayLeave(this.questionFor(event.target))) {
                event.preventDefault();
                this.sayStays();
            }
        };
        this.onStays = () => { this.leaving = false; };
        // Not saved, whichever form it was: what was typed is still here
        this.onSubmitEnd = event => {
            if (event.detail?.success !== true && (event.target === form || !event.target.closest?.('turbo-frame'))) {
                this.leaving = false;
            }
        };

        win.addEventListener('beforeunload', this.onBeforeUnload);
        this.stopAskingBack = askBeforeBack(event => this.popped(event));
        win.document.addEventListener('turbo:before-visit', this.onBeforeVisit);
        win.document.addEventListener('submit', this.onSubmit);
        win.document.addEventListener(STAYS, this.onStays);
        win.document.addEventListener('turbo:submit-end', this.onSubmitEnd);
    }

    stop() {
        this.win.removeEventListener('beforeunload', this.onBeforeUnload);
        this.stopAskingBack();
        this.win.document.removeEventListener('turbo:before-visit', this.onBeforeVisit);
        this.win.document.removeEventListener('submit', this.onSubmit);
        this.win.document.removeEventListener(STAYS, this.onStays);
        this.win.document.removeEventListener('turbo:submit-end', this.onSubmitEnd);
    }

    /** Where this page stands in the history - called while it is the page in front */
    remember() {
        this.index = this.win.history.state?.turbo?.restorationIndex ?? null;
    }

    /** A link whose address brings back all that was typed is not asked about */
    carries(url) {
        this.carrying = url;
    }

    unsaved() {
        return !this.leaving && this.isUnsaved();
    }

    sayStays() {
        this.win.document.dispatchEvent(new this.win.CustomEvent(STAYS));
    }

    questionFor(form) {
        return form.matches('[data-controller~="organizer-edit-form"]') ? this.otherQuestion : this.question;
    }

    mayLeave(question = this.question) {
        if (this.unsaved() && !this.win.confirm(question)) {
            return false;
        }

        this.leaving = true;

        return true;
    }

    // Only a jump within the page ("#night-…")
    samePage(url) {
        const to = url === undefined ? null : new URL(url, this.win.location.href);

        return to !== null && to.hash !== '' && to.pathname === this.win.location.pathname;
    }

    // The address has changed already when this is heard: "No" sends the browser back to where it was
    popped(event) {
        if (this.returning) {
            this.returning = false;
            event.stopImmediatePropagation();

            return;
        }

        const index = event.state?.turbo?.restorationIndex;

        if (this.index === null || index === undefined || index === this.index || this.mayLeave()) {
            return;
        }

        event.stopImmediatePropagation();
        this.returning = true;
        this.win.history.go(this.index - index);
    }
}
