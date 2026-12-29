/**
 * What an answer changes on the page comes when its window has gone (templates/_after_window_stream.html.twig): first the
 * window closes, then the rows leave, the bar and the message follow - each thing moves once, and a long list that is laid
 * out anew does not hold the window up.
 */
const WINDOW = '.modal.show, .modal-backdrop';
// The window's own way down takes 300 ms. Whatever happens to it, the answer is never lost
const LATEST_MS = 1500;

export function afterWindow(run) {
    // The stream before this one emptied the window: it starts to close a moment later (dynamic_modal_controller.js)
    window.setTimeout(() => {
        if (document.querySelector(WINDOW) === null) {
            run();

            return;
        }

        let done = false;
        const once = () => {
            if (!done) {
                done = true;
                document.removeEventListener('hidden.bs.modal', gone);
                window.clearTimeout(latest);
                run();
            }
        };
        // Bootstrap's other listeners first: the page scrolls again, the focus is back
        const gone = () => document.querySelector('.modal.show') === null && window.setTimeout(once);
        const latest = window.setTimeout(once, LATEST_MS);
        document.addEventListener('hidden.bs.modal', gone);
    });
}

/** Many rows leave in one go. What the reader looks at stays where it is, also where the browser does not see to it (Safari) */
export function leaveTogether(rows) {
    const going = new Set(rows);
    const list = rows[0]?.parentElement;

    if (!list) {
        return;
    }

    const stays = [...list.children].find((row) => !going.has(row) && row.getBoundingClientRect().bottom > 0 && row.getClientRects().length > 0) ?? null;
    const before = stays?.getBoundingClientRect().top;
    const root = document.documentElement;

    root.style.setProperty('overflow-anchor', 'none');
    rows.forEach((row) => row.remove());

    const moved = stays === null ? 0 : stays.getBoundingClientRect().top - before;

    // Only what went above the screen: rows that leave in sight let the next ones come up
    if (moved !== 0 && before < 0) {
        window.scrollBy({ top: moved, behavior: 'instant' });
    }

    window.requestAnimationFrame(() => window.requestAnimationFrame(() => root.style.removeProperty('overflow-anchor')));
}
