import { Controller } from '@hotwired/stimulus';
import TomSelect from 'tom-select';
import { ListFilterPills, sayWhyNothing, writeCount } from '../list_filter_pills.js';
import { RowsInSteps } from '../rows_in_steps.js';
import { searchKeyMatcher } from '../search_fold.js';

/**
 * A list that is all in the page, filtered, searched and sorted in the browser: collections, wishlist, solved and unsolved
 * puzzles, sell/swap lists (templates/filters/_list.html.twig, docs/design-system/filters.md "A list filtered in the browser").
 *
 * The fields in the filters' sheet hold what is chosen, the pills show it (list_filter_pills.js). The address keeps it too, so
 * Back brings the list as it was left and a fresh visit starts empty: a value this page does not offer is ignored. A shared
 * collection's `?owner_solved=1|0` is the owner's solves - a viewer who may not know them has no such filter and sees the
 * collection unfiltered.
 *
 * All targets are optional. An item without the attribute a filter reads (re-rendered by a turbo stream) is never hidden by
 * that filter.
 *
 * Up to 1,754 cards: a filter decides every card first and writes the changed styles after; a sort reads each card's
 * key once, sorts plain values and moves the cards in one go (and not at all when the order stays).
 *
 * From 51 puzzles on only the first 50 rows show (rows_in_steps.js, "Show 50 more"): the search, the filters and the sorts work
 * on all of them, and another filter or sort starts at 50 again.
 */
// Cards moved per idle slice while the DOM catches up with a sort's CSS order
const RECONCILE_CHUNK = 60;

export default class extends Controller {
    static targets = [
        "place",             // The search, the pills, the count and the sheet (filters/_list.html.twig)
        "item",              // Each filterable collection item - data-search holds its stored search keys (names + codes)
        "search",            // Text search input
        "manufacturer",      // Manufacturer select dropdown
        "artist",            // Artist select - options from the items' data-artists ([{id, name}], docs/features/artists)
        "piecesChip",        // Piece-count chips - data-min / data-max (empty = unbounded) fill the inputs below
        "piecesMin",         // Custom piece-count "from" input - what the filter actually reads
        "piecesMax",         // Custom piece-count "to" input
        "difficultyTier",    // Difficulty tier checkboxes (members) - items carry data-difficulty-tier
        "sortChoice",        // One order each, data-sort, the chosen one with aria-current - "" = the page's own order (a collection: recently added first); oldest, name,
                             // pieces_asc, pieces_desc, brand, ean (collection cards' data-name / data-brand / data-ean);
                             // easiest / hardest (members) by data-difficulty-score, empty = not rated yet
        "solvedChip",        // Collection page: "" all, "1" solved, "0" not solved - items carry data-solved (the viewer's own)
        "ownerSolvedChip",   // Somebody else's collection page: "" all, "1" / "0" solved by the owner - items carry
                             // data-owner-solved, only for a viewer who may know them (CollectionOwnerSolves)
        "lentChip",          // Collection page, the owner's: "" all, "0" at home, "1" lent out - items carry data-lent
        "availability",      // Wishlist availability checkboxes - value "offers" / "shipsToMe" / "favorites" keeps items whose
                             // data-offers / data-ships-to-me / data-favorites is above 0 (docs/features/wishlist-availability.md)
        "listingType",       // Listing type: "" any, "swap", "sell", "free" (sell-swap)
        "priceMin",          // Price min input (sell-swap)
        "priceMax",          // Price max input (sell-swap)
        "visibleCount",      // Counter showing visible items
        "noResults",         // No results message
        "end",               // "Show 50 more" under a list of more than 50 (_rows_in_steps.html.twig)
        "box"                // A box with every puzzle in the collection, one card in front of its puzzles' own cards, which it
                             // hides - data-box-puzzles holds their ids, data-name (docs/features/multi-box/README.md)
    ];

    static classes = ["hidden"];

    static values = {
        // Where the chosen sort is remembered (a collection page: one key per collection); empty = only in the address
        sortKey: String,
    };

    connect() {
        // The page's own order, for "Default order" - by puzzle id, so an item a turbo stream replaced keeps its place
        this.defaultPositions = new Map(this.itemTargets.map((item, index) => [item.dataset.puzzleId, index]));

        this.steps = null;
        this.pills = this.hasPlaceTarget ? new ListFilterPills(this.placeTarget) : null;
        this.initializeFilters();
        this.readAddress();
        this.filter();

        if (this.sortBy !== '') {
            this.arrange();
        }

        if (this.hasEndTarget) {
            this.steps = new RowsInSteps(this.endTarget);
            this.laidFor = this.criteria();
            this.layRows();
        }

        this.ready = true;
    }

    showMore(event) {
        this.steps?.more(event);
    }

    showAll(event) {
        this.steps?.all(event);
    }

