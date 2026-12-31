import { Controller } from '@hotwired/stimulus';
import TomSelect from 'tom-select';
import { filterOptionRow } from '../filter_option_row.js';
import { showWaitingRows } from '../waiting_rows.js';

/**
 * Enhances a <select> bound to a LiveComponent model with Tom Select.
 * Tom Select syncs its value back to the original select and fires a native
 * change event, which the on(change) model modifier picks up.
 *
 * The <option value=""> placeholder MUST stay in the select: LiveComponent
 * writes model values back onto the field after re-renders, and a single
 * select without an empty option cannot represent "no selection" - the
 * browser falls back to the first option, silently activating a bogus
 * filter. Tom Select uses the empty option as placeholder text and does
 * not offer it in the dropdown; clearing happens via the clear button.
 *
 * When optionsUrl/optionsKey values are set, the option list is NOT expected
 * in the initial HTML: it is fetched once from that (cached) endpoint on
 * first focus. Only the currently selected option needs to be pre-rendered.
 *
 * Usage:
 * <div data-live-ignore>
 *     <select data-controller="tomselect-sync" data-model="on(change)|brandId"
 *             data-tomselect-sync-options-url-value="/puzzle-search-filter-options"
 *             data-tomselect-sync-options-key-value="manufacturers">
 *         <option value="">Placeholder</option>
 *     </select>
 * </div>
 */
export default class extends Controller {
    static values = {
        optionsUrl: String,
        optionsKey: String,
        // A search endpoint answering `?q=` with {[optionsKey]: [{value, text}]} - for lists too long to load at once
        // (artists: artist_filter_options). The options of the previous query are dropped, the selected one stays.
        searchUrl: String,
        // 'brand' or 'artist': the list has the shared row, its options carry `name` and `count` beside `text`
        kind: String,
        // What `count` counts, "28 puzzles" with all its forms: browser_translation()
        count: Object,
    };

    optionsLoaded = false;

    connect() {
        const remoteOptions = this.hasOptionsUrlValue && this.optionsUrlValue !== '';
        const remoteSearch = !remoteOptions && this.hasSearchUrlValue && this.searchUrlValue !== '';

        const options = {
            // No sortField override: options keep the order the server produced
            // (brands are intentionally ordered by popularity).
            // Typing happens in the control itself, like the add-form selects -
            // no separate search box inside the dropdown.
            plugins: {
                clear_button: { title: '' },
            },
            // Options may carry a `logo` (thumbnail URL) - brands do, like in the add form.
            // Pre-rendered <option data-data='{"logo": ...}'> elements are picked up too.
            // TomSelect looks the JSON up in the option's dataset, so `data-data` is 'data'.
            dataAttr: 'data',
            render: {
                option: (data, escape) => filterOptionRow(this.kindValue, data, this.countValue, escape) ?? this.renderWithLogo(data, escape),
                item: (data, escape) => this.renderWithLogo(data, escape),
            },
            ...(remoteOptions ? {
                preload: 'focus',
                shouldLoad: () => !this.optionsLoaded,
                load: (query, callback) => this.loadOptions(callback),
            } : {}),
            ...(remoteSearch ? {
                preload: 'focus',
                loadThrottle: 250,
                // Every query asks the server (an empty one too: its first options)
                shouldLoad: () => true,
                load: (query, callback) => this.searchOptions(query, callback),
                // The server decides what matches (folded: "ondr" finds "Ondřej") and in which order - every option
                // it answered is shown as it came
                score: () => () => 1,
            } : {}),
        };

        if (options.load) {
            // Only one query's answer is listed, with the selected one
            showWaitingRows(options, { kind: this.kindValue || 'words', whole: remoteOptions, replaces: remoteSearch });
        }

        this.tomSelect = new TomSelect(this.element, options);

        this.tomSelect.on('change', () => {
            this.tomSelect.blur();
        });
    }

    async loadOptions(callback) {
        if (this.optionsLoaded) {
            callback();

            return;
        }

        try {
            const response = await fetch(this.optionsUrlValue, {
                headers: { 'Accept': 'application/json' },
            });

            if (!response.ok) {
                callback();

                return;
            }

            const data = await response.json();
            const options = data[this.optionsKeyValue] ?? [];
            this.optionsLoaded = true;
            // The chosen ones were in the page with their words only: their rows get the logo and the number too
            options.filter((option) => this.tomSelect.options[option.value] !== undefined)
                .forEach((option) => this.tomSelect.updateOption(option.value, { ...option, text: this.tomSelect.options[option.value].text }));
            callback(options);
        } catch (e) {
            callback();
        }
    }

    async searchOptions(query, callback) {
        try {
            const url = new URL(this.searchUrlValue, window.location.origin);
            url.searchParams.set('q', query.trim());

            const response = await fetch(url, { headers: { 'Accept': 'application/json' } });

            if (!response.ok) {
                callback();

                return;
            }

            const data = await response.json();

            // An answer that arrives after the visitor typed on belongs to an older query - never replace newer options
            if (this.tomSelect.lastQuery !== undefined && this.tomSelect.lastQuery !== null && this.tomSelect.lastQuery !== query) {
                callback();

                return;
            }

            callback(data[this.optionsKeyValue] ?? []);
        } catch (e) {
            callback();
        }
    }

    renderWithLogo(data, escape) {
        const logo = data.logo
            ? `<img class="rounded-1 me-2 flex-shrink-0" style="width: 24px; height: 24px; object-fit: contain;" alt="" loading="lazy" src="${escape(data.logo)}">`
            : '';

        return `<div class="d-flex align-items-center">${logo}<span>${escape(data.text)}</span></div>`;
    }

    disconnect() {
        if (this.tomSelect) {
            this.tomSelect.destroy();
        }
    }
}
