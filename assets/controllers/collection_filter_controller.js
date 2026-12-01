import { Controller } from '@hotwired/stimulus';
import TomSelect from 'tom-select';
import { searchKeyMatcher } from '../search_fold.js';

/**
 * Collection Filter Controller
 *
 * A unified filter for collection/library items across all pages.
 * Features: text search, manufacturer dropdown, piece-count chips + custom from-to,
 * difficulty tier chips + difficulty sort (members), listing type filter, price range filter.
 *
 * All targets are optional - the controller gracefully handles missing elements.
 */
export default class extends Controller {
    static targets = [
        "item",              // Each filterable collection item - data-search holds its stored search keys (names + codes)
        "search",            // Text search input
        "manufacturer",      // Manufacturer select dropdown
        "artist",            // Artist select - options from the items' data-artists ([{id, name}], docs/features/artists)
        "artistWrapper",     // The artist select's column - shown once an item names an artist
        "piecesChip",        // Piece-count chips - data-min / data-max (empty = unbounded) fill the inputs below
        "piecesMin",         // Custom piece-count "from" input - what the filter actually reads
        "piecesMax",         // Custom piece-count "to" input
        "difficultyTier",    // Difficulty tier checkboxes (members) - items carry data-difficulty-tier
        "sortSelect",        // Difficulty sort (members) - items carry data-difficulty-score, empty = not rated yet
        "availability",      // Wishlist availability checkboxes - value "offers" / "shipsToMe" / "favorites" keeps items whose
                             // data-offers / data-ships-to-me / data-favorites is above 0 (docs/features/wishlist-availability.md)
        "listingTypeSelect", // Listing type select dropdown (sell-swap)
        "priceMin",          // Price min input (sell-swap)
        "priceMax",          // Price max input (sell-swap)
        "visibleCount",      // Counter showing visible items
        "noResults"          // No results message
    ];

    static classes = ["hidden"];

    connect() {
        // The page's own order, for "Default order" - by puzzle id, so an item a turbo stream replaced keeps its place
        this.defaultPositions = new Map(this.itemTargets.map((item, index) => [item.dataset.puzzleId, index]));

        this.initializeFilters();
        this.updateVisibleCount();

        // A browser restoring form values on reload (Firefox) keeps the chosen sort - apply it
        if (this.hasSortSelectTarget && this.sortSelectTarget.value !== '') {
            this.sort();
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

        if (this.hasArtistWrapperTarget) {
            this.artistWrapperTarget.hidden = false;
        }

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

    filter() {
        const matchesSearch = searchKeyMatcher(this.hasSearchTarget ? this.searchTarget.value : '');
        const manufacturer = this.hasManufacturerTarget ? this.manufacturerTarget.value : '';
        this.artist = this.hasArtistTarget ? this.artistTarget.value : '';
        const piecesRange = this.getSelectedPiecesRange();
        const difficultyTiers = this.getSelectedDifficultyTiers();
        const listingType = this.getSelectedListingType();
        const priceRange = this.getPriceRange();
        this.availability = this.availabilityTargets.filter(checkbox => checkbox.checked).map(checkbox => checkbox.value);

        let visibleCount = 0;

        this.itemTargets.forEach(item => {
            const isVisible = this.itemMatchesFilters(item, matchesSearch, manufacturer, piecesRange, difficultyTiers, listingType, priceRange);
            item.style.display = isVisible ? '' : 'none';
            if (isVisible) visibleCount++;
        });

        this.updateVisibleCount(visibleCount);
        this.updateNoResultsMessage(visibleCount === 0);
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

        // Wishlist availability: every ticked one must hold. An item without the attribute is never hidden by it.
        for (const key of this.availability ?? []) {
            if (item.dataset[key] !== undefined && !(parseInt(item.dataset[key], 10) > 0)) {
                return false;
            }
        }

        // Listing type filter (sell-swap)
        if (listingType && listingType !== 'all') {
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

    getSelectedDifficultyTiers() {
        return new Set(this.difficultyTierTargets.filter(checkbox => checkbox.checked).map(checkbox => checkbox.value));
    }

    getSelectedListingType() {
        if (!this.hasListingTypeSelectTarget) return '';
        return this.listingTypeSelectTarget.value || '';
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

    updateVisibleCount(count) {
        if (!this.hasVisibleCountTarget) return;

        if (count === undefined) {
            count = this.itemTargets.filter(item => item.style.display !== 'none').length;
        }

        this.visibleCountTarget.textContent = count;
    }

    updateNoResultsMessage(show) {
        if (!this.hasNoResultsTarget) return;
        this.noResultsTarget.classList.toggle('hidden', !show);
    }

    // Reorders the items, independent of the filters (they only hide). Not rated yet - or an item a turbo stream
    // re-rendered without the score - goes last either way, equal ones keep the page's own order.
    sort() {
        if (this.itemTargets.length < 2) return;

        const direction = this.hasSortSelectTarget ? this.sortSelectTarget.value : '';
        const items = this.itemTargets;
        const container = items[0].parentElement;
        const anchor = items[items.length - 1].nextSibling;
        const position = item => this.defaultPositions.get(item.dataset.puzzleId) ?? Number.MAX_SAFE_INTEGER;
        const score = item => {
            const value = parseFloat(item.dataset.difficultyScore ?? '');
            return Number.isFinite(value) ? value : null;
        };

        const sorted = [...items].sort((a, b) => {
            if (direction === 'easiest' || direction === 'hardest') {
                const scoreA = score(a);
                const scoreB = score(b);

                if (scoreA !== scoreB) {
                    if (scoreA === null) return 1;
                    if (scoreB === null) return -1;
                    return direction === 'hardest' ? scoreB - scoreA : scoreA - scoreB;
                }
            }

            return position(a) - position(b);
        });

        sorted.forEach(item => container.insertBefore(item, anchor));
    }

    reset() {
        // Reset search
        if (this.hasSearchTarget) {
            this.searchTarget.value = '';
        }

        // Reset manufacturer
        if (this.hasManufacturerTarget && this.tomSelect) {
            this.tomSelect.setValue('', true);
        }

        if (this.artistTomSelect) {
            this.artistTomSelect.setValue('', true);
        }

        // Reset pieces to "All"
        if (this.hasPiecesMinTarget) this.piecesMinTarget.value = '';
        if (this.hasPiecesMaxTarget) this.piecesMaxTarget.value = '';
        this.syncActiveChip();

        this.difficultyTierTargets.forEach(checkbox => {
            checkbox.checked = false;
        });

        // Reset listing type to "all"
        if (this.hasListingTypeSelectTarget) {
            this.listingTypeSelectTarget.value = 'all';
        }

        // Reset price range
        if (this.hasPriceMinTarget) {
            this.priceMinTarget.value = '';
        }
        if (this.hasPriceMaxTarget) {
            this.priceMaxTarget.value = '';
        }

        if (this.hasSortSelectTarget) {
            this.sortSelectTarget.value = '';
            this.sort();
        }

        this.filter();
    }
}