    // What the person chose: something else is a new list, the same again (a loan, an opened box) keeps the rows shown
    criteria() {
        return JSON.stringify([
            this.hasSearchTarget ? this.searchTarget.value.trim() : '',
            this.hasManufacturerTarget ? this.manufacturerTarget.value : '',
            this.hasArtistTarget ? this.artistTarget.value : '',
            this.getSelectedPiecesRange(),
            [...this.getSelectedDifficultyTiers()],
            this.getSelectedListingType(),
            this.getPriceRange(),
            this.availabilityTargets.filter((checkbox) => checkbox.checked).map((checkbox) => checkbox.value),
            this.checkedChip(this.solvedChipTargets),
            this.checkedChip(this.ownerSolvedChipTargets),
            this.checkedChip(this.lentChipTargets),
            this.sortBy,
        ]);
    }

    // Which rows show and which wait, in the order seen. A closed or opened box is one row with its puzzles
    layRows() {
        const items = this.itemTargets;

        if (!this.steps || items.length === 0) return;

        const criteria = this.criteria();

        if (criteria !== this.laidFor) {
            this.laidFor = criteria;
            this.steps.startAgain();
        }

        const container = items[0].parentElement;
        const puzzles = new Set(items);
        const boxes = new Set(this.boxTargets);
        const cards = [...container.children].filter((card) => puzzles.has(card) || boxes.has(card));

        if (cards.some((card) => card.style.order !== '')) {
            // A sort is painted, the DOM still follows
            cards.sort((a, b) => Number(a.style.order) - Number(b.style.order));
        }

        // Apart, a box is hidden and its puzzles stand alone
        const rowOf = new Map();
        (this.boxesApart() ? [] : boxes).forEach((box) => {
            const row = { cards: [box], puzzles: 0 };
            rowOf.set(box, row);
            this.puzzlesOf(box).forEach((id) => rowOf.set(id, row));
        });

        const rows = [];
        const others = [];

        cards.forEach((card) => {
            if (rowOf.has(card)) {
                rows.push(rowOf.get(card));
            } else if (rowOf.has(card.dataset.puzzleId)) {
                const row = rowOf.get(card.dataset.puzzleId);
                row.cards.push(card);
                row.puzzles++;
            } else if (card.style.display === 'none' || boxes.has(card)) {
                others.push(card);
            } else {
                rows.push({ cards: [card], puzzles: 1 });
            }
        });

        this.steps.lay(rows, others);
        container.classList.remove('rows-in-steps');
    }

    itemTargetConnected() {
        this.boxesMayHaveChanged();
    }

    itemTargetDisconnected() {
        this.boxesMayHaveChanged();
    }

    boxTargetConnected() {
        this.boxesMayHaveChanged();
    }

    // Once per batch of changes, before the next paint: a card a stream replaced comes without its place in the box, one it
    // removed takes the box apart
    boxesMayHaveChanged() {
        if (this.boxesQueued) return;

        this.boxesQueued = true;
        queueMicrotask(() => {
            this.boxesQueued = false;
            this.syncBoxes();
            this.layRows();
            if (this.ready) this.showChosen();
        });
    }

    syncBoxes() {
        const boxes = this.boxTargets;
        if (boxes.length === 0) return;

        const items = new Map(this.itemTargets.map((item) => [item.dataset.puzzleId, item]));

        boxes.forEach((box) => {
            const ids = this.puzzlesOf(box);
            const members = ids.map((id) => items.get(id)).filter((item) => item !== undefined);
            const complete = members.length === ids.length;
            const open = box.classList.contains('is-open');

            members.forEach((item) => {
                item.classList.toggle('collection-in-box', complete);
                item.classList.toggle('is-open', complete && open);
            });

            if (!complete) {
                box.remove();
                return;
            }

            // Lent or returned from a puzzle's own menu: only that card is drawn again
            const lent = box.querySelector('[data-box-lent]');

            if (lent !== null && members.some((item) => item.dataset.lent !== undefined)) {
                const count = members.filter((item) => item.dataset.lent === '1').length;
                lent.hidden = count === 0;
                lent.querySelector('[data-box-lent-count]').textContent = String(count);
            }
        });

        this.element.classList.toggle('collection-boxes-apart', this.boxesApart());
    }

    puzzlesOf(box) {
        try {
            const ids = JSON.parse(box.dataset.boxPuzzles);

            return Array.isArray(ids) ? ids : [];
        } catch (e) {
            return [];
        }
    }

    // "Show one by one" / "Show as one box"
    toggleBox(event) {
        const box = event.currentTarget.closest('[data-collection-filter-target~="box"]');
        const open = box.classList.toggle('is-open');

        event.currentTarget.setAttribute('aria-expanded', open ? 'true' : 'false');
        this.syncBoxes();

        // Its puzzles right after it, wherever they were added - in the DOM at once: the focus is on this button, and the
        // rest of a sort waits for it to leave the list
        const items = new Map(this.itemTargets.map((item) => [item.dataset.puzzleId, item]));
        box.after(...this.puzzlesOf(box).map((id) => items.get(id)).filter((item) => item !== undefined));
        this.sort();
    }

    // A filter answers about single puzzles, and a box has no difficulty of its own
    boxesApart() {
        return this.filtersActive === true || ['easiest', 'hardest'].includes(this.sortBy);
    }

    // ---- The address ----

