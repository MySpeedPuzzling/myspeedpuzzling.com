import { Controller } from '@hotwired/stimulus';
import { pickRow } from '../pick_row.js';
import { realMatchesFirst, renderCreateOption } from '../tom_select_create_option.js';
import { chooseTranslation } from '../translation_choice.js';
import { showWaitingRows } from '../waiting_rows.js';

/**
 * A puzzle's artists (docs/features/artists/README.md "Picker", templates/puzzle/_artist_picker.html.twig): a TomSelect
 * on a multiple <select> loading its options from the `artist_autocomplete` endpoint - most puzzles
 * first, the most common ones on focus. A typed name nobody has yet can be added: its value is `new:<name>`
 * (ArtistChoices::NEW_PREFIX), the server finds or creates the artist when the form is saved. At most `max` artists, in
 * the order picked (drag to reorder). The picked values are the <select>'s own options, so the form posts them as they
 * are; without JavaScript the <select> keeps the artists the form was rendered with.
 *
 * Reusable outside a Symfony form: the <select>'s name is whatever the template gives it (the add form's plain
 * `puzzle_artists[]`).
 */
export default class extends Controller {
    static targets = ['select'];

    static values = {
        url: String,
        max: { type: Number, default: 5 },
        // false: only artists that exist (the moderators' "merge into")
        create: { type: Boolean, default: true },
        texts: Object,
    };

    connect() {
        this.tomSelect = null;

        if (!this.hasSelectTarget) {
            return;
        }

        import('tom-select').then(({ default: TomSelect }) => {
            if (!this.element.isConnected || this.tomSelect || this.selectTarget.tomselect) {
                return;
            }

            const options = this.options();
            showWaitingRows(options, { kind: 'artist' });
            this.tomSelect = new TomSelect(this.selectTarget, options);

            // "Add as a new artist" last, like a new brand: on top it was the easy tap that makes an artist twice
            if (this.createValue) {
                realMatchesFirst(this.tomSelect);
            }
        }).catch(() => {
            // The plain <select> stays - it still posts the artists the form was rendered with
        });
    }

    disconnect() {
        if (!this.tomSelect) {
            return;
        }

        // destroy() puts the select back as it was rendered: the artists picked meanwhile go into it again, in their
        // order, so a form that was only set aside (form_set_aside.js) comes back with them
        const picked = this.tomSelect.items.map((value) => ({ value, option: this.tomSelect.options[value] }));
        this.tomSelect.destroy();
        this.tomSelect = null;
        this.selectTarget.replaceChildren(...picked.map(({ value, option }) => {
            const element = new Option(option?.text ?? value, value, true, true);

            // A name just typed has none to show
            if (!option?.isNew && option?.count !== undefined && option.count !== null) {
                element.dataset.count = String(option.count);
            }

            return element;
        }));
    }

    /**
     * The artists as they should be, in order: [{value, text}] - puzzle_record_controller.js uses it for "Undo my edit".
     */
    load(artists) {
        if (!this.tomSelect) {
            Array.from(this.selectTarget.options).forEach((option) => {
                option.selected = artists.some((artist) => artist.value === option.value);
            });
            return;
        }

        artists.forEach((artist) => this.tomSelect.addOption({ value: artist.value, text: artist.text }));
        this.tomSelect.setValue(artists.map((artist) => artist.value));
    }

