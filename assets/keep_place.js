// A frame that is drawn again after every choice keeps what the person looks at where it was: the control just changed, the
// boxes that scroll inside it (`data-keep-scroll`) and the focus. Everything is found again by its id.
// The frame needs `overflow-anchor: none`: else Chrome holds on to a line that is gone and moves the page by hundreds of pixels.

/**
 * @param {Element} frame
 * @param {string|null} changed the id of the control changed last
 */
export function placeOf(frame, changed) {
    const { ownerDocument: page } = frame;
    const focused = frame.contains(page.activeElement) && page.activeElement.id ? page.activeElement.id : null;
    const id = [changed, focused].find((one) => one && frame.contains(page.getElementById(one))) ?? null;

    return {
        id,
        top: id === null ? 0 : page.getElementById(id).getBoundingClientRect().top,
        focused,
        boxes: [...frame.querySelectorAll('[data-keep-scroll][id]')].map((box) => [box.id, box.scrollTop]),
    };
}

/**
 * @param {Element} frame the same frame with its new content
 * @param {ReturnType<typeof placeOf>} place
 */
export function putBack(frame, place) {
    const { ownerDocument: page } = frame;
    const find = (id) => {
        const element = id === null ? null : page.getElementById(id);

        return element && frame.contains(element) ? element : null;
    };

    // The boxes first: they move what stands in them
    place.boxes.forEach(([id, top]) => {
        const box = find(id);

        if (box) {
            box.scrollTop = top;
        }
    });

    // Before the page moves: focus that went with the old content comes back, nobody gets one they did not have
    find(place.focused)?.focus({ preventScroll: true });

    const moved = (find(place.id)?.getBoundingClientRect().top ?? place.top) - place.top;

    if (Math.abs(moved) >= 1) {
        // To a position, not by a distance: WebKit on iOS 26 moves twice with scrollBy
        page.defaultView.scrollTo({ top: page.defaultView.scrollY + moved, behavior: 'instant' });
    }
}

const LATE_PICTURE_MS = 3000;

const scrollerOf = (element) => {
    const { ownerDocument: page } = element;

    for (let box = element.parentElement; box && box !== page.body; box = box.parentElement) {
        if (box.scrollHeight > box.clientHeight && ['auto', 'scroll'].includes(page.defaultView.getComputedStyle(box).overflowY)) {
            return box;
        }
    }

    return page.scrollingElement;
};

/**
 * `change()` makes the page at `place` longer or shorter. The field somebody is in further down must not move under their
 * finger; with the whole place scrolled off the top, what is in the middle of the screen stays. Else the page changes as
 * usual. Safari before 27 does not do this at all, Chrome not at the top of the page - so the browser is kept out of it.
 *
 * @param {Element} place
 * @param {() => void} change
 */
export function holdStill(place, change) {
    const { ownerDocument: page } = place;
    const view = page.defaultView;
    const isBelow = (element) => Boolean(element) && (place.compareDocumentPosition(element) & 4) !== 0 && !place.contains(element);
    const { activeElement: focused } = page;
    let seen = null;

    if (focused?.matches?.('input, textarea, select') && isBelow(focused)) {
        const { top, bottom } = focused.getBoundingClientRect();
        seen = bottom > 0 && top < view.innerHeight ? focused : null;
    }

    if (seen === null && place.getBoundingClientRect().bottom < 0) {
        const middle = page.elementFromPoint(view.innerWidth / 2, view.innerHeight / 2);
        seen = isBelow(middle) ? middle : null;
    }

    if (seen === null) {
        change();

        return;
    }

    const scroller = scrollerOf(place);
    const before = seen.getBoundingClientRect().top;
    scroller.style.setProperty('overflow-anchor', 'none');
    change();

    const putItBack = () => {
        const moved = seen.getBoundingClientRect().top - before;

        // Gone with the change = nothing to hold on to
        if (Math.abs(moved) >= 1 && seen.isConnected && seen.getClientRects().length > 0) {
            scroller.scrollTo({ top: scroller.scrollTop + moved, behavior: 'instant' });
        }
    };
    putItBack();

    // A chosen puzzle's picture has no height until it is here. Told before the page is drawn; who scrolls is left alone
    let left = scroller.scrollTop;
    const watcher = new view.ResizeObserver(() => {
        if (Math.abs(scroller.scrollTop - left) > 1) {
            watcher.disconnect();

            return;
        }

        putItBack();
        left = scroller.scrollTop;
    });
    watcher.observe(place);
    view.setTimeout(() => watcher.disconnect(), LATE_PICTURE_MS);

    view.requestAnimationFrame(() => view.requestAnimationFrame(() => scroller.style.removeProperty('overflow-anchor')));
}