    // One group of radios each, by the name it has in the address (data-url-param)
    get radioGroups() {
        const groups = new Map();

        [...this.solvedChipTargets, ...this.ownerSolvedChipTargets, ...this.lentChipTargets, ...this.listingTypeTargets].forEach((chip) => {
            const name = chip.dataset.urlParam;

            if (name) {
                groups.set(name, [...(groups.get(name) ?? []), chip]);
            }
        });

        return groups;
    }

    // Puts what the address says into the fields. What this page does not have or does not know stays out
    readAddress() {
        const params = new URLSearchParams(window.location.search);
        const number = (value) => (value !== null && /^\d+(\.\d+)?$/.test(value) ? value : '');

        if (this.hasSearchTarget && params.has('q')) this.searchTarget.value = params.get('q');

        [[this.tomSelect, 'brand'], [this.artistTomSelect, 'artist']].forEach(([select, name]) => {
            if (select && params.has(name) && Object.hasOwn(select.options, params.get(name))) {
                select.setValue(params.get(name), true);
            }
        });

        const pieces = /^(\d{0,6})(-?)(\d{0,6})$/.exec(params.get('pieces') ?? '');

        if (pieces !== null && this.hasPiecesMinTarget && this.hasPiecesMaxTarget) {
            this.piecesMinTarget.value = this.parsePieces(pieces[1]) ?? '';
            this.piecesMaxTarget.value = this.parsePieces(pieces[2] === '' ? pieces[1] : pieces[3]) ?? '';
            this.syncActiveChip();
        }

        const levels = (params.get('difficulty') ?? '').split(',');
        this.difficultyTierTargets.forEach((checkbox) => { checkbox.checked = levels.includes(checkbox.value); });

        this.availabilityTargets.forEach((checkbox) => { checkbox.checked = params.get(checkbox.dataset.filterOf) === '1'; });

        this.radioGroups.forEach((chips, name) => {
            const chosen = chips.find((chip) => chip.value === (params.get(name) ?? ''));

            if (chosen !== undefined) chosen.checked = true;
        });

        if (this.hasPriceMinTarget) this.priceMinTarget.value = number(params.get('price_min'));
        if (this.hasPriceMaxTarget) this.priceMaxTarget.value = number(params.get('price_max'));

        this.markSort(this.rememberedSort() ?? (this.sortKeyValue ? '' : params.get('sort')) ?? '');
    }

    // Only what the person chose, and only the names this page has: a return link in the address stays as it is
    writeAddress() {
        const url = new URL(window.location.href);
        const range = this.getSelectedPiecesRange();
        const price = this.getPriceRange();
        const written = new Map();

        if (this.hasSearchTarget) written.set('q', this.searchTarget.value.trim());
        if (this.hasManufacturerTarget) written.set('brand', this.manufacturerTarget.value);
        if (this.hasArtistTarget) written.set('artist', this.artistTarget.value);
        if (this.hasPiecesMinTarget) written.set('pieces', range.min !== null && range.min === range.max ? String(range.min) : (range.min === null && range.max === null ? '' : `${range.min ?? ''}-${range.max ?? ''}`));
        if (this.hasDifficultyTierTarget) written.set('difficulty', [...this.getSelectedDifficultyTiers()].join(','));
        this.availabilityTargets.forEach((checkbox) => written.set(checkbox.dataset.filterOf, checkbox.checked ? '1' : ''));
        this.radioGroups.forEach((chips, name) => written.set(name, this.checkedChip(chips)));
        if (this.hasPriceMinTarget) written.set('price_min', price.min === null ? '' : String(price.min));
        if (this.hasPriceMaxTarget) written.set('price_max', price.max === null ? '' : String(price.max));
        if (this.hasSortChoiceTarget && !this.sortKeyValue) written.set('sort', this.sortBy);

        written.forEach((value, name) => {
            if (value === '') {
                url.searchParams.delete(name);
            } else {
                url.searchParams.set(name, value);
            }
        });

        if (url.href === window.location.href) return;

        try {
            // Turbo's own state stays: with it Back knows the page
            window.history.replaceState(window.history.state, '', url.href);
        } catch (e) {
            // Safari allows only so many in half a minute: the list is right, only the address is behind
        }
    }

    // ---- The pills ----

    // What is chosen, one entry per pill
    chosen() {
        const on = [];
        const range = this.getSelectedPiecesRange();
        const price = this.getPriceRange();

        if (range.min !== null || range.max !== null) {
            on.push({ key: 'pieces', value: 'on', fill: { '%filter%': this.piecesWords(range) } });
        }

        if (this.hasManufacturerTarget && this.manufacturerTarget.value !== '') {
            on.push({ key: 'brand', value: 'on', fill: { '%filter%': this.manufacturerTarget.value } });
        }

        if (this.hasArtistTarget && this.artistTarget.value !== '') {
            on.push({ key: 'artist', value: 'on', fill: { '%filter%': this.artistNames.get(this.artistTarget.value) ?? '' } });
        }

        if (price.min !== null || price.max !== null) {
            const value = price.min === null ? 'to' : (price.max === null ? 'from' : 'between');
            on.push({ key: 'price', value, fill: { '%min%': String(price.min), '%max%': String(price.max) } });
        }

        this.getSelectedDifficultyTiers().forEach((value) => on.push({ key: 'difficulty', value }));
        this.availabilityTargets.filter((checkbox) => checkbox.checked).forEach((checkbox) => on.push({ key: checkbox.dataset.filterOf, value: 'on' }));
        this.radioGroups.forEach((chips) => {
            const value = this.checkedChip(chips);

            if (value !== '') on.push({ key: chips[0].dataset.filterOf, value });
        });

        return on;
    }

