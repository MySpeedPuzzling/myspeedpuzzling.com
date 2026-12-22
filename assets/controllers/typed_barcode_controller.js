import { Controller } from '@hotwired/stimulus';
import { checkTypedBarcode } from '../typed_barcode.js';

const FULL_LENGTH = 13;

/**
 * "Type it" beside the add form's scan button (docs/features/barcode-scanner/typed-barcode.md): the buttons turn into a
 * number field. A right number leaves as `typed-barcode:found` ({code}) and goes the way of a scan
 * (time_form_autocomplete_controller.js); nothing here touches the form - the field is not even part of it (form="").
 */
export default class extends Controller {
    static targets = ['buttons', 'typing', 'input', 'hint'];

    static values = {
        texts: { type: Object, default: {} },
    };

    open(event) {
        const number = event?.detail?.number;

        this._show(true);

        if (number) {
            this.inputTarget.value = number;
        }

        this._judge(false);
        // Within the tap, so a phone opens its keyboard
        this.inputTarget.focus();
    }

    close() {
        this._show(false);
        this.inputTarget.value = '';
    }

    type(event) {
        event.stopPropagation();
        const { digits, state } = this._judge(false);

        // Shorter codes wait for Find: the player may still be typing
        if (state === 'complete' && digits.length === FULL_LENGTH) {
            this._send(digits);
        }
    }

    // The form's own listeners (first try, unfinished result) have nothing to do with this field
    keepInside(event) {
        event.stopPropagation();
    }

    key(event) {
        if (event.key === 'Enter') {
            event.preventDefault();
            event.stopPropagation();
            this.find();
        }
    }

    find() {
        const { digits, state } = this._judge(true);

        if (state === 'complete') {
            this._send(digits);
        } else {
            this.inputTarget.focus();
        }
    }

    _send(code) {
        this.close();
        // The row, not a button: a USB barcode reader sends Enter after the digits
        this.element.focus({ preventScroll: true });
        this.dispatch('found', { detail: { code } });
    }

    _show(typing) {
        this.buttonsTarget.classList.toggle('d-none', typing);
        this.typingTarget.classList.toggle('d-none', !typing);
    }

    // `asked`: Find was tapped - then a number that is too short is an answer too, not only one still being typed
    _judge(asked) {
        const check = checkTypedBarcode(this.inputTarget.value);
        const { digits, state } = check;
        // 8 and 12 digits may be the start of a longer number
        const wrong = state === 'wrong' && (asked || digits.length === FULL_LENGTH);
        const wrongLength = state === 'length' && (asked || digits.length > FULL_LENGTH);
        let text = this.textsValue.start ?? '';

        if (wrong) {
            text = this.textsValue.wrong ?? '';
        } else if (wrongLength) {
            text = (this.textsValue.length ?? '').replace('%count%', String(digits.length));
        } else if (state === 'complete' && digits.length < FULL_LENGTH) {
            text = this.textsValue.complete ?? '';
        }

        if (this.hintTarget.textContent !== text) {
            this.hintTarget.textContent = text;
        }

        this.hintTarget.classList.toggle('text-danger', wrong || wrongLength);
        this.inputTarget.classList.toggle('is-invalid', wrong || wrongLength);
        this.inputTarget.setAttribute('aria-invalid', String(wrong || wrongLength));

        return check;
    }
}
