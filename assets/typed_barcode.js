// A barcode typed by hand (docs/features/barcode-scanner/typed-barcode.md). What is accepted here must never be refused
// by the form later (EanList::isAcceptedNewCode()) - stricter is fine, TypedBarcodeCheckTest runs one list through both.

const LENGTHS = [8, 12, 13];
// Without leading zeros: what the catalogue can show as printed again (EanList::DISPLAYABLE_LENGTHS)
const STORED_LENGTHS = [7, 8, 11, 12, 13];
// Ravensburger's code read without its two zeros - the check digit stays right (EanList::ravensburgerMisreadSuggestion())
const RAVENSBURGER_MISREAD = /^4555[56]\d{6}$/;

// Full-width digits (a Japanese keyboard) are digits; spaces, dashes and everything else go
export const typedDigits = (text) => String(text ?? '').normalize('NFKC').replace(/[^0-9]/g, '');

const checkDigitFits = (digits) => {
    let sum = 0;

    for (let i = digits.length - 2, weight = 3; i >= 0; i--, weight = 4 - weight) {
        sum += Number(digits[i]) * weight;
    }

    return (10 - (sum % 10)) % 10 === Number(digits[digits.length - 1]);
};

/**
 * @returns {{digits: string, state: 'empty'|'length'|'wrong'|'complete'}} `length`: no barcode has this many digits (yet)
 */
export function checkTypedBarcode(text) {
    const digits = typedDigits(text);

    if (digits === '') {
        return { digits, state: 'empty' };
    }

    if (!LENGTHS.includes(digits.length)) {
        return { digits, state: 'length' };
    }

    const stored = digits.replace(/^0+/, '');

    return {
        digits,
        state: checkDigitFits(digits) && STORED_LENGTHS.includes(stored.length) && !RAVENSBURGER_MISREAD.test(stored) ? 'complete' : 'wrong',
    };
}