    // As the chip says it, or PiecesRange::label() for an own range
    piecesWords(range) {
        const chip = this.piecesChipTargets.find((candidate) => {
            const { min, max } = this.chipRange(candidate);

            return min === range.min && max === range.max;
        });

        if (chip !== undefined) return chip.labels[0].textContent.trim();
        if (range.max === null) return `${range.min}+`;
        if (range.min === null) return `≤ ${range.max}`;

        return range.min === range.max ? String(range.min) : `${range.min}–${range.max}`;
    }

    // A yes or no pill
    toggleFilter(event) {
        this.availabilityTargets.filter((checkbox) => checkbox.dataset.filterOf === event.params.filter).forEach((checkbox) => {
            checkbox.checked = !checkbox.checked;
        });
        this.filter();
    }

    // The × of a pill
    removeFilter(event) {
        this.empty(event.params.filter, event.params.value === undefined ? null : String(event.params.value));
        this.filter();
    }

    // Every filter, never what was typed and never the order
    clearFilters() {
        new Set(this.chosen().map(({ key }) => key)).forEach((key) => this.empty(key, null));
        this.filter();
    }

    empty(key, value) {
        if (key === 'brand') {
            this.tomSelect?.clear(true);
        } else if (key === 'artist') {
            this.artistTomSelect?.clear(true);
        } else if (key === 'pieces') {
            this.piecesMinTarget.value = '';
            this.piecesMaxTarget.value = '';
            this.syncActiveChip();
        } else if (key === 'price') {
            this.priceMinTarget.value = '';
            this.priceMaxTarget.value = '';
        } else if (key === 'difficulty') {
            this.difficultyTierTargets.filter((checkbox) => value === null || checkbox.value === value).forEach((checkbox) => { checkbox.checked = false; });
        } else {
            this.availabilityTargets.filter((checkbox) => checkbox.dataset.filterOf === key).forEach((checkbox) => { checkbox.checked = false; });
            this.radioGroups.forEach((chips) => chips.filter((chip) => chip.dataset.filterOf === key).forEach((chip) => { chip.checked = chip.value === ''; }));
        }
    }

    // Lending or returning one changes what "Lent out" can take away
    offerWhatNarrows() {
        [[this.solvedChipTargets, 'solved'], [this.ownerSolvedChipTargets, 'ownerSolved'], [this.lentChipTargets, 'lent']].forEach(([chips, name]) => {
            if (chips.length === 0) return;

            const answers = new Set(this.itemTargets.map((item) => item.dataset[name]).filter((answer) => answer !== undefined));
            this.pills.offer(chips[0].dataset.filterOf, answers.size > 1);
        });
    }

    // ---- The order ----

    get sortBy() {
        return this.sortChoiceTargets.find((choice) => choice.getAttribute('aria-current') === 'true')?.dataset.sort ?? '';
    }

    // Only one this page offers: a lapsed member's "Easiest" is not
    markSort(value) {
        const chosen = this.sortChoiceTargets.find((choice) => choice.dataset.sort === value);

        if (chosen === undefined || value === this.sortBy) return;

        const tick = this.sortChoiceTargets.map((choice) => choice.querySelector('.action-list-icon > *')).find((icon) => icon !== null);

        this.sortChoiceTargets.forEach((choice) => {
            if (choice === chosen) {
                choice.setAttribute('aria-current', 'true');
            } else {
                choice.removeAttribute('aria-current');
            }
        });

        if (tick) chosen.querySelector('.action-list-icon').append(tick);

        const words = chosen.closest('.filter-sort')?.querySelector('.filter-sort-words');
        if (words) words.textContent = chosen.textContent.trim();
    }

    rememberedSort() {
        if (!this.sortKeyValue) return null;

        try {
            return window.localStorage.getItem(this.sortKeyValue);
        } catch (e) {
            return null;
        }
    }

    rememberSort(value) {
        if (!this.sortKeyValue) return;

        try {
            if (value === '') {
                window.localStorage.removeItem(this.sortKeyValue);
            } else {
                window.localStorage.setItem(this.sortKeyValue, value);
            }
        } catch (e) {
            // Private mode, storage full or switched off: the sort simply is not remembered
        }
    }

