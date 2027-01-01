/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';

/**
 * "When was it?" under the add/edit-time form's "Competition / event" picker (docs/features/event-day-hint.md): when the
 * picked event used the puzzle on an earlier day than the form's date, it offers that day - "Use 24 Oct 2026" sets the
 * date field, "Keep my date" hides the line for this event, puzzle and day.
 *
 * Idle while no event or no existing puzzle is chosen. Refreshes (debounced) when the form changes; the server answers
 * with every text (solving_time_event_day_hint). Fail-open: a failed or slow answer shows nothing, and nothing here can
 * submit, re-render or navigate the form - only the player's tap changes the date.
 */
export default class extends Controller {
    static targets = ['output'];

    static values = {
        url: String,
    };

    connect() {
        this.form = this.element.closest('form');
        this.timer = null;
        this.request = null;
        this.dismissed ??= new Set();
        this.shownKey = null;
        // The query last answered: a change elsewhere in the form (a time box, a photo) asks nothing new
        this.answeredQuery = null;

        this.onFormChange = (event) => {
            if (this.hasOutputTarget && this.outputTarget.contains(event.target)) {
                return;
            }

            this.schedule();
        };

        this.form?.addEventListener('change', this.onFormChange);

        // A refused submit, the edit form or a deep link may hold an event already
        this.schedule();
    }

    disconnect() {
        this.form?.removeEventListener('change', this.onFormChange);
        clearTimeout(this.timer);
        this.request?.abort();
    }

    schedule() {
        clearTimeout(this.timer);
        this.timer = setTimeout(() => this.refresh(), 250);
    }

    formField(suffix) {
        if (!this.form) {
            return null;
        }

        return Array.from(this.form.elements).find((element) => element.name && element.name.endsWith('[' + suffix + ']')) || null;
    }

    people() {
        if (!this.form) {
            return 0;
        }

        return Array.from(this.form.querySelectorAll('input[name="group_players[]"]'))
            .filter((input) => input.value.trim() !== '')
            .length;
    }

    browserZone() {
        try {
            return Intl.DateTimeFormat().resolvedOptions().timeZone || '';
        } catch {
            return '';
        }
    }

    async refresh() {
        const competition = this.formField('competition');
        const puzzle = this.formField('puzzle');
        const date = this.formField('finishedAt');
        const competitionValue = competition ? competition.value.trim() : '';
        const puzzleValue = puzzle ? puzzle.value.trim() : '';

        this.request?.abort();

        if (competitionValue === '' || !/^[0-9a-f-]{36}$/i.test(puzzleValue) || !this.hasUrlValue) {
            this.answeredQuery = null;
            this.clear();
            return;
        }

        const params = new URLSearchParams({
            competition: competitionValue,
            puzzle: puzzleValue,
            date: date ? date.value.trim() : '',
            people: String(this.people()),
            tz: this.browserZone(),
        });

        if (params.toString() === this.answeredQuery) {
            // Back to what is answered (and shown): a request still out for something else no longer counts
            this.request = null;
            return;
        }

        const request = new AbortController();
        this.request = request;
        const timeout = setTimeout(() => request.abort(), 10000);

        try {
            const response = await fetch(this.urlValue + '?' + params.toString(), {
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
                signal: request.signal,
            });

            if (!response.ok) {
                this.answeredQuery = null;
                this.clear();
                return;
            }

            const body = await response.json();
            this.answeredQuery = params.toString();
            const hint = body && body.hint;
            const key = competitionValue + '|' + puzzleValue + '|' + (hint ? hint.day : '');

            if (!hint || typeof hint.day !== 'string' || this.dismissed.has(key)) {
                this.clear();
                return;
            }

            this.render(hint, key);
        } catch {
            // Aborted by a newer request or a failed fetch: nothing to offer
            if (this.request === request) {
                this.answeredQuery = null;
                this.clear();
            }
        } finally {
            clearTimeout(timeout);
        }
    }

    render(hint, key) {
        if (!this.hasOutputTarget) {
            return;
        }

        if (this.shownKey === key) {
            return;
        }

        this.shownKey = key;

        const box = document.createElement('div');
        box.className = 'field-question';

        const text = document.createElement('span');
        text.className = 'event-day-hint-text';
        text.textContent = hint.text;

        const use = document.createElement('button');
        use.type = 'button';
        use.className = 'field-question-yes';
        use.textContent = hint.use;
        use.addEventListener('click', () => this.useDay(hint.day));

        const keep = document.createElement('button');
        keep.type = 'button';
        keep.className = 'field-question-no';
        keep.textContent = hint.keep;
        keep.addEventListener('click', () => {
            this.dismissed.add(key);
            this.clear();
        });

        box.append(text, use, keep);
        this.outputTarget.replaceChildren(box);
    }

    useDay(day) {
        const date = this.formField('finishedAt');

        this.clear();

        if (!date) {
            return;
        }

        const picker = date._flatpickr;

        if (picker) {
            const before = date.value;
            // Quietly first: told to fire the change, flatpickr rebuilds its month list for another year, which the device's own
            // picker on a phone does not have - over New Year it threw here and the old day stayed
            picker.setDate(day, false, 'd.m.Y');

            // A day the picker refuses (outside its range) must never leave the field empty
            if (date.value !== day && before !== '') {
                picker.setDate(before, false, 'd.m.Y');
            }

            // Already on its year: fires the input's change, once - the form's other checks (first try, the round hint) follow the day
            picker.setDate(date.value, true, 'd.m.Y');
        } else {
            date.value = day;
            date.dispatchEvent(new Event('change', { bubbles: true }));
        }
    }

    clear() {
        this.shownKey = null;

        if (this.hasOutputTarget) {
            this.outputTarget.replaceChildren();
        }
    }
}
