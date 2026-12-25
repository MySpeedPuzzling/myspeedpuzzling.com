/**
 * A number the MySpeedPuzzling way, as Value\PlainNumber writes it on the server: never a comma between the thousands. Up to
 * 99999 the digits stand alone ("4141"), from 100000 a no-break space sets the thousands apart ("1 234 567").
 */
const GROUPING_FROM = 100000;

export function plainNumber(value) {
    const format = new Intl.NumberFormat(document.documentElement.lang || undefined, { useGrouping: Math.abs(value) >= GROUPING_FROM });

    return format.formatToParts(value).map((part) => (part.type === 'group' ? '\u00A0' : part.value)).join('');
}
