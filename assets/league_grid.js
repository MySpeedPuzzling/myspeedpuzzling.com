// The wide league grid (templates/league/_tables.html.twig): opens at the latest counted week and says, while weeks lie
// under its pinned columns, that there is more to that side. Used by the page (league_table_controller.js) and by the
// embed, which has no Stimulus.
//
// The work is done in a ResizeObserver: it is called before the paint, also when a grid's division tab is opened (a
// hidden panel has no width to scroll), so nobody sees the table jump. The only marks written into the table part are the
// two edge classes - live_swap_choices.js carries them onto the fresh HTML, so they never count as a change.

export const EDGE_CLASSES = ['is-under-start', 'is-under-end'];

/** Grids whose opening scroll is done - or whose visitor's scroll was put back after a live swap */
const opened = new WeakSet();

export function isOpened(grid) {
    return opened.has(grid);
}

export function markOpened(grid) {
    opened.add(grid);
}

/** Where the grid has to be scrolled for its latest counted week to stand right before the pinned columns. */
export function latestScroll(grid) {
    const head = grid.querySelector(`[data-league-week="${CSS.escape(grid.dataset.leagueLatest ?? '')}"]`);

    if (head === null) {
        return 0;
    }

    const pinned = [...grid.querySelectorAll('thead .lg-col-behind, thead .lg-col-total')].reduce((width, cell) => width + cell.offsetWidth, 0);

    return Math.max(0, head.offsetLeft + head.offsetWidth + pinned - grid.clientWidth);
}

function showEdges(grid) {
    const left = grid.scrollLeft;
    grid.classList.toggle(EDGE_CLASSES[0], left > 1);
    grid.classList.toggle(EDGE_CLASSES[1], left < grid.scrollWidth - grid.clientWidth - 1);
}

/** Looks after one grid; the returned function lets go of it. */
export function watchGrid(grid) {
    const onScroll = () => showEdges(grid);
    const measure = () => {
        if (grid.clientWidth === 0) {
            return;
        }

        if (!opened.has(grid)) {
            opened.add(grid);
            grid.scrollLeft = latestScroll(grid);
        }

        showEdges(grid);
    };

    grid.addEventListener('scroll', onScroll, { passive: true });
    const observer = typeof ResizeObserver === 'undefined' ? null : new ResizeObserver(measure);
    observer?.observe(grid);

    if (observer === null) {
        measure();
    }

    return () => {
        grid.removeEventListener('scroll', onScroll);
        observer?.disconnect();
    };
}
