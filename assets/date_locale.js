/**
 * The locale a date and a time of day are written in for people: the page's, English as British English - "8 Oct 2026",
 * "19:30". The browser's half of src/Services/DateLocale.php; every script that writes a date asks here.
 */
export function dateLocale(lang) {
    const locale = String(lang || '').replace('_', '-');

    return locale === 'en' ? 'en-GB' : (locale || undefined);
}
