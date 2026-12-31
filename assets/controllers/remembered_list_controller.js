/* stimulusFetch: 'lazy' */
import { Controller } from '@hotwired/stimulus';
import { session } from '@hotwired/turbo';
import { QUIET_RENDER } from '../native_page_refresh.js';
import { RememberedFilters, isLeftHere, isLoadedAgain, isPulled, showRows } from '../remembered_filters.js';
import { forgetPlaces, tellTheServer, tellsWhileOpen } from '../remembered_cookie.js';
import { filtersIn, forTheServer, isAlwaysSaid, placeOf, withFilters } from '../remembered_lists.js';

// Not a word from the server: the whole list, as without the switch
const NO_ANSWER_AFTER = 5000;

const isSame = (one, other) => one.chosen === other.chosen && JSON.stringify(one.private) === JSON.stringify(other.private);

/**
 * "Remember my filters" on a list the server filters (docs/design-system/filters.md), around its Live component. On a visit inside
 * the site the page's own request said what was kept (remembered_lists.js), so the list is here as it was left. A page the
 * browser loaded itself has the whole list: its rows wait (_remembered_rows.html.twig) and the component is told now.
 */
export default class extends Controller {
    static targets = ['switch', 'state'];

    connect() {
        this.said = this.state();
        this.kept = null;
        this.onComponent = ({ detail }) => this.listenTo(detail.component);
        this.onLoad = () => { if (this.said?.opened) this.putInAddress(); };
        this.onRendered = () => this.rendered();
        this.onFailed = () => this.show();
        this.element.addEventListener('live:connect', this.onComponent);
        // After a redirect Turbo puts the page's own address back once the page is there
        document.addEventListener('turbo:load', this.onLoad);
        this.open();
        this.stopTelling = tellsWhileOpen((how) => this.tell(how));
        this.listenTo(this.element.querySelector('[data-controller~="live"]')?.__component);
    }

    disconnect() {
        this.element.removeEventListener('live:connect', this.onComponent);
        document.removeEventListener('turbo:load', this.onLoad);
        this.component?.off('render:finished', this.onRendered);
        this.component?.off('response:error', this.onFailed);
        this.component = null;
        this.stopTelling();
        this.show();
    }

    // The copy for a page the browser loads itself. When this one goes, the address may be the next page's already
    tell({ isOpen }) {
        if (isOpen && this.hasSwitchTarget) this.told = { about: this.about(), place: this.place() };
        if (this.told) tellTheServer(this.told.about, [this.told.place], { isOpen });
    }

    listenTo(component) {
        if (!component || component === this.component) return;

        this.component = component;
        component.on('render:finished', this.onRendered);
        component.on('response:error', this.onFailed);

        this.ask();
    }

    ask() {
        if (this.kept !== null) this.component?.set('toOpen', this.kept, true);
    }

    // What the list is now: `chosen` as the address says it, `private` never for the address, `opened` = with the filters from last time
    state() {
        return this.hasStateTarget ? JSON.parse(this.stateTarget.dataset.state) : null;
    }

    // Which list it is and whose
    about() {
        return JSON.parse(this.switchTarget.dataset.remembers);
    }

    place() {
        return placeOf(this.about().list, window.location.pathname);
    }

    remembered() {
        return this.hasSwitchTarget ? new RememberedFilters(this.about()) : null;
    }

    open() {
        const remembered = this.remembered();

        if (remembered === null || this.said === null) {
            this.show();

            return;
        }

        this.switchTarget.checked = remembered.isOn;
        // The page in another language: the next visit's request knows its address
        const { path } = remembered.read() ?? {};
        if (path && path !== this.place()) forgetPlaces(this.about(), [path]);
        remembered.isAt(this.place());

        if (this.said.opened) {
            this.show();
            this.putInAddress();

            return;
        }

        const { search } = window.location;
        const entry = remembered.read();
        const { list } = this.about();
        const pulled = isPulled();
        const again = pulled || isLoadedAgain() || session.navigator?.currentVisit?.action === 'replace';

        // By a cookie too (remembered_cookie.js), and another tab had the list open: it says nothing of last time then
        const isAsKept = entry !== null && isSame(entry, this.said) && (again || entry.chosen !== '');
        // A board loaded again has its filters from the address, but not the line that says so
        const lacksTheLine = isAsKept && again && isAlwaysSaid(list) && this.said.chosen !== '';

        // The page's own request brought them already (remembered_lists.js)
        if (isAsKept && !lacksTheLine) {
            this.show();
            this.putInAddress();

            return;
        }

        // The address of a page loaded again says all but what is private
        const lacksPrivate = again && Boolean(entry?.private) && this.said.private === null && entry.chosen === this.said.chosen;

        if (!lacksPrivate && !lacksTheLine && remembered.opens({ address: search, names: filtersIn(list, search), asLeft: isLeftHere() }) === null) {
            this.show();

            return;
        }

        this.kept = JSON.stringify({ ...forTheServer(this.about(), entry), again: !isAlwaysSaid(list) && (lacksPrivate || pulled) });
        this.noAnswer = window.setTimeout(this.onFailed, NO_ANSWER_AFTER);
        this.element.dataset.asks = '';
    }

    rendered() {
        const before = this.said;
        // Neither our own question nor the apps' refresh behind the scenes is a change by the person. The puzzle database's window
        // comes without a wheel too, but by a tap (popular_period_controller.js)
        const asked = this.kept !== null || this.component.element?.getAttribute(QUIET_RENDER) === '';
        const remembered = this.remembered();
        this.said = this.state();
        this.show();

        if (remembered === null || this.said === null) return;

        // The render brings the switch as the server knows it: off
        this.switchTarget.checked = remembered.isOn;

        // The page came with an address that has filters, its list only now (puzzles.html.twig)
        if (before === null) {
            this.open();
            this.ask();

            return;
        }

        // Written only when the person changed something: a brand that is gone, or a membership, may come back. A search that came
        // or went took the puzzle database's window with it
        if (!asked && !this.said.opened && before.typed === this.said.typed && !isSame(before, this.said)) {
            remembered.changed(this.said.chosen, this.more());
            this.tell({ isOpen: true });
        }
    }

    remember({ currentTarget }) {
        currentTarget.checked = this.remembered().turn(currentTarget.checked, this.said.chosen, this.more());
        this.tell({ isOpen: true });
    }

    more() {
        return { path: this.place(), private: this.said.private };
    }

    putInAddress() {
        const href = withFilters(this.about().list, window.location.href, this.said.chosen);

        if (href !== window.location.href) window.history.replaceState(window.history.state, '', href);
    }

    show() {
        window.clearTimeout(this.noAnswer);
        this.kept = null;
        delete this.element.dataset.asks;
        showRows(this.element);
    }
}
