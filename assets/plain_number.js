/**
 * A number the MySpeedPuzzling way, as Value\PlainNumber writes it on the server: never a comma between the thousands. Up to
 * 99999 the digits stand alone ("4141"), from 100000 a no-break space sets the thousands apart ("1 234 567").
 */
const GROUPING_FROM = 100000;

/** Value\PriceText::WITH_SIGN; anything else is a seller's own words */
const WITH_SIGN = ['USD', 'EUR', 'GBP', 'CZK', 'PLN'];

export function plainNumber(value) {
    return written(value, {});
}

/** A price as Value\PriceText writes it: "€1200", "1250,50 €", a typed currency after the number; two decimals or none */
export function plainPrice(value, currency) {
    const decimals = Number.isInteger(value) ? 0 : 2;
    const options = { minimumFractionDigits: decimals, maximumFractionDigits: decimals };

    if (WITH_SIGN.includes(currency)) {
        return written(value, { ...options, style: 'currency', currency });
    }

    const number = written(value, options);

    return currency === '' ? number : `${number}\u00A0${currency}`;
}

function written(value, options) {
    const format = new Intl.NumberFormat(document.documentElement.lang || undefined, { useGrouping: Math.abs(value) >= GROUPING_FROM, ...options });

    return format.formatToParts(value).map((part) => (part.type === 'group' ? '\u00A0' : part.value)).join('');
}
