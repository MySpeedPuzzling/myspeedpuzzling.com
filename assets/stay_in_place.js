// A page that loads itself again after something was changed in a window over it (`<turbo-stream action="refresh"
// scroll="preserve">`, templates/_refresh_in_place_stream.html.twig) stays where it was scrolled, with as many rows as were
// shown: it asks for them as Back does (kept_rows.js). On the web and in the apps, whose shells leave a refresh of the page's
// own address to Turbo. In a library's list the row somebody acted on stays, not the pixel (held_row.js), and an opened box
// stays open.

import { endOfKeptRows } from './back_in_place.js';
import { offRow, seenRows } from './held_row.js';
import { askForRows, shownRows } from './kept_rows.js';

// Of a big list the page has only some rows: it holds the row itself (far_rows.js)
const LIST = '[data-controller~="collection-filter"]';
const listIn = (root) => root.querySelector(`${LIST}:not([data-collection-filter-data-url-value])`);

export function installStayInPlace(session, win = window) {
    const { document: doc } = win;
    const { history, navigator } = session;
    const refresh = session.refresh.bind(session);
    let place = null;
    let seen = [];
    const staysNow = () => navigator.currentVisit?.refresh?.scroll === 'preserve';

    session.refresh = (url, options = {}) => {
        if (options.scroll !== 'preserve') {
            return refresh(url, options);
        }

        // The pages of online events start at the top until after 28 February 2027 (docs/TODO.md)
        if (doc.body.classList.contains('links-as-before')) {
            return refresh(url, { ...options, scroll: null });
        }

        // A list's filters change the address without telling Turbo. The apps open a new screen for any address but Turbo's
        if (history.location.href !== win.location.href) {
            history.replace(new URL(win.location.href), history.restorationIdentifier);
        }

        return refresh(url, options);
    };

    doc.addEventListener('turbo:before-fetch-request', ({ target, detail }) => {
        // The page itself, not a frame or a form in it
        if (target !== doc.documentElement) {
            return;
        }

        place = staysNow() ? win.scrollY : null;

        if (place !== null) {
            askForRows(detail.fetchOptions, shownRows(doc));
        }
    });

    doc.addEventListener('turbo:visit', () => {
        if (staysNow()) {
            // The same entry of the history, so what is remembered for it is found: "Show all" and the row of a list
            // (rows_in_steps.js, far_rows.js). The apps' shells keep it by themselves, Turbo's web adapter makes a new one
            navigator.currentVisit.restorationIdentifier = history.restorationIdentifier;
        } else {
            // Left before the answer came, for a page out of the cache: that one asks for nothing, and the place is not its own
            place = null;
        }
    });

    // Whoever scrolled on while the page was on its way stays there
    doc.addEventListener('turbo:before-render', ({ detail }) => {
        if (place === null) {
            return;
        }

        const list = listIn(doc);
        const { openBoxes } = doc.querySelector(LIST)?.dataset ?? {};
        const next = detail?.newBody?.querySelector(LIST);

        place = win.scrollY;
        seen = list === null ? [] : seenRows(list, win);

        if (openBoxes && next) {
            next.dataset.openBoxes = openBoxes;
        }
    });

    doc.addEventListener('turbo:load', () => {
        if (place === null) {
            return;
        }

        const { style } = doc.documentElement;
        // Not scrollTo(): that one still glides when the style was set just before it
        const goTo = (top) => {
            style.scrollBehavior = 'auto';
            doc.scrollingElement.scrollTop = top;
            style.scrollBehavior = '';
        };

        // The new page came with its first rows and got the opened ones a moment later: the browser went up with its end, and
        // held on to something below the list when that grew
        if (Math.abs(place - win.scrollY) > 1) {
            goTo(place);
        }

        const list = listIn(doc);
        const off = list === null ? 0 : offRow(seen, list);

        if (Math.abs(off) > 1) {
            place = win.scrollY + off;
            goTo(place);
        }

        // The place is gone, as on Back: a long list comes with its first 200 rows
        const gone = place - win.scrollY > win.innerHeight;
        // Home starts at the top as on Back, and so does a page with something that must be read: that stands there and does
        // not float (base.html.twig), like a photo that could not be sent
        const atTop = ['[data-back-at-top]', 'main > [data-flash]'].some((mark) => doc.querySelector(mark) !== null);
        place = null;

        if (gone || atTop) {
            goTo(atTop ? 0 : endOfKeptRows(win));
        }
    });
}
