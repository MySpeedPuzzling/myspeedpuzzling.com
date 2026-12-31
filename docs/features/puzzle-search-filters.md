# Puzzle database: filters

Jan's decision of 2026-12-06 (F24, mockups "puzzle-filters.html": option **A + D2**). On a phone the filters used to
take the whole first screen of `/puzzle` - brand, artist, event, my list, ten piece buttons and seven difficulty buttons
came first and the first puzzle started at the bottom edge. In the apps they sat behind an inline `<details>` expander
(R4-9).

## As built

(Since 2026-12-24. The sheet and the chips of F24 became the shared filters of every list: `docs/design-system/filters.md`
has the rules, this part only what is special here.)

One Live Component, `PuzzleSearch` (`src/Component/PuzzleSearch.php`, `templates/components/PuzzleSearch.html.twig`),
rendered only by `puzzles.html.twig`: the search field with the scanner, the row of pills, the count with the sort, the list.

- **Pills** (`getFilterPills()`): Pieces, Brand, Artist, Event, My lists, Difficulty. What is on (`getActiveFilters()`, from the
  normalised criteria, so a dropped value never shows) stands first, one pill per difficulty level. × = `removeFilter(filter,
  value)`, "Clear all" = `clearFilters()`: every filter, never the typed term or the sort.
- **Difficulty is for members**: anybody else has no pill for it, only the locked line in the sheet.
- **Addresses** did not change: `brand`, `artist`, `tag`, `pieces`, `difficultyTiers[]`, `list`, `search`, `sortBy`, `period`
  (`PuzzleSearchTest`, "old addresses").
- **Scanner (F25)**: the shared `barcode_scanner_controller.js` around the field, the global search's gate - members get the
  camera (or the app's reader where the shell advertises `barcode-scanner`) and the code fills the field; anybody else sees the
  padlock and gets `#membersExclusiveModal`. Starting it keeps what is typed: a cancelled scan leaves field and list agreeing.
- **The pickers** (TomSelect) sit in `data-live-ignore`: after each render the controller clears a picker whose `<select>`
  Live emptied, silently, without a second request.
- **Keyboard over the sheet**: a focused picker is scrolled to the top of the sheet's body so its options open above the
  keyboard; where the visual viewport reports the keyboard the sheet stands on top of it and hides its foot (`is-typing`). The
  apps' iOS web view reports nothing and pans to the field itself.
- **Leaving with the sheet open**: disposed at once and the scroll lock released by the controller (Bootstrap 5.2's deferred end
  would hit the disposed instance). `native_page_cache.js` keeps no copy while `.offcanvas-backdrop` is in the page.
- **Installed PWA**: `pwa_lifecycle_controller.js` counts the open sheet as a layer, so pulling it down never reloads the page
  (`PullToRefreshGestureTest::testTheControllerSeesEveryOpenSheet`).
- **Header links**: "What next?", "Brands" (`puzzle_search.links.brands`), "Artists" (`puzzle_search.links.artists`) are the
  buttons of the page's head (`_page_head.html.twig`). `brand_directory.all_brands_link` ("All puzzle brands A–Z") stays for the
  footer and the brand hub.
- **Skeleton** (deferred deep links, `.puzzle-search-skeleton`): the field, the row of pills and the count line at their real
  heights. When it shows, and what a late or failed answer says: DESIGN.md "The Loading Rule".

Tests: `tests/Component/PuzzleSearchTest.php` (pills, count, remove/clear, scanner gate, web vs app sheet, old addresses, the locked line).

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
lent and borrowed puzzles (`_puzzle_library_item.html.twig`), and the hardest / easiest puzzles
(`puzzle/difficulty_ranking.html.twig`: the place on the picture, solo solves; the difficulty for members only).

On phones (below 576 px) the rows and their lines run from one side of the screen to the other, 10 px beside the content; a
narrowed computer window gets 18 px, because half of its scrollbar lies over each side. That is the rule for every list
(DESIGN.md "The Edge to Edge Rule", mixin `list-edge-to-edge` in `assets/styles/_mixins.scss`).

- **`_puzzle_item.html.twig`** (the list around it is `.row.puzzle-rows`): below `lg` a plain row with a line under it - from
  744 px (`$puzzle-rows-two`) two of them beside each other -, from `lg` two columns of white cards, two side by side equally tall (`.puzzle-rows`, the library too). The picture and the name link the puzzle; in the apps the whole row does. The
  picture's link holds the discs (the apps lift a row's links above the stretched name link - the picture alone would cover them). Under the
  name the second name and "Matched: …", behind the brand the code the search found it by, under it the box whose name was found
  ([multi-box](multi-box/README.md) "part 6"), under the facts "Used at N
  competitions". The loading placeholder has the same boxes.

