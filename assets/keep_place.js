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