    initializeFilters() {
        const manufacturerCounts = new Map();
        const artists = new Map();
        const pieceCounts = new Set();

        // Collect unique values and counts from items
        this.itemTargets.forEach(item => {
            const manufacturer = item.dataset.manufacturer;
            if (manufacturer) {
                manufacturerCounts.set(manufacturer, (manufacturerCounts.get(manufacturer) || 0) + 1);
            }
            pieceCounts.add(parseInt(item.dataset.piecesCount, 10));

            this.artistIds(item)?.forEach(({ id, name }) => {
                const artist = artists.get(id) ?? { name, count: 0 };
                artist.count++;
                artists.set(id, artist);
            });
        });

        this.artistNames = new Map();
        this.populateArtists(artists);

        // Populate manufacturer dropdown with counts and Tom Select
        this.populateManufacturers(manufacturerCounts);

        // Show only relevant piece count options
        this.updatePiecesChipVisibility(Array.from(pieceCounts));
    }

    populateManufacturers(manufacturerCounts) {
        if (!this.hasManufacturerTarget) return;

        // Sort manufacturers by count descending, then alphabetically
        const sorted = Array.from(manufacturerCounts.entries()).sort((a, b) => b[1] - a[1] || a[0].localeCompare(b[0]));

        sorted.forEach(([manufacturer, count]) => {
            const option = document.createElement('option');
            option.value = manufacturer;
            option.textContent = `${manufacturer} (${count})`;
            this.manufacturerTarget.appendChild(option);
        });

        // Read placeholder from the empty option, then remove it so Tom Select
        // shows the placeholder config instead of treating it as a selected item
        const emptyOption = this.manufacturerTarget.querySelector('option[value=""]');
        const placeholder = emptyOption ? emptyOption.textContent.trim() : '';
        if (emptyOption) emptyOption.remove();

        this.tomSelect = new TomSelect(this.manufacturerTarget, {
            placeholder: placeholder,
            plugins: { clear_button: { title: '' } },
        });

        // Without the empty option the browser selects the first remaining one (the most common brand), and Tom
        // Select would take it as the chosen brand - as in marketplace_brand_filter_controller.js
        this.tomSelect.clear(true);

        this.tomSelect.on('change', () => {
            this.tomSelect.blur();
        });
    }

    // The item's artists as [{id, name}], null when the item carries no such attribute (re-rendered by a turbo
    // stream) - such an item is never hidden by the artist filter
    artistIds(item) {
        if (item.dataset.artists === undefined) {
            return null;
        }

        try {
            const artists = JSON.parse(item.dataset.artists);

            return Array.isArray(artists) ? artists.filter((artist) => artist && typeof artist.id === 'string') : [];
        } catch (e) {
            return [];
        }
    }

    populateArtists(artists) {
        if (!this.hasArtistTarget || artists.size === 0) return;

        // Most puzzles first, then by name - like the brands
        const sorted = Array.from(artists.entries()).sort((a, b) => b[1].count - a[1].count || a[1].name.localeCompare(b[1].name));

        sorted.forEach(([id, artist]) => {
            const option = document.createElement('option');
            option.value = id;
            option.textContent = `${artist.name} (${artist.count})`;
            this.artistTarget.appendChild(option);
        });

        this.artistNames = new Map(sorted.map(([id, { name }]) => [id, name]));

        const emptyOption = this.artistTarget.querySelector('option[value=""]');
        const placeholder = emptyOption ? emptyOption.textContent.trim() : '';
        if (emptyOption) emptyOption.remove();

        this.artistTomSelect = new TomSelect(this.artistTarget, {
            placeholder: placeholder,
            plugins: { clear_button: { title: '' } },
        });

        // Without the empty option the browser selects the first remaining one - nothing is chosen yet
        this.artistTomSelect.clear(true);

        this.artistTomSelect.on('change', () => {
            this.artistTomSelect.blur();
        });
    }

    disconnect() {
        this.ready = false;
        window.clearTimeout(this.typing);
        this.cancelReconcile();
        // The rows leave with the page and the brand select loses its value below: nobody chose another list, what the apps
        // keep for Back stays
        this.steps = null;

        if (this.tomSelect) {
            this.tomSelect.destroy();
            this.tomSelect = null;
        }

        if (this.artistTomSelect) {
            this.artistTomSelect.destroy();
            this.artistTomSelect = null;
        }
    }

    updatePiecesChipVisibility(pieceCounts) {
        this.piecesChipTargets.forEach(chip => {
            const range = this.chipRange(chip);
            if (range.min === null && range.max === null) return; // "All" - always visible

            const hasMatch = pieceCounts.some(count => this.matchesPiecesRange(count, range));

            const wrapper = chip.closest('.form-option');
            if (wrapper) {
                wrapper.style.display = hasMatch ? '' : 'none';
            }
        });
    }

    pickPieces(event) {
        const range = this.chipRange(event.currentTarget);

        if (this.hasPiecesMinTarget) this.piecesMinTarget.value = range.min ?? '';
        if (this.hasPiecesMaxTarget) this.piecesMaxTarget.value = range.max ?? '';

        this.filter();
    }

    customPieces() {
        this.syncActiveChip();
        this.filter();
    }

    // Checks the chip equal to the typed range, none when it is a custom one
    syncActiveChip() {
        const range = this.getSelectedPiecesRange();

        this.piecesChipTargets.forEach(chip => {
            const chipRange = this.chipRange(chip);
            chip.checked = chipRange.min === range.min && chipRange.max === range.max;
        });
    }

