/**
 * A start time as people type it, as "HH:MM": "1800", "18:00", "18.00", "18h30", "6 pm", "6:00 PM", "6pm", "6:30p", "noon". Without
 * am / pm it is read on the 24-hour clock; null = no time can be read. The twin of SpeedPuzzling\Web\Value\TypedClockTime
 * (tests/fixtures/typed-clock-time-cases.json runs through both).
 */
export function typedClockTime(typed) {
    const value = String(typed ?? '').replace(/[\s\p{Zs}]+/gu, '').toLowerCase();

    if (value === 'noon') {
        return '12:00';
    }

    const match = /^(\d{1,2})(?:(?:[:.,h時])?(\d{2})分?|[h時])?(a\.?(?:m\.?)?|p\.?(?:m\.?)?)?$/u.exec(value);

    if (match === null) {
        return null;
    }

    let hour = Number(match[1]);
    const minutes = Number(match[2] ?? 0);

    if (match[3] !== undefined) {
        if (hour < 1 || hour > 12) {
            return null;
        }

        hour = (hour % 12) + (match[3].startsWith('p') ? 12 : 0);
    }

    return hour > 23 || minutes > 59 ? null : `${String(hour).padStart(2, '0')}:${String(minutes).padStart(2, '0')}`;
}

/**
 * A bare hour of 1-11 typed without am / pm and without a leading zero ("7", "6.30", "11:15"): read on the 24-hour
 * clock as a morning, which for an evening start is almost surely not what was meant - said next to the field, never
 * changed ("07:00" or "7 am" are meant as typed).
 */
export function readAsMorning(typed) {
    const value = String(typed ?? '').replace(/[\s\p{Zs}]+/gu, '').toLowerCase();
    const time = typedClockTime(value);

    if (time === null || !/^[1-9]/.test(value) || /[ap]/.test(value)) {
        return false;
    }

    const hour = Number(time.slice(0, 2));

    return hour >= 1 && hour <= 11;
}
