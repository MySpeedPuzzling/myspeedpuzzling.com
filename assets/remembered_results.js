import { askForRows } from './kept_rows.js';
import { RememberedFilters } from './remembered_filters.js';

/**
 * "Remember my filters" on the player's own results (docs/design-system/filters.md). The server filters that list, so a visit inside
 * the site hands it what was kept, in the header Back uses too (kept_rows.js): the first answer is filtered already. Never in
 * the address - some of it is private. The list itself: remembered_results_controller.js.
 */
const NAMES = ['category', 'first_try', 'unboxed', 'sort', 'placing', 'brand', 'artist', 'pieces', 'team', 'search', 'relax', 'from', 'to', 'speed', 'than', 'unit', 'difficulty'];
const PLAYER = /\/([0-9a-f]{8}-[0-9a-f-]{27})$/i;

/** Which of the list's filters an address names */
export const filtersIn = (search) => [...new URLSearchParams(search).keys()].filter((name) => NAMES.includes(name.split('[')[0]));

/** The address with these filters and no others */
export function withFilters(href, chosen) {
    const url = new URL(href);
    filtersIn(url.search).forEach((name) => url.searchParams.delete(name));
    new URLSearchParams(chosen).forEach((value, name) => url.searchParams.append(name, value));

    return url.href;
}

/** What the server is told of an entry (Value\RememberedResultFilters) */
export const forTheServer = ({ chosen, seen, private: ofTheOwner = null }) => ({ chosen, private: ofTheOwner, seen });

export function installRememberedResults({ navigator }, win = window) {
    win.document.addEventListener('turbo:before-fetch-request', ({ target, detail }) => {
        const visit = navigator.currentVisit;

        // The page itself, not a frame or a form in it. Back and a refresh in place show the list as it was left
        if (target !== win.document.documentElement || !visit || visit.action === 'restore' || visit.refresh?.scroll || visit.refresh?.method) return;

        const { pathname, search } = new URL(detail.url, win.location.href);
        const player = PLAYER.exec(pathname)?.[1];

        if (player === undefined || filtersIn(search).length > 0) return;

        const entry = new RememberedFilters({ player, list: 'results', seen: null, storage: () => win.localStorage }).read();

        // Only the page this was kept on: others end with a player's id too, and what is private stays off their requests
        if (entry?.path === pathname && (entry.chosen !== '' || entry.private)) {
            askForRows(detail.fetchOptions, JSON.stringify([{ of: 'results', opens: forTheServer(entry) }]));
        }
    });
}