    chipRange(chip) {
        return {
            min: this.parsePieces(chip.dataset.min),
            max: this.parsePieces(chip.dataset.max),
        };
    }

    parsePieces(value) {
        const count = parseInt(value, 10);
        return Number.isInteger(count) && count >= 1 ? count : null;
    }

    // Typed: the list follows at once, the address once the typing stops
    typed() {
        window.clearTimeout(this.typing);
        this.typing = window.setTimeout(() => this.writeAddress(), 300);
        this.apply();
    }

    filter() {
        if (this.ready) {
            window.clearTimeout(this.typing);
            this.writeAddress();
        }

        this.apply();
    }

    apply() {
        const matchesSearch = searchKeyMatcher(this.hasSearchTarget ? this.searchTarget.value : '');
        const manufacturer = this.hasManufacturerTarget ? this.manufacturerTarget.value : '';
        this.artist = this.hasArtistTarget ? this.artistTarget.value : '';
        const piecesRange = this.getSelectedPiecesRange();
        const difficultyTiers = this.getSelectedDifficultyTiers();
        const listingType = this.getSelectedListingType();
        const priceRange = this.getPriceRange();
        this.availability = this.availabilityTargets.filter(checkbox => checkbox.checked).map(checkbox => checkbox.value);
        this.solved = this.checkedChip(this.solvedChipTargets);
        this.ownerSolved = this.checkedChip(this.ownerSolvedChipTargets);
        this.lent = this.checkedChip(this.lentChipTargets);

        // Decide every item first, write afterwards - and only the styles that change
        const items = this.itemTargets;
        const visible = items.map(item => this.itemMatchesFilters(item, matchesSearch, manufacturer, piecesRange, difficultyTiers, listingType, priceRange));

        items.forEach((item, index) => {
            const display = visible[index] ? '' : 'none';
            if (item.style.display !== display) item.style.display = display;
        });

        this.filtersActive = [this.hasSearchTarget ? this.searchTarget.value.trim() : '', manufacturer, this.artist, this.solved, this.ownerSolved, this.lent].some((value) => value !== '')
            || [piecesRange.min, piecesRange.max, priceRange.min, priceRange.max].some((bound) => bound !== null)
            || difficultyTiers.size > 0 || this.availability.length > 0 || listingType !== '';

        this.showChosen();

        // The boxes come apart or together: their puzzles go to their own places or back behind the box
        if (this.hasBoxTarget && this.element.classList.contains('collection-boxes-apart') !== this.boxesApart()) {
            this.arrange();
        }

        this.layRows();
    }

    itemMatchesFilters(item, matchesSearch, manufacturer, piecesRange, difficultyTiers, listingType, priceRange) {
        // Text search - every name of the puzzle, its barcodes and brand codes, folded by the server
        if (!matchesSearch(item.dataset.search)) {
            return false;
        }

        // Manufacturer filter
        if (manufacturer && item.dataset.manufacturer !== manufacturer) {
            return false;
        }

        // Artist filter: one of the puzzle's artists
        if (this.artist) {
            const artists = this.artistIds(item);

            if (artists !== null && !artists.some((artist) => artist.id === this.artist)) {
                return false;
            }
        }

        // Pieces count filter
        if (!this.matchesPiecesRange(parseInt(item.dataset.piecesCount, 10), piecesRange)) {
            return false;
        }

        // Difficulty tier filter: "0" = not rated yet, which has its own chip, as on the puzzle database.
        // An item without the attribute (re-rendered by a turbo stream) is never hidden by it.
        if (difficultyTiers.size > 0 && item.dataset.difficultyTier !== undefined && !difficultyTiers.has(item.dataset.difficultyTier)) {
            return false;
        }

        // Solved / Not solved (the viewer's own), At home / Lent out (the owner's)
        if (this.solved && item.dataset.solved !== undefined && item.dataset.solved !== this.solved) {
            return false;
        }

        // Solved by the owner (somebody else's collection, a viewer who may know it)
        if (this.ownerSolved && item.dataset.ownerSolved !== undefined && item.dataset.ownerSolved !== this.ownerSolved) {
            return false;
        }

        if (this.lent && item.dataset.lent !== undefined && item.dataset.lent !== this.lent) {
            return false;
        }

        // Wishlist availability: every ticked one must hold. An item without the attribute is never hidden by it.
        for (const key of this.availability ?? []) {
            if (item.dataset[key] !== undefined && !(parseInt(item.dataset[key], 10) > 0)) {
                return false;
            }
        }

        // Listing type filter (sell-swap)
        if (listingType) {
            const itemListingType = item.dataset.listingType;
            // 'both' matches swap and sell filters (but not 'free')
            if (itemListingType !== listingType && !(itemListingType === 'both' && (listingType === 'swap' || listingType === 'sell'))) {
                return false;
            }
        }

        // Price range filter (sell-swap)
        if (priceRange.min !== null || priceRange.max !== null) {
            const price = parseFloat(item.dataset.price) || 0;
            if (priceRange.min !== null && price < priceRange.min) {
                return false;
            }
            if (priceRange.max !== null && price > priceRange.max) {
                return false;
            }
        }

        return true;
    }

