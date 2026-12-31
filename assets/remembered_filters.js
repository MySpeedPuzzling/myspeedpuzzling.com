import { session } from '@hotwired/turbo';

/**
 * "Remember my filters" (docs/design-system/filters.md): a list of the player's own opens the way they left it. Off until they
 * switch it on, one switch per list, kept in this browser only. The server stores none of it: a list it filters is told what was kept with
 * the page's own request, in a header (remembered_lists.js) or a cookie (remembered_cookie.js).
 *
 * One entry per player and list: `msp-filters:<player>:<list>`. Another player, or nobody, signed in on the same device never
 * reads it, so it may stay after a sign-out. What was typed is never in it. An entry in a form this file does not know is ignored.
 *
 * It is written when the person changes something, never because a list was opened - except for what the list has (`seen`),
 * once a puzzle was added: that visit shows the whole list, so the new puzzle is there, and the next one is filtered again. A list
 * filtered in the browser also says how high its pills are (`room`), so the next first paint keeps that room for them.
 */
const PREFIX = 'msp-filters:';
const VERSION = 1;
const MOST = 50;
// What was typed is no filter; a list the server filters leaves it out itself
const TYPED = 'q';

const keyOf = (player, list) => `${PREFIX}${player}:${list}`;

const parse = (text) => {
    try {
        return JSON.parse(text);
    } catch {
        return null;
    }
};

const isSeen = (seen) => typeof seen?.newest === 'string' && Number.isInteger(seen.rows);

const isKnown = (entry) => entry?.v === VERSION && typeof entry.chosen === 'string' && isSeen(entry.seen);

const withoutTyped = (params) => {
    const chosen = new URLSearchParams(params);
    chosen.delete(TYPED);

    return chosen.toString();
};

/** The newest day and the number of rows only ever go up when something was added: not by a removal, its Undo or an edit */
const hasMore = (now, before) => now.newest > before.newest || now.rows > before.rows;

/** After Back into the middle of a big list the page's first row is not the newest: the later day of the two is right */
const withNewest = (now, before) => ({ ...now, newest: now.newest > before.newest ? now.newest : before.newest });

export class RememberedFilters {
    /**
     * player, list: whose and which; '' = nobody's: nothing is read or written
     * seen: what the list had when the page was made: { newest: the day of its newest row, as sorted by text; rows: how many }
     */
    constructor({ player, list, seen, storage = () => window.localStorage }) {
        this.key = player === '' || list === '' ? null : keyOf(player, list);
        this.seen = seen;
        this.storage = storage;
    }

    get isOn() {
        return this.read() !== null;
    }

    /**
     * The filters this visit opens with, as the address would say them; null = as the address says.
     * asLeft: Back or a reload - the address says how the list was left, also when it says nothing
     */
    opens({ address, names, asLeft }) {
        const entry = this.read();

        if (entry === null) return null;

        if (hasMore(this.seen, entry.seen)) {
            this.write({ ...entry, seen: this.seen });

            return null;
        }

        const said = new URLSearchParams(address);

        if (asLeft || (entry.chosen === '' && !entry.private) || [TYPED, ...names].some((name) => said.has(name))) return null;

        return new URLSearchParams(entry.chosen);
    }

    /**
     * The person changed a filter or the order. A switch turned off meanwhile, in another tab too, stays off.
     * more: what a list the server filters keeps besides (remembered_lists.js): its path, and the private filters, null = none
     */
    changed(params, more = {}) {
        const entry = this.read();
        const next = { ...entry, chosen: withoutTyped(params), ...more };
        // Other pills: how high they are is said once they stand there
        if (next.chosen !== entry?.chosen) delete next.room;

        if (entry !== null && JSON.stringify(next) !== JSON.stringify(entry)) this.write({ ...next, seen: withNewest(this.seen, entry.seen) });
    }

    /** Where a list the server filters is: its request is known by the path. Not a choice of the person's, like `seen` */
    isAt(path) {
        const entry = this.read();

        if (entry !== null && entry.path !== path) this.write({ ...entry, path });
    }

    /** The pills of these filters stand there, this high. Not of others: a link's, or those another tab has changed meanwhile */
    tookRoom(params, room) {
        const entry = this.read();

        if (entry !== null && entry.chosen === withoutTyped(params) && JSON.stringify(entry.room) !== JSON.stringify(room)) this.write({ ...entry, room });
    }

