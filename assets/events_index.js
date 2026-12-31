// The search and calendar index of the events page (docs/features/events-page/implementation-plan.md, 1.5 and 1.7):
// one entry per occurrence and series line, rendered by EventsIndexFactory into
// `<script type="application/json" data-events-index>`. The list page (events_page_controller.js) and the calendar
// (events_calendar_controller.js) read it through this module - nobody else edits it. Pinned by
// tests/EventsIndexScriptTest.php, which runs it under node.
//
// Entry keys: id, k (e = one-time event, d = edition, s = series, o = a publicly visible organization - its card shows
// first when the search matches it, matchingOrganizers()), n (name; an edition's: the series name), en (an
// edition's own name), sl (a session's label), cm (the competition when it has two or more sessions - they share it;
// null otherwise), sid (an edition's series entry), u (link), f / t (first / last day, Y-m-d; t null for one day), lr
// (long-running), sc (scope key: online / country code / ''), c (country code), p (place label), st (status: live,
// upcoming, past, tba, ongoing; null for a series), r (results), rn (how many of them its
// round pages list, 0 = only a link is known), w (waiting for approval), x (folded search text, with the names of
// revealed round puzzles).
//
// The page ships the index compact (EventsIndexFactory::compact(), docs/features/events-page/high-frequency-series.md
// P25): keys holding their default are left out, and an edition carries only what differs from its series' entry
// (`n`, `sc`, `c`, `p` when they differ, its link as `es` = its path after its series' path, only its own words in
// `x`). readEventsIndex() rebuilds the full entries (expandEventsIndex()) - every reader (search, calendar, archive,
// country views) sees exactly what the server's index holds; tests/EventsIndexScriptTest.php pins that.

import { foldSearchText } from './search_fold.js';
import { chooseTranslation } from './translation_choice.js';

// For the scripts that write the events' dates next to this module's own
export { dateLocale } from './date_locale.js';

// EventsIndexFactory::DEFAULTS - what a key holds when the shipped entry leaves it out; also the full entry's key order
const ENTRY_DEFAULTS = {
    n: null,
    en: null,
    sl: null,
    cm: null,
    sid: null,
    u: null,
    f: null,
    t: null,
    lr: false,
    sc: '',
    c: null,
    p: null,
    st: null,
    r: false,
    rn: 0,
    w: false,
    x: '',
};

// EventsIndexFactory::INHERITED - an edition takes these from its series entry when it leaves them out
const INHERITED = ['n', 'sc', 'c', 'p'];

// EventsPageBuilder::LONG_RUN_DAYS - over this many days an occurrence shows only its first day ("Runs until …")
export const LONG_RUN_DAYS = 14;

// Typed abbreviations that also find their full name (already folded)
const ALIASES = {
    wjpc: 'world jigsaw puzzle championship',
    ejpc: 'european jigsaw puzzle championship',
};

/**
 * The index of the page under `root` (an element containing the script, or the document). Never throws: a missing or
 * broken index is an empty list.
 *
 * @returns {Array<Object>}
 */
export function readEventsIndex(root) {
    const script = root?.querySelector?.('script[data-events-index]');

    if (!script) {
        return [];
    }

    try {
        const entries = JSON.parse(script.textContent || '[]');

        return Array.isArray(entries) ? expandEventsIndex(entries) : [];
    } catch {
        return [];
    }
}

/**
 * The full entries of a compact index (EventsIndexFactory::compact()): every key with its default when left out, and
 * an edition completed from its series entry (`sid`) - its name, scope, country and place unless it has its own, its
 * link from its series' link + "/" + `es`, its search text = its own words + its series'. The position is the id.
 *
 * @returns {Array<Object>}
 */
export function expandEventsIndex(entries) {
    if (!Array.isArray(entries)) {
        return [];
    }

    const has = (entry, key) => Object.prototype.hasOwnProperty.call(entry, key);

    return entries.map((raw) => {
        const entry = raw && typeof raw === 'object' ? raw : {};
        const full = { id: entry.id, k: entry.k };

        Object.keys(ENTRY_DEFAULTS).forEach((key) => {
            full[key] = has(entry, key) ? entry[key] : ENTRY_DEFAULTS[key];
        });

        const sid = entry.sid;
        const series = entry.k === 'd' && Number.isInteger(sid) ? entries[sid] : null;

        if (!series || typeof series !== 'object' || series.k !== 's' || series.id !== sid) {
            return full;
        }

        INHERITED.forEach((key) => {
            if (!has(entry, key)) {
                full[key] = has(series, key) ? series[key] : ENTRY_DEFAULTS[key];
            }
        });

        if (!has(entry, 'u') && has(entry, 'es') && typeof series.u === 'string' && series.u !== '') {
            full.u = `${series.u}/${entry.es}`;
        }

        const own = typeof entry.x === 'string' ? entry.x : '';
        const seriesText = typeof series.x === 'string' ? series.x : '';
        full.x = own !== '' && seriesText !== '' ? `${own} ${seriesText}` : own + seriesText;

        return full;
    });
}