    options() {
        const texts = this.textsValue;

        return {
            valueField: 'value',
            labelField: 'text',
            // The artist's other names too (docs/features/artists/other-names.md) - an option the server found by one of
            // them stays when TomSelect filters the loaded options by what was typed
            searchField: ['text', 'otherNamesText'],
            // Most puzzles first, like the server orders them; what the visitor typed decides among the loaded ones
            sortField: [{ field: '$score', direction: 'desc' }, { field: 'count', direction: 'desc' }, { field: 'text', direction: 'asc' }],
            mode: 'multi',
            maxItems: this.maxValue,
            maxOptions: 20,
            persist: false,
            closeAfterSelect: true,
            hideSelected: true,
            preload: 'focus',
            loadThrottle: 250,
            placeholder: texts.placeholder || '',
            plugins: { remove_button: { title: texts.remove || '' }, drag_drop: {} },
            create: this.createValue ? (input) => {
                const name = this.clean(input);

                return name !== '' ? { value: `new:${name}`, text: name, count: 0, isNew: true } : false;
            } : false,
            // A name the list already has exactly is picked, not created again
            createFilter: (input) => {
                const name = this.clean(input);

                if (name === '' || name.length > 120) {
                    return false;
                }

                const folded = this.fold(name);

                return !Object.values(this.tomSelect?.options || {}).some((option) => [option.text, ...(option.otherNames || [])].some((known) => this.fold(known) === folded));
            },
            // Every query goes to the server (an empty one too: the most common artists)
            shouldLoad: () => true,
            load: (query, callback) => {
                const url = new URL(this.urlValue, window.location.origin);
                url.searchParams.set('q', query.trim());

                fetch(url, { headers: { Accept: 'application/json' }, credentials: 'same-origin' })
                    .then((response) => (response.ok ? response.json() : Promise.reject(new Error(`HTTP ${response.status}`))))
                    .then((data) => {
                        // An answer that arrives after the visitor typed on belongs to an older query - it must not
                        // overwrite the options (and their "matched" other name) of the newer one
                        const lastQuery = this.tomSelect?.lastQuery;

                        if (lastQuery !== undefined && lastQuery !== null && lastQuery !== query) {
                            // TomSelect marked this query loaded before fetching it - forget that, or typing it again
                            // (or clearing back to the empty preload) never fetches it
                            delete this.tomSelect.loadedSearches[query];
                            callback();

                            return;
                        }

                        const options = (data.artists || []).map((artist) => ({
                            value: artist.id,
                            text: artist.name,
                            count: artist.count,
                            otherNames: artist.otherNames || [],
                            otherNamesText: (artist.otherNames || []).join('\n'),
                            matched: artist.matched || null,
                        }));

                        // TomSelect keeps an option it has (one picked and removed again, one from an earlier query) and
                        // ignores it when sent again - refresh it, or its other names and "matched" never reach the
                        // filter above and the artist found by another name stays hidden
                        options.forEach((option) => {
                            if (this.tomSelect?.options[option.value]) {
                                this.tomSelect.updateOption(option.value, option);
                            }
                        });

                        callback(options);
                    })
                    .catch(() => callback());
            },
            render: {
                // "Tom Wood", "12 puzzles", and "Also: Tom Shifter Wood" when the query matched another name of the artist
                option: (artist) => `<div>${pickRow({
                    kind: 'artist',
                    name: escapeHtml(artist.text),
                    lines: [
                        [artist.isNew ? '' : `<span class="no-highlight">${escapeHtml(this.countInWords(Number(artist.count) || 0))}</span>`],
                        [artist.matched ? escapeHtml(texts.also || '%name%').replace('%name%', () => escapeHtml(artist.matched)) : ''],
                    ],
                })}</div>`,
                // A chosen known artist keeps its count (Vroni: is it an artist we have, or a name just typed?)
                item: (artist) => `<div>${escapeHtml(artist.text)}${!artist.isNew && artist.count !== undefined && artist.count !== null ? `<span class="text-muted ms-1">(${Number(artist.count) || 0})</span>` : ''}</div>`,
                option_create: (data) => renderCreateOption(texts.create || 'Add', this.clean(data.input), escapeHtml),
                // Not under "Add as a new artist": the card says it already
                no_results: (data) => (this.tomSelect?.canCreate(data.input) ? null : `<div class="no-results">${escapeHtml(texts.noResults || '')}</div>`),
                not_loading: () => (this.tomSelect && this.tomSelect.isFull() ? `<div class="no-results">${escapeHtml(texts.full || '')}</div>` : null),
            },
        };
    }

    countInWords(count) {
        const words = this.textsValue.count;

        return (words && chooseTranslation(words.message, count, words.locale)) ?? String(count);
    }

    // Like ArtistName::clean() - trimmed, inner whitespace one space
    clean(name) {
        return (name || '').replace(/\s+/gu, ' ').trim();
    }

    // Close enough to SearchText::fold() for "is it on the list already" - the server decides for real
    fold(name) {
        return this.clean(name).normalize('NFKD').replace(/\p{M}+/gu, '').replace(/['`´ʹʼ‘’‛′＇]+/gu, '').toLowerCase();
    }
}

function escapeHtml(text) {
    const element = document.createElement('div');
    element.textContent = text ?? '';

    return element.innerHTML;
}
