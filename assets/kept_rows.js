// Back brings a long list back as far as it was opened: the request of the page says how many rows were shown,
// so the first answer is complete and Turbo finds the old place in it (src/Services/RequestedKeptRows.php). A list that was
// opened further says so on its element, `data-kept-rows` (src/Value/KeptRows.php); it is kept per history entry. So are the
// filters that are private and never in the address: a page visited anew starts without them.
//
// In the apps too: their kept copy of a page is dropped by every action of a list, "Show more" included
// (native_page_cache.js), so Back loads the page there as well. When there is a copy no request is made.

const HEADER = 'X-Kept-Rows';
const LONGEST = 4000;

/** Of a big collection (far_rows.js): where its place is kept, per history entry and address */
export const keyOfPlace = (entry, { pathname, search }) => `msp-far-rows:${entry}:${pathname}${search}`;

/**
 * The rows around the reader's place in a big collection, so they are in the page's first answer (Value\RowsAroundPlace). Not of a
 * searched list, and not when another order was chosen since: that is remembered for all visits.
 */
function rowsAroundPlace(visit, { sessionStorage, localStorage }) {
    const { near, orderKey, order } = JSON.parse(sessionStorage.getItem(keyOfPlace(visit.restorationIdentifier, visit.location))) ?? {};

    if (!Array.isArray(near) || (orderKey && (localStorage.getItem(orderKey) ?? '') !== order)) {
        return [];
    }

    const idsOf = (isBox) => near.filter(([, box]) => Boolean(box) === isBox).map(([id]) => id).join('.');

    return [{ of: 'collection-place', ids: idsOf(false), boxes: idsOf(true) }];
}

/** What the lists of the page say about themselves, null when all are as they came */
export function shownRows(doc) {
    const lists = [...doc.querySelectorAll('[data-kept-rows]')].map((list) => list.dataset.keptRows);

    return lists.length > 0 ? `[${lists.join(',')}]` : null;
}

export function askForRows(fetchOptions, rows) {
    const value = rows === null ? '' : encodeURIComponent(rows);

    if (value !== '' && value.length <= LONGEST) {
        fetchOptions.headers[HEADER] = value;
    }
}

export function installKeptRows({ history, navigator }, win = window) {
    const { document: doc } = win;
    // The entry of the page on the screen: Turbo has moved on to the next one when `turbo:visit` says so
    let here = null;

    const key = (entry) => `msp-kept-rows:${entry}`;
    const keep = () => {
        const rows = shownRows(doc);

        try {
            if (here !== null && rows !== null) {
                win.sessionStorage.setItem(key(here), rows);
            } else if (here !== null) {
                win.sessionStorage.removeItem(key(here));
            }
        } catch {
            // Blocked or full storage: Back shows the first rows
        }
    };

    doc.addEventListener('turbo:load', () => {
        here = history.restorationIdentifier;
    });
    doc.addEventListener('turbo:visit', keep);
    win.addEventListener('pagehide', keep);

    doc.addEventListener('turbo:before-fetch-request', ({ target, detail }) => {
        const visit = navigator.currentVisit;

        // The page itself, not a frame or a form in it
        if (target !== doc.documentElement || visit?.action !== 'restore') {
            return;
        }

        let kept = null;

        try {
            kept = win.sessionStorage.getItem(key(visit.restorationIdentifier));
        } catch {
            return;
        }

        try {
            const around = rowsAroundPlace(visit, win);

            if (around.length > 0) {
                kept = JSON.stringify([...JSON.parse(kept ?? '[]'), ...around]);
            }
        } catch {
            // Blocked storage, or something else stands there: the page comes with its first rows
        }

        askForRows(detail.fetchOptions, kept);
    });
}