/**
 * EventsPageBuilder::archiveYears() for one year's past entries: several editions of one series are one line placed at
 * its newest edition, lines newest first; each line belongs to the scope of its (newest) occurrence. The sessions of one
 * edition or one-time event (same `cm`) are one line too; `editions` counts competitions (`cm ?? id`), never sessions.
 *
 * @returns {Array<{entries: Array<Object>, newest: Object, editions: number, sort: string, title: string, scope: string}>}
 */
export function archiveLinesOf(entries) {
    const keyOf = (entry) => (entry.k === 'd' && entry.sid !== null && entry.sid !== undefined ? `s${entry.sid}` : `c${entry.cm ?? entry.id}`);
    const byKey = new Map();

    entries.forEach((entry) => {
        byKey.set(keyOf(entry), [...(byKey.get(keyOf(entry)) ?? []), entry]);
    });

    const lines = [];
    const rolledUp = new Set();

    entries.forEach((entry) => {
        const key = keyOf(entry);
        const grouped = byKey.get(key);

        if (grouped.length >= 2) {
            if (!rolledUp.has(key)) {
                rolledUp.add(key);
                const sorted = [...grouped].sort((a, b) => (a.f < b.f ? -1 : a.f > b.f ? 1 : 0));
                const newest = sorted[sorted.length - 1];
                const editions = new Set(sorted.map((item) => item.cm ?? item.id)).size;
                lines.push({ entries: sorted, newest, editions, sort: newest.f, title: newest.n, scope: newest.sc ?? '' });
            }

            return;
        }

        lines.push({ entries: [entry], newest: entry, editions: 1, sort: entry.f, title: entry.n, scope: entry.sc ?? '' });
    });

    return lines.sort((a, b) => (a.sort < b.sort ? 1 : a.sort > b.sort ? -1 : 0)
        || foldSearchText(a.title).localeCompare(foldSearchText(b.title)));
}

/**
 * An entry's name with its own part after a comma - "Moonlight Sprint League, Season One · Sprint 3" (the name, an
 * edition's own name, a session's label), like EventOccurrence::subtitle() and the rows on the server.
 */
export function entryTitle(entry) {
    const said = (parts, between) => parts.filter((part) => part !== null && part !== undefined && part !== '').join(between);

    return said([entry?.n, said([entry?.en, entry?.sl], ' · ')], ', ');
}

/**
 * Whether an entry with `scopeKey` (its `sc`) belongs to `scope` (`all`, `online` or a country code). Online entries
 * have the scope key `online` - they count under Online only, never under a country.
 */
export function scopeMatches(scopeKey, scope) {
    if (!scope || scope === 'all') {
        return true;
    }

    return String(scopeKey ?? '') === String(scope);
}

/**
 * A matcher of index entries for what was typed: every typed word must be in the entry's folded search text `x`
 * (folded like the server folds it, SearchText::fold()). `wjpc` and `ejpc` also match their full names. Nothing typed
 * matches everything.
 *
 * @returns {function(Object): boolean}
 */
export function createQueryMatcher(text) {
    const tokens = foldSearchText(text).split(' ').filter((token) => token !== '');

    if (tokens.length === 0) {
        return () => true;
    }

    return (entry) => {
        const haystack = String(entry?.x ?? '');

        return tokens.every((token) => haystack.includes(token)
            || (Object.prototype.hasOwnProperty.call(ALIASES, token) && haystack.includes(ALIASES[token])));
    };
}

/**
 * The ids of the organizer entries (kind `o`, docs/features/events-page/README.md "Organizers") the typed query
 * matches - their cards show first, in every scope. Nothing typed matches none (the cards show only while searching).
 *
 * @returns {Array<number>}
 */
export function matchingOrganizers(entries, query) {
    if (foldSearchText(query ?? '').trim() === '') {
        return [];
    }

    const matches = createQueryMatcher(query);

    return (Array.isArray(entries) ? entries : []).filter((entry) => entry?.k === 'o' && matches(entry)).map((entry) => entry.id);
}

/**
 * Whether a search hit counts in `scope` - an organizer in every scope, anything else by its scope key
 */
export function hitInScope(entry, scope) {
    return entry?.k === 'o' || scopeMatches(entry?.sc ?? '', scope);
}

