/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { LeaveGuard } from '../organizer_leave_guard.js';

const PROBLEM = '.is-invalid, .invalid-feedback, .mng-field-error, [data-wizard-step-problem]';

/**
 * A step of a wizard (templates/event_wizard/_page.html.twig), on its <form>:
 * - a refused answer is scrolled to and its field takes the focus, a fold it stands in opens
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

        // Turbo scrolls a page it brings to the top first; a refused form (422) brings no load
        this.frame = requestAnimationFrame(() => { this.frame = requestAnimationFrame(() => this.showProblem()); });
    }

    disconnect() {
        ['pointerdown', 'keydown', 'focusin'].forEach(name => this.element.removeEventListener(name, this.onFirst, true));
        cancelAnimationFrame(this.frame);
        this.guard?.stop();
    }

    answers() {
        return [...new FormData(this.element)].map(([name, value]) => `${name}=${value instanceof File ? value.name : value}`).join('\n');
    }

    showProblem() {
        const problem = [...this.element.querySelectorAll(PROBLEM)]
            // A picked date keeps its own input hidden, what is seen has no name
            .find(element => !element.closest('[hidden], [type="hidden"], template, .d-none') && (element.matches('.is-invalid') || element.textContent.trim() !== ''));

        if (!problem) {
            return;
        }

        for (let fold = problem.closest('details:not([open])'); fold; fold = fold.parentElement.closest('details:not([open])')) {
            fold.open = true;
        }

        const place = problem.closest('.mb-3, fieldset, .wz-table-row, [data-round-row], .wz-q') ?? problem;
        place.scrollIntoView({ block: place.getBoundingClientRect().height < window.innerHeight / 2 ? 'center' : 'start', behavior: 'instant' });

        const field = problem.matches('input, select, textarea') ? problem : place.querySelector('input:not([type="hidden"]), select, textarea');

        if (field?.matches('.date-picker')) {
            // A focused picker opens its calendar over the words that say what is missing
            place.tabIndex = -1;
            place.focus({ preventScroll: true });
        } else {
            (field?.tomselect?.control_input ?? field)?.focus({ preventScroll: true });
        }

        // The focus alone is no answer changed
        this.before = null;
    }
}
