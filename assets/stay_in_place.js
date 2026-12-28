// A page that loads itself again after something was changed in a window over it (`<turbo-stream action="refresh"
// scroll="preserve">`, templates/_refresh_in_place_stream.html.twig) stays where it was scrolled, with as many rows as were
// shown: it asks for them as Back does (kept_rows.js). On the web and in the apps, whose shells leave a refresh of the page's
// own address to Turbo.

import { endOfKeptRows } from './back_in_place.js';
import { askForRows, shownRows } from './kept_rows.js';

export function installStayInPlace(session, win = window) {
    const { document: doc } = win;
    const { history, navigator } = session;
    const refresh = session.refresh.bind(session);
    let place = null;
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

    // Left before the answer came, for a page out of the cache: that one asks for nothing, and the place is not its own
    doc.addEventListener('turbo:visit', () => {
        if (!staysNow()) {
            place = null;
        }
    });

    doc.addEventListener('turbo:load', () => {
        if (place === null) {
            return;
        }

        // The place is gone, as on Back: a long list comes with its first 200 rows
        const gone = place - win.scrollY > win.innerHeight;
        // Home starts at the top as on Back, and so does a page with something that must be read: that stands there and does
        // not float (base.html.twig), like a photo that could not be sent
        const atTop = ['[data-back-at-top]', 'main > [data-flash]'].some((mark) => doc.querySelector(mark) !== null);
        place = null;

        if (gone || atTop) {
            const { style } = doc.documentElement;
            style.scrollBehavior = 'auto';
            // Not scrollTo(): that one still glides when the style was set just before it
            doc.scrollingElement.scrollTop = atTop ? 0 : endOfKeptRows(win);
            style.scrollBehavior = '';
        }
    });
}
