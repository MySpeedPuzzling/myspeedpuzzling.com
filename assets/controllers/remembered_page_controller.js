/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { session } from '@hotwired/turbo';
import { RememberedFilters, isLoadedAgain, isPulled, saidLastTime, saysLastTime, showRows } from '../remembered_filters.js';
import { forgetPlaces, tellTheServer, tellsWhileOpen } from '../remembered_cookie.js';
import { choseByHand, filtersIn, tookByHand } from '../remembered_lists.js';

// Not a word from the server: the page as it is
const NO_ANSWER_AFTER = 5000;

// Asked for by this script: a page that still comes without filters is not asked for a second time (a membership that ended)
let hasAsked = false;
// The address that stands with the line about last time: the apps bring it up to date after a pause, and the line stays
let lineAt = null;
const forgetWhenGone = () => { if (lineAt !== window.location.href) lineAt = null; };

/**
 * "Remember my filters" on a page whose address is its filters (docs/design-system/filters.md), around the filters and the board.
 * On a visit inside the site the page's own request said what was kept (remembered_lists.js), so it is here as it was left. A page the
 * browser loaded itself is asked for once more, its rows wait meanwhile (_remembered_rows.html.twig).
 *
 * What is kept changes only when the person tapped something in here: a link with a filter that somebody sent keeps nothing.
 */
export default class extends Controller {
    static targets = ['switch', 'state', 'note'];
    static values = { places: String, address: String };

    connect() {
        // Turbo's copy of the page, shown until the new one is there
        if (document.documentElement.hasAttribute('data-turbo-preview')) return;

        const asked = hasAsked;
        hasAsked = false;
        const { list } = this.about();
        const byHand = tookByHand(list);
        const remembered = this.remembered();
        const entry = remembered.read();
        const { chosen, opened } = this.state();

        this.switchTarget.checked = remembered.isOn;
        // The page in another language: the next visit's request knows its address
        if (entry?.path && entry.path !== this.placesValue) forgetPlaces(this.about(), entry.path.split(' '));
        remembered.isAt(this.placesValue);

        const isAsKept = entry !== null && chosen !== '' && entry.chosen === chosen;

        if (byHand) {
            // Pairs instead of Solo, 1000 pieces instead of 500: the filters are still the ones from last time
            this.show(isAsKept && lineAt !== null);
            remembered.changed(chosen, this.more());
            this.beginTelling();

            return;
        }

        this.beginTelling();
        const isRestored = session.navigator?.currentVisit?.action === 'restore';

        if (opened && !isRestored) {
            this.putInAddress();
            this.show(true);

            return;
        }

        const isLoadedAsKept = isAsKept && (isLoadedAgain() || isPulled());
        const isBroughtUpToDate = session.navigator?.currentVisit?.action === 'replace' && lineAt === window.location.href;

        if (isRestored || isLoadedAsKept || asked || chosen !== '' || this.opens(remembered, list) === null) {
            this.show(isLoadedAsKept || isBroughtUpToDate || (chosen !== '' && saidLastTime()));

            return;
        }

        hasAsked = true;
        this.element.dataset.asks = '';
        this.noAnswer = window.setTimeout(() => this.show(false), NO_ANSWER_AFTER);
        window.Turbo.visit(window.location.href, { action: 'replace' });
    }

    disconnect() {
        window.clearTimeout(this.noAnswer);
        document.addEventListener('turbo:load', forgetWhenGone, { once: true });
        this.stopTelling?.();
        this.stopTelling = null;
    }

    beginTelling() {
        const about = this.about();
        this.stopTelling = tellsWhileOpen((how) => tellTheServer(about, this.placesValue.split(' '), how));
    }

    opens(remembered, list) {
        const { search } = window.location;

        return remembered.opens({ address: search, names: filtersIn(list, search), asLeft: isLoadedAgain() && !isPulled() });
    }

    // A filter, "Clear all", another type or period: a link or a form to one of this page's own addresses, a country's among them. Not a
    // jump to one's own row, and not more rows of the board: these load only a part of the page
    chooses({ target }) {
        const url = new URL(target.href ?? target.action, window.location.href);
        const isThisPage = this.placesValue.split(' ').some((place) => url.pathname === place || url.pathname.startsWith(`${place}/`));
        const isAJump = target.href !== undefined && url.hash !== '' && url.pathname + url.search === window.location.pathname + window.location.search;
        const bringsAPage = (target.dataset.turboFrame ?? (target.closest('turbo-frame') ? 'this' : '_top')) === '_top';

        if (isThisPage && !isAJump && bringsAPage) choseByHand(this.about().list);
    }

    remember({ currentTarget }) {
        currentTarget.checked = this.remembered().turn(currentTarget.checked, this.state().chosen, this.more());
        tellTheServer(this.about(), this.placesValue.split(' '), { isOpen: true });
    }

    state() {
        return JSON.parse(this.stateTarget.dataset.state);
    }

    about() {
        return JSON.parse(this.switchTarget.dataset.remembers);
    }

    remembered() {
        return new RememberedFilters(this.about());
    }

    more() {
        return { path: this.placesValue, private: null };
    }

    putInAddress() {
        const { href } = new URL(this.addressValue + window.location.hash, window.location.href);

        if (href !== window.location.href) window.history.replaceState(window.history.state, '', href);
    }

    show(asLastTime) {
        window.clearTimeout(this.noAnswer);
        delete this.element.dataset.asks;
        this.noteTarget.hidden = !asLastTime;
        lineAt = asLastTime ? window.location.href : null;
        saysLastTime(asLastTime);
        showRows(this.element);
    }
}
