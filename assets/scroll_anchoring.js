/**
 * Chrome (and Safari from 27) holds on to something it sees and moves the page when that is pushed away. A script that keeps the
 * reader's place itself says so: as long as anybody does, the browser holds on to nothing - else both would move the page, or the
 * browser would hold on to what stands below a list that grows. One place says it, so nobody takes off what another one set.
 */
const keepers = new Set();

export function keepsPlace(who, does) {
    does ? keepers.add(who) : keepers.delete(who);

    const { style } = document.documentElement;

    keepers.size > 0 ? style.setProperty('overflow-anchor', 'none') : style.removeProperty('overflow-anchor');
}

/** For one change: until it is on the screen. The first frame begins before the change is laid out */
export function keepsPlaceOnce() {
    const once = {};

    keepsPlace(once, true);
    window.requestAnimationFrame(() => window.requestAnimationFrame(() => keepsPlace(once, false)));
}
