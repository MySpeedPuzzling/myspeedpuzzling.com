// "Your event is live" - what the pill says about time: the browser twin of src/Value/LiveEventWhen.php (read its
// docblock for the rule). Both are pinned by tests/fixtures/live-event-when-cases.json - change all three together.
// Windows are today's [start, end) pairs in Unix seconds, by start.

export const BEFORE = 'before';
export const LIVE = 'live';
export const BETWEEN = 'between';
export const AFTER = 'after';
export const UNKNOWN = 'unknown';

function ahead(state, start, now) {
    const seconds = start - now;
    const prefix = state === BETWEEN ? 'next_in_' : 'in_';

    if (seconds < 60) {
        return { state, key: 'starting', hours: null, minutes: null, nextStart: start };
    }

    const minutes = Math.floor((seconds + 59) / 60);

    if (minutes < 60) {
        return { state, key: `${prefix}minutes`, hours: null, minutes, nextStart: start };
    }

    if (minutes < 180) {
        const rest = minutes % 60;

        return rest === 0
            ? { state, key: `${prefix}hours`, hours: Math.floor(minutes / 60), minutes: null, nextStart: start }
            : { state, key: `${prefix}hours_minutes`, hours: Math.floor(minutes / 60), minutes: rest, nextStart: start };
    }

    return { state, key: `${prefix}hours`, hours: Math.floor((minutes + 30) / 60), minutes: null, nextStart: start };
}

export function whenOf(windows, now) {
    if (windows.length === 0) {
        return { state: UNKNOWN, key: 'today', hours: null, minutes: null, nextStart: null };
    }

    let started = false;
    for (const [start, end] of windows) {
        if (start <= now && now < end) {
            return { state: LIVE, key: 'live', hours: null, minutes: null, nextStart: null };
        }
        started = started || start <= now;
    }

    for (const [start] of windows) {
        if (start > now) {
            return ahead(started ? BETWEEN : BEFORE, start, now);
        }
    }

    return { state: AFTER, key: 'today', hours: null, minutes: null, nextStart: null };
}

export function manyOf(whens, now) {
    let soonest = null;
    for (const when of whens) {
        if (when.state === LIVE) {
            return { state: LIVE, key: 'live', hours: null, minutes: null, nextStart: null };
        }
        if (when.nextStart !== null && (soonest === null || when.nextStart < soonest.nextStart)) {
            soonest = when;
        }
    }

    if (soonest === null) {
        return { state: AFTER, key: 'today', hours: null, minutes: null, nextStart: null };
    }

    return ahead(BETWEEN, soonest.nextStart, now);
}

export function dotOf(when) {
    if (when.state === LIVE) {
        return 'live';
    }

    return when.state === BEFORE || when.state === BETWEEN ? 'upcoming' : 'today';
}

/** The words of a when from the page's raw texts (`live_event_pill.when.*`, `%hours%` / `%minutes%` - no plurals) */
export function wordsOf(when, texts) {
    return (texts[when.key] ?? '')
        .replace('%hours%', String(when.hours ?? ''))
        .replace('%minutes%', String(when.minutes ?? ''));
}

/** Seconds until any of the windows starts or ends - when the words change next, at the latest (null: never today) */
export function nextBoundaryIn(windows, now) {
    let next = null;
    for (const [start, end] of windows) {
        for (const moment of [start, end]) {
            if (moment > now && (next === null || moment < next)) {
                next = moment;
            }
        }
    }

    return next === null ? null : next - now;
}
