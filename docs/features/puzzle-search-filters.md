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
  route `artists`) - the buttons of the page's head (`_page_head.html.twig`): one line, the last ones round where the words
  do not fit.
  `brand_directory.all_brands_link` ("All puzzle brands A–Z") stays for the footer, the brand hub and the browse section.
- **Desktop looks as before**: from `lg` the inline controls keep the compact size the old `.filters` wrapper gave them
  (12 px text, 32 px high field/selects, compact TomSelect) - scoped to the component in `_puzzle-search.scss`; the
  sheet below `lg` keeps the full-size, touch-friendly controls.
- **Keyboard over the sheet**: a focused picker is scrolled to the top of the sheet's body so its options open above
  the keyboard; where the visual viewport reports the keyboard (Safari, Chrome) the sheet also stands on top of it and
  hides its foot while typing (`is-typing`). The apps' iOS web view reports nothing and pans to the field itself.
- **Installed PWA**: `pwa_lifecycle_controller.js` counts an open `.offcanvas-lg` as a layer, so pulling the sheet
  down never reloads the page (`PullToRefreshGestureTest::testTheControllerSeesEveryOpenSheet`).
- **Leaving with the sheet open**: disposed at once (no animated hide - Bootstrap 5.2's deferred end would hit the
  disposed instance) and the scroll lock released by the controller.
- **Skeleton** (deferred deep links): built from the real controls' boxes (`form-control`, `btn btn-sm`, a chip, option
  labels - `.puzzle-search-skeleton`), so it has their heights at every width: the bar below `lg`, the compact inline
  filters from `lg`, and the chips row (with "Clear all" for two or more) when the URL carries filters. Measured on a
  filtered deep link (first card's top, skeleton vs rendered): 1440 px 411 vs 411 (was 359 vs 445), 390 px 354 vs
  355 (was 296 vs 355). When it shows, and what a late or failed answer says: DESIGN.md "The Loading Rule".

Tests: `tests/Component/PuzzleSearchTest.php` (chips, count, remove/clear, scanner gate, web vs app sheet).

## The card (2026-12-07)

(Its look is "A puzzle in a list" below since 2026-12-23; the decisions here still hold.)

The card of a puzzle in the database (`_puzzle_item.html.twig`, also the brand, pieces and artist pages and an event's
"More puzzles") was made quieter. Proposal with production figures and the 360 px mock-ups:
https://claude.ai/artifact/7MyHP6nAMnW2EcbMgq7XnB. Jan picked the recommended option in each of the three decisions.

- **Competitions: one counted line.** "◆ Used at 3 competitions" (`puzzle_used_at_competitions`, plural in all six
  locales) replaces the coral badge per competition. On production 19 of the first 20 "Most solved" cards carried
  badges (43 in total, one name per row on a phone), although only 1.4 % of puzzles have any. The count is the length of
  the card's list from `GetTags::allGroupedPerPuzzle()`, which already leaves out tags only of drafts, so it gives no
  draft away. `title` holds the names (desktop hover). One line, `text-truncate`, never wrapped: the widest locale
  takes about 85 % of the 214 px a 360 px screen leaves. The names stay on the puzzle page (Details, linked), the
  event pages and the Competition filter.
- **Codes on the card: only the one the search found it by.** While browsing, no brand code or EAN. When the typed
  search matched a code, `puzzle_matched_code(ean, identification_number, search)` (`Value\SearchMatchedCode`,
  mirroring `PuzzleSearchQuery`: a whole barcode without leading zeros, a whole brand code, a brand code with the EAN's
  check digit, a part from 5 letters/digits; whole before part, brand code before EAN; also one word of several:
  "summer time 37533") returns that code, shown marked:
  a brand code next to the brand, an EAN on its own line with the barcode icon. A secret picture's codes are never on
  the card (`PuzzleOverview` drops them, and the search does not match them). A "twin" exception (keep the codes when
  another puzzle has the same brand, name and pieces) was measured and dropped: the codes tell the twins apart in only
  131 of 666 such groups.
- **The brand on the card** is marked when the typed text names it, alone or with other words ("ravensburger", "ravensburger
  500", "summer time trefl"): `puzzle_matched_brand(brand, search)` (`Value\SearchMatchedBrand`), by the word rules of the
  search (puzzle-names README "Word by word"). A code that is nothing but the brand's own name ("RAVENSBURGER" as the brand
  code of a Ravensburger puzzle) is never printed beside it, a real code typed with the brand is; "RAVENSBURGER 2026" stays.
- **Second name: one line.** The name in the viewer's language stays (puzzle-names decision 1) but is cut with an
  ellipsis (`text-truncate`) instead of wrapping, here and on the library cards (`_puzzle_library_item.html.twig`,
  whose column holds `min-w-0` so the cut works).

Guarded by `PuzzleListCardTest` (the line, no badges, codes only on a match) and `SearchMatchedCodeTest`.

## A puzzle in a list (Jan 2026-12-23, "Facts with icons")

One look for a puzzle wherever it is a line of a list. Its parts are partials, each list keeps its own wrapper, links
and menu: `puzzle/_row_picture`, `_row_mark`, `_row_facts`, styles `_puzzle-row.scss` (`.puzzle-row`). Used by the
starting view's rows (`puzzle-overview/popular-puzzles.md`) and by `_puzzle_item.html.twig`: the results of a search or a
filter, the brand, piece count and artist pages, an event's "More puzzles", and the library: collections, wishlist, solved, unsolved,
lent and borrowed puzzles (`_puzzle_library_item.html.twig`).

On phones (below 576 px) the rows and their lines run from one side of the screen to the other, 10 px beside the content; a
narrowed computer window gets 18 px, because half of its scrollbar lies over each side. That is the rule for every list
(DESIGN.md "The Edge to Edge Rule", mixin `list-edge-to-edge` in `assets/styles/_mixins.scss`).

- **`_puzzle_item.html.twig`** (the list around it is `.row.puzzle-rows`): below `lg` a plain row with a line under it,
  from `lg` two columns of white cards, two side by side equally tall (`.puzzle-rows`, the library too). The picture and the name link the puzzle; in the apps the whole row does. The
  picture's link holds the discs (the apps lift a row's links above the stretched name link - the picture alone would cover them). Under the
  name the second name and "Matched: …", behind the brand the code the search found it by, under the facts "Used at N
  competitions". The loading placeholder has the same boxes.

