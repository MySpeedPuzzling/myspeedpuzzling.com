import { Controller } from '@hotwired/stimulus';
import {
    DEBOUNCE_MS,
    forgetRecent,
    moveActive,
    normalizeQuery,
    readRecent,
    rememberRecent,
    writeRecent,
} from '../site_search.js';

/*
 * The site search's panel (templates/site_search/_panel.html.twig, docs/features/site-search.md) - the web overlay, the
 * search page and the web part of the apps' native search screen. Typing asks site_search_results for the groups after
 * a pause (one request at a time, the older one aborted); nothing typed shows the empty state: recent searches, scan,
 * favourite puzzlers, browse.
 *
 * Recent searches: the query text only, in localStorage under the player's own key (`msp-recent-searches:<id>`, a guest
 * its own), at most 8, stored when the person commits to a text - Enter / the keyboard's Search, a tapped result, a
 * scanned code - never per keystroke; rendered with textContent. Never sent anywhere.
 *
 * Keyboard (a combobox): the results are its popup - a listbox of `role=option` rows while any is shown
 * (`aria-expanded`), the empty state and "No matches" are ordinary content. The focus stays in the field, ↑/↓/Home/End
 * move the active option (aria-activedescendant), Enter opens it; without one Enter keeps the text as a recent search,
 * on the search page also in the address (`?q=`), and a phone's keyboard goes away. An input method's composing keys
 * (keyCode 229) are never ours.
 *
 * In the native screen (mode `native`) the shell's field drives the panel through native_search_controller.js:
 * setQuery() from the shell, and the panel tells it a text it chose itself (a recent search, a scan) by the
 * `site-search:fill` event.
 */
function isTouchScreen() {
    try {
        return window.matchMedia('(pointer: coarse)').matches;
    } catch (e) {
        return false;
    }
}

export default class extends Controller {
    static targets = ['input', 'clear', 'empty', 'results', 'recent', 'recentList', 'recentTemplate', 'suggestions', 'status', 'scanButton'];

    static values = {
        mode: String,
        resultsUrl: String,
        recentKey: String,
        removeLabel: String,
        resultsLabel: String,
        suggestionsLoaded: Boolean,
    };

    connect() {
        this.active = -1;
        this.timer = null;
        this.request = null;
        this.shownQuery = normalizeQuery(this.inputTarget.value);
        this.typedQuery = this.shownQuery;
        this.onClick = (event) => this.clicked(event);
        this.element.addEventListener('click', this.onClick);
        this.renderRecent();
        this.showState(this.shownQuery);
        this.markPopup();
    }

    disconnect() {
        clearTimeout(this.timer);
        this.request?.abort();
        this.element.removeEventListener('click', this.onClick);
    }

    get query() {
        return normalizeQuery(this.inputTarget.value);
    }

    /** The field changed (typing, the clear button, the scanner) */
    typed() {
        const query = this.query;
        // `change` comes again on Enter with the same text: the option the arrow keys are on stays
        if (query === this.typedQuery) {
            return;
        }
        this.typedQuery = query;
        this.showState(query);
        this.markPopup();
        this.setActive(-1);
        clearTimeout(this.timer);

        if (query === '') {
            this.request?.abort();
            this.request = null;
            this.shownQuery = '';
            this.resultsTarget.replaceChildren();
            this.statusTarget.textContent = '';
            this.markPopup();
            return;
        }

        if (query === this.shownQuery && this.resultsTarget.childElementCount > 0) {
            return;
        }

        this.timer = setTimeout(() => this.fetchResults(query), DEBOUNCE_MS);
    }

