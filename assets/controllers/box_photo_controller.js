import ResultPhotosController from './result_photos_controller.js';
import { holdStill } from '../keep_place.js';

const PUZZLE_ID = /^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/i;
const NO_PUZZLE = '00000000-0000-0000-0000-000000000000';
const ANSWER_WITHIN_MS = 10000;

/**
 * "The box" beside the photos of the finished puzzle (templates/result_photos/_box_field.html.twig,
 * docs/features/result-photos.md "The photo of the box"): a photo row for one photo - picking, the camera, dropping, the
 * upload in the background and its states are the row's.
 *
 * It shows only while the chosen puzzle has no picture of its box. The page says so for the puzzle it opens with, for one
 * chosen later the server is asked (box_photo_asked) - no answer and "no" both leave the form as it is without the field.
 * A photo already picked stays when the puzzle changes, and is said not to go where it is not asked for.
 *
 * Only the photo's token ever travels (`box_photo[token]`), never the file: nothing here can stop or slow the form more
 * than another photo of the row does.
 */
export default class extends ResultPhotosController {
    static targets = ['stays', 'failed'];

    static values = {
        asked: { type: Boolean, default: false },
        puzzle: { type: String, default: '' },
        askedUrl: { type: String, default: '' },
        suggestionId: { type: String, default: '' },
    };

    get uploadField() {
        return 'boxPhoto';
    }

    connect() {
        this.pair = this.element.closest('.photo-pair');
        this.answers ??= new Map(this.puzzleValue === '' ? [] : [[this.puzzleValue.toLowerCase(), this.askedValue]]);
        this.asked ??= this.askedValue;
        this.request = null;

        super.connect();

        this.onFormChange = () => this.formChanged();
        this.form?.addEventListener('change', this.onFormChange);

        // A photo dropped between the two fields must not open instead of the form
        this.onPairDrag = (event) => {
            if (!event.defaultPrevented && [...(event.dataTransfer?.types ?? [])].includes('Files')) {
                event.preventDefault();
            }
        };
        this.pair?.addEventListener('dragover', this.onPairDrag);
        this.pair?.addEventListener('drop', this.onPairDrag);

        this.formChanged();
        this.show();
    }

    disconnect() {
        this.form?.removeEventListener('change', this.onFormChange);
        this.pair?.removeEventListener('dragover', this.onPairDrag);
        this.pair?.removeEventListener('drop', this.onPairDrag);

        // Set aside before the answer came: asked again when the form is back
        if (this.request !== null) {
            this.request.abort();
            this.request = null;
            this.askedFor = undefined;
        }

        super.disconnect();
    }

    // ------------------------------------------------------------------ whether it is asked for

    field(name) {
        return Array.from(this.form?.elements ?? []).find((element) => element.name && element.name.endsWith(`[${name}]`)) ?? null;
    }

    /** The chosen puzzle, '' while there is none or a new one is typed */
    puzzle() {
        const value = this.field('puzzle')?.value.trim() ?? '';

        return PUZZLE_ID.test(value) ? value.toLowerCase() : '';
    }

    /** "Don't show this result yet": the moderators would learn of it from the photo */
    hiddenResult() {
        return Array.from(this.form?.elements ?? []).some((element) => element.name === 'hidden_until[on]'
            && element.value === '1'
            && (element.type === 'hidden' || element.checked));
    }

    wanted() {
        return this.asked && !this.hiddenResult();
    }

    formChanged() {
        const puzzle = this.puzzle();

        if (puzzle !== this.askedFor) {
            this.askedFor = puzzle;
            this.request?.abort();
            this.request = null;

            if (puzzle === '') {
                this.asked = false;
            } else if (this.answers.has(puzzle)) {
                this.asked = this.answers.get(puzzle);
            } else {
                this.ask(puzzle);
            }
        }

        this.show();
    }

    async ask(puzzle) {
        const request = new AbortController();
        this.request = request;
        const timeout = setTimeout(() => request.abort(), ANSWER_WITHIN_MS);
        let answer = false;

        try {
            const response = await fetch(this.askedUrlValue.replace(NO_PUZZLE, puzzle), {
                headers: { Accept: 'application/json' },
                credentials: 'same-origin',
                signal: request.signal,
            });

            if (response.ok) {
                answer = (await response.json())?.ask === true;
                this.answers.set(puzzle, answer);
            }
        } catch (error) {
            // No connection: the form goes on without the field
        } finally {
            clearTimeout(timeout);
        }

        // Another puzzle was chosen meanwhile, or the form is gone
        if (this.request !== request) {
            return;
        }

        this.request = null;
        this.asked = answer;
        this.show();
    }

    // ------------------------------------------------------------------ showing

    /** One photo has no order: its tile is a button only while a tap tries the upload again */
    renderTile(tile, index) {
        super.renderTile(tile, index);

        const body = tile.element.querySelector('.result-photos-tile-body');

        if (tile.element.classList.contains('is-retry')) {
            body?.setAttribute('role', 'button');
            body?.setAttribute('tabindex', '0');
        } else {
            body?.removeAttribute('role');
            body?.removeAttribute('tabindex');
            body?.removeAttribute('aria-label');
        }

        tile.element.draggable = false;
    }

    wordsToCome() {
        return [...super.wordsToCome(), [this.failedTarget, this.textsValue.failed ?? '', 'invalid-feedback d-block']];
    }

    /** It could not be uploaded and a tap does not try again: what happens now stands under the fields */
    renderStatus() {
        super.renderStatus();

        const failed = this.tiles.some((tile) => tile.upload?.state === 'failed' && !tile.upload.retryable);
        const words = failed ? this.textsValue.failed ?? '' : '';

        // Said once, not with every change of the row
        if (this.failedTarget.textContent !== words) {
            this.failedTarget.textContent = words;
            // With the sign of a mistake in the form, and only while it says something
            this.failedTarget.classList.toggle('invalid-feedback', words !== '');
            this.failedTarget.classList.toggle('d-block', words !== '');
        }
    }

    show() {
        const wanted = this.wanted();
        const stays = !wanted && this.tiles.length > 0
            ? (this.hiddenResult() && this.asked ? this.textsValue.with_hidden : this.textsValue.not_needed) ?? ''
            : '';

        // Not while the answer is on its way: a photo picked for the puzzle before it may well go with this one
        if (this.request !== null && this.tiles.length > 0) {
            return;
        }

        if (this.pair === null || (this.pair.classList.contains('has-box') === wanted && this.staysTarget.textContent === stays)) {
            return;
        }

        holdStill(this.pair, () => {
            this.pair.classList.toggle('has-box', wanted);
            this.staysTarget.textContent = stays;
            this.form?.dispatchEvent(new CustomEvent('result-photos:pair-changed'));
        });
    }

    // ------------------------------------------------------------------ saving (submit_prevention_controller.js)

    collect(event) {
        // Save waits for no photo that does not go
        if (this.wanted()) {
            super.collect(event);
        }
    }

    commit() {
        try {
            this.refsTarget.replaceChildren();

            if ((this.tiles.length === 0 && !this.lostWhileSaving) || !this.wanted()) {
                return;
            }

            const token = this.tiles.length > 0 ? this.tokenOf(this.tiles[0]) : null;

            this.refsTarget.append(
                this.hidden('box_photo[id]', this.suggestionIdValue),
                token ? this.hidden('box_photo[token]', token) : this.hidden('box_photo[left_out]', '1'),
            );
        } catch (error) {
            // The form goes without the photo of the box
        }
    }
}
