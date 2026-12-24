import { Controller } from '@hotwired/stimulus';

/**
 * The columns of a sheet's page (docs/features/data-import/columns-screen.md "Columns"):
 *
 * - "Don't import" on a column's card sets its picker to "Don't import" and folds the card to one line ("Will not be
 *   imported"); "Import it" unfolds it and brings back what the picker said before, if it said anything;
 * - a column whose picker changes loses the error the last save left at it ("… is already this"), and the notice at
 *   the top goes with the last of them - a message never stays next to a choice it is not about any more;
 * - a year typed beside "Another year" picks that answer.
 *
 * The picker is the form's field either way: a folded card still sends its "Don't import". The server checks
 * everything again when the form is saved.
 */
export default class extends Controller {
    static targets = ['notice'];

    skip(event) {
        const card = event.currentTarget.closest('[data-column]');
        const picker = card?.querySelector('select');

        if (!card || !picker) {
            return;
        }

        if (picker.value !== '') {
            card.dataset.before = picker.value;
        }

        picker.value = '';
        this.clear(card, picker);
        this.fold(card, true);
        card.querySelector('[data-testid="import-column-include"]')?.focus();
    }

    include(event) {
        const card = event.currentTarget.closest('[data-column]');
        const picker = card?.querySelector('select');

        if (!card || !picker) {
            return;
        }

        if (card.dataset.before) {
            picker.value = card.dataset.before;
            delete card.dataset.before;
        }

        this.fold(card, false);
        picker.focus();
    }

    changed(event) {
        const picker = event.target;

        if (!(picker instanceof HTMLSelectElement) || !picker.name.startsWith('columns[')) {
            return;
        }

        const card = picker.closest('[data-column]');

        if (card) {
            delete card.dataset.before;
            this.clear(card, picker);
        }
    }

    pick(event) {
        const answer = document.getElementById(event.params.answer);

        if (answer !== null && event.currentTarget.value.trim() !== '') {
            answer.checked = true;
        }
    }

    clear(card, picker) {
        picker.classList.remove('is-invalid');
        card.classList.remove('border-danger');
        card.querySelectorAll('[data-testid="import-column-error"]').forEach((error) => error.remove());

        // "Something needs your attention below" only while something below still does
        if (this.hasNoticeTarget && this.noticeTarget.dataset.kind === 'check_below' && this.element.querySelector('.is-invalid') === null) {
            this.noticeTarget.hidden = true;
        }
    }

    fold(card, folded) {
        card.dataset.folded = folded ? 'true' : 'false';
        card.querySelectorAll('[data-column-part]').forEach((part) => {
            part.hidden = (part.dataset.columnPart === 'folded') !== folded;
        });
    }
}
