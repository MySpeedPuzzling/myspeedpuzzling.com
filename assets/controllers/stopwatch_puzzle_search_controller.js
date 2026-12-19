import { Controller } from '@hotwired/stimulus';
import TomSelect from 'tom-select';

/**
 * "Which puzzle is this?" on the stopwatch page (stopwatch.html.twig): one field across every brand - a name, a brand
 * code or a barcode (typed or from a hardware scanner: digits + Enter pick the one puzzle found) - the site's own search
 * (PuzzleSearchAutocompleteController), the same as the event wizard's (puzzle_search_picker_controller.js).
 * A pick dispatches `stopwatch-puzzle-search:picked` with the puzzle's id; stopwatch_controller.js saves it.
 * Focuses itself when its dialog opens.
 */
export default class extends Controller {
    static targets = ['input'];

    static values = {
        url: String,
        noResultsLabel: String,
    };

    connect() {
        this.pendingEnter = false;
        this.onKeyDown = this.onKeyDown.bind(this);
        this.onShown = () => this.tomSelect?.focus();
        this.modal = this.element.closest('.modal');
        this.modal?.addEventListener('shown.bs.modal', this.onShown);

        this.tomSelect = new TomSelect(this.inputTarget, {
            maxItems: 1,
            create: false,
            valueField: 'value',
            labelField: 'name',
            searchField: [],
            // The server's order (best match first) - never re-scored here
            score: () => () => 1,
            loadThrottle: 250,
            shouldLoad: (query) => query.trim().length >= 2,
            load: (query, callback) => this.search(query, callback),
            closeAfterSelect: true,
            render: {
                // The option's markup is built and escaped by the server (PuzzleChoicesBuilder)
                option: (data) => `<div>${data.text}</div>`,
                item: (data, escape) => `<div>${escape(data.name)}</div>`,
                no_results: () => `<div class="no-results">${this.escape(this.noResultsLabelValue)}</div>`,
                loading: () => '<div class="spinner-border spinner-border-sm m-2" role="status"></div>',
            },
            onChange: (value) => this.picked(value),
        });

        // Capture: before Tom Select
        this.tomSelect.control_input.addEventListener('keydown', this.onKeyDown, true);
    }

    disconnect() {
        this.modal?.removeEventListener('shown.bs.modal', this.onShown);
        this.tomSelect?.control_input?.removeEventListener('keydown', this.onKeyDown, true);
        this.tomSelect?.destroy();
        this.tomSelect = null;
    }

    async search(query, callback) {
        const url = new URL(this.urlValue, window.location.href);
        url.searchParams.set('query', query);

        try {
            const response = await fetch(url, { headers: { Accept: 'application/json' } });
            const data = response.ok ? await response.json() : { results: [] };
            const results = Array.isArray(data.results) ? data.results : [];

            // Only this query's results - an earlier query's must not stay listed
            this.tomSelect.clearOptions();
            callback(results);

            if (this.pendingEnter && results.length === 1) {
                // A scanned barcode (digits + Enter) finds its one puzzle: picked at once
                this.tomSelect.setValue(results[0].value);
            }
        } catch {
            callback();
        } finally {
            this.pendingEnter = false;
        }
    }

    onKeyDown(event) {
        if (event.key !== 'Enter') {
            return;
        }

        // With nothing to pick yet, Enter picks the only result once it is in
        if (!this.tomSelect.activeOption) {
            event.preventDefault();
            this.pendingEnter = this.tomSelect.inputValue().trim().length >= 2;
        }
    }

    picked(value) {
        if (!value) {
            return;
        }

        this.dispatch('picked', { detail: { puzzleId: value } });

        this.tomSelect.clear(true);
        this.tomSelect.setTextboxValue('');
    }

    escape(text) {
        return String(text ?? '').replace(/[&<>"']/g, (char) => ({
            '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;',
        }[char]));
    }
}