    /** @returns {boolean} whether it is on now: a browser that keeps nothing leaves the switch off */
    turn(on, params, more = {}) {
        if (this.key === null) return false;

        if (on) {
            this.write({ chosen: withoutTyped(params), ...more, seen: this.seen });
        } else {
            this.reach((storage) => storage.removeItem(this.key));
        }

        return this.isOn;
    }

    read() {
        if (this.key === null) return null;

        const entry = parse(this.reach((storage) => storage.getItem(this.key)) ?? 'null');

        return isKnown(entry) ? entry : null;
    }

    write(entry) {
        this.reach((storage) => {
            storage.setItem(this.key, JSON.stringify({ ...entry, v: VERSION, at: Date.now() }));
            this.dropOldest(storage);
        });
    }

    /** Every list the server filters, whoever's it is: { list, places: its addresses } */
    static everywhere(win = window) {
        const { localStorage: storage } = win;

        return Object.keys(storage).filter((key) => key.startsWith(PREFIX))
            .map((key) => ({ list: key.split(':')[2], places: parse(storage.getItem(key))?.path?.split(' ') ?? [] }))
            .filter(({ places }) => places.length > 0);
    }

    dropOldest(storage) {
        Object.keys(storage)
            .filter((key) => key.startsWith(PREFIX))
            .map((key) => ({ key, at: Number(parse(storage.getItem(key))?.at) || 0 }))
            .sort((a, b) => b.at - a.at)
            .slice(MOST)
            .forEach(({ key }) => storage.removeItem(key));
    }

    // Blocked or full storage: the list opens whole, as without the switch
    reach(use) {
        try {
            return use(this.storage());
        } catch {
            return null;
        }
    }
}

/** The browser itself loaded the page once more */
export const isLoadedAgain = () => !session.navigator?.currentVisit
    && ['back_forward', 'reload'].includes(window.performance?.getEntriesByType?.('navigation')[0]?.type);

/** Back, Forward, a reload or a refresh in place after a save in a window (stay_in_place.js), not a new visit */
export function isLeftHere() {
    const visit = session.navigator?.currentVisit;

    return visit ? visit.action === 'restore' || Boolean(visit.refresh?.scroll ?? visit.refresh?.method) : isLoadedAgain();
}

const LAST_PAGE = 'msp-last-page';

/**
 * A pull to refresh in the apps loads the page like a new one, on Android even at the address it was opened with, so without the
 * filters. Only the page before it tells: each one says on its way out which it was, in its own tab of the app
 */
export function sayWhichPageGoes(win = window) {
    if (win.isNativeApp !== true) return;

    win.addEventListener('pagehide', () => {
        try {
            win.sessionStorage.setItem(LAST_PAGE, win.location.pathname);
        } catch {
            // Blocked storage: the line about last time comes once too often
        }
    });
}

/** Pulled to refresh in the apps: the kept filters are used as on a new visit, but nothing is said of last time */
export function isPulled() {
    try {
        return !session.navigator?.currentVisit && window.sessionStorage.getItem(LAST_PAGE) === window.location.pathname;
    } catch {
        return false;
    }
}

// The pages that stand with the line about last time, by their history entry: Turbo names them anew after a full load, so memory
// is enough
const withTheLine = new Set();
let here = null;

/** The line "Opened with your filters from last time." stands on this page now, or it is gone */
export function saysLastTime(on) {
    here = session.navigator?.currentVisit?.restorationIdentifier ?? session.restorationIdentifier;
    withTheLine[on ? 'add' : 'delete'](here);
}

/** Back, Forward and a refresh in place bring the line again where it stood: without it the rows would move up by its height */
export function saidLastTime() {
    const visit = session.navigator?.currentVisit;

    return Boolean(visit) && isLeftHere() && withTheLine.has(visit.action === 'restore' ? visit.restorationIdentifier : here);
}

/** How high the row of pills is, and for what it holds: templates/filters/_remembered_opens.html.twig keeps the room only where all is the same */
export const roomOf = (list, row) => ({
    height: row.getBoundingClientRect().height,
    width: window.innerWidth,
    language: document.documentElement.lang,
    // Grows with the reader's letters in the browser and in both apps (docs/features/mobile-apps/native-chrome.md)
    letters: window.getComputedStyle(list).fontSize,
});

/** The list's rows waited out of sight (templates/filters/_remembered_rows.html.twig): they are right now */
export function showRows(list) {
    list.classList.remove('opens-later');
    list.style.removeProperty('--filter-row-height');
}
