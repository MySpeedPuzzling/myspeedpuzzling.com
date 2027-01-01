import { Controller } from '@hotwired/stimulus';
import TomSelect from 'tom-select';
import { filterOptionRow } from '../filter_option_row.js';
import { ListFilterPills, sayWhyNothing, writeCount, writeCountOf } from '../list_filter_pills.js';
import { FarRows } from '../far_rows.js';
import { holdRow } from '../held_row.js';
import { brandAndRest, choicesOf, inOrder, inRange, searchedIn, stays } from '../list_rows.js';
import { chosenSort, markSort } from '../list_sort.js';
import { RememberedFilters, isLeftHere, isPulled, roomOf, saidLastTime, saysLastTime, showRows } from '../remembered_filters.js';
import { keyOfRow } from '../row_data.js';
import { ROWS_IN_A_STEP, RowsInSteps } from '../rows_in_steps.js';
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
 * A row may leave the page and still be in the list: whoever takes its card out marks it `data-let-go` first, and what it says
 * stays here (`away`) until its card is back. A card that goes without the mark has left the list.
 *
 * A big collection (`dataUrl`) has only its first rows in the page: far_rows.js knows the others, brings them when they are to be
 * seen, and decides what stands in the page. Here nothing is different but where the rows come from (`far`).
 *
 * A list of the player's own can open the way they left it ("Remember my filters", remembered_filters.js): what was kept goes into
 * the address before anything is read from it, so the list is the same as by a link, in the page or not.
 *
 * From 51 puzzles on only the first 50 rows show (rows_in_steps.js, "Show 50 more"): the search, the filters and the sorts work
 * on all of them, and another filter or sort starts at 50 again.
 */
// Cards moved per idle slice while the DOM catches up with a sort's CSS order
const RECONCILE_CHUNK = 60;

export default class extends Controller {
    static targets = [
        "place",             // The search, the pills, the count and the sheet (filters/_list.html.twig)
        "item",              // Each filterable collection item - data-search holds its stored search keys (names + codes), its brand and artists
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
        "availability",      // Wishlist availability checkboxes - value "offers" / "shipsToMe" / "favorites" / "organizations" keeps items whose
                             // data-offers / data-ships-to-me / data-favorites / data-organizations is above 0 (docs/features/wishlist-availability.md)
        "listingType",       // Listing type: "" any, "swap", "sell", "free" (sell-swap)
        "priceMin",          // Price min input (sell-swap)
        "priceMax",          // Price max input (sell-swap)
        "visibleCount",      // Counter showing visible items
        "noResults",         // No results message
        "aboveRows",         // What stands between the count and the rows and is about the rows alone (links, "Display", "Estimates for")
        "remember",          // "Remember my filters", data-remembers = whose list it is and what it has - on the player's own lists only
        "rememberedNote",    // "Opened with your filters from last time."
        "end",               // "Show 50 more" under a list of more than 50 (_rows_in_steps.html.twig)
        "rows", "waits", "outOfDate", // What holds the rows of a big collection, and what stands there while they are waited for (collections/_far_rows.html.twig)
        "box"                // A box with every puzzle in the collection, one card in front of its puzzles' own cards, which it
                             // hides - data-box-puzzles holds their ids, data-name (docs/features/multi-box/README.md)
    ];

    static classes = ["hidden"];

    static values = {
        // Where the chosen sort is remembered (a collection page: one key per collection); empty = only in the address
        sortKey: String,
        // A big collection: its list as data, and its rows by their puzzles
        dataUrl: String,
        rowsUrl: String,
    };