/**
 * Whether an entry takes place on `isoDay` (Y-m-d) - any day from its first to its last, long-running ones included.
 * Series and undated entries never do.
 */
export function occursOn(entry, isoDay) {
    if (!entry?.f) {
        return false;
    }

    const to = entry.t || entry.f;

    return entry.f <= isoDay && isoDay <= to;
}

/**
 * Whether an entry takes place on any day of a month (`month0`: 0 = January).
 */
export function overlapsMonth(entry, year, month0) {
    if (!entry?.f) {
        return false;
    }

    const first = isoDate(year, month0, 1);
    const last = isoDate(year, month0, new Date(Date.UTC(year, month0 + 1, 0)).getUTCDate());
    const to = entry.t || entry.f;

    return entry.f <= last && to >= first;
}

/**
 * An archive line for a past entry, cloned from `templateRoot` (the `<template data-events-archive-line-template>`, or
 * a line element) and filled into its `data-slot` elements: date, title, results, place and the link.
 *
 * @param {{locale: string, withYear: boolean, onlineLabel: string}} options
 * @returns {HTMLElement}
 */
export function fillArchiveLine(templateRoot, entry, { locale, withYear = false, onlineLabel = '' } = {}) {
    const source = templateRoot.content ? templateRoot.content.firstElementChild : templateRoot;
    const line = source.cloneNode(true);
    const slot = (name) => line.querySelector(`[data-slot="${name}"]`);

    line.setAttribute('data-ev-ids', String(entry.id));
    line.setAttribute('data-ev-scope', String(entry.sc ?? ''));
    line.hidden = false;

    const date = slot('date');

    if (date) {
        date.textContent = formatDays(entry, locale, withYear);
    }

    const title = slot('title');

    if (title) {
        title.textContent = entryTitle(entry);
    }

    const link = slot('link');

    if (link) {
        if (entry.u) {
            link.setAttribute('href', entry.u);
        } else {
            link.removeAttribute('href');
        }
    }

    fillResults(slot('results'), [entry]);

    const place = slot('place');

    if (place) {
        place.replaceChildren(placeElement(line.ownerDocument, placeParts(entry, onlineLabel, locale)));
    }

    return line;
}

/**
 * "48 results" of a line's entries together - like event_parts/_line_results.html.twig: "Results", the template's own
 * word, when only a link to them is known; nothing without any.
 *
 * @param {HTMLElement|null} slot the line's `data-slot="results"`
 */
export function fillResults(slot, entries) {
    if (!slot) {
        return;
    }

    slot.hidden = !entries.some((entry) => entry.r);
    const count = entries.reduce((sum, entry) => sum + (entry.rn ?? 0), 0);
    const words = slot.querySelector('[data-results-words]');

    if (count === 0 || !words || !slot.dataset.resultsMessage) {
        return;
    }

    const { message, locale } = JSON.parse(slot.dataset.resultsMessage);
    words.textContent = (chooseTranslation(message, count, locale) ?? message).replaceAll('%count%', String(count));
}

/**
 * What a line's place shows - like event_parts/_place.html.twig and events/_search_results.html.twig: the flag of the
 * entry's country (`c`, also for an online entry) and the place label, or "Online" with the country's name for screen
 * readers only (the flag is aria-hidden, never the only sign of the country).
 *
 * @returns {{online: boolean, flag: string|null, text: string, hidden: string|null}}
 */
export function placeParts(entry, onlineLabel, locale) {
    const online = entry.sc === 'online';
    const flag = entry.c ? String(entry.c) : null;

    return {
        online,
        flag,
        text: online ? onlineLabel : String(entry.p ?? ''),
        hidden: online && flag !== null ? countryName(flag, locale) : null,
    };
}

// The names the server writes shorter in English (CountryCode::SHORT_ENGLISH_NAMES)
const SHORT_ENGLISH_NAMES = { HK: 'Hong Kong', MO: 'Macao', MM: 'Myanmar', PS: 'Palestine' };

/**
 * A country's name in the page's language ("ca" → "Canada" / "Kanada"), null when the browser cannot tell
 */
export function countryName(code, locale) {
    const region = String(code).toUpperCase();

    if (region in SHORT_ENGLISH_NAMES && String(locale).startsWith('en')) {
        return SHORT_ENGLISH_NAMES[region];
    }

    try {
        return new Intl.DisplayNames([locale], { type: 'region' }).of(region) ?? null;
    } catch {
        return null;
    }
}

