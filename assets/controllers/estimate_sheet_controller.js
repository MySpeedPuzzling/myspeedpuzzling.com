/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { Modal } from 'bootstrap';
import { giveFocus } from '../give_focus.js';

/**
 * A personal time estimate on a list row (templates/insights/estimate/_line.html.twig) opens the page's one estimate
 * sheet (#estimate-sheet, base.html.twig) filled with its own texts - rendered by the server into the values, so the
 * sheet never computes or translates anything. Rows without a value hide; the tier chip is copied from the row.
 * docs/features/insights/estimates.md
 */
export default class extends Controller {
    static values = {
        name: String,
        time: String,
        likely: String,
        range80: String,
        basis: String,
        estimated: Boolean,
        puzzle: String,
    };

    open(event) {
        event.preventDefault();

        const sheet = document.getElementById('estimate-sheet');

        if (sheet === null) {
            return;
        }

        this.fill(sheet, 'name', this.nameValue);
        this.fill(sheet, 'time', this.timeValue);
        this.fill(sheet, 'likely', this.likelyValue);
        this.fill(sheet, 'range80', this.range80Value);
        this.fill(sheet, 'basis', this.basisValue);

        const tier = sheet.querySelector('[data-estimate-sheet-field="tier"]');
        const chip = this.element.querySelector('.est-chip');
        tier.replaceChildren();

        if (chip !== null) {
            const copy = chip.cloneNode(true);
            copy.querySelector('.est-chip__label')?.removeAttribute('aria-hidden');
            copy.querySelector('.visually-hidden')?.remove();
            tier.append(copy);
        }

        this.toggleRow(sheet, 'tier', chip !== null);
        this.toggleRow(sheet, 'estimated', this.estimatedValue);

        this.loadChoices(sheet);

        // Bootstrap gives the focus back only to a data-bs-toggle trigger - this one is not
        sheet.addEventListener('hidden.bs.modal', () => giveFocus(this.element), { once: true });
        Modal.getOrCreateInstance(sheet).show(this.element);
    }

    /**
     * "Estimates for" under the numbers (docs/features/pair-team-predictions/README.md D4): Solo + each line-up with its
     * own range for this puzzle - only when the sheet has the section (a member with line-ups). Choosing posts the
     * setting; the sheet closes first and the page refreshes in place.
     */
    loadChoices(sheet) {
        const frame = sheet.querySelector('[data-estimate-sheet-choices]');

        if (frame === null || this.puzzleValue === '') {
            return;
        }

        const url = new URL(frame.dataset.url, window.location.origin);
        url.searchParams.set('puzzle', this.puzzleValue);
        url.searchParams.set('return', window.location.pathname + window.location.search);
        // Another puzzle's choices never stand under this one's numbers while they load
        frame.replaceChildren(sheet.querySelector('[data-estimate-sheet-waiting]').content.cloneNode(true));
        // An address that did not load before loads only when it is set anew
        frame.removeAttribute('src');
        frame.setAttribute('src', url.pathname + url.search);

        if (frame.dataset.closesOnSubmit === undefined) {
            frame.dataset.closesOnSubmit = '';
            frame.addEventListener('submit', () => Modal.getInstance(sheet)?.hide());
        }
    }

    fill(sheet, field, text) {
        const element = sheet.querySelector(`[data-estimate-sheet-field="${field}"]`);

        if (element !== null) {
            element.textContent = text;
        }

        this.toggleRow(sheet, field, text !== '');
    }

    toggleRow(sheet, row, visible) {
        const element = sheet.querySelector(`[data-estimate-sheet-row="${row}"]`) ?? sheet.querySelector(`[data-estimate-sheet-field="${row}"]`);

        if (element !== null) {
            element.hidden = !visible;
        }
    }
}
