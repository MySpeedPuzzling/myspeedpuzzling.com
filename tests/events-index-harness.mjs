// Runs assets/events_index.js (the events page index helpers) for what tests/EventsIndexScriptTest.php hands over on
// stdin - scope checks, typed queries against entries, day and month checks, dates, the detail pages' times, rebuilding
// the compact index the page ships, the archive's lines and the organizer cards - and prints the results as JSON.
// `places`: a line's name and place as fillArchiveLine() builds them into the archive line template (jsdom, loaded only then).
// `results`: "48 results" of a line's entries as fillResults() writes it.

import { readFileSync } from 'node:fs';
import { createRequire } from 'node:module';
import { createQueryMatcher, occursOn, overlapsMonth, scopeMatches, formatDays, formatDate, formatDayRange, dateLocale, formatTime, zoneLabel, visitorTime, expandEventsIndex, archiveLinesOf, matchingOrganizers, hitInScope, fillArchiveLine, fillResults } from '../assets/events_index.js';

const input = JSON.parse(readFileSync(0, 'utf8'));

// The template mode of templates/event_parts/_archive_line.html.twig (its data-slot elements)
const LINE_TEMPLATE = '<template><li class="ev-line" data-ev-ids=""><span class="ev-line-date" data-slot="date"></span>'
    + '<span class="ev-line-main"><a class="ev-line-title" data-slot="link" href=""><span data-slot="title"></span></a>'
    + '</span><span class="ev-line-foot"><span class="ev-line-place" data-slot="place"></span>'
    + '<span class="ev-line-end" data-slot="results"><span class="ev-line-results"><span data-results-words>Results</span></span></span></span></li></template>';

const placesOf = (cases) => {
    if (cases.length === 0) {
        return [];
    }

    const { JSDOM } = createRequire(import.meta.url)('jsdom');
    const { document } = new JSDOM(`<!DOCTYPE html><body>${LINE_TEMPLATE}</body>`).window;
    const template = document.querySelector('template');

    return cases.map(({ entry, lang, onlineLabel }) => fillArchiveLine(template, entry, { locale: dateLocale(lang), onlineLabel }))
        .map((line) => ({ name: line.querySelector('[data-slot="title"]').textContent, place: line.querySelector('[data-slot="place"]').innerHTML }));
};

// What a line says of its entries' results: null = nothing, else the words
const resultsOf = (cases) => {
    if (cases.length === 0) {
        return [];
    }

    const { JSDOM } = createRequire(import.meta.url)('jsdom');
    const { document } = new JSDOM(`<!DOCTYPE html><body>${LINE_TEMPLATE}</body>`).window;

    return cases.map(({ entries, message, locale }) => {
        const slot = document.querySelector('template').content.firstElementChild.cloneNode(true).querySelector('[data-slot="results"]');
        slot.dataset.resultsMessage = JSON.stringify({ message, locale });
        fillResults(slot, entries);

        return slot.hidden ? null : slot.textContent;
    });
};

// The archive of one year from a shipped index, as the events page builds it (events_page_controller.js)
const archiveOf = ({ index, year }) => archiveLinesOf(expandEventsIndex(index)
    .filter((entry) => entry.st === 'past' && !entry.w && entry.f && Number(entry.f.slice(0, 4)) === year))
    .map((line) => ({ ids: line.entries.map((entry) => entry.id).sort((a, b) => a - b), editions: line.editions, title: line.title, scope: line.scope }));

process.stdout.write(JSON.stringify({
    scopes: input.scopes.map(({ scopeKey, scope }) => scopeMatches(scopeKey, scope)),
    queries: input.queries.map(({ query, entry }) => createQueryMatcher(query)(entry)),
    days: input.days.map(({ entry, day }) => occursOn(entry, day)),
    months: input.months.map(({ entry, year, month0 }) => overlapsMonth(entry, year, month0)),
    formatted: input.formatted.map(({ entry, locale, withYear }) => formatDays(entry, locale, withYear)),
    dates: (input.dates ?? []).map(({ from, to, lang, skeleton }) => (to === undefined
        ? formatDate(from, dateLocale(lang), skeleton)
        : formatDayRange(from, to, dateLocale(lang), skeleton))),
    times: (input.times ?? []).map(({ instant, zone, lang }) => formatTime(instant, zone, dateLocale(lang))),
    zones: (input.zones ?? []).map(({ zone, lang, instant }) => zoneLabel(zone, dateLocale(lang), instant)),
    visitor: (input.visitor ?? []).map(({ instant, eventZone, lang, visitorZone }) => visitorTime(instant, eventZone, dateLocale(lang), visitorZone)),
    expanded: (input.expand ?? []).map((index) => expandEventsIndex(index)),
    searched: (input.search ?? []).map(({ index, query }) => expandEventsIndex(index).filter(createQueryMatcher(query)).map((entry) => entry.id)),
    archives: (input.archive ?? []).map(archiveOf),
    // The organizer cards a query shows (events_page_controller.js) and whether a hit counts in a scope
    organizers: (input.organizers ?? []).map(({ index, query }) => matchingOrganizers(expandEventsIndex(index), query)),
    hitsInScope: (input.hitsInScope ?? []).map(({ entry, scope }) => hitInScope(entry, scope)),
    expandedDays: (input.expandedDays ?? []).map(({ index, ids, lang }) => {
        const entries = expandEventsIndex(index);

        return ids.map((id) => formatDays(entries[id], dateLocale(lang)));
    }),
    places: placesOf(input.places ?? []),
    results: resultsOf(input.results ?? []),
}));
