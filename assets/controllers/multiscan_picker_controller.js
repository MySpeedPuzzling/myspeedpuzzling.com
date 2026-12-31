import { Controller } from '@hotwired/stimulus';
import TomSelect from 'tom-select';
import { realMatchesFirst, renderCreateOption } from '../tom_select_create_option.js';
import { ownIconHtml } from '../own_icon.js';
import { pickRow } from '../pick_row.js';
import { playerFaceHtml } from '../player_face.js';
import { playerRow } from '../player_row.js';
import { sameBrandName } from '../same_brand_name.js';
import { scoreWithoutPunctuation } from '../tom_select_punctuation.js';
import { chooseTranslation } from '../translation_choice.js';
import { showWaitingRows } from '../waiting_rows.js';

/**
 * The typeahead pickers of the multiscan tray, on a <select> bound to a
 * LiveComponent model with on(change). The select sits inside data-live-ignore so
 * re-renders never destroy Tom Select; the pre-rendered options are the "smart"
 * suggestions (people lent to / borrowed from, favourites; own collections).
 *
 *  mode="person":     remote search of players (with avatars) + free text = a name without an account
 *  mode="collection": own collections + free text = a new collection created on apply
 *  mode="brand":      quick-add's brand - every brand (fetched once from optionsUrl, most puzzles first,
 *                     with logos), searchable by name or EAN prefix; free text = a new brand, unless it
 *                     is an existing brand's name (then that brand is picked)
 */
export default class extends Controller {
    static values = {
        mode: String,
        searchUrl: String,
        optionsUrl: String,
        createLabel: String,
        noResultsLabel: String,
        // "28 puzzles" with all its forms: browser_translation()
        count: Object,
        placeholder: String,
    };

    connect() {
        const person = this.modeValue === 'person';
        const brand = this.modeValue === 'brand';

        const options = {
            maxItems: 1,
            // Move's "no target yet": the empty option is the placeholder, never an item to pick
            ...(this.hasPlaceholderValue && this.placeholderValue !== '' ? { placeholder: this.placeholderValue, allowEmptyOption: false } : {}),
            create: (input) => (brand ? this.createBrand(input) : { value: input.trim(), text: input.trim(), created: true }),
            createOnBlur: true,
            persist: true,
            valueField: 'value',
            labelField: 'text',
            // Pre-rendered suggestions carry `code` + `avatar` in `data-data` (TomSelect's name for it is the dataset key)
            dataAttr: 'data',
            searchField: brand ? ['text', 'eanPrefix', 'loose'] : ['text', 'code'],
            ...(brand ? { score: scoreWithoutPunctuation } : {}),
            // Hundreds of brands match one letter
            maxOptions: brand ? 60 : 50,
            // Pre-rendered suggestions keep their order (most useful first). Brands stand as in the add form, by Tom Select's own rule: the
            // best match of what was typed ("r": Ravensburger before Trefl), among equals and with nothing typed the most common
            sortField: brand ? '$order' : [{ field: '$order' }, { field: '$score' }],
            // No × on the collection: a target is changed by picking another one (Move's empty start shows the
            // placeholder); the × sat far from the name at the right edge (a member's report, 2026-11-24)
            plugins: this.modeValue === 'collection' ? {} : { clear_button: { title: '' } },
            render: {
                option: (data, escape) => (brand ? this.renderBrand(data, escape) : this.renderPerson(data, escape)),
                item: (data, escape) => (brand ? this.renderBrand(data, escape, true) : this.renderPerson(data, escape, true)),
                option_create: (data, escape) => renderCreateOption(this.createLabelValue, data.input.trim(), escape),
                no_results: () => `<div class="no-results">${this.noResultsLabelValue}</div>`,
            },
            ...(person && this.hasSearchUrlValue && this.searchUrlValue !== '' ? {
                shouldLoad: (query) => query.length >= 2 && !query.startsWith('#'),
                loadThrottle: 250,
                load: (query, callback) => this.searchPlayers(query, callback),
            } : {}),
            ...(brand && this.hasOptionsUrlValue && this.optionsUrlValue !== '' ? {
                preload: true,
                shouldLoad: () => !this.brandsLoaded,
                load: (query, callback) => this.loadBrands(callback),
            } : {}),
        };

        if (options.load) {
            showWaitingRows(options, { kind: brand ? 'brand' : 'player', whole: brand });
        }

        this.tomSelect = new TomSelect(this.element, options);

        // Quick-add's brand like the add form's: real matches first, "Add as a new brand" last. The same for a person (a
        // name typed above the real player of that name was the easy tap that lent to nobody we know) and a collection
        realMatchesFirst(this.tomSelect, brand ? (typed) => this.sameBrand(typed) : null);

        // Tom Select updates the underlying select silently; the on(change) model modifier needs a real event
        this.tomSelect.on('change', () => {
            this.element.dispatchEvent(new Event('change', { bubbles: true }));
            this.tomSelect.blur();
        });
    }

