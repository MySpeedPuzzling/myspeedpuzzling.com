import { Controller } from '@hotwired/stimulus';
import { watchGrid } from '../league_grid.js';
import { scrollBehavior } from '../reduced_motion.js';

/**
 * The public league page's table part (templates/league/detail.html.twig). Sits on the element around the live frame, so
 * it survives the swaps; the grids are its targets.
 *
 * - every wide grid opens at the latest counted week and shows that there is more beside it (assets/league_grid.js)
 * - "Jump to my row": the signed-in player's row - found by the id the page (never the shared table part) hands over, among
 *   the ids the rows carry for their linked people. The highlight and the button itself are plain CSS of the page.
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

        // The open tab's row first; nothing there = the first table that has one
        let row = rows.find((candidate) => candidate.getClientRects().length > 0);

        if (row === undefined) {
            const panel = rows[0]?.closest('[data-league-table]');
            const tab = panel ? this.element.querySelectorAll('[data-league-tab-input]')[[...this.element.querySelectorAll('[data-league-table]')].indexOf(panel)] : undefined;

            if (tab === undefined) {
                return;
            }

            tab.checked = true;
            row = rows.find((candidate) => candidate.getClientRects().length > 0);
        }

        // `nearest` sideways: the weeks stay where they are
        row?.scrollIntoView({ block: 'center', inline: 'nearest', behavior: scrollBehavior() });
    }
}