    async fetchResults(query) {
        this.request?.abort();
        const request = new AbortController();
        this.request = request;
        this.element.setAttribute('aria-busy', 'true');

        try {
            const url = new URL(this.resultsUrlValue, window.location.href);
            url.searchParams.set('q', query);
            const response = await fetch(url, { signal: request.signal, headers: { Accept: 'text/html' }, credentials: 'same-origin' });
            if (!response.ok) {
                return;
            }
            const html = await response.text();
            if (this.request !== request || this.query !== query) {
                return;
            }
            this.resultsTarget.innerHTML = html;
            this.shownQuery = query;
            this.markPopup();
            this.setActive(-1);
            this.announce();
        } catch (error) {
            // Aborted by newer typing, or the network failed: the next keystroke asks again
        } finally {
            if (this.request === request) {
                this.request = null;
                this.element.removeAttribute('aria-busy');
            }
        }
    }

    /** Screen readers hear how many results there are (or the "No matches" line) */
    announce() {
        const none = this.resultsTarget.querySelector('[data-site-search-none]');
        const count = this.resultsTarget.querySelectorAll('[data-site-search-option]').length;
        this.statusTarget.textContent = none ? none.textContent : this.resultsLabelValue.replace('%count%', String(count));
    }

    /**
     * The results are the combobox's popup: a listbox while it holds options (`aria-expanded` true), nothing of the
     * kind for the empty state or "No matches" - those are ordinary content
     */
    markPopup() {
        const expanded = !this.resultsTarget.hidden && this.resultsTarget.querySelector('[data-site-search-option]') !== null;
        if (expanded) {
            this.resultsTarget.setAttribute('role', 'listbox');
        } else {
            this.resultsTarget.removeAttribute('role');
        }
        this.inputTarget.setAttribute('aria-expanded', expanded ? 'true' : 'false');
    }

    showState(query) {
        const has = query !== '';
        this.emptyTarget.hidden = has;
        this.resultsTarget.hidden = !has;
        if (this.hasClearTarget) {
            this.clearTarget.hidden = !has;
        }
    }

    /** A text set from outside the field: the shell's field, a recent search, the overlay closing */
    setQuery(query, { fromNative = false } = {}) {
        const text = normalizeQuery(query);
        if (fromNative && text === this.query) {
            return;
        }
        this.inputTarget.value = text;
        this.typed();
        if (!fromNative) {
            this.element.dispatchEvent(new CustomEvent('site-search:fill', { detail: { query: text } }));
        }
    }

    submit(event) {
        event.preventDefault();
        const option = this.options()[this.active];
        if (option) {
            this.remember(this.query);
            option.click();
            return;
        }
        this.remember(this.query);
        clearTimeout(this.timer);
        if (this.query !== '' && this.query !== this.shownQuery) {
            this.fetchResults(this.query);
        }
        // The search page keeps its address shareable (?q=); the overlay never changes the URL
        if (this.modeValue === 'page') {
            const url = new URL(window.location.href);
            if (this.query === '') {
                url.searchParams.delete('q');
            } else {
                url.searchParams.set('q', this.query);
            }
            window.history.replaceState(window.history.state, '', url.toString());
        }
        // A phone's Search key: the person wants to read the results - the keyboard goes away
        if (this.modeValue !== 'native' && isTouchScreen()) {
            this.inputTarget.blur();
        }
    }

    keydown(event) {
        // An input method composing (Japanese, Chinese…): its Enter commits the conversion - Safari reports that key
        // with isComposing false but keyCode 229
        if (event.isComposing || event.keyCode === 229) {
            return;
        }
        // Enter: the marked option, else keep the text (the search page's form never leaves while JavaScript runs)
        if (event.key === 'Enter') {
            this.submit(event);
            return;
        }
        const options = this.options();
        const next = moveActive(options.length, this.active, event.key);
        if (next === null) {
            return;
        }
        event.preventDefault();
        this.setActive(next, options);
    }

    focused() {
        // Typing again closes the camera (as the old search did)
        if (this.modeValue !== 'native') {
            window.dispatchEvent(new CustomEvent('barcode-scan:close'));
        }
    }

    /** The options shown now: the results' rows (the empty state is ordinary content - Tab moves through it) */
    options() {
        if (this.resultsTarget.hidden) {
            return [];
        }

        return [...this.resultsTarget.querySelectorAll('[data-site-search-option]')].filter((element) => element.closest('[hidden]') === null);
    }