// `<span class="ev-place[ ev-place-online]">[flag]<span class="ev-place-city">Label</span></span>` /
// `…[flag]Online<span class="visually-hidden">, Canada</span></span>` - the server's markup, built without innerHTML
function placeElement(doc, { online, flag, text, hidden }) {
    const wrap = doc.createElement('span');
    wrap.className = online ? 'ev-place ev-place-online' : 'ev-place';

    if (flag !== null) {
        const icon = doc.createElement('span');
        icon.className = `fi fi-${flag} ev-flag`;
        icon.setAttribute('aria-hidden', 'true');
        wrap.append(icon);
    }

    if (online) {
        wrap.append(text);

        if (hidden) {
            const name = doc.createElement('span');
            name.className = 'visually-hidden';
            name.textContent = `, ${hidden}`;
            wrap.append(name);
        }
    } else {
        const label = doc.createElement('span');
        label.className = 'ev-place-city';
        label.textContent = text;
        wrap.append(label);
    }

    return wrap;
}

/**
 * An archive line's day(s): "3 Mar", "10–11 Oct", "30 Oct – 2 Nov 2025", "2025年10月10日–11日" - in the page's
 * language, like the server writes them (EventsPageDates::range() with MMMd / yMMMd).
 */
export function formatDays(entry, locale, withYear = false) {
    if (!entry?.f) {
        return '';
    }

    return formatDayRange(entry.f, entry.t || null, locale, withYear ? 'yMMMd' : 'MMMd');
}

// The ICU skeletons of EventsPageDates as Intl.DateTimeFormat options - same skeleton, same text on both sides
const SKELETONS = {
    yMMMM: { year: 'numeric', month: 'long' },
    yMMM: { year: 'numeric', month: 'short' },
    MMM: { month: 'short' },
    MMMd: { month: 'short', day: 'numeric' },
    yMMMd: { year: 'numeric', month: 'short', day: 'numeric' },
};

const FIELDS = { year: 'y', relatedYear: 'y', month: 'M', day: 'd', weekday: 'E' };

function dateParts(iso, locale, skeleton) {
    const options = SKELETONS[skeleton] ?? SKELETONS.yMMMd;

    return new Intl.DateTimeFormat(locale || undefined, { ...options, timeZone: 'UTC' })
        .formatToParts(new Date(`${iso}T00:00:00Z`))
        .map((part) => ({ value: part.value, field: FIELDS[part.type] ?? (part.type === 'literal' ? null : part.type) }));
}

const joinParts = (parts) => parts.map((part) => part.value).join('').trim();

/**
 * One day (or month) from an ICU skeleton of SKELETONS, read in UTC: formatDate('2026-10-01', 'cs', 'yMMMM') = "říjen
 * 2026"
 */
export function formatDate(iso, locale, skeleton) {
    try {
        return joinParts(dateParts(iso, locale, skeleton));
    } catch {
        return String(iso);
    }
}

/**
 * Two days (or months) as one compact range - EventsPageDates::range(), rule for rule: what they share is written once,
 * on the side the locale puts it. Only the fields of the skeleton count.
 */
export function formatDayRange(fromIso, toIso, locale, skeleton) {
    try {
        const from = dateParts(fromIso, locale, skeleton);
        const full = joinParts(from);

        if (!toIso) {
            return full;
        }

        const fields = from.map((part) => part.field).filter((field) => field !== null);
        const has = (field) => fields.includes(field);
        const sameYear = fromIso.slice(0, 4) === toIso.slice(0, 4);
        const sameMonth = fromIso.slice(0, 7) === toIso.slice(0, 7);
        const sameDay = fromIso.slice(0, 10) === toIso.slice(0, 10);

        if ((sameDay || !has('d')) && (sameMonth || !has('M')) && (sameYear || !has('y'))) {
            return full;
        }

        const to = dateParts(toIso, locale, skeleton);
        const fullTo = joinParts(to);

        if (!has('E')) {
            const first = fields[0];
            const last = fields[fields.length - 1];

            if (has('d') && sameMonth) {
                if (first === 'd') {
                    return `${joinParts(segment(from, 'd'))}–${fullTo}`;
                }

                if (last === 'd') {
                    return `${full}–${joinParts(segment(to, 'd'))}`;
                }
            }

            if (has('y') && sameYear) {
                if (last === 'y') {
                    return joined(joinParts(without(from, 'y')), fullTo);
                }

                if (first === 'y') {
                    return joined(full, joinParts(without(to, 'y')));
                }
            }
        }

        return joined(full, fullTo);
    } catch {
        return toIso ? `${fromIso} – ${toIso}` : String(fromIso);
    }
}

