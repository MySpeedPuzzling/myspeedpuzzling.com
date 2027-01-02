/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { bringIntoSight, watchHands } from '../bring_into_sight.js';
import { takeMistakeOff } from '../first_wrong_field.js';
import { NEW_BAG, pickedBag } from '../picked_bag.js';

const UUID = /^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/i;
const PUZZLE = '[data-time-form-autocomplete-target="puzzle"]';

/**
 * "What did you solve?" on a puzzle that comes in bags (docs/features/bag-question.md): a place in the result form that holds
 * the question of the puzzle the form is about. The card of a given puzzle has it in the page; for one picked from the list
 * (`url`) it is asked for, only when the puzzle is big enough. The answer is sent as it stands, the server makes the bag of it.
 */
export default class extends Controller {
    static targets = ['which', 'bag', 'new', 'row', 'image', 'name', 'pieces', 'again', 'againWords', 'here', 'newFields', 'label'];
    static values = { url: String, minPieces: Number };

    connect() {
        this.form = this.element.closest('form');
        this.onPuzzle = (event) => this.puzzleChanged(event.detail);
        this.form?.addEventListener('ppm:piecesCountUpdated', this.onPuzzle);
        this.show();
    }

    disconnect() {
        this.form?.removeEventListener('ppm:piecesCountUpdated', this.onPuzzle);
        this.request?.abort();
        this.leaveInPlace?.();
        this.markPhoto(false);
    }

    async puzzleChanged({ piecesCount, chosen }) {
        const puzzleId = this.puzzleId();

        if (puzzleId === this.askedFor()) {
            return;
        }

        this.request?.abort();
        this.leaveInPlace?.();
        this.markPhoto(false);
        this.element.replaceChildren();
        const other = this.otherPlaceAsking(puzzleId);

        if (other !== null) {
            // "Change" puts the list in the card's place with the same puzzle in it: the question comes along, answered as it is
            if (this.urlValue && other.closest('.hidden') !== null) {
                this.element.replaceChildren(...other.childNodes);
                this.show();
            }

            return;
        }

        if (!this.urlValue || !UUID.test(puzzleId) || !(piecesCount >= this.minPiecesValue)) {
            return;
        }

        this.request = new AbortController();
        const hands = chosen ? watchHands() : null;
        this.leaveInPlace = hands?.stop;

        try {
            const response = await fetch(this.urlValue.replace('__PUZZLE__', puzzleId), { credentials: 'same-origin', signal: this.request.signal });
            const question = response.status === 200 ? await response.text() : '';

            if (this.puzzleId() === puzzleId && question !== '') {
                this.element.innerHTML = question;
                this.show();
                // What is checked while typing now asks about the bag
                this.element.dispatchEvent(new Event('change', { bubbles: true }));
            }
        } catch {
            // No connection, or another puzzle by now: the form works without the question
        }

        if (hands && !hands.taken && this.askedFor() === puzzleId) {
            this.bringIntoSight(hands);
        } else {
            hands?.stop();
        }
    }

    /** The page may have moved on with the list: without an answer the whole puzzle is saved, by somebody who was never asked */
    bringIntoSight(hands) {
        const puzzle = this.form.querySelector(PUZZLE);
        const answers = this.element.querySelectorAll('[name="bag_answer"]');
        const last = answers[answers.length - 1];

        this.leaveInPlace = bringIntoSight(puzzle.closest('.field, .mb-3') ?? this.element, this.element, last.closest('.field-choice') ?? last, hands);
    }

    show(event) {
        const bag = this.bagTargets.find((input) => input.checked);
        const isNew = this.hasNewFieldsTarget && (this.bagTargets.length === 0 || (this.hasNewTarget && this.newTarget.checked));

        if (event && this.hasWhichTarget && (bag || isNew)) {
            takeMistakeOff(this.whichTarget, this.form);
        }

        if (this.hasNewFieldsTarget) {
            this.newFieldsTarget.classList.toggle('d-none', !isNew);
        }

        if (this.hasRowTarget) {
            this.hereTarget.hidden = true;
            this.rowTarget.hidden = !bag;
            this.againTarget.hidden = !bag || !('solved' in bag.dataset);
            bag && this.fill(bag);
        }

        this.markPhoto(isNew && pickedBag(this.form) === NEW_BAG);
    }

    /** The bag is here already: it is picked and said, nobody adds it twice */
    labelled() {
        const mark = this.labelTarget.value.trim().replace(/^bag\s+/i, '').toLowerCase();
        const known = mark === '' ? null : this.bagTargets.find((input) => input.dataset.mark.toLowerCase() === mark);

        if (!known) {
            return;
        }

        this.labelTarget.value = '';
        known.checked = true;
        this.show();
        this.hereTarget.textContent = this.hereTarget.dataset.words.replace('%bag%', known.dataset.name);
        this.hereTarget.hidden = false;
        known.focus({ preventScroll: true });
        known.dispatchEvent(new Event('change', { bubbles: true }));
        this.hereTarget.hidden = false;
    }

    fill({ dataset }) {
        this.nameTarget.textContent = dataset.name;
        this.piecesTarget.textContent = dataset.words;
        this.againWordsTarget.textContent = this.againTarget.dataset.words.replace('%bag%', dataset.name);
        this.imageTarget.hidden = !dataset.image;

        if (dataset.image) {
            this.imageTarget.src = dataset.image;
        } else {
            this.imageTarget.removeAttribute('src');
        }
    }

    /** Only a new bag needs a picture, which everybody sees: the label has both marks, the class picks the star (form/_label.html.twig) */
    markPhoto(needed) {
        // The form has two places for the question, the empty one has no say
        if (this.askedFor() === '') {
            return;
        }

        this.form?.querySelectorAll('label[for$="_finishedPuzzlesPhoto"]').forEach((label) => label.classList.toggle('required', needed));
        this.form?.querySelectorAll('[data-bag-photo]').forEach((words) => { words.hidden = !needed; });
    }

    /** Never the same question twice in one form: two answers would be sent */
    otherPlaceAsking(puzzleId) {
        const asking = [...this.form.querySelectorAll('[name="bag_of"]')].find((input) => puzzleId !== '' && input.value.toLowerCase() === puzzleId);

        return asking?.closest('[data-controller~="bag-question"]') ?? null;
    }

    askedFor() {
        return this.element.querySelector('[name="bag_of"]')?.value.toLowerCase() ?? '';
    }

    puzzleId() {
        return (this.form.querySelector(PUZZLE)?.value ?? '').trim().toLowerCase();
    }
}
