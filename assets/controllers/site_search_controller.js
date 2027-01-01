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
import { ANSWER_LIMIT_MS, askForPart, NotLoaded } from '../ask_for_part.js';
import { giveFocus } from '../give_focus.js';
import { announce } from '../live_region.js';
import { wordsWithAgain } from '../show_more_late.js';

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
 * Filter chips (All · Puzzles 128 · Players 12 …, _filters.html.twig): toggle buttons above the listbox, pinned while
 * the results scroll. A chip asks the same endpoint with `type` at once; the chosen type stays while typing and the
 * server answers All when the new text has none of it (the answer's `data-type` is the truth). Clearing the text goes
 * back to All. A mouse click leaves the focus in the field (the arrow keys keep working); a keyboard press keeps it on
 * the chip.
 *
 * When the answer does not come (or not within 15 seconds), "This did not load. Try again" stands above the listbox and what was found for another text or
 * type goes: results never stand under what they are not for.
 *
 * A text that found nothing until a typing mistake in it was repaired is answered with a line saying so (_repair.html.twig):
 * it has its place above the listbox, like the chips.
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
    static targets = ['input', 'clear', 'empty', 'filters', 'repair', 'results', 'recent', 'recentList', 'recentTemplate', 'suggestions', 'status', 'scanButton'];

    static values = {
        mode: String,
        resultsUrl: String,
        recentKey: String,
        removeLabel: String,
        resultsLabel: String,
        suggestionsLoaded: Boolean,
        // The kind a search starts on (the apps' native search opened from the Community page: `players`), else All
        type: String,
    };

    connect() {
        this.active = -1;
        this.timer = null;
        this.request = null;
        this.shownQuery = normalizeQuery(this.inputTarget.value);
        this.typedQuery = this.shownQuery;
        // The type the page was rendered with (the search page's ?type=, the filters row only renders with two kinds
        // of results), else the kind the screen was opened on, else All
        const renderedType = this.hasFiltersTarget ? this.filtersTarget.dataset.type : '';
        this.type = renderedType && renderedType !== 'all' ? renderedType : this.startType();
        this.shownType = this.type;
        this.onClick = (event) => this.clicked(event);
        this.element.addEventListener('click', this.onClick);
        this.renderRecent();
        this.showState(this.shownQuery);
        this.markPopup();

        // A copy of the page kept for Back while the words stood here (their button does nothing any more), or before the results came
        const resultsOf = this.resultsTarget.dataset.of ?? this.shownQuery;
        if (resultsOf !== this.shownQuery) {
            this.forgetNotLoaded();
            this.shownQuery = resultsOf;

            if (this.query !== '' && !document.documentElement.hasAttribute('data-turbo-preview')) {
                this.fetchResults(this.query);
            }
        }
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
            delete this.resultsTarget.dataset.of;
            // A new search starts from All (or the kind the screen was opened on)
            this.type = this.startType();
            this.shownType = this.type;
            this.resultsTarget.replaceChildren();
            this.forgetNotLoaded();
            this.clearFilters();
            this.showRepair(null);
            this.statusTarget.textContent = '';
            this.markPopup();
            return;
        }

        if (query === this.shownQuery && this.type === this.shownType && this.resultsTarget.childElementCount > 0) {
            return;
        }

        this.timer = setTimeout(() => this.fetchResults(query), DEBOUNCE_MS);
    }

    async fetchResults(query, { focusType = null } = {}) {
        this.request?.abort();
        const request = new AbortController();
        this.request = request;
        const type = this.type;
        this.element.setAttribute('aria-busy', 'true');

        try {
            const url = new URL(this.resultsUrlValue, window.location.href);
            url.searchParams.set('q', query);
            if (type !== 'all') {
                url.searchParams.set('type', type);
            }
            const { html } = await askForPart(url, { signal: request.signal, limit: ANSWER_LIMIT_MS });
            if (this.request !== request || this.query !== query || this.type !== type) {
                return;
            }
            const wasAskedAgain = this.notLoadedWords()?.contains(document.activeElement) === true;
            this.forgetNotLoaded();
            this.render(html);
            this.shownQuery = query;
            this.resultsTarget.dataset.of = query;
            this.markPopup();
            this.setActive(-1);
            this.announce();
            if (focusType !== null) {
                this.focusChip(focusType);
            } else if (wasAskedAgain && this.modeValue !== 'native' && !isTouchScreen()) {
                // The pressed "Try again" is gone: the arrow keys go through what came
                giveFocus(this.inputTarget);
            }
        } catch (error) {
            // Newer typing has the word (also the text whose results stand here, typed back meanwhile), or the page was left
            if (this.request !== request || request.signal.aborted || this.query !== query) {
                return;
            }
            if (!(error instanceof NotLoaded)) {
                throw error;
            }
            this.tellNotLoaded(query);
        } finally {
            if (this.request === request) {
                this.request = null;
                this.element.removeAttribute('aria-busy');
            }
        }
    }

    /** What was found for another text or type goes, and the words stand in its place - outside the listbox */
    tellNotLoaded(query) {
        const text = document.getElementById('toast-container')?.dataset.lostView ?? '';
        this.resultsTarget.replaceChildren();
        this.showRepair(null);
        // The numbers in the chips are of the text they came with. The chosen type stays chosen
        if (query !== this.shownQuery) {
            this.clearFilters();
        }
        if (this.hasFiltersTarget) {
            this.filtersTarget.dataset.type = this.type;
        }
        this.shownQuery = '';
        this.resultsTarget.dataset.of = '';
        this.statusTarget.textContent = '';
        this.markPopup();
        this.setActive(-1);
        // Asked again in vain: the line stays as it is, with the focus on its button
        if (this.notLoadedWords() === null) {
            const words = wordsWithAgain(document, text, () => this.askAgain());
            // A mouse leaves the focus in the field, as on a chip
            words.querySelector('button').setAttribute('data-action', 'pointerdown->site-search#keepFocus');
            this.resultsTarget.before(words);
        }
        announce(text);
    }

    askAgain() {
        clearTimeout(this.timer);
        this.fetchResults(this.query);
    }

    notLoadedWords() {
        return this.resultsTarget.parentElement.querySelector(':scope > .ls-words');
    }

    forgetNotLoaded() {
        this.notLoadedWords()?.remove();
    }

    /** The answer: the chips go to their own place above the listbox, the groups into it */
    render(html) {
        const template = document.createElement('template');
        template.innerHTML = html;
        const filters = template.content.querySelector('[data-site-search-filters]');
        filters?.remove();
        if (filters && this.hasFiltersTarget) {
            this.filtersTarget.replaceWith(filters);
        }
        const repair = template.content.querySelector('[data-site-search-repair]');
        repair?.remove();
        this.showRepair(repair);
        // What the server showed: a type with nothing for this text came back as All. An answer without the chips row
        // (one kind of results) keeps the kind the screen was opened on (the Community page's "Search puzzlers")
        this.type = filters ? (filters.dataset.type || 'all') : this.startType();
        this.shownType = this.type;
        // The search page's address keeps a chosen type only while it is shown
        if (this.modeValue === 'page' && this.type === 'all' && new URL(window.location.href).searchParams.has('type')) {
            const url = new URL(window.location.href);
            url.searchParams.delete('type');
            window.history.replaceState(window.history.state, '', url.toString());
        }
        this.resultsTarget.replaceChildren(template.content);
        this.revealChosenChip();
        if (this.hasFiltersTarget && this.resultsTarget.hidden) {
            this.filtersTarget.hidden = true;
        }
    }

    /** The new chip row starts scrolled to its start: the chosen chip is scrolled into the row's view (a phone) */
    revealChosenChip() {
        const chip = this.hasFiltersTarget ? this.filtersTarget.querySelector('[aria-pressed="true"]') : null;
        const row = chip?.parentElement;
        if (!row || this.type === 'all') {
            return;
        }
        const end = chip.offsetLeft + chip.offsetWidth;
        if (chip.offsetLeft < row.scrollLeft || end > row.scrollLeft + row.clientWidth) {
            row.scrollLeft = Math.max(0, end - row.clientWidth + 16);
        }
    }

    /** The answer's line about a repaired typing mistake; null = none */
    showRepair(repair) {
        if (!this.hasRepairTarget) {
            return;
        }
        if (repair) {
            this.repairTarget.replaceWith(repair);
        } else {
            this.repairTarget.replaceChildren();
            delete this.repairTarget.dataset.text;
            this.repairTarget.hidden = true;
        }
    }

    startType() {
        return this.typeValue || 'all';
    }

    clearFilters() {
        if (!this.hasFiltersTarget) {
            return;
        }
        this.filtersTarget.replaceChildren();
        this.filtersTarget.dataset.type = 'all';
        this.filtersTarget.hidden = true;
    }

    /** A chip: that type at once (no pause - the text did not change) */
    filter(event) {
        // The search page's chips are its form's submit buttons (for a page without JavaScript)
        event.preventDefault();
        const type = event.currentTarget.dataset.type || 'all';
        if (type === this.type || this.query === '') {
            return;
        }
        this.type = type;
        this.filtersTarget.querySelectorAll('[data-type][aria-pressed]').forEach((chip) => {
            chip.setAttribute('aria-pressed', chip.dataset.type === type ? 'true' : 'false');
        });
        clearTimeout(this.timer);
        // A keyboard press (Enter/Space: no pointer, detail 0) keeps the focus on the chip it pressed
        this.fetchResults(this.query, { focusType: event.detail === 0 ? type : null });
        if (this.modeValue === 'page') {
            this.keepAddress();
        }
    }

    /** A mouse click on a chip leaves the focus in the field - the arrow keys still move through the results */
    keepFocus(event) {
        if (event.pointerType === 'mouse' && this.modeValue !== 'native' && document.activeElement === this.inputTarget) {
            event.preventDefault();
        }
    }

    focusChip(type) {
        if (this.hasFiltersTarget) {
            // The types are the server's own words (a whitelist) - nothing to escape
            this.filtersTarget.querySelector(`[data-type="${type}"]`)?.focus({ preventScroll: true });
        }
    }

    /** Screen readers hear the type shown and how many results there are (or the "No matches" line) */
    announce() {
        const none = this.resultsTarget.querySelector('[data-site-search-none]');
        const count = this.resultsTarget.querySelectorAll('[data-site-search-option]').length;
        const text = none ? none.textContent : this.resultsLabelValue.replace('%count%', String(count));
        const chip = this.type !== 'all' && this.hasFiltersTarget ? this.filtersTarget.querySelector('[aria-pressed="true"]') : null;
        const repair = this.hasRepairTarget ? this.repairTarget.dataset.text : null;
        this.statusTarget.textContent = [repair, chip?.dataset.label ? `${chip.dataset.label} – ${text}` : text].filter(Boolean).join(' ');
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
        if (this.hasFiltersTarget) {
            // Chips only above results that have them (the server leaves them out for a single type)
            this.filtersTarget.hidden = !has || this.filtersTarget.childElementCount === 0;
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
            this.keepAddress();
        }
        // A phone's Search key: the person wants to read the results - the keyboard goes away
        if (this.modeValue !== 'native' && isTouchScreen()) {
            this.inputTarget.blur();
        }
    }

    /** The search page's address: ?q= and the chosen chip's ?type= (Turbo's history state kept) */
    keepAddress() {
        const url = new URL(window.location.href);
        if (this.query === '') {
            url.searchParams.delete('q');
        } else {
            url.searchParams.set('q', this.query);
        }
        if (this.query === '' || this.type === 'all') {
            url.searchParams.delete('type');
        } else {
            url.searchParams.set('type', this.type);
        }
        window.history.replaceState(window.history.state, '', url.toString());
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
