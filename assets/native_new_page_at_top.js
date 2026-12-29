// The iPhone app: a page opened from far down on another one starts at its top (docs/features/mobile-apps/native-chrome.md
// "A new page starts at its top").
//
// iOS tells the page where its scroll view stands, and the old page's place can be heard of just after Turbo has scrolled the
// new one to its top. It counts as a finger's scroll, and the page asks the app for that place: the result after "Save" came
// up 300 to 500 px too low. That scroll is undone in its own event, before a frame is drawn and before the app hears of it,
// so nothing is seen to move.
//
// Never a scroll somebody wanted: a script that moves the page (a conversation goes to its newest message), a finger, a wheel
// or a key end the watch at once. One script does not: a page that a form opens at a place further down (anchor_after_form.js)
// goes on being watched, and is put back there instead of at its top.
import { isPageAsBefore } from './sheet_pull.js';

// Seen 14 to 82 ms after the new page
const LATE_MS = 500;
// As good as the top: nothing to undo
const NEAR_TOP = 8;
// The app takes the room of its tab bar (49 or 83 px) away for a moment: a page that stands at its end is pulled up by it
const TAB_BAR = 90;
// One was seen each time. The app moves its scroll view for two reasons (the tab bar, a shorter page), so a second one is undone
// too; more would be a fight with something else
const MOST = 2;

let watchGoing = null;

/** Moves the new page to where it begins, by `go`. The watch, if there is one, holds it there from now on */
export function goWatched(go) {
    if (watchGoing === null) {
        go();
    } else {
        watchGoing(go);
    }
}

/**
 * Calls `moved` once a script moves the page (not a box inside it, nor to the very top). The answer gives the browser's calls
 * back. Whoever put a call of their own over ours meanwhile keeps it: ours then only passes on.
 */
export function watchScriptScrolls(win, moved) {
    const { Element, HTMLElement } = win;
    const taken = [];
    let on = true;
    const watched = (original) => function (...values) {
        const before = on ? win.scrollY : 0;
        const answer = original.apply(this, values);

        if (on && ((win.scrollY !== before && win.scrollY > 0) || values.some((value) => value?.behavior === 'smooth'))) {
            moved();
        }

        return answer;
    };

    for (const [owner, name] of [
        ...['scroll', 'scrollTo', 'scrollBy'].map((method) => [win, method]),
        ...['scroll', 'scrollTo', 'scrollBy', 'scrollIntoView', 'scrollTop'].map((method) => [Element.prototype, method]),
        [HTMLElement.prototype, 'focus'],
    ]) {
        const own = Object.getOwnPropertyDescriptor(owner, name);

        if (own?.configurable && (own.set || own.value)) {
            const part = own.set ? 'set' : 'value';
            const ours = watched(own[part]);
            Object.defineProperty(owner, name, { ...own, [part]: ours });
            taken.push(() => {
                if (Object.getOwnPropertyDescriptor(owner, name)?.[part] === ours) {
                    Object.defineProperty(owner, name, own);
                }
            });
        }
    }

    return () => {
        on = false;
        taken.splice(0).forEach((giveBack) => giveBack());
    };
}

export function installNativeNewPageAtTop({ session }, win = window) {
    if (win.nativePlatform !== 'ios') {
        return;
    }

    const doc = win.document;
    // Where the page that goes has stood since the visit began; null: nothing to watch
    let old = null;
    // The highest place the tab bar can have pulled the old page to
    let pulledTo = null;
    // Where the new page has ended since it came: it can get shorter while the word is on its way
    let ends = [];
    let left = 0;
    // Where the new page begins: its top, or the place goWatched() went to
    let begins = 0;
    let going = false;
    let timer = null;
    let giveBack = null;

    const stop = () => {
        old = null;
        win.clearTimeout(timer);
        giveBack?.();
        giveBack = null;
    };

    watchGoing = (go) => {
        going = true;

        try {
            go();
        } finally {
            going = false;
            begins = win.scrollY;
        }
    };

    const endOfPage = () => doc.documentElement.scrollHeight - win.innerHeight;

    // The old page's place, or as much of it as the new page had room for
    const isOldPlace = (y) => {
        const lowest = Math.max(...old);

        return old.some((place) => [place, ...ends].some((end) => Math.abs(Math.min(place, end) - y) < 2))
            || (y >= pulledTo && y <= lowest)
            || (y > endOfPage() && y <= lowest);
    };

    // Only a page that Turbo puts at its top: Back, a refresh in place and an address with a # have a place of their own
    const startsAtTop = (visit) => visit.action !== 'restore' && visit.location.hash === '' && !session.view.shouldPreserveScrollPosition(visit);

    doc.addEventListener('turbo:visit', () => {
        stop();
        const visit = session.navigator.currentVisit;

        if (visit && win.scrollY > NEAR_TOP && !isPageAsBefore(doc) && startsAtTop(visit)) {
            old = [win.scrollY];
            pulledTo = Math.min(win.scrollY, endOfPage() - TAB_BAR);
            ends = [];
            left = MOST;
            begins = 0;
        }
    });

    // Turbo scrolls right after it. A kept copy first and then the page itself: twice
    doc.addEventListener('turbo:render', () => {
        if (old === null || isPageAsBefore(doc)) {
            stop();

            return;
        }

        ends.push(endOfPage());
        giveBack ??= watchScriptScrolls(win, () => going || stop());
        win.clearTimeout(timer);
        timer = win.setTimeout(stop, LATE_MS);
    });

    win.addEventListener('scroll', () => {
        if (old === null) {
            return;
        }

        const y = win.scrollY;

        // Still the old page: the app's step to the next screen moves it a little
        if (giveBack === null) {
            old.push(y);

            return;
        }

        ends.push(endOfPage());

        if (y > NEAR_TOP && Math.abs(y - begins) > NEAR_TOP && isOldPlace(y)) {
            going = true;
            win.scrollTo({ top: begins, left: 0, behavior: 'instant' });
            going = false;
            left--;

            if (left === 0) {
                stop();
            }
        }
    }, { passive: true });

    // Asleep, the clock stands still: nothing is watched when the app comes back
    doc.addEventListener('visibilitychange', () => {
        if (doc.visibilityState === 'hidden') {
            stop();
        }
    });

    for (const person of ['touchstart', 'wheel', 'keydown']) {
        doc.addEventListener(person, stop, { capture: true, passive: true });
    }
}
