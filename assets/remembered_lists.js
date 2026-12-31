import { askForRows } from './kept_rows.js';
import { forgetEverybody } from './remembered_cookie.js';
import { RememberedFilters, sayWhichPageGoes } from './remembered_filters.js';

/**
 * "Remember my filters" on the lists the server filters (docs/design-system/filters.md): the player's own results, the marketplace, the
 * puzzle database, a puzzle's times, the MSP Rating and Insights. A visit inside the site hands the server what was kept, in the header Back uses too (kept_rows.js): the first
 * answer is filtered already. Never in the address - some of it is private. The list itself: remembered_list_controller.js.
 *
 * names: every filter an address can hold, also those that are never kept (the search, an event) - then the address is right.
 * playerIn: where the address says whose list it is; else it is for whoever is signed in, and the server is told who that was
 * alwaysSaid: a board or numbers. Filtered they look like the whole, so the line about last time stands there after a reload too
 * placeOf: the page as it is known by, where one switch is for many pages
 *
 * Players, Records and the boards of Level, Achievement Points and Karma have no Live component: their address is their filters, and
 * remembered_page_controller.js is around them. The server reads what was kept as if the address had said it (Services\RememberedPages).
 */
const LISTS = {
    results: {
        names: ['category', 'first_try', 'unboxed', 'sort', 'placing', 'brand', 'artist', 'pieces', 'team', 'search', 'relax', 'from', 'to', 'speed', 'than', 'unit', 'difficulty'],
        playerIn: (path) => /\/([0-9a-f]{8}-[0-9a-f-]{27})$/i.exec(path)?.[1],
    },
    marketplace: {
        names: ['search', 'manufacturer', 'artist', 'piecesMin', 'piecesMax', 'listingType', 'priceMin', 'priceMax', 'condition', 'shipToMyCountry', 'sellerCountry', 'sort', 'myOffers', 'onMyWishlist', 'difficulty', 'event', 'onlyBringing'],
    },
    puzzles: {
        names: ['brand', 'search', 'pieces', 'tag', 'artist', 'difficultyTiers', 'sortBy', 'list', 'period'],
    },
    times: {
        names: ['first_try', 'unboxed', 'favorites', 'mine', 'country'],
        alwaysSaid: true,
        // Every puzzle's page
        placeOf: (path) => path.replace(/[^/]+$/, '*'),
    },
    rating: {
        names: ['search', 'country', 'onlyFavorites'],
        alwaysSaid: true,
    },
    insights: {
        names: ['period', 'year', 'from', 'to', 'pieces', 'results', 'brands', 'difficulty', 'events', 'unboxed', 'shelf', 'weekdays', 'personality', 'traits', 'timeOfDay'],
        alwaysSaid: true,
    },
    players: {
        names: ['scope', 'active', 'events', 'swaps', 'instagram', 'sort', 'period', 'kind'],
        alwaysSaid: true,
    },
    records: {
        names: ['period', 'from', 'to', 'country', 'first_try', 'unboxed'],
        alwaysSaid: true,
    },
    level: {
        names: ['country', 'favorites', 'period'],
        alwaysSaid: true,
    },
    'achievement-points': {
        names: ['country', 'favorites'],
        alwaysSaid: true,
    },
    karma: {
        names: ['kind', 'country', 'favorites', 'period'],
        alwaysSaid: true,
    },
};

export const isAlwaysSaid = (list) => LISTS[list].alwaysSaid === true;

/** What an entry knows its page by */
export const placeOf = (list, path) => LISTS[list].placeOf?.(path) ?? path;

/** Which of the list's filters an address names */
export const filtersIn = (list, search) => [...new URLSearchParams(search).keys()].filter((name) => LISTS[list].names.includes(name.split('[')[0]));

/** The address with these filters and no others */
export function withFilters(list, href, chosen) {
    const url = new URL(href);
    filtersIn(list, url.search).forEach((name) => url.searchParams.delete(name));
    new URLSearchParams(chosen).forEach((value, name) => url.searchParams.append(name, value));

    return url.href;
}

const inOneOrder = (params) => [...params].map(([name, value]) => `${name}=${value}`).sort();

/** The address has the filters that were kept, and no others: a Live component writes the ones that are off too, as "unboxed=0" or "country=" */
function saysWhatWasKept(list, search, chosen) {
    const names = filtersIn(list, search);
    const kept = inOneOrder(new URLSearchParams(chosen));
    const said = inOneOrder([...new URLSearchParams(search)].filter(([name]) => names.includes(name)))
        .filter((one) => kept.includes(one) || !/=0?$/.test(one));

    return said.join('&') === kept.join('&');
}

// The list whose filters the person just changed with a link or a form, until the page they lead to is there
let byHand = null;

export const choseByHand = (list) => { byHand = list; };

export function tookByHand(list) {
    const was = byHand === list;
    byHand = null;

    return was;
}

/** What the server is told of an entry (Value\RememberedFilters) */
export const forTheServer = ({ list, player }, { chosen, seen, private: ofTheOwner = null }) => ({
    chosen,
    private: ofTheOwner,
    seen,
    ...(LISTS[list].playerIn ? {} : { player }),
});

// Who is signed in, from the live updates every page of theirs listens to (MercureTopicCollector). A guest's page has none
function viewerOf(document) {
    const topics = document.querySelector('[data-mercure-hub-topics-value]')?.dataset.mercureHubTopicsValue ?? '[]';

    return JSON.parse(topics).map((topic) => /^\/unread-count\/(.+)$/.exec(topic)?.[1]).find(Boolean);
}

export function installRememberedLists({ navigator }, win = window) {
    sayWhichPageGoes(win);
    win.document.addEventListener('turbo:load', () => {
        // Another page came: whatever was tapped is done
        byHand = null;
        // Signed out, here or because the session ended
        if (!viewerOf(win.document)) forgetEverybody(win);
    });

    win.document.addEventListener('turbo:before-fetch-request', ({ target, detail }) => {
        const visit = navigator.currentVisit;

        // The page itself, not a frame or a form in it. Back and a refresh in place show the list as it was left
        if (target !== win.document.documentElement || !visit || visit.action === 'restore' || visit.refresh?.scroll || visit.refresh?.method) return;

        const { pathname, search } = new URL(detail.url, win.location.href);
        // The apps bring a page up to date after a pause (pwa_lifecycle_controller.js): no new visit, so nothing is said of last time
        const again = visit.action === 'replace' && pathname === win.location.pathname;

        for (const [list, { playerIn }] of Object.entries(LISTS)) {
            const player = playerIn ? playerIn(pathname) : viewerOf(win.document);

            if (!player) continue;

            const entry = new RememberedFilters({ player, list, seen: null, storage: () => win.localStorage }).read();

            // Only the page this was kept on: others end with a player's id too, and what is private stays off their requests. The
            // boards of Records are several addresses with one switch, in one line
            if (!entry?.path?.split(' ').includes(placeOf(list, pathname)) || (entry.chosen === '' && !entry.private)) continue;

            // "Clear all" leads to an address without a filter, and that is what they want
            if (byHand === list) return;

            // An address with a filter wins. A board brought up to date has the kept ones in it: they are handed over for the line
            if (filtersIn(list, search).length === 0 || (again && isAlwaysSaid(list) && saysWhatWasKept(list, search, entry.chosen))) {
                askForRows(detail.fetchOptions, JSON.stringify([{ of: list, opens: { ...forTheServer({ list, player }, entry), ...(again && !isAlwaysSaid(list) ? { again } : {}) } }]));

                return;
            }
        }
    });
}
