/**
 * Chrome (and Safari from 27) holds on to something it sees and moves the page when that is pushed away. A script that keeps the
 * reader's place itself says so: as long as anybody does, the browser holds on to nothing - else both would move the page, or the
 * browser would hold on to what stands below a list that grows. One place says it, so nobody takes off what another one set.
 *
 * Rows that come under a button: Safari on an iPhone held on to what stands below it, and "Show 34 more" went past every new row. It
 * has to be said before the page is laid out with them, also by a measurement or a focus: once it was, the page has moved.
 */
const keepers = new Set();

export function keepsPlace(who, does) {
    does ? keepers.add(who) : keepers.delete(who);

    const { style } = document.documentElement;

    keepers.size > 0 ? style.setProperty('overflow-anchor', 'none') : style.removeProperty('overflow-anchor');
}

/** For one change: until it is on the screen */
export function keepsPlaceOnce() {
    keepsPlaceUntilNow()();
}

const waiting = new Set();

/**
 * From now on until what is returned is called and the change of that moment is on the screen (the first frame begins before it is laid
 * out), or until the page is left: another one is not held by what was asked for here.
 */
export function keepsPlaceUntilNow() {
    const who = {};

    keepsPlace(who, true);
    waiting.add(who);

    return () => window.requestAnimationFrame(() => window.requestAnimationFrame(() => letGo(who)));
}

function letGo(who) {
    waiting.delete(who);
    keepsPlace(who, false);
}

if (typeof window !== 'undefined') {
    const leaves = () => [...waiting].forEach(letGo);

    // Not turbo:before-cache: a frame that writes the address asks for a copy of the page before its rows are there
    window.document.addEventListener('turbo:before-render', leaves);
    window.addEventListener('pagehide', leaves);
}
