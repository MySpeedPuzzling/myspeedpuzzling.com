import { Controller } from '@hotwired/stimulus';
import { watchGrid } from '../league_grid.js';
import { scrollBehavior } from '../reduced_motion.js';

/**
 * The public league page's table part (templates/league/detail.html.twig). Sits on the element around the live frame, so
 * it survives the swaps; the grids are its targets.
 *
 * - every wide grid opens at the latest counted week and shows that there is more beside it (assets/league_grid.js)
 * - "Jump to my row": the signed-in player's row - found by the id the page (never the shared table part) hands over, among
 *   the ids the rows carry for their linked people. In a block folded under a final table ("Not ranked") it is opened first. The highlight and the button itself are plain CSS of the page.
 */
export default class extends Controller {
    static targets = ['grid'];

    static values = { player: String };

    initialize() {
        this.watched = new Map();
    }

    gridTargetConnected(grid) {
        this.watched.set(grid, watchGrid(grid));
    }

    gridTargetDisconnected(grid) {
        this.watched.get(grid)?.();
        this.watched.delete(grid);
    }

    jump() {
        if (this.playerValue === '') {
            return;
        }

        const rows = [...this.element.querySelectorAll(`[data-league-players~="${CSS.escape(this.playerValue)}"]`)];

        // A row of a folded block shows as soon as the block is opened: the block itself says whether it is in the open tab
        const isThere = (candidate) => (candidate.closest('[data-league-unplaced]') ?? candidate).getClientRects().length > 0;
        // The open tab's row first; nothing there = the first table that has one
        let row = rows.find(isThere);

        if (row === undefined) {
            const panel = rows[0]?.closest('[data-league-table]');
            const tab = panel ? this.element.querySelectorAll('[data-league-tab-input]')[[...this.element.querySelectorAll('[data-league-table]')].indexOf(panel)] : undefined;

            if (tab === undefined) {
                return;
            }

            tab.checked = true;
            row = rows.find(isThere);
        }

        if (row !== undefined) {
            const block = row.closest('[data-league-unplaced]');

            if (block !== null) {
                block.open = true;
            }

            this.show(row);
        }
    }

    /**
     * The row with its table's header in view: the table's box goes right under the site's header (its scroll-margin-top),
     * then the row to the middle of a box that scrolls by itself. A table without a box of its own keeps its header on the
     * screen when the row is near enough, else - as on a phone, where there is none - the row goes to the middle.
     */
    show(row) {
        const behavior = scrollBehavior();
        const grid = row.closest('[data-league-grid]');
        // `nearest` sideways: the weeks stay where they are
        const rowToTheMiddle = () => row.scrollIntoView({ block: 'center', inline: 'nearest', behavior });

        if (grid === null) {
            rowToTheMiddle();

            return;
        }

        const place = row.getBoundingClientRect();
        const below = place.top - grid.getBoundingClientRect().top;

        if (grid.scrollHeight > grid.clientHeight + 1) {
            const head = grid.querySelector('thead')?.offsetHeight ?? 0;
            grid.scrollTo({ top: grid.scrollTop + below - head - (grid.clientHeight - head - place.height) / 2, behavior });
        } else if (below + place.height + (parseFloat(getComputedStyle(grid).scrollMarginTop) || 0) > window.innerHeight) {
            rowToTheMiddle();

            return;
        }

        grid.scrollIntoView({ block: 'start', inline: 'nearest', behavior });
    }
}
