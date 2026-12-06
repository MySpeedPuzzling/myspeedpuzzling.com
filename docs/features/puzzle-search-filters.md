# Puzzle database: filters bar, sheet and chips

Jan's decision of 2026-12-06 (F24, mockups "puzzle-filters.html": option **A + D2**). On a phone the filters used to
take the whole first screen of `/puzzle` - brand, artist, event, my list, ten piece buttons and seven difficulty buttons
came first and the first puzzle started at the bottom edge. In the apps they sat behind an inline `<details>` expander
(R4-9).

## As built

One Live Component, `PuzzleSearch` (`src/Component/PuzzleSearch.php`, `templates/components/PuzzleSearch.html.twig`),
rendered only by `puzzles.html.twig`. The other lists (profile results, collections, wishlist, sell/swap, marketplace)
have their own components and share only `_pieces_filter_live.html.twig` - unchanged.

- **Toolbar**: the search field ("Name, code, EAN…") with the barcode scanner button, then **Filters (n)** and
  **Sort: … ▾**. `n` = the number of chips. On the web from `lg` (992 px) the Filters button hides, the field takes
  26 rem and "Sort by: …" sits at the right end.
- **Scanner (F25)**: the shared `barcode_scanner_controller.js` around the field, exactly the global search's gate -
  members get the camera (or the app's reader where the shell advertises `barcode-scanner`) and the scanned code fills
  the field (a `change` event: the Live model updates, the search finds the EAN like a typed one); anybody else sees the
  lock badge and gets `#membersExclusiveModal` (base.html.twig). Starting the scanner keeps what is typed in the field
  (the shared controller empties only its own hidden input - `_clearOwnInput()`, the global search too): a cancelled
  scan leaves field and list agreeing, a read replaces the text.
- **One sheet, every field once**: the filters are one element - Bootstrap's offcanvas, `offcanvas-bottom`:
  - web: `.offcanvas-lg` = a bottom sheet below `lg`, the inline block of filters from `lg` (D2: all filters visible,
    head and foot hidden);
  - apps (`is_native_app()`): `.offcanvas` = a bottom sheet at every width (rounded top, grab handle, safe-area padding
    in the foot, `data-native-prevent-pull-to-refresh` so Android's shell starts no pull from inside it).
  Each field exists once, so each Live model binds once. The CSS is a subset in `assets/styles/_puzzle-search.scss`
  (the full Bootstrap offcanvas partial stays out of app.css); the JS is Bootstrap's `Offcanvas`, driven by
  `assets/controllers/puzzle_filters_controller.js`.
- **Sheet behaviour**: focus moves into the sheet (Bootstrap's focus trap) and back to "Filters" on close - with the
  focus ring only when the sheet was used from the keyboard (`is-quiet-focus` after a tap, a pull or Android Back; no
  sticky grey `:hover` on touch screens);
  `aria-expanded` follows; Escape, ×, the backdrop, "Show N puzzles", a pull down on the handle and the Android back
  gesture (CloseWatcher) close it; the page's scroll is locked with the scrollbar's width as padding. Every change
  re-renders the component under the open sheet - Live keeps Bootstrap's classes/attributes and the backdrop, so it stays
  open and **"Show N puzzles"** counts along from the component's own `totalCount` (no extra query). "Clear all" =
  `clearFilters()` (every filter, never the typed term or the picked sort).
- **Chips**: `getActiveFilters()` from the normalised criteria (a dropped value never shows): brand (without the
  picker's puzzle count), artist, event, my list, pieces (`PiecesRange::label()` + "pieces"), one chip per difficulty
  tier. × = `removeFilter(filter, value)`; "Clear all" next to two chips or more. Accessible name "Remove filter X".
  The TomSelect pickers sit in `data-live-ignore`: after each render the controller clears a picker whose `<select>`
  Live emptied (silently - no second request).
- **Back in the apps**: the page is not in the page cache classes today; if it ever is, `native_page_cache.js` keeps no
  copy while `.offcanvas-backdrop` is in the page, so Back never shows the sheet open. A Turbo visit while it is open
  disposes it (the scroll lock lived on the swapped body).
- **Header links**: "What next?", "Brands" (`puzzle_search.links.brands`), "Artists" (`puzzle_search.links.artists`,
  route `artists`) on one line (`.puzzle-overview-links`, `flex-wrap: nowrap`) - checked at 360 px in all six locales.
  `brand_directory.all_brands_link` ("All puzzle brands A–Z") stays for the footer, the brand hub and the browse section.
- **Skeleton** (deferred deep links): the same toolbar; the inline filter placeholders only where the filters are inline.

Tests: `tests/Component/PuzzleSearchTest.php` (chips, count, remove/clear, scanner gate, web vs app sheet).