    // Inclusive bounds, null = unbounded; swapped bounds are put in order
    getSelectedPiecesRange() {
        let min = this.hasPiecesMinTarget ? this.parsePieces(this.piecesMinTarget.value) : null;
        let max = this.hasPiecesMaxTarget ? this.parsePieces(this.piecesMaxTarget.value) : null;

        if (min !== null && max !== null && min > max) {
            [min, max] = [max, min];
        }

        return { min, max };
    }

    // The value of the checked radio chip, "" for "All" or none
    checkedChip(chips) {
        return chips.find(chip => chip.checked)?.value ?? '';
    }

    getSelectedDifficultyTiers() {
        return new Set(this.difficultyTierTargets.filter(checkbox => checkbox.checked).map(checkbox => checkbox.value));
    }

    getSelectedListingType() {
        return this.checkedChip(this.listingTypeTargets);
    }

    getPriceRange() {
        return {
            min: this.hasPriceMinTarget && this.priceMinTarget.value ? parseFloat(this.priceMinTarget.value) : null,
            max: this.hasPriceMaxTarget && this.priceMaxTarget.value ? parseFloat(this.priceMaxTarget.value) : null
        };
    }

    matchesPiecesRange(count, range) {
        return (range.min === null || count >= range.min) && (range.max === null || count <= range.max);
    }

    // How many are left, what is chosen, and why nothing is left
    showChosen() {
        const on = this.pills === null ? [] : this.chosen();
        const found = this.itemTargets.filter((item) => item.style.display !== 'none').length;

        if (this.hasVisibleCountTarget) writeCount(this.visibleCountTarget, found);

        if (this.pills !== null) {
            this.offerWhatNarrows();
            this.pills.show(on, { found });
        }

        if (this.hasNoResultsTarget) {
            const nothing = found === 0 && this.hasItemTarget;
            this.noResultsTarget.classList.toggle('hidden', !nothing);
            if (nothing) sayWhyNothing(this.noResultsTarget, { filters: on.length, query: this.hasSearchTarget ? this.searchTarget.value.trim() : '' });
        }
    }

    // Reorders the items, independent of the filters (they only hide). An item without the sort's value (not rated
    // yet, no EAN, no brand - or re-rendered by a turbo stream without it) goes last either way; equal ones keep the
    // page's own order (by name first for pieces, brand and EAN). Each card's key is read once, the comparator sees
    // plain values, the cards move in one go - and not at all when the order stays.
    sort(event) {
        // Chosen by the person: remembered for this collection
        if (event) {
            this.markSort(event.currentTarget.dataset.sort);
            this.rememberSort(this.sortBy);
            this.writeAddress();
        }

        this.arrange();
        this.layRows();
    }

    arrange() {
        const direction = this.sortBy;
        const items = this.itemTargets;
        if (items.length < 2) return;

        const boxes = this.boxTargets;
        const apart = this.boxesApart();
        this.element.classList.toggle('collection-boxes-apart', apart);

        const descending = direction === 'pieces_desc' || direction === 'hardest';
        // Equal values by name - also a difficulty's: within one score, and the puzzles not rated yet at the end, the page's
        // own order (most recently added) looked random to a player sorting by difficulty
        const tieByName = ['pieces_asc', 'pieces_desc', 'brand', 'ean', 'easiest', 'hardest'].includes(direction);
        const reversed = direction === 'oldest';

        const rows = items.map((item) => {
            const data = item.dataset;
            let primary = null;

            if (direction === 'name') {
                primary = data.name ?? null;
            } else if (direction === 'pieces_asc' || direction === 'pieces_desc') {
                const pieces = parseInt(data.piecesCount, 10);
                primary = Number.isFinite(pieces) ? pieces : null;
            } else if (direction === 'brand') {
                primary = data.brand ? data.brand : null;
            } else if (direction === 'ean') {
                primary = data.ean ? data.ean.padStart(14, '0') : null;
            } else if (direction === 'easiest' || direction === 'hardest') {
                const score = parseFloat(data.difficultyScore ?? '');
                primary = Number.isFinite(score) ? score : null;
            }

            return {
                item,
                primary,
                name: data.name ?? '',
                position: this.defaultPositions.get(data.puzzleId) ?? Number.MAX_SAFE_INTEGER,
            };
        });

        const compare = (a, b) => {
            if (a.primary !== b.primary) {
                if (a.primary === null) return 1;
                if (b.primary === null) return -1;
                const order = a.primary < b.primary ? -1 : 1;
                return descending ? -order : order;
            }

            if (tieByName && a.name !== b.name) {
                // A card without its name (re-rendered by a stream) after the named ones, like a missing value
                if (a.name === '') return 1;
                if (b.name === '') return -1;
                return a.name < b.name ? -1 : 1;
            }

            return reversed ? b.position - a.position : a.position - b.position;
        };

        rows.sort(compare);

        this.cancelReconcile();

        const sorted = boxes.length === 0 ? rows.map(row => row.item) : this.withBoxes(rows, boxes, apart, direction, compare);
        const container = items[0].parentElement;
        const current = boxes.length === 0 ? items : [...container.children].filter((child) => boxes.includes(child) || child.matches('[data-collection-filter-target~="item"]'));

        if (sorted.every((item, index) => item === current[index])) {
            sorted.forEach((item) => { if (item.style.order !== '') item.style.order = ''; });
            return;
        }

        // A list that is not a flex / grid row (`order` would do nothing there): the cards move in one go
        if (!/flex|grid/.test(window.getComputedStyle(container).display)) {
            const anchor = current[current.length - 1].nextSibling;
            const fragment = document.createDocumentFragment();
            sorted.forEach((item) => {
                if (item.style.order !== '') item.style.order = '';
                fragment.appendChild(item);
            });
            container.insertBefore(fragment, anchor);
            return;
        }

        // Moving every card at once blocked the page: about a second from the change to the next paint for 368 cards
        // in Chromium (each card is styled and laid out again, its Stimulus targets reconnect) - also on every visit
        // with a remembered sort. So the new order is painted at once by the cards' CSS `order` (~30 ms), and the
        // cards are then moved into the same order in chunks while the browser is idle (~2-4 s for 368 cards, no task
        // over ~150 ms): keyboard focus and screen readers follow the DOM, so it must end up matching what is seen.
        // When it does, the `order`s are cleared.
        sorted.forEach((item, index) => {
            const order = String(index);
            if (item.style.order !== order) item.style.order = order;
        });
        this.reconcile(container, sorted);
    }

