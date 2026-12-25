/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { showFirstWrongField } from '../first_wrong_field.js';
import { LeaveGuard } from '../organizer_leave_guard.js';

/**
 * A step of a wizard (templates/event_wizard/_page.html.twig), on its <form>:
 * - a refused answer is scrolled to and its field takes the focus, a fold it stands in opens
 * - so does a field the browser itself refuses before sending (a capacity of 0 under the Extras' closed "More options"):
 *   a browser neither focuses nor names a field in a closed <details>, Continue would just do nothing
 * - leaving with an answer that is not saved asks first (LeaveGuard) - Continue saves, Back does not. What counts is what the
 *   reader changed: the answers are read at the first touch or key, after every picker has put its own value in. Without a
 *   `leave` question nothing is asked (a form whose answers stand in the address)
 * Without JavaScript the errors stand beside their fields all the same.
 */
export default class extends Controller {
    static values = { leave: String, refused: Boolean };

    connect() {
        this.before = null;
        this.onFirst = () => { this.before ??= this.answers(); };
        ['pointerdown', 'keydown', 'focusin'].forEach(name => this.element.addEventListener(name, this.onFirst, true));
        this.guard = this.hasLeaveValue ? new LeaveGuard(this.element, () => this.refusedValue || (this.before !== null && this.before !== this.answers()), this.leaveValue) : null;
        this.guard?.remember();

        // `invalid` does not bubble: caught on the way down, once per refused Continue (the first field the browser names)
        this.onInvalid = (event) => this.openFoldOf(event.target);
        this.element.addEventListener('invalid', this.onInvalid, true);

        // Turbo scrolls a page it brings to the top first; a refused form (422) brings no load
        this.frame = requestAnimationFrame(() => { this.frame = requestAnimationFrame(() => this.showProblem()); });
    }

    disconnect() {
        ['pointerdown', 'keydown', 'focusin'].forEach(name => this.element.removeEventListener(name, this.onFirst, true));
        this.element.removeEventListener('invalid', this.onInvalid, true);
        cancelAnimationFrame(this.frame);
        cancelAnimationFrame(this.invalidFrame);
        this.guard?.stop();
    }

    openFoldOf(field) {
        // One Continue fires `invalid` for every refused field in page order and the browser names the first: only that one
        if (this.invalidSeen) {
            return;
        }

        this.invalidSeen = true;
        setTimeout(() => { this.invalidSeen = false; });

        if (!field.closest('details:not([open])')) {
            return;
        }

        for (let fold = field.closest('details:not([open])'); fold; fold = fold.parentElement.closest('details:not([open])')) {
            fold.open = true;
        }

        // The browser looked for a field it could focus before the fold opened: name this one now (once - asking fires
        // `invalid` again, which finds its fold open)
        this.invalidFrame = requestAnimationFrame(() => {
            this.invalidFrame = null;

            if (document.activeElement !== field) {
                field.reportValidity();
            }
        });
    }

    answers() {
        return [...new FormData(this.element)].map(([name, value]) => `${name}=${value instanceof File ? value.name : value}`).join('\n');
    }

    showProblem() {
        if (showFirstWrongField(this.element)) {
            // The focus alone is no answer changed
            this.before = null;
        }
    }
}
