import { Controller } from '@hotwired/stimulus';

/* stimulusFetch: 'lazy' */

/**
 * The leaderboards tab row (templates/_leaderboards_nav.html.twig) - sideways scrolling and the faded edges are
 * scroll_tabs_controller.js, shared with the player profile.
 *
 * On the MSP Rating page (liveFilters) the filters change without a reload (its Live Component keeps them in the URL),
 * so the tabs built by the server may be stale: at the click, each tab takes the country and favorites from the
 * current URL again - only those its data attributes say the target accepts for this viewer.
 *
 * Filters from last time ("Remember my filters", docs/design-system/filters.md) stay with their board on every page: the next one has a
 * switch of its own, and with somebody else's country in its address it would say nothing of where that came from.
 */
export default class extends Controller {
    static values = { liveFilters: Boolean };

    carryFilters(event) {
        const tab = event.target.closest('a.leaderboards-nav-pill');

        if (!tab || !tab.dataset.base) {
            return;
        }

        if ([...document.querySelectorAll('[data-testid="remembered-note"]')].some((line) => line.closest('[hidden]') === null)) {
            tab.href = tab.dataset.base;

            return;
        }

        if (!this.liveFiltersValue) {
            return;
        }

        const current = new URLSearchParams(window.location.search);
        const country = (current.get('country') || '').toLowerCase();
        const validCountry = /^[a-z]{2}$/.test(country) ? country : null;
        const favorites = ['1', 'true'].includes(current.get('onlyFavorites') || '');
        const url = new URL(tab.dataset.base, window.location.origin);

        if (tab.dataset.countryParam && validCountry) {
            url.searchParams.set(tab.dataset.countryParam, validCountry);
        }

        if (tab.dataset.favoritesParam && favorites) {
            url.searchParams.set(tab.dataset.favoritesParam, '1');
        }

        tab.href = url.pathname + url.search;
    }
}
