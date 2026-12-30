import { Controller } from '@hotwired/stimulus';
import { scrollBelowHeader } from '../first_wrong_field.js';

/*
 * "Who can see this puzzle?" of a new puzzle in "Puzzle to Collection" (docs/features/data-import/unlisted-puzzles.md "On the add
 * form"). On the <form>, beside the controllers that know nothing about it. No field appears, disappears or moves with the
 * answer: the form gets `data-puzzle-for`, and _result-form.scss changes the words and stars in their places. What a private
 * puzzle has no room for (artists, other names) is `inert`: what was typed there stays, is sent and comes back with the answer.
 *
 * The question itself is asked in "Puzzle to Collection" only. "Only me" taken along to Speed Puzzling or Relax shows a notice in
 * its place: the server refuses such a save (Services\AddFormWhoSees).
 */
export default class extends Controller {
    static targets = ['question', 'notice', 'off', 'needed'];

    connect() {
        // The switch of the modes stands outside the form; puzzle-add-form has written the mode when this hears of it
        this.onChange = ({ target }) => {
            if (target?.name === 'form-mode' || (target?.name === 'puzzle_for' && target.form === this.element)) {
                this.show();
            }
        };

        document.addEventListener('change', this.onChange);
        // Also after a reload or Back: the browser may have brought another answer than the page was drawn with
        this.show();

        // Refused: Turbo scrolls a page it brings to the top first, then the notice is shown with its two ways out
        const refused = this.noticeTargets.find((notice) => notice.hasAttribute('autofocus'));

        if (refused) {
            refused.removeAttribute('autofocus');
            this.frame = requestAnimationFrame(() => { this.frame = requestAnimationFrame(() => this.showNotice(refused)); });
        }
    }

    showNotice(notice) {
        scrollBelowHeader(notice, '1rem', 'center');
        notice.focus({ preventScroll: true });
    }

    disconnect() {
        cancelAnimationFrame(this.frame);
        document.removeEventListener('change', this.onChange);
    }

    showToEverybody() {
        this.choose(this.element.querySelector('[name="puzzle_for"][value="everybody"]'));
    }

    backToCollection() {
        this.choose(document.querySelector('[name="form-mode"][value="collection"]'));
    }

    choose(radio) {
        if (!radio) {
            return;
        }

        radio.checked = true;
        radio.dispatchEvent(new Event('change', { bubbles: true }));
        // The notice with the button is gone: the focus goes to a switch that is there, never to nothing
        const seen = radio.closest('.d-none') === null ? radio : document.querySelector('[name="form-mode"]:checked');
        seen?.focus({ preventScroll: true });
    }

    show() {
        const onlyMe = this.element.querySelector('[name="puzzle_for"]:checked')?.value === 'me';
        const inCollection = document.querySelector('[name="form-mode"]:checked')?.value === 'collection';

        this.element.dataset.puzzleFor = onlyMe ? 'me' : 'everybody';
        this.questionTargets.forEach((question) => question.classList.toggle('d-none', !inCollection));
        this.noticeTargets.forEach((notice) => notice.classList.toggle('d-none', inCollection || !onlyMe));
        this.offTargets.forEach((field) => { field.inert = onlyMe; });
        this.neededTargets.forEach((field) => field.setAttribute('aria-required', onlyMe ? 'false' : 'true'));
    }
}
