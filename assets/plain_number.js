/**
 * A number the MySpeedPuzzling way, as Value\PlainNumber writes it on the server: never a comma between the thousands. Up to
 * 99999 the digits stand alone ("4141"), from 100000 a no-break space sets the thousands apart ("1 234 567").
 */
const GROUPING_FROM = 100000;

export function plainNumber(value) {
    return written(value, {});
}

/** A price as Value\PriceText::of() writes it: "1200 CZK", "1250.50 EUR", with two decimals or none */
export function plainPrice(value, currency) {
    const decimals = Number.isInteger(value) ? 0 : 2;
    const number = written(value, { minimumFractionDigits: decimals, maximumFractionDigits: decimals });

    return currency === '' ? number : `${number}\u00A0${currency}`;
}

function written(value, options) {
    const format = new Intl.NumberFormat(document.documentElement.lang || undefined, { useGrouping: Math.abs(value) >= GROUPING_FROM, ...options });

    return format.formatToParts(value).map((part) => (part.type === 'group' ? '\u00A0' : part.value)).join('');
}
