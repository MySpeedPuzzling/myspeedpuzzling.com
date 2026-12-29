/**
 * A moment on the results desk ("entered at", "published since"), in the round's zone - the zone the desk's header,
 * the export and the round's pages use, not the device's. The time alone only when the moment falls on the round's
 * own day and that day is today; otherwise the date goes along, so a result entered on 12 Dec for a round on 16 Jan
 * never reads as if it came in on the 16th.
 *
 * @param {string} iso the moment
 * @param {{now: Date, zone?: string, locale?: string, roundStartsAt?: string|null, dayOnly?: boolean}} context `dayOnly`: the
 *        day without the time ("14 Apr"), today too
 * @returns {string}
 */
export function formatDeskMoment(iso, { now, zone, locale, roundStartsAt = null, dayOnly = false }) {
    const date = new Date(iso);

    if (Number.isNaN(date.getTime())) {
        return '';
    }

    const timeZone = typeof zone === 'string' && zone !== '' ? zone : undefined;
    // YYYY-MM-DD in the zone (the device's own day for a zone the browser does not know)
    const day = (value) => {
        try {
            return new Intl.DateTimeFormat('en-CA', { timeZone, year: 'numeric', month: '2-digit', day: '2-digit' }).format(value);
        } catch (e) {
            return `${value.getFullYear()}-${String(value.getMonth() + 1).padStart(2, '0')}-${String(value.getDate()).padStart(2, '0')}`;
        }
    };

    const roundStart = roundStartsAt ? new Date(roundStartsAt) : null;
    const onRoundDay = roundStart === null || Number.isNaN(roundStart.getTime()) || day(roundStart) === day(date);
    const timeOnly = day(now) === day(date) && onRoundDay;
    const otherYear = day(now).slice(0, 4) !== day(date).slice(0, 4);
    const time = { hour: '2-digit', minute: '2-digit', hourCycle: 'h23' };
    const dayOfYear = { day: 'numeric', month: 'short', ...(otherYear ? { year: 'numeric' } : {}) };
    const options = dayOnly ? dayOfYear : (timeOnly ? time : { ...dayOfYear, ...time });

    try {
        // "8 Dec", as every date of the English pages
        return new Intl.DateTimeFormat(locale === 'en' ? 'en-GB' : (locale || undefined), { ...options, timeZone }).format(date);
    } catch (e) {
        return date.toLocaleString();
    }
}