    connect() {
        // Undo put a card back (taken_off.js): it finds its place again under the filter and the sort of the moment
        this.onPutBack = () => {
            this.apply();
            this.arrange();
            this.layRows();
        };
        this.element.addEventListener('msp:put-back', this.onPutBack);

        this.away = new Map();

        // The page's own order, for "Default order" - by the row's key, so an item a turbo stream replaced keeps its place
        this.defaultPositions = new Map(this.itemTargets.map((item, index) => [keyOfRow(item.dataset), index]));

        this.steps = null;
        this.artistNames = new Map();
        this.pills = this.hasPlaceTarget ? new ListFilterPills(this.placeTarget) : null;

        this.openRemembered();

        if (this.fetchesRows) {
            this.readAddress();
            this.far = new FarRows(this, { rows: this.rowsTarget, end: this.endTarget, waits: this.waitsTarget, outOfDate: this.outOfDateTarget }, { data: this.dataUrlValue, rows: this.rowsUrlValue });
            this.showChosen();
            this.far.ask();

            return;
        }

        this.initializeFilters();
        this.readAddress();
        this.openBoxesAgain();
        this.apply();

        if (this.sortBy !== '') {
            this.arrange();
        }

        if (this.hasEndTarget) {
            this.steps = new RowsInSteps(this.endTarget);
            this.laidFor = this.criteria();
            this.layRows();
        }

        this.ready = true;
        showRows(this.element);
        // A kept filter this list has no use for any more
        if (this.isAsRemembered) this.writeAddress();
        this.keepRoom();
    }

    get fetchesRows() {
        return this.hasDataUrlValue;
    }

    // far_rows.js has the whole list: its brands and artists can be chosen now, also by the address
    listIsKnown() {
        this.initializeFilters();
        this.readChoices(new URLSearchParams(window.location.search));
        this.ready = true;
        this.writeAddress();
        this.apply();
        if (this.changedEarly) this.keepChosen();
        this.keepRoom();
    }

    /** Whether the page's first rows are not what the person asked for */
    isAnythingChosen() {
        return this.sortBy !== '' || this.isFiltered() || this.isSearched();
    }

    isFiltered() {
        const params = new URLSearchParams(window.location.search);

        return this.chosen().length > 0 || (!this.ready && ['brand', 'artist'].some((name) => (params.get(name) ?? '') !== ''));
    }

    isSearched() {
        return this.hasSearchTarget && this.searchTarget.value.trim() !== '';
    }

    // "Try again"
    askAgain() {
        this.far.again();
    }

    /** The list did not come: its first rows stand in the page's own order, and the button says so. The chosen one is for "Try again" */
    standsInOrderOfPage() {
        this.sortWaiting = this.sortBy;
        this.markSort('');
    }

    asksForOrder() {
        if (this.sortWaiting === undefined) return;

        if (this.sortBy === '') this.markSort(this.sortWaiting);
        this.sortWaiting = undefined;
    }

    showMore(event) {
        this.far ? this.far.more(event, this.far.steps.limit + ROWS_IN_A_STEP) : this.steps?.more(event);
    }