- **`_puzzle_library_item.html.twig`** (the same `.row.puzzle-rows`): the select checkbox over the picture's top left corner, under
  the facts everything the library adds, as it was (estimate, "Solved by …", "My times", Practice, lent / borrowed, offers,
  notes, copies, comment), a club's lending as the card's last row. A visitor's own buttons (heart, "Ask to borrow", remove)
  stand in a column on the right; beside their heart button the picture has only the tick. The heart on the picture
  replaces the Wishlist pill; solved **and** wished for keeps the pill beside the tick. The own best time is on a row
  once: where "My times", Practice or an estimate led by it has it, the facts line shows the usual time.
  Data: `ResolvePuzzleListInsights::forRows()` once per page; a card a stream puts on the page again asks for its one puzzle
  (`puzzle_row_insights()`), so it keeps difficulty, times, solves and mark. A tick on somebody else's list is always the viewer's:
  whether the owner solved it is said only by "Solved by …" to those who may know. Test: `LibraryRowsTest`.
  The filter hides and orders the rows by style: never lean on `:last-child` there.

- **Picture**: at most 84 px wide and high, its own shape, centred in a box 84 px wide so all names start on one line.
  Small white discs hang over the corners of that box: top left the place in a chart, top right the viewer's own mark,
  bottom right the difficulty (`_difficulty_corner.html.twig`, members only, "not rated yet" included).
- **The viewer's mark**: a coral tick on a puzzle they solved (also in a pair, a team or without a time), else a filled heart on
  one they wish for. Always the **viewer's** statuses. The pills Solved and Wishlist say the same, so `.puzzle-row`
  hides them (`data-status` in `puzzle/_badges.html.twig`); a puzzle both solved and wished for shows the tick and keeps
  the Wishlist pill. The other pills stay. The ⋯ menu's actions update the mark by stream
  (`puzzle/_row_mark_stream.html.twig`, class `puzzle-mark-<id>` - every list of the page at once).
- **Text**: the name (500, at most 3 lines, the whole one in `title`), then "**500 pieces** · Brand", then one line of facts with
  our own icons (`own_icon`): the viewer's best solo time in coral ("You 48:20"), else the **usual solo time**
  (`PuzzleOverview::$usualTimeSolo`, rounded: "55 min", "1 h 13"; nothing when there is only one solo time - that would
  be somebody's own), then how many times it was solved ("2,127×", nothing for 0). The words behind an icon are in
  `title` and for screen readers. A list that counts people says so in words, never with ×.

## Tester fixes (2026-12-10, Android report of 2026-12-09)

- "Show N puzzles" has no loading spinner: it popped in for a moment, pushed the words aside and showed as a thin line.
  The count changes when the new one is there.
- TomSelect's clear button draws its × as a centred SVG (the "⨯" glyph sat off-centre, depending on the font) -
  `_tom-select.scss`, every TomSelect with the clear button.
- The sheet's close button is a 48 px target, its cross 36 px from the screen's edge (was ~26 px, hard to hit).
- Android app: the sheet's foot ignores `env(safe-area-inset-bottom)` (`.puzzle-filters-sheet-android`). The shell's tab
  bar sits under the WebView, so the system navigation bar never covers the page; the tester's screenshots show the
  buttons over a ~48 px empty strip (3-button navigation) and the list above them cut. Inferred: newer Android WebViews
  report the navigation bar as the bottom safe area (the emulator's WebView 133 reports 0, so not reproduced).
  Other bottom bars of the site use the same inset; the shell-side fix (not passing the bottom inset to the WebView)
  is in docs/TODO.md.

