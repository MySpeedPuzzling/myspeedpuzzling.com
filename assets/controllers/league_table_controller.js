import { Controller } from '@hotwired/stimulus';
import { watchGrid } from '../league_grid.js';
import { announce } from '../live_region.js';
import { followDivision, showChosen, tableOfStep } from '../league_divisions.js';
import { scrollBehavior } from '../reduced_motion.js';

/**
 * The public league page's table part (templates/league/detail.html.twig). Sits on the element around the live frame, so
 * it survives the swaps; the grids are its targets.
 *
 * - every wide grid opens at the latest counted week and shows that there is more beside it (assets/league_grid.js)
 * - a league shown in parts: the page's address, its live updates and the language links follow the part chosen, the division stays
 *   chosen
 * - the choice of a division (league/_divisions.html.twig): its links open the table in place, the address follows
 * - "My row": the signed-in player's row - found by the id the page (never the shared table part) hands over, among
 *   the ids the rows carry for their linked people. In a block folded under a final table ("Not ranked") it is opened first. The highlight is plain CSS of the page.
 */
export default class extends Controller {
    static targets = ['grid', 'dates'];

    static values = { player: String };

    initialize() {
        this.watched = new Map();
    }

    /**
     * A division, or the overall table: by the switch, the list or an arrow. A link of its own, so a click for a new tab is
     * left alone. Not a visit: in the apps every division would be one more screen to go Back from.
     */
    choose(event) {
        if (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) {
            return;
        }

        const link = event.currentTarget;
        const step = Number(link.dataset.leagueChoiceStep ?? 0);
        const tab = step === 0
            ? [...this.element.querySelectorAll('[data-league-tab-input]')].find((input) => input.value === link.dataset.leagueChoice)
            : tableOfStep(this.element, step);

        // The first one has nothing before it: its arrow is off
        if (tab === undefined && step === 0) {
            return;
        }

        event.preventDefault();

        if (tab === undefined || tab.checked) {
            return;
        }

        this.open(tab);
        const url = new URL(window.location.href);
        url.searchParams.set('division', tab.value);
        this.moveTo(url);

        if (step !== 0) {
            announce(this.element.querySelector('[data-league-choice-name]')?.textContent ?? '');
        }
    }

    open(tab) {
        tab.checked = true;
        followDivision(this.element);
    }

    /** The page's address without a step in the history, and the language links along with it */
    moveTo(url) {
        history.replaceState(history.state, '', url.pathname + url.search);
        this.followInLanguageMenus();
    }

    gridTargetConnected(grid) {
        this.watched.set(grid, watchGrid(grid));
    }

    gridTargetDisconnected(grid) {
        this.watched.get(grid)?.();
        this.watched.delete(grid);
    }

    /**
     * Another part of a league shown in parts came into the frame (league/_parts.html.twig): the address and the live
     * updates follow it. Not a visit of its own - in the apps every part would be one more screen to go Back from.
     */
    partShown() {
        const part = this.element.querySelector('[data-league-part-table]');

        if (part === null) {
            return;
        }

        this.element.dataset.standingLiveUrlValue = part.dataset.leaguePartTable;
        const url = new URL(part.dataset.leaguePartPage, window.location.href);
        const division = new URL(window.location.href).searchParams.get('division');

        if (division !== null) {
            url.searchParams.set('division', division);
        }

        this.moveTo(url);
        // The link that was pressed is gone with the old content: the keyboard stays where it was
        const chosen = [...(this.pressedDate && this.hasDatesTarget ? this.datesTarget : part).querySelectorAll('[aria-current]')];
        // Of a list its button, or the arrow that was pressed while it leads on
        const list = this.pressedDate ? null : part.querySelector('[data-league-part-button]');
        const pressed = list === null
            ? chosen.find((link) => link.getAttribute('href') === this.pressed) ?? chosen[chosen.length - 1]
            : part.querySelector(`[data-league-part-step="${this.pressedStep}"]:not(.disabled)`) ?? list;

        if (document.activeElement === document.body) {
            pressed?.focus({ preventScroll: true });
        }
    }

    /**
     * The part asked for did not come (assets/frame_lost.js): only the choice stays, and says what was chosen. The address of the
     * page stays with the part that was shown last.
     */
    partLost({ detail: { url } }) {
        const asked = new URL(url, window.location.href).href;

        for (const choice of this.element.querySelectorAll('[data-league-part] > *')) {
            const links = [...choice.querySelectorAll('[data-league-part-link], .lg-part')];
            const at = links.findIndex((link) => link.href === asked);

            if (at !== -1) {
                showChosen(choice, links, at);
            } else if (choice.matches('[data-league-part-dates]') && links.every((link) => !this.isOfPart(link, asked))) {
                // The dates of the part that was left
                choice.remove();
            }
        }
    }

    isOfPart(link, asked) {
        return new URL(link.href).searchParams.get('table') === new URL(asked).searchParams.get('table');
    }

    /**
     * Before another part is drawn: the division looked at so far stays the chosen one (every part has the same tabs under
     * the same ids; the table of everybody has none and changes nothing).
     */
    partComing(event) {
        const focused = document.activeElement?.closest?.('[data-league-part] a');
        this.pressed = focused?.getAttribute('href') ?? null;
        this.pressedStep = focused?.dataset.leaguePartStep ?? '';
        // "Season" and the table of everybody are the same address
        this.pressedDate = Boolean(focused?.closest('[data-league-part-dates]'));
        this.chosenTab = this.element.querySelector('[data-league-tab-input]:checked')?.id ?? this.chosenTab;
        const tab = this.chosenTab ? event.detail.newFrame?.querySelector(`#${CSS.escape(this.chosenTab)}`) : null;

        if (tab) {
            tab.checked = true;
            followDivision(event.detail.newFrame);
        }
    }

    /**
     * The language links of the layout carry the page's query as it was loaded: they lead to the part shown now.
     */
    followInLanguageMenus() {
        for (const link of document.querySelectorAll('a[data-locale-preference-locale-param]')) {
            const url = new URL(link.href);
            url.search = window.location.search;
            link.setAttribute('href', url.pathname + url.search);
        }
    }

    /**
     * On a phone the dates are one line that scrolls: it opens at the chosen one - also when another part or a live update
     * brought it anew.
     */
    datesTargetConnected(dates) {
        const chosen = dates.querySelector('[aria-current]');

        if (chosen) {
            dates.scrollLeft = chosen.offsetLeft - (dates.clientWidth - chosen.offsetWidth) / 2;
        }
    }

    jump(event) {
        event.preventDefault();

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

            this.open(tab);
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
