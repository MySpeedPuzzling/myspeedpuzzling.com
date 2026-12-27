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

        const stays = navigator.currentVisit?.refresh?.scroll === 'preserve';
        place = stays ? win.scrollY : null;

        if (stays) {
            askForRows(detail.fetchOptions, shownRows(doc));
        }
    });

    doc.addEventListener('turbo:load', () => {
        if (place === null) {
            return;
        }

        // The place is gone, as on Back: Home comes with its first cards only, a long list with its first 200 rows
        const gone = place - win.scrollY > win.innerHeight;
        place = null;

        if (gone) {
            const { style } = doc.documentElement;
            style.scrollBehavior = 'auto';
            win.scrollTo(0, doc.querySelector('[data-back-at-top]') === null ? endOfKeptRows(win) : 0);
            style.scrollBehavior = '';
        }
    });
}
