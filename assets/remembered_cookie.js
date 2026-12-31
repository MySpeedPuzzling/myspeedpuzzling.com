import { RememberedFilters } from './remembered_filters.js';

/**
 * "Remember my filters" for a page the browser loads itself: a reload, a pull to refresh in the apps, a typed address. No script can add a header
 * to that request, so what is kept stands in a cookie too, sent only to the list's own address (Value\RememberedFiltersCookie). The entry in
 * localStorage is the truth and this its copy: written and deleted in the same breath, and only while the list is at that address - the page in
 * another language has no old one. A missing cookie = the page asks once more, as before.
 *
 * Never the private filters, nor an entry that is too long: those have no cookie. Nobody signed in = no cookie at all.
 */
const PREFIX = 'msp_kept_';
const LONGEST = 1500;
// Safari keeps a script's cookie for seven days, and every visit writes it again
const LASTS = 180 * 24 * 60 * 60;

// "Only puzzles from my ..." names a collection of one's own
const IN_NO_COOKIE = { puzzles: ['list'] };

const isPrivate = (list, { chosen, private: ofTheOwner }) => {
    const said = new URLSearchParams(chosen);

    return Boolean(ofTheOwner) || (IN_NO_COOKIE[list] ?? []).some((name) => said.has(name));
};

const cookieOf = (list) => PREFIX + list.replaceAll('-', '_');

// The times of every puzzle are `/en/puzzle/*`: the slash at the end keeps their cookie away from the puzzle database, `/en/puzzle`
const pathOf = (place) => place.replace(/\*$/, '');

function write(list, places, value, { document, location }) {
    const secure = location.protocol === 'https:' ? '; Secure' : '';

    try {
        places.forEach((place) => {
            document.cookie = `${cookieOf(list)}=${value}; Path=${pathOf(place)}; Max-Age=${value === '' ? 0 : LASTS}; SameSite=Lax${secure}`;
        });
    } catch {
        // Cookies are off: the page asks once more
    }
}

/**
 * about: whose list and which, as on the switch. places: its addresses, one or more
 * isOpen: the page stands in front of them, so its next request is a page loaded again. That is no opening, and the server says
 * nothing of last time. It cannot tell a pull to refresh from a new visit; the old page's `pagehide` comes after the new request, so it can
 */
export function tellTheServer({ player, list }, places, { isOpen }, win = window) {
    const entry = new RememberedFilters({ player, list, seen: null, storage: () => win.localStorage }).read();
    const value = entry === null || entry.chosen === '' || isPrivate(list, entry)
        ? ''
        : encodeURIComponent(JSON.stringify({ chosen: entry.chosen, seen: entry.seen, player, again: isOpen }));

    write(list, places, value.length > LONGEST ? '' : value, win);
}

/** The page is at another address now, in another language: nobody would bring the cookie of the old one up to date */
export const forgetPlaces = ({ list }, places, win = window) => write(list, places, '', win);

/**
 * Nobody is signed in: a shared computer keeps no cookie with the id of who was. The entries stay, only their player ever reads them,
 * and the next visit of theirs writes the cookie again
 */
export function forgetEverybody(win = window) {
    try {
        RememberedFilters.everywhere(win).forEach(({ list, places }) => write(list, places, '', win));
    } catch {
        // Blocked storage: there is no entry, so no cookie
    }
}

/** Says it while the page stands there, and once more when it goes. tell: ({ isOpen }) => void. Gives back what stops it */
export function tellsWhileOpen(tell, win = window) {
    const onHide = () => tell({ isOpen: false });
    // Safari's Back brings the page as it was
    const onShow = ({ persisted }) => { if (persisted) tell({ isOpen: true }); };
    // The phone may end an app in the background without another word
    const onVisible = () => tell({ isOpen: win.document.visibilityState !== 'hidden' });
    win.addEventListener('pagehide', onHide);
    win.addEventListener('pageshow', onShow);
    win.document.addEventListener('visibilitychange', onVisible);
    tell({ isOpen: true });

    return () => {
        win.removeEventListener('pagehide', onHide);
        win.removeEventListener('pageshow', onShow);
        win.document.removeEventListener('visibilitychange', onVisible);
        onHide();
    };
}