/**
 * A start time in the event's zone, like the server writes it (EventsPageDates::time(), skeleton `jm`, two-digit hours):
 * "22:00", "04:00". `locale` is a dateLocale() - English pages read 24 hours (en-GB). Empty for an invalid instant or zone.
 */
export function formatTime(instantIso, zone, locale) {
    try {
        return new Intl.DateTimeFormat(locale || undefined, { hour: '2-digit', minute: '2-digit', timeZone: zone }).format(new Date(instantIso));
    } catch {
        return '';
    }
}

/**
 * The zone's localised generic name, like the server's (EventsPageDates::zoneName()): "Central European Time",
 * "Eastern Time"; without one the zone id's last segment ("Kolkata").
 */
export function zoneLabel(zone, locale, instantIso = undefined) {
    const fallback = String(zone || '').split('/').pop().replace(/_/g, ' ');

    try {
        const part = new Intl.DateTimeFormat(locale || undefined, { timeZone: zone, timeZoneName: 'longGeneric' })
            .formatToParts(instantIso ? new Date(instantIso) : new Date())
            .find((item) => item.type === 'timeZoneName');

        // Without a name of its own Intl gives an offset ("GMT+05:30") - the city says more
        return part && !/^(GMT|UTC)([+\-−]|$)/.test(part.value) ? part.value : fallback;
    } catch {
        return fallback;
    }
}

// The wall date ("2026-06-16") and time ("22:00") of an instant in a zone
function wallClock(instant, zone, locale) {
    const parts = new Intl.DateTimeFormat('en-CA', { year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', hourCycle: 'h23', timeZone: zone })
        .formatToParts(instant);
    const value = (type) => parts.find((part) => part.type === type)?.value ?? '';

    return { date: `${value('year')}-${value('month')}-${value('day')}`, time: `${value('hour')}:${value('minute')}`, text: formatTime(instant.toISOString(), zone, locale) };
}

/**
 * The visitor's own time for an event's start (online events, event_local_time_controller.js): null when the visitor's
 * zone is unknown or invalid, or gives the same wall date and time as the event's zone; else
 * `{time, zone, dayShift}` - `dayShift` is the visitor's calendar day minus the event's (-1, 0, 1).
 */
export function visitorTime(instantIso, eventZone, locale, visitorZone) {
    if (!instantIso || !eventZone || !visitorZone) {
        return null;
    }

    try {
        const instant = new Date(instantIso);

        if (Number.isNaN(instant.getTime())) {
            return null;
        }

        const event = wallClock(instant, eventZone, locale);
        const visitor = wallClock(instant, visitorZone, locale);

        if (event.date === visitor.date && event.time === visitor.time) {
            return null;
        }

        const days = Math.round((Date.parse(`${visitor.date}T00:00:00Z`) - Date.parse(`${event.date}T00:00:00Z`)) / 86400000);

        return { time: visitor.text, zone: zoneLabel(visitorZone, locale, instantIso), dayShift: Math.max(-1, Math.min(1, days)) };
    } catch {
        return null;
    }
}

const joined = (from, to) => (/[\s\p{Zs}]/u.test(from + to) ? `${from} – ${to}` : `${from}–${to}`);

// A field with the literals that follow it, up to the next field
function segment(parts, field) {
    const start = parts.findIndex((part) => part.field === field);
    const result = [];

    for (let i = start; i >= 0 && i < parts.length; i++) {
        if (i > start && parts[i].field !== null) {
            break;
        }

        result.push(parts[i]);
    }

    return result;
}

// The parts without their last (or first) field and the literals between it and the rest; a dot closing the field
// before stays ("d. M." of "d. M. y")
function without(parts, field) {
    const indexes = parts.map((part, index) => (part.field !== null ? index : -1)).filter((index) => index >= 0);
    const lastIndex = indexes[indexes.length - 1];

    if (parts[lastIndex]?.field === field) {
        const kept = parts.slice(0, lastIndex);
        let dot = '';

        while (kept.length > 0 && kept[kept.length - 1].field === null) {
            dot = kept.pop().value.startsWith('.') ? '.' : '';
        }

        return [...kept, ...(dot ? [{ value: dot, field: null }] : []), ...parts.slice(lastIndex + 1)];
    }

    const firstIndex = indexes[0];

    if (parts[firstIndex]?.field === field) {
        const rest = parts.slice(firstIndex + 1);

        while (rest.length > 0 && rest[0].field === null) {
            rest.shift();
        }

        return [...parts.slice(0, firstIndex), ...rest];
    }

    return parts;
}

function isoDate(year, month0, day) {
    return `${String(year).padStart(4, '0')}-${String(month0 + 1).padStart(2, '0')}-${String(day).padStart(2, '0')}`;
}
