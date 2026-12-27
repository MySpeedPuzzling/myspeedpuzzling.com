// The rules behind the hint under a round's start time (start_time_hint_controller.js), the twins of the server's:
// nightStart() = NightStartTime::of(), zoneLabelOf() = StartTimeZoneLabel::of(). Pure - tests/start-time-hint-harness.mjs
// runs them over tests/fixtures/start-time-hint-cases.json, the cases NightStartTimeTest reads too.

export const LAST_NIGHT_HOUR = 6;

/**
 * The start when it is between 0:00 and 6:59 - the last "H:MM" of the value, so "02:00", "2026-12-14T02:00" and
 * "14.12.2026 02:00" read alike - else null. { time: "2:00", hour12: "2", afternoon: "14:00" }
 */
export function nightStart(value) {
    const matches = [...String(value ?? '').matchAll(/(?:^|\D)(\d{1,2}):(\d{2})(?!\d)/g)];

    if (matches.length === 0) {
        return null;
    }

    const [, hourText, minutes] = matches[matches.length - 1];
    const hour = Number(hourText);

    if (hour > LAST_NIGHT_HOUR || Number(minutes) > 59) {
        return null;
    }

    const hour12 = hour === 0 ? 12 : hour;

    return {
        time: `${hour}:${minutes}`,
        hour12: minutes === '00' ? String(hour12) : `${hour12}:${minutes}`,
        afternoon: `${hour === 0 ? 12 : hour + 12}:${minutes}`,
    };
}

/** "America/Toronto" → "Toronto", "America/Argentina/Buenos_Aires" → "Buenos Aires" */
export function cityOf(zone) {
    return String(zone || '').split('/').pop().replace(/_/g, ' ');
}

/**
 * "Eastern Time (Toronto)": the zone's localised generic name and its city; only assumed (no country) or a name with
 * brackets of its own = the name alone; without a name of its own (Intl answers an offset) = the city alone.
 */
export function zoneLabelOf(zone, locale, assumed = false) {
    const city = cityOf(zone);
    let name = '';

    try {
        name = new Intl.DateTimeFormat(locale || undefined, { timeZone: zone, timeZoneName: 'longGeneric' })
            .formatToParts(new Date())
            .find((part) => part.type === 'timeZoneName')?.value ?? '';
    } catch {
        name = '';
    }

    if (name === '' || /^(GMT|UTC)([+\-−]|$)/.test(name)) {
        return city;
    }

    // A name with its own brackets ("Pacific Time (Canada)") stays as it is - never "(Canada) (Vancouver)"
    return assumed || city === '' || name.includes('(') ? name : `${name} (${city})`;
}

/** The question's text: the translation with its %placeholders% filled */
export function nightMessage(template, night, zoneLabel) {
    return String(template)
        .replaceAll('%time%', night.time)
        .replaceAll('%hour12%', night.hour12)
        .replaceAll('%afternoon%', night.afternoon)
        .replaceAll('%zone%', zoneLabel);
}
