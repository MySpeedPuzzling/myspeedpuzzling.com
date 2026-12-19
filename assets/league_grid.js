// The wide league grid (templates/league/_tables.html.twig): opens at the latest counted week and says, while weeks lie
// under its pinned columns, that there is more to that side. Used by the page (league_table_controller.js) and by the
// embed, which has no Stimulus.
//
// The work is done in a ResizeObserver: it is called before the paint, also when a grid's division tab is opened (a
// hidden panel has no width to scroll), so nobody sees the table jump. The only marks written into the table part are the
// two edge classes - live_swap_choices.js carries them onto the fresh HTML, so they never count as a change.

export const EDGE_CLASSES = ['is-under-start', 'is-under-end'];

/** Where a grid that had its opening scroll stands - also while its tab is closed and the browser answers 0 */
const places = new WeakMap();

/** Grids to be put back to their place as soon as they have a size again */
const waiting = new WeakSet();

const isShown = (grid) => grid.clientWidth > 0;

function remember(grid) {
    places.set(grid, { left: grid.scrollLeft, top: grid.scrollTop });
}

function scrollToPlace(grid) {
    const { left, top } = places.get(grid);
    grid.scrollLeft = left;
    grid.scrollTop = top;
}

/** The grid's place, undefined = it has not had its opening scroll yet (its tab was never opened). */
export function placeOf(grid) {
    if (places.has(grid) && isShown(grid) && !waiting.has(grid)) {
        remember(grid);
    }

    return places.get(grid);
}

/** Puts a fresh grid (a live swap) where the one before it stood - at once, or when its closed tab is opened. */
export function putBack(grid, place) {
    places.set(grid, place);

    if (isShown(grid)) {
        scrollToPlace(grid);
    } else {
        waiting.add(grid);
    }
}

/** Where the grid has to be scrolled for its latest counted week to stand right before the pinned columns. */
export function latestScroll(grid) {
    const head = grid.querySelector(`[data-league-week="${CSS.escape(grid.dataset.leagueLatest ?? '')}"]`);

    if (head === null) {
        return 0;
    }

    // "Behind" is pinned only where there is room for it (a cell of the body says so - the head's is sticky to the top
    // either way); after the season's last week it is shown anyway
    const behind = grid.querySelector('tbody .lg-col-behind');
    const behindIsPinned = behind !== null && getComputedStyle(behind).position === 'sticky';
    const pinned = [...grid.querySelectorAll('thead .lg-col-behind, thead .lg-col-total')]
        .filter((cell) => cell.classList.contains('lg-col-total') || cell === head.nextElementSibling || behindIsPinned)
        .reduce((width, cell) => width + cell.offsetWidth, 0);

    return Math.max(0, head.offsetLeft + head.offsetWidth + pinned - grid.clientWidth);
}

function showEdges(grid) {
    const left = grid.scrollLeft;
    grid.classList.toggle(EDGE_CLASSES[0], left > 1);
    grid.classList.toggle(EDGE_CLASSES[1], left < grid.scrollWidth - grid.clientWidth - 1);
}

/** Looks after one grid; the returned function lets go of it. */
export function watchGrid(grid) {
    const onScroll = () => {
        if (isShown(grid) && !waiting.has(grid)) {
            remember(grid);
            showEdges(grid);
        }
    };
    const measure = () => {
        if (!isShown(grid)) {
            if (places.has(grid)) {
                waiting.add(grid);
            }

            return;
        }

        if (waiting.has(grid)) {
            waiting.delete(grid);
            scrollToPlace(grid);
        } else if (!places.has(grid) && grid.scrollLeft === 0) {
            // Else the page's own line did it before the first paint (templates/league/_grid_start.html.twig)
            grid.scrollLeft = latestScroll(grid);
        }

        remember(grid);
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