    // Moves the cards into the DOM order of `sorted`, RECONCILE_CHUNK at a time while the browser is idle. Nothing
    // changes on screen meanwhile (the CSS order decides); a card holding the focus is never moved (moving it would
    // blur it) - the work waits until the focus has left the list.
    reconcile(container, sorted) {
        let index = 0;

        const step = () => {
            this.reconcileHandle = null;

            if (container.contains(document.activeElement) && document.activeElement !== container) {
                this.reconcileHandle = { timeout: window.setTimeout(step, 300) };
                return;
            }

            const until = Math.min(index + RECONCILE_CHUNK, sorted.length);

            for (; index < until; index++) {
                const item = sorted[index];

                if (item.parentElement !== container) continue;

                const reference = index === 0 ? this.firstOf(container, sorted) : sorted[index - 1].nextSibling;
                if (reference !== item) container.insertBefore(item, reference);
            }

            if (index < sorted.length) {
                this.scheduleReconcile(step);
                return;
            }

            sorted.forEach((item) => { if (item.style.order !== '') item.style.order = ''; });
        };

        this.scheduleReconcile(step);
    }

    firstOf(container, sorted) {
        const moved = new Set(sorted);

        return [...container.children].find((child) => moved.has(child)) ?? null;
    }

    // The sorted cards with the boxes among them. Together, a box stands where its first puzzle would (by name: where its own
    // name belongs) with its puzzles behind it; apart, every puzzle keeps its own place and the hidden box waits at the first one.
    withBoxes(rows, boxes, apart, direction, compare) {
        const boxOf = new Map(boxes.flatMap((box) => this.puzzlesOf(box).map((id) => [id, box])));
        const heads = new Map();
        const arranged = [];

        rows.forEach((row) => {
            const box = boxOf.get(row.item.dataset.puzzleId);

            if (box === undefined) {
                arranged.push({ ...row, cards: [row.item] });
                return;
            }

            const head = heads.get(box);

            if (head !== undefined) {
                if (apart) {
                    arranged.push({ ...row, cards: [row.item] });
                } else {
                    head.cards.push(row.item);
                }

                return;
            }

            const name = box.dataset.name ?? row.name;
            const first = { ...row, ...(apart ? {} : { name, primary: direction === 'name' ? name : row.primary }), cards: [box, row.item] };
            heads.set(box, first);
            arranged.push(first);
        });

        if (apart) {
            return arranged.flatMap((row) => row.cards);
        }

        // Behind the box in the order of the box: 1 of 4, 2 of 4
        heads.forEach((head, box) => {
            const place = new Map(this.puzzlesOf(box).map((id, index) => [id, index]));
            head.cards = [box, ...head.cards.slice(1).sort((a, b) => place.get(a.dataset.puzzleId) - place.get(b.dataset.puzzleId))];
        });

        return arranged.sort(compare).flatMap((row) => row.cards);
    }

    scheduleReconcile(step) {
        this.reconcileHandle = typeof window.requestIdleCallback === 'function'
            ? { idle: window.requestIdleCallback(step, { timeout: 50 }) }
            : { timeout: window.setTimeout(step, 16) };
    }

    cancelReconcile() {
        if (!this.reconcileHandle) return;

        if (this.reconcileHandle.idle !== undefined) window.cancelIdleCallback(this.reconcileHandle.idle);
        if (this.reconcileHandle.timeout !== undefined) window.clearTimeout(this.reconcileHandle.timeout);
        this.reconcileHandle = null;
    }
}