    // A re-render that moves the field in the page takes the controller off and puts it back: Tom Select gives the select
    // its first options again, so what the player picked or typed goes back into it for the next connect()
    disconnect() {
        if (!this.tomSelect) {
            return;
        }

        const value = this.tomSelect.getValue();
        const picked = this.tomSelect.options[value];
        this.tomSelect.destroy();
        this.tomSelect = null;

        if (value !== '' && picked && ![...this.element.options].some((option) => option.value === value)) {
            const option = document.createElement('option');
            option.value = value;
            option.textContent = picked.text;
            const { code, id, avatar, country, hidden, logo, created } = picked;
            option.dataset.data = JSON.stringify({ code, id, avatar, country, hidden, logo, created });
            this.element.append(option);
        }

        this.element.value = value;
    }

    async loadBrands(callback) {
        if (this.brandsLoaded) {
            callback();
            return;
        }

        try {
            const response = await fetch(this.optionsUrlValue, { headers: { Accept: 'application/json' } });

            if (!response.ok) {
                callback();
                return;
            }

            // The list's own order for all of them: the brand of the barcode stands in the field before the list is here, and Tom Select
            // counts it as the first (the add form does the same in _applyBrandOptions()). From 100: its row ids are made of the number
            const brands = (await response.json()).map((brand, index) => ({ ...brand, $order: 100 + index }));
            this.brandsLoaded = true;
            // The one that was there keeps its data when the list is added: it gets its logo and its place first, callback() draws the list
            brands.filter((brand) => this.tomSelect.options[brand.value] !== undefined)
                .forEach((brand) => this.tomSelect.updateOption(brand.value, brand));
            callback(brands);
        } catch (e) {
            callback();
        }
    }

    sameBrand(typed) {
        return sameBrandName(typed, Object.entries(this.tomSelect.options)
            .filter(([, option]) => !option.created && typeof option.text === 'string')
            .map(([value, option]) => [value, option.text]));
    }

    createBrand(input) {
        const { brand } = this.sameBrand(input);

        if (brand !== null) {
            this.tomSelect.addItem(brand);

            return false;
        }

        return { value: input.trim(), text: input.trim(), created: true };
    }

    // The add form's row (docs/design-system/forms.md "The list under a field"). In the field no count: it is not known before the
    // list is here, and a name that was just typed has a plus there instead
    renderBrand(data, escape, item = false) {
        const count = item || data.created || data.count === undefined ? '' : `<span class="no-highlight">${escape(this.countInWords(Number(data.count) || 0))}</span>`;

        return `<div>${pickRow({
            kind: 'brand',
            picture: data.logo ? `<img alt="" src="${escape(data.logo)}" loading="lazy" decoding="async">` : (data.created ? ownIconHtml('plus') : ''),
            sign: data.logo || data.created ? '' : 'brand',
            name: escape(data.text),
            lines: [[count]],
        })}</div>`;
    }

    countInWords(count) {
        return chooseTranslation(this.countValue.message, count, this.countValue.locale) ?? String(count);
    }

    async searchPlayers(query, callback) {
        try {
            const url = new URL(this.searchUrlValue, window.location.origin);
            url.searchParams.set('query', query);
            const response = await fetch(url.toString(), { headers: { Accept: 'application/json' } });

            if (!response.ok) {
                callback();
                return;
            }

            const players = await response.json();
            callback(players.map((player, index) => ({
                // Below the suggestions: Tom Select counts the order of loaded options from 1 again, which put a stranger
                // above the people the list was built for
                $order: 1000 + index,
                value: '#' + player.code,
                text: player.label,
                code: player.code,
                id: player.key,
                avatar: player.avatar,
                country: player.country,
                hidden: player.hidden,
            })));
        } catch (e) {
            callback();
        }
    }

    renderPerson(data, escape, item = false) {
        const person = this.modeValue === 'person';

        // Somebody lent to by a typed name has the grey figure there: all names begin at one place
        if (person && !item) {
            return playerRow({ ...data, label: data.text });
        }

        const face = data.code
            ? playerFaceHtml({ ...data, label: data.text }, 'copuzzler-avatar--line')
            : (person ? '<i class="bi-person-lines-fill me-2 text-muted"></i>' : '');

        return `<div class="d-flex align-items-center">${face}<span class="text-truncate">${escape(data.text)}</span></div>`;
    }
}