    showAll(event) {
        this.far ? this.far.more(event, Infinity) : this.steps?.all(event);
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

    // Every row of the list, those without a card in the page last: { id, card, data, hidden }
    rows() {
        if (this.far?.known) return this.far.rows();

        return [
            ...this.itemTargets.map((card) => ({ id: keyOfRow(card.dataset), card, data: card.dataset, hidden: card.style.display === 'none' })),
            ...(this.away?.values() ?? []),
        ];
    }

    /** The puzzles that fit the filters and have no card in the page now, for "Select all" (collection_selection_controller.js) */
    fittingAway() {
        return (this.far?.known ? this.far.rows() : [...this.away.values()]).filter(({ hidden }) => !hidden).map(({ data }) => data.puzzleId);
    }

    /** From one ticked row or box to another, also over rows that are not in the page (Shift and a tap); null = every row is */
    between(id, other) {
        return this.far?.known ? this.far.between(id, other) : null;
    }

    /** Whether the puzzle has a row beside these (their names): borrowed and one's own it has two, and one may not be in the page */
    hasAnotherRow(puzzleId, rows) {
        return this.far?.known === true && [...this.far.records.values()].some(({ id, data }) => data.puzzleId === puzzleId && !rows.has(id));
    }

    isAway(id) {
        return this.far?.known ? this.far.records.has(id) : this.away.has(id);
    }

    // The rows and the boxes in the order of the moment
    ordered(rows, boxes) {
        return inOrder(
            rows.map((row) => ({ row, data: row.data, position: this.defaultPositions.get(row.id) ?? Number.MAX_SAFE_INTEGER })),
            boxes.map((box) => ({ row: { card: box }, puzzles: this.puzzlesOf(box), name: box.dataset.name, isApart: this.isApart(box) })),
            this.sortBy,
        );
    }

    // Which rows show and which wait, in the order seen. A closed or opened box is one row with its puzzles
    layRows() {
        const items = this.itemTargets;

        if (!this.steps || items.length === 0) return;

        const list = this.rows();

        const criteria = this.criteria();

        if (criteria !== this.laidFor) {
            this.laidFor = criteria;
            this.steps.startAgain();
        }

        const container = items[0].parentElement;
        const rowOfCard = new Map(list.map((row) => [row.card, row]));
        const boxes = new Set(this.boxTargets);
        let entries;

        if (this.away.size > 0) {
            entries = this.ordered(list, [...boxes]);
        } else {
            entries = [...container.children].filter((card) => rowOfCard.has(card) || boxes.has(card)).map((card) => rowOfCard.get(card) ?? { card });

            if (entries.some(({ card }) => card.style.order !== '')) {
                // A sort is painted, the DOM still follows
                entries.sort((a, b) => Number(a.card.style.order) - Number(b.card.style.order));
            }
        }

        // Apart, a box is hidden and its puzzles stand alone
        const rowOf = new Map();
        [...boxes].filter((box) => !this.isApart(box)).forEach((box) => {
            const row = { cards: [box], puzzles: 0 };
            rowOf.set(box, row);
            this.puzzlesOf(box).forEach((id) => rowOf.set(id, row));
        });

        const rows = [];
        const others = [];

        entries.forEach(({ id, card, hidden }) => {
            const cards = card === null ? [] : [card];

            if (boxes.has(card)) {
                rowOf.has(card) ? rows.push(rowOf.get(card)) : others.push(card);
            } else if (rowOf.has(id)) {
                const row = rowOf.get(id);
                row.cards.push(...cards);
                row.puzzles++;
            } else if (hidden) {
                others.push(...cards);
            } else {
                rows.push({ cards, puzzles: 1 });
            }
        });

        this.steps.lay(rows, others);
        container.classList.remove('rows-in-steps');
    }

    itemTargetConnected(card) {
        this.away?.delete(keyOfRow(card.dataset));
        this.boxesMayHaveChanged();
    }

    itemTargetDisconnected(card) {
        if (card.dataset.letGo !== undefined && !this.fetchesRows && !this.element.contains(card)) {
            const id = keyOfRow(card.dataset);
            this.away?.set(id, { id, card: null, data: { ...card.dataset }, hidden: card.style.display === 'none' });
        }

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

            if (this.far?.known) {
                this.far.changed();

                return;
            }

            if (this.syncBoxes() && this.ready) this.arrange();
            this.layRows();
            if (this.ready) this.showChosen();
        });
    }

    // Every box one card or its puzzles, by what the filters left of it. True when one of them changed
    syncBoxes() {
        const boxes = this.boxTargets;
        if (boxes.length === 0) return false;

        const allApart = this.sortsBoxesApart;
        let changed = false;
        const rows = new Map(this.rows().map((row) => [row.id, row]));

        boxes.forEach((box) => {
            const ids = this.puzzlesOf(box);
            const members = ids.map((id) => rows.get(id)).filter((row) => row !== undefined);
            // A big list's page may have a box and only some of its puzzles
            const complete = members.length === ids.length || this.fetchesRows;
            const open = box.classList.contains('is-open');
            // One card says "all of these": with one of them filtered out the others stand alone
            const together = complete && !allApart && members.every(({ hidden }) => !hidden);

            members.forEach(({ card }) => {
                card?.classList.toggle('collection-in-box', together);
                card?.classList.toggle('is-open', together && open);
            });

            if (!complete) {
                box.remove();
                return;
            }

            if (this.isApart(box) === together) {
                box.classList.toggle('is-apart', !together);
                changed = true;
            }

            this.writeLent(box, members);
        });

        return changed;
    }

    // Lent or returned from a puzzle's own menu: only that card is drawn again
    writeLent(box, members) {
        const lent = box.querySelector('[data-box-lent]');

        if (lent !== null && members.some(({ data }) => data.lent !== undefined)) {
            const count = members.filter(({ data }) => data.lent === '1').length;
            const written = lent.querySelector('[data-box-lent-count]');
            const write = () => {
                lent.hidden = count === 0;
                written.textContent = String(count);
            };

            // "1 lent" can make the card of an open box a line higher, above the row it was lent from
            this.ready && box.isConnected && (lent.hidden ? 0 : Number(written.textContent)) !== count ? holdRow(this.element, write) : write();
        }
    }

    // A box has no difficulty of its own
    get sortsBoxesApart() {
        return ['easiest', 'hardest'].includes(this.sortBy);
    }

    isApart(box) {
        return box.classList.contains('is-apart');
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
        if (this.far?.known) {
            this.far.toggleBox(event);

            return;
        }

        const box = event.currentTarget.closest('[data-collection-filter-target~="box"]');
        const open = box.classList.toggle('is-open');

        event.currentTarget.setAttribute('aria-expanded', open ? 'true' : 'false');
        this.boxIsOpen(box.dataset.boxId, open);
        this.syncBoxes();
        this.placeBehind(box);
        this.sort();
    }

    // Its puzzles right after it, wherever they were added - in the DOM at once: the focus is on its button, and the rest of a
    // sort waits for it to leave the list
    placeBehind(box) {
        const items = new Map(this.itemTargets.map((item) => [item.dataset.puzzleId, item]));
        box.after(...this.puzzlesOf(box).map((id) => items.get(id)).filter((item) => item !== undefined));
    }

    // Which boxes stand open: the page that loads itself again after a loan opens them again (stay_in_place.js). Back closes them
    get openBoxes() {
        return new Set((this.element.dataset.openBoxes ?? '').split(' ').filter((id) => id !== ''));
    }

    boxIsOpen(id, open) {
        const { openBoxes } = this;

        open ? openBoxes.add(id) : openBoxes.delete(id);
        this.element.dataset.openBoxes = [...openBoxes].join(' ');
    }

    openBoxesAgain() {
        const { openBoxes } = this;

        this.boxTargets.filter((box) => openBoxes.has(box.dataset.boxId)).forEach((box) => {
            box.classList.add('is-open');
            box.querySelector('.collection-box-toggle')?.setAttribute('aria-expanded', 'true');
            this.placeBehind(box);
        });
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

        this.readChoices(params);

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

    readChoices(params) {
        [[this.tomSelect, 'brand'], [this.artistTomSelect, 'artist']].forEach(([select, name]) => {
            if (select && params.has(name) && Object.prototype.hasOwnProperty.call(select.options, params.get(name))) {
                select.setValue(params.get(name), true);
            }
        });
    }

    // What the person chose, by the names this page has in the address; '' = nothing
    said() {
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

        return written;
    }

    // Only the names this page has: a return link in the address stays as it is
    writeAddress() {
        // What the address says of brands and artists is not read yet
        if (this.fetchesRows && !this.far?.known) return;

        this.putInAddress(this.said());
    }

    putInAddress(written) {
        const url = new URL(window.location.href);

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

    // ---- "Remember my filters" ----

    openRemembered() {
        this.isAsRemembered = false;
        this.tellsLastTime = false;
        this.changedEarly = false;
        this.remembered = this.hasRememberTarget ? new RememberedFilters(JSON.parse(this.rememberTarget.dataset.remembers)) : null;

        if (this.remembered === null) return;

        const kept = this.remembered.opens({ address: window.location.search, names: [...this.said().keys()], asLeft: isLeftHere() });
        this.rememberTarget.checked = this.remembered.isOn;

        if (kept !== null) {
            this.isAsRemembered = true;
            this.tellsLastTime = !isPulled();
            this.putInAddress(kept);
            // After a redirect Turbo puts the page's own address back once the page is there
            this.onLoad = () => { if (this.isAsRemembered) this.putInAddress(this.ready ? this.said() : kept); };
            document.addEventListener('turbo:load', this.onLoad, { once: true });
        } else {
            this.isAsRemembered = this.tellsLastTime = this.remembered.isOn && saidLastTime();
        }

        saysLastTime(this.tellsLastTime);
    }

    // The person changed something
    keepChosen() {
        this.isAsRemembered = this.tellsLastTime = false;
        if (this.remembered !== null) saysLastTime(false);
        this.changedEarly = !this.ready;

        // Of a big list nobody knows yet, a kept brand is not in its field
        if (this.ready) this.remembered?.changed(this.chosenAsAddress());
        this.keepRoom();
    }

    remember(event) {
        event.currentTarget.checked = this.remembered.turn(event.currentTarget.checked, this.chosenAsAddress());
        this.changedEarly = !this.ready;
        this.keepRoom();
    }

    // How high the pills are, for the next first paint. Said by the browser after it has laid them out: now, and when a turned phone or the
    // font changes it. What was typed is not kept, so its row is not either
    keepRoom() {
        this.room?.disconnect();
        if (!this.ready || this.pills === null || !this.remembered?.isOn) return;

        const row = this.placeTarget.querySelector('.filter-row');
        this.room = new ResizeObserver(() => {
            if (!this.isSearched()) this.remembered.tookRoom(this.chosenAsAddress(), roomOf(this.element, row));
        });
        this.room.observe(row);
    }

    chosenAsAddress() {
        return new URLSearchParams([...this.said()].filter(([, value]) => value !== ''));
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

            const answers = new Set(this.rows().map(({ data }) => data[name]).filter((answer) => answer !== undefined));
            this.pills.offer(chips[0].dataset.filterOf, answers.size > 1);
        });

        // The page could not say it: it came with the first rows alone
        if (this.far?.known) Object.entries(this.narrowing).forEach(([key, narrows]) => this.pills.offer(key, narrows));
    }

    // "Print the list" opens a page of its own, which knows neither the search nor the order: the puzzles go along. While the list
    // is not known, and when nothing is chosen, the whole list is printed
    listToPrint(event) {
        event.currentTarget.elements.namedItem('puzzles').value = this.far?.known && this.isAnythingChosen() ? this.far.fitting.join(',') || 'none' : '';
    }

    // ---- The order ----

    get sortBy() {
        return chosenSort(this.sortChoiceTargets);
    }

    // Only one this page offers: a lapsed member's "Easiest" is not
    markSort(value) {
        markSort(this.sortChoiceTargets, value);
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
        const { manufacturers, artists, pieces, difficulties } = choicesOf(this.rows().map(({ data }) => data));

        const total = this.rows().length;

        // As Value\ListChoices says it of a list that is all in the page
        this.narrowing = {
            pieces: pieces.size > 1,
            brand: manufacturers.size > 1,
            artist: artists.size > 0 && Math.min(...[...artists.values()].map(({ count }) => count)) < total,
            difficulty: difficulties.size > 1,
        };
        this.populateArtists(artists);
        this.populateManufacturers(manufacturers);
        // Show only relevant piece count options
        this.updatePiecesChipVisibility(Array.from(pieces));
    }

    populateManufacturers(manufacturerCounts) {
        if (!this.hasManufacturerTarget) return;

        // By the brand's name, of the brands that have one: the rows of the list know no logo
        const logos = JSON.parse(this.manufacturerTarget.dataset.logos ?? '{}');

        // Sort manufacturers by count descending, then alphabetically
        const sorted = Array.from(manufacturerCounts.entries()).sort((a, b) => b[1] - a[1] || a[0].localeCompare(b[0]));

        sorted.forEach(([manufacturer, count]) => {
            const option = document.createElement('option');
            option.value = manufacturer;
            option.textContent = `${manufacturer} (${count})`;
            option.dataset.data = JSON.stringify({ name: manufacturer, count, logo: logos[manufacturer] });
            this.manufacturerTarget.appendChild(option);
        });

        // Read placeholder from the empty option, then remove it so Tom Select
        // shows the placeholder config instead of treating it as a selected item
        const emptyOption = this.manufacturerTarget.querySelector('option[value=""]');
        const placeholder = emptyOption ? emptyOption.textContent.trim() : '';
        if (emptyOption) emptyOption.remove();

        this.tomSelect = new TomSelect(this.manufacturerTarget, {
            ...this.rowsOf('brand', this.manufacturerTarget),
            placeholder: placeholder,
            plugins: { clear_button: { title: '' } },
        });

        // Without the empty option the browser selects the first remaining one (the most common brand), and Tom
        // Select would take it as the chosen brand
        this.tomSelect.clear(true);

        this.tomSelect.on('change', () => {
            this.tomSelect.blur();
        });
    }

    // The shared rows (filter_option_row.js)
    rowsOf(kind, select) {
        const words = JSON.parse(select.dataset.countWords ?? '{}');

        return {
            dataAttr: 'data',
            render: { option: (data, escape) => filterOptionRow(kind, data, words, escape) ?? `<div>${escape(data.text)}</div>` },
        };
    }

    populateArtists(artists) {
        if (!this.hasArtistTarget || artists.size === 0) return;

        // Most puzzles first, then by name - like the brands
        const sorted = Array.from(artists.entries()).sort((a, b) => b[1].count - a[1].count || a[1].name.localeCompare(b[1].name));

        sorted.forEach(([id, artist]) => {
            const option = document.createElement('option');
            option.value = id;
            option.textContent = `${artist.name} (${artist.count})`;
            option.dataset.data = JSON.stringify(artist);
            this.artistTarget.appendChild(option);
        });

        this.artistNames = new Map(sorted.map(([id, { name }]) => [id, name]));

        const emptyOption = this.artistTarget.querySelector('option[value=""]');
        const placeholder = emptyOption ? emptyOption.textContent.trim() : '';
        if (emptyOption) emptyOption.remove();

        this.artistTomSelect = new TomSelect(this.artistTarget, {
            ...this.rowsOf('artist', this.artistTarget),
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
        this.element.removeEventListener('msp:put-back', this.onPutBack);
        document.removeEventListener('turbo:load', this.onLoad);
        this.ready = false;
        this.room?.disconnect();
        window.clearTimeout(this.typing);
        this.cancelReconcile();
        // The rows leave with the page and the brand select loses its value below: nobody chose another list, what the apps
        // keep for Back stays
        this.steps = null;
        this.far?.leave();
        this.far = null;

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

            const hasMatch = pieceCounts.some(count => inRange(count, range));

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

        this.keepChosen();
        this.apply();
    }

    apply() {
        if (this.far?.state === 'asking') {
            this.showChosen();
            this.far.waitForList();

            return;
        }

        // What a stream or Undo did to the page, before anything is decided on it
        if (this.far?.known) this.far.adopt();

        const typed = this.hasSearchTarget ? this.searchTarget.value : '';
        const holdsTyped = searchKeyMatcher(typed);
        // A name of a box finds every puzzle in it
        const ofNamedBoxes = new Set(this.boxesToSearch().filter(({ search }) => holdsTyped(search)).flatMap(({ puzzles }) => puzzles));
        const asTyped = (data) => ofNamedBoxes.has(data.puzzleId) || holdsTyped(searchedIn(data));
        const chosen = {
            manufacturer: this.hasManufacturerTarget ? this.manufacturerTarget.value : '',
            artist: this.hasArtistTarget ? this.artistTarget.value : '',
            pieces: this.getSelectedPiecesRange(),
            difficultyTiers: this.getSelectedDifficultyTiers(),
            listingType: this.getSelectedListingType(),
            price: this.getPriceRange(),
            availability: this.availabilityTargets.filter(checkbox => checkbox.checked).map(checkbox => checkbox.value),
            solved: this.checkedChip(this.solvedChipTargets),
            ownerSolved: this.checkedChip(this.ownerSolvedChipTargets),
            lent: this.checkedChip(this.lentChipTargets),
        };

        // Decide every row first, write afterwards - and only the styles that change
        const rows = this.rows();
        const matchesSearch = rows.some(({ data }) => asTyped(data)) ? asTyped : brandAndRest(typed);
        const visible = rows.map(({ data }) => matchesSearch(data) && stays(data, chosen));

        if (this.far?.known) {
            rows.forEach((row, index) => { row.hidden = !visible[index]; });
            this.showChosen();
            this.far.show();

            return;
        }

        rows.forEach((row, index) => {
            const display = visible[index] ? '' : 'none';
            row.hidden = !visible[index];
            if (row.card !== null && row.card.style.display !== display) row.card.style.display = display;
        });

        this.showChosen();

        // A box comes apart or together: its puzzles go to their own places or back behind it
        if (this.syncBoxes()) {
            this.arrange();
        }

        this.layRows();
    }

    boxesToSearch() {
        return this.far?.known ? [...this.far.boxes.values()] : this.boxTargets.map((box) => ({ search: box.dataset.search, puzzles: this.puzzlesOf(box) }));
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

    // How many are left, what is chosen, and why nothing is left
    showChosen() {
        const on = this.pills === null ? [] : this.chosen();
        const left = this.rows().filter(({ hidden }) => !hidden);
        const found = left.length;

        // Of a list nobody knows (yet) no number is said, and never "nothing found": the pills alone
        if (this.fetchesRows && !this.far?.known) {
            if (this.hasVisibleCountTarget) this.visibleCountTarget.style.visibility = this.isAnythingChosen() ? 'hidden' : '';
            // Its room is kept since the first paint, and a kept brand has no pill yet
            if (this.hasRememberedNoteTarget) this.rememberedNoteTarget.hidden = !this.tellsLastTime || !this.isFiltered();
            this.pills?.show(on, { found: null });

            return;
        }

        if (this.hasVisibleCountTarget) {
            this.visibleCountTarget.style.visibility = '';
            // A loan that has just come back keeps its row for its Undo (organization_lending/_lent_row.html.twig)
            const counted = (rows) => rows.filter(({ data }) => data.cameBack === undefined).length;
            on.length > 0 && this.remembered !== null ? writeCountOf(this.visibleCountTarget, counted(left), counted(this.rows())) : writeCount(this.visibleCountTarget, counted(left));
        }

        if (this.hasRememberedNoteTarget) this.rememberedNoteTarget.hidden = !this.tellsLastTime || on.length === 0 || found === 0;

        if (this.pills !== null) {
            const criteria = this.criteria();
            const show = () => {
                this.offerWhatNarrows();
                this.pills.show(on, { found });
            };

            // The first puzzle that is lent brings a choice more to the filters above the list: the row stays, not the pixel.
            // Whoever chooses a filter gets another list
            this.shownFor === criteria ? holdRow(this.element, show) : show();
            this.shownFor = criteria;
        }

        // A search that finds nothing: the sentence stands above a phone's keyboard, not under it
        const searchedInVain = found === 0 && this.hasSearchTarget && this.searchTarget.value.trim() !== '';
        this.aboveRowsTargets.forEach((row) => row.classList.toggle('d-none', searchedInVain));

        if (this.hasNoResultsTarget) {
            const nothing = found === 0 && (this.hasItemTarget || this.away.size > 0 || (this.far?.records.size ?? 0) > 0);
            this.noResultsTarget.classList.toggle('hidden', !nothing);
            const query = this.hasSearchTarget ? this.searchTarget.value.trim() : '';
            if (nothing) sayWhyNothing(this.noResultsTarget, { filters: on.length, query, why: this.tellsLastTime && query === '' ? 'remembered' : null });
        }
    }

    // Reorders the items, independent of the filters (they only hide). An item without the sort's value (not rated
    // yet, no EAN, no brand - or re-rendered by a turbo stream without it) goes last either way; equal ones keep the
    // page's own order (by name first for pieces, brand and EAN: list_rows.js). The cards move in one go - and not at all when
    // the order stays.
    sort(event) {
        // Chosen by the person: remembered for this collection
        if (event) {
            this.markSort(event.currentTarget.dataset.sort);
            this.rememberSort(this.sortBy);
            this.writeAddress();
            this.keepChosen();

            // An order needs the whole list, and it did not come: the tap asks for it once more
            if (['failed', 'outOfDate'].includes(this.far?.state)) {
                this.sortWaiting = undefined;
                this.far.again();

                return;
            }
        }

        this.arrange();
        this.layRows();
    }

    arrange() {
        if (this.far) {
            this.apply();

            return;
        }

        const items = this.itemTargets;
        if (items.length < 2) return;

        const boxes = this.boxTargets;
        this.syncBoxes();

        this.cancelReconcile();

        const sorted = this.ordered(this.rows(), boxes).map(({ card }) => card).filter((card) => card !== null);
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