    setActive(index, options = this.options()) {
        options.forEach((element) => {
            element.classList.remove('is-active');
            element.removeAttribute('aria-selected');
        });
        this.active = index;
        const option = options[index];
        if (!option) {
            this.active = -1;
            this.inputTarget.removeAttribute('aria-activedescendant');
            return;
        }
        if (!option.id) {
            this.sequence = (this.sequence || 0) + 1;
            option.id = `ss-option-${this.modeValue}-${this.sequence}`;
        }
        option.setAttribute('aria-selected', 'true');
        option.classList.add('is-active');
        this.inputTarget.setAttribute('aria-activedescendant', option.id);
        option.scrollIntoView({ block: 'nearest' });
    }

    clicked(event) {
        if (event.target.closest('[data-site-search-hit]')) {
            this.remember(this.query);
        }
    }

    clear(event) {
        event?.preventDefault();
        this.setQuery('');
        if (this.modeValue !== 'native') {
            this.inputTarget.focus();
        }
    }

    cancel() {
        this.element.dispatchEvent(new CustomEvent('site-search:close', { bubbles: true }));
    }

    /** The empty state's "Scan a barcode" and the shell's scan button: the panel's own scan control (members: the
     *  camera; anybody else: the members-only modal, as before) */
    scan() {
        if (this.hasScanButtonTarget) {
            this.scanButtonTarget.click();
        }
    }

    /** A code the scanner read: it is in the field already (barcode_scanner_controller.js) */
    scanned(event) {
        const code = normalizeQuery(event.detail?.code ?? this.inputTarget.value);
        if (code === '') {
            return;
        }
        this.remember(code);
        this.element.dispatchEvent(new CustomEvent('site-search:fill', { detail: { query: code } }));
    }

    // --- Recent searches ---

    remember(query) {
        const list = rememberRecent(readRecent(this.storage(), this.recentKeyValue), query);
        writeRecent(this.storage(), this.recentKeyValue, list);
        this.renderRecent(list);
    }

    pickRecent(event) {
        const query = event.currentTarget.closest('[data-query]')?.dataset.query ?? '';
        this.setQuery(query);
        this.remember(query);
        if (this.modeValue !== 'native') {
            this.inputTarget.focus();
        }
    }

    removeRecent(event) {
        const query = event.currentTarget.closest('[data-query]')?.dataset.query ?? '';
        const list = forgetRecent(readRecent(this.storage(), this.recentKeyValue), query);
        writeRecent(this.storage(), this.recentKeyValue, list);
        this.renderRecent(list);
    }

    clearRecent() {
        writeRecent(this.storage(), this.recentKeyValue, []);
        this.renderRecent([]);
    }

    renderRecent(list = readRecent(this.storage(), this.recentKeyValue)) {
        this.recentListTarget.replaceChildren(...list.map((query) => {
            const item = this.recentTemplateTarget.content.firstElementChild.cloneNode(true);
            item.dataset.query = query;
            item.querySelector('[data-text]').textContent = query;
            item.querySelector('.ss-recent-x').setAttribute('aria-label', this.removeLabelValue.replace('%query%', query));
            return item;
        }));
        this.recentTarget.hidden = list.length === 0;
        this.setActive(-1);
    }

    storage() {
        try {
            return window.localStorage;
        } catch (e) {
            return null;
        }
    }

    // --- The overlay's first open: the favourite puzzlers ---

    async loadSuggestions() {
        if (this.suggestionsLoadedValue || this.loadingSuggestions) {
            return;
        }
        this.loadingSuggestions = true;
        try {
            const url = new URL(this.resultsUrlValue, window.location.href);
            const response = await fetch(url, { headers: { Accept: 'text/html' }, credentials: 'same-origin' });
            if (response.ok) {
                this.suggestionsTarget.innerHTML = await response.text();
                this.suggestionsLoadedValue = true;
            }
        } catch (e) {
            // Asked again on the next open
        } finally {
            this.loadingSuggestions = false;
        }
    }
}