- **`_puzzle_library_item.html.twig`** (the same `.row.puzzle-rows`): the select checkbox over the picture's top left corner, under
  the facts everything the library adds, as it was (estimate, "Solved by …", "My times", Practice, lent / borrowed, offers,
  notes, copies, comment), a club's lending as the card's last row. A visitor's own buttons (heart, "Ask to borrow", remove)
  stand in a column on the right; beside their heart button the picture has only the tick. The heart on the picture
  replaces the Wishlist pill; solved **and** wished for keeps the pill beside the tick. The own best time is on a row
  once: where "My times", Practice or an estimate led by it has it, the facts line shows the usual time.
  Data: `ResolvePuzzleListInsights::forRows()` once per page; a card a stream puts on the page again (lent, wished for,
  removed elsewhere …) is the row a reload would draw: `Services\ResolveReplacedRow` asks the pages' own services for its one puzzle -
  times, estimate, Practice, offers of a Wishlist list, the box to tick, the numbers the sorting reads (`ReplacedRowTest`). A tick on somebody else's list is always the viewer's:
  whether the owner solved it is said only by "Solved by …" to those who may know. Test: `LibraryRowsTest`.
  The filter hides and orders the rows by style: never lean on `:last-child` there.

- **Picture**: at most 84 px wide and high, its own shape, centred in a box 84 px wide so all names start on one line.
  Small white discs hang over the corners of that box: top left the place in a chart, top right the viewer's own mark,
  bottom right the difficulty (`_difficulty_corner.html.twig`, members only, "not rated yet" included).
- **Large letters: two storeys** (2026-12-28), every kind of row on this page: on top the picture and what ends the row (heart, ⋯, time,
  day), under them the name and all other words over the full width, nothing cut. It changes where the list has less than 15 rem
  (`large-letters`, in the apps by the same measure), never at normal letters. The list is what is measured: a new list of such rows
  needs the mixin `puzzle-list`, else its rows stay on one storey. The list is a container only while letters are large
  (`large-letters-container`): in older browsers a container holds the fixed menus inside it.
- **Small rows** (`.puzzle-row-small`, `small` of `_row_picture`): a list of one's own data to look through (My data on a phone). The
  picture 56 px, at most two lines of the name, no marks (`statuses: null`).
- **Compact rows** (`puzzle/_row_compact.html.twig` in a `.puzzle-rows-compact`): a list inside a card (Insights, an event's
  rounds, a competitor's page). `secret: true` without a `puzzle_id`: a tile instead of a picture kept secret, nothing leads to the
  puzzle. The discs on the picture are optional and smaller (20 and 18 px). With `.puzzle-rows-compact-whole` (a round's few puzzles)
  the name is never cut. `messaging/_puzzle.html.twig` is that row for the puzzle people write about: `link: false` over a message
  being written, price - kind - condition below the facts.
  In a link that is already there (a hit of the site search) `in_link: true`: the row brings no link of its own and its picture is
  silent for a screen reader. `query` marks the typed text in the name, `name_language` is the language of a name found in
  another one.
  With `.puzzle-rows-compact-alone` the one puzzle a card is about ("Check your results"): its name is the card's title, 16 px and
  never cut, the facts 14 px, no number. The picture 48 px, the name (at most two lines) with one number at the end of its line and a short note under the number, no lines between the rows, the
  whole row opens the puzzle. The facts below have the full width in a narrow list, pieces and brand first; a fact with
  `wide: true` shows from 576 px only. An estimate line stays a button above the row's link, never inside it.
- **A picture to look at** (`zoom` of `_row_picture`): a tap opens it big in the lightbox instead of the puzzle, the name leads there
  (Puzzles needing improvement).
- **The viewer's mark**: a coral tick on a puzzle they solved (also in a pair, a team or without a time), else a filled heart on
  one they wish for. Always the **viewer's** statuses. The pills Solved and Wishlist say the same, so `.puzzle-row`
  hides them (`data-status` in `puzzle/_badges.html.twig`); a puzzle both solved and wished for shows the tick and keeps
  the Wishlist pill. The other pills stay. The ⋯ menu's actions update the mark by stream
  (`puzzle/_row_mark_stream.html.twig`, class `puzzle-mark-<id>` - every list of the page at once).
- **Text**: the name (500, at most 3 lines, the whole one in `title`), then "**500 pieces** · Brand", then one line of facts with
  our own icons (`own_icon`): the viewer's best solo time in coral ("You 48:20"), else the **usual solo time**
  (`PuzzleOverview::$usualTimeSolo`, rounded: "55 min", "1 h 13", to the second only in the lists of the hardest and
  easiest puzzles, which say above the rows what the two numbers are; nothing when there is only one solo time - that would
  be somebody's own), then how many times it was solved ("2,127×", nothing for 0). The words behind an icon are in
  `title` and for screen readers. A list that counts people says so in words, never with ×.

## Tester fixes (2026-12-10, Android report of 2026-12-09)

- "Show N puzzles" has no loading spinner: it popped in for a moment, pushed the words aside and showed as a thin line.
  The count changes when the new one is there.
- TomSelect's clear button draws its × as a centred SVG (the "⨯" glyph sat off-centre, depending on the font) -
  `_tom-select.scss`, every TomSelect with the clear button.
- The sheet's close button is a 48 px target, its cross 36 px from the screen's edge (was ~26 px, hard to hit).
- Android app: the sheet's foot ignores `env(safe-area-inset-bottom)` (`.filter-sheet--android`). The shell's tab
  bar sits under the WebView, so the system navigation bar never covers the page; the tester's screenshots show the
  buttons over a ~48 px empty strip (3-button navigation) and the list above them cut. Inferred: newer Android WebViews
  report the navigation bar as the bottom safe area (the emulator's WebView 133 reports 0, so not reproduced).
  Other bottom bars of the site use the same inset; the shell-side fix (not passing the bottom inset to the WebView)
  is in docs/TODO.md.

