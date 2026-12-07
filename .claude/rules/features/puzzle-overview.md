---
paths:
  - "src/**/*Popular*"
  - "src/Component/PuzzleSearch.php"
  - "src/Controller/PuzzleSearchItemsController.php"
  - "src/Controller/PuzzlesController.php"
  - "templates/puzzles.html.twig"
  - "templates/components/PuzzleSearch.html.twig"
  - "templates/puzzle/_popular_*"
  - "templates/puzzle/_search_result_items.html.twig"
  - "assets/controllers/popular_*"
  - "assets/controllers/puzzle_load_more_controller.js"
  - "assets/styles/_popular-puzzles.scss"
  - "tests/**/*Popular*"
  - "tests/Controller/PuzzlesPageQueryBudgetTest.php"
  - "docs/features/puzzle-overview/**"
---

# Puzzle database starting view (`/puzzle`)

Loaded when you touch the puzzle list's starting view. Design of record: `docs/features/puzzle-overview/popular-puzzles.md`
(Jan's decisions, ranking rules, secret rule, caching, "UI (as built)"). Filters, search and the card:
`.claude/rules/features/catalogue.md` "Puzzle database filters".

- **Popular now** (PR 1, 2026-12-07): with no term and no filter `PuzzleSearch` opens on the strips **Trending**, then
  **At events this week**, then "Popular" with the switch **This week | This month | All time** (10 rows + "Show more"
  20 at a time from the cached top 100, then "Browse all puzzles" → All time), then the catalogue-browse section (Jan
  2026-12-07: Rising renamed Trending and put on top; New in the catalogue and Most wanted removed, not useful).
  All time = the most-solved list, on the starting view under the hard rule below
  (`initial_puzzles_v7` built by `PopularPuzzles::computeAllTime()`, its "Show more" = `SearchPuzzle` `startingView`,
  the thin fallback too). Search, filters and their results are unchanged (site-wide search rule). No sort control on
  week / month. Trending never shows one of the **default view's** first 10 rows (the week or its thin fallback),
  whichever window is shown - the strips are the same in every window (32 stored for it). A row with an event chip has
  no "Used at N competitions"; the chip shows the event's shortcut (full name in `title`).
- **One ranking definition** `PopularPuzzles` (`GetPopularPuzzles` SQL): distinct players whose result was entered AND
  solved in the window, ≥ 3 players, top 100 per window, chip event > trending (≥ 10 players, ≥ 3 × its usual week;
  "New this week" with nobody before) > new. Payloads `popular_puzzles_cache` (`popular_puzzles_v2_week|month` hold
  the chip enum, `popular_strips_v2`), overwritten every 10 minutes by `myspeedpuzzling:refresh-popular-puzzles`
  (`RefreshPopularPuzzles`), a miss computes on the request. Thin fallback: under 10 rows (`THIN_BELOW`) the default view
  opens on the next wider window; the switch marks the window **shown** (`PopularPuzzlesView::$window`); a picked empty
  window says so in one line and offers the next.
- **Secret puzzles never appear** (unapproved, `hide_until` / `hide_image_until` ahead, any hidden round row):
  `PopularPuzzleVisibility::sqlVisible()` in every statement + the read-time guard on every server render (one statement
  over the cached puzzle ids, one over the events and the cached tags - `GetTags::sqlNotOnlyOfDrafts()`). Not re-rendered
  = what that viewer already saw: strips kept across a switch, the apps' kept copy, a guest page in a shared cache
  (60 s). Every new surface of this view goes into `PopularPuzzlesSecretTest`
  (it renders `/en/puzzle` anonymous and signed in, every window, every "Show more" page).
- **`period` LiveProp** (`null|string`, `url: true`): normalised in `normalizeState()` - unknown, `week`, or any term/filter
  = null (Live drops null from the URL); `changePeriod` action. `puzzles.html.twig` defers the component only for query
  keys other than `period` - keep it so. The switch (`puzzle/_popular_switch.html.twig`, per platform: iOS segmented,
  Android M3 filter chips, web button group) is links + `popular_period_controller.js` (marks the choice, runs the action
  under `data-msp-quiet-render` - no spinner, no blip). `data-msp-quiet-render` hides `[data-loading]` on the web too.
- **Rows**: `_puzzle_item.html.twig` with `popular_entry` ("N puzzlers", the chip on its own line `.popular-row-chip`,
  `puzzle/_popular_chip.html.twig`); ids `puzzle-list-item-<puzzleId>`; Trending cards `popular-trending-<puzzleId>`,
  event cards `popular-event-<kind>-<id>` (`RefreshedPageRowIdsTest`). Strips are `data-live-ignore` (a switch never
  re-renders them; the page does) inside always-rendered wrappers `#puzzle-search-strips-on|off` (Trending) then
  `#puzzle-search-events-strip-on|off`, above `#puzzle-search-popular-head`: the library never removes a live-ignore
  element, a changed wrapper id makes it replace the content (a filter drops the strips) - pinned by
  `PuzzlesPopularViewTest::testTheViewsKeepTheIdsTheirMorphNeeds`. **The strips sit above the list - nothing in them may
  change height after the first paint**: rendered with the page, picture boxes sized, `.popular-strip-head` as tall as
  its previous/next buttons; Trending's first 4 pictures eager, the first with `fetchpriority=high`; the rows under the
  strips lazy (`position_offset` 999).
- **"Show more"**: `puzzle_search_items?period=week|month&offset=N` serves the popular list only while the criteria are
  default; its last page sends `endHtml` ("Browse all puzzles"). `puzzle_load_more_controller.js` marks appended rows
  `data-msp-appended` and removes them on the component's `render:started` - the library keeps a script-added element
  unmorphed when the new HTML has one with its id (stale rows after a switch or a filter). Keep the result wrappers' ids
  (`puzzle-search-results`, `puzzle-search-count`, `puzzle-search-popular-*`). A fetched row whose id the grid holds
  already is skipped (the guard leaving a puzzle out shifts the pages). All time's next pages (`offset=N`, default
  criteria) use `startingView`. Pins: `PuzzleLoadMoreScriptTest`.
- **Budget**: warm, every window costs 2 statements for a guest and 8 signed in (`PuzzlesPageQueryBudgetTest`); nothing
  ranks per request. The starting view's count is its own entry (`puzzle_starting_count_v1`) - week and month never
  compute All time's list; the refresh writes all five entries. Guest HTML is shared-cacheable 60 s (`AnonymousCacheHeadersSubscriber`).
- Tests: `PuzzlesPopularViewTest` (switch, URL, filters ignore the window, defer rule, Show more, fallback, the viewer's
  data, platforms, strip order, Trending skips the first rows, sort hidden, chip shortcut), `PopularPuzzlesSecretTest` (every case on every
  surface incl. All time with `puzzle_statistics` seeded, the computed payloads alone, the thin fallback, tags of an event
  turned draft), `DraftCanaryTest::testThePuzzleDatabaseStartingViewNamesNoDraftEvent`, `PopularPuzzlesRankingTest` +
  `RefreshPopularPuzzlesHandlerTest`; seeding `PopularPuzzlesSeeding` (`quietFixtures()`, `seedPopularWeek()` - 14
  rows so Trending keeps 4 after the first 10, `seedAllTimeSolvedCount()`, clear the cache first and last).
- Open (PR 2): "From your favourite puzzlers" strip, "Popular this week" sort for filtered views.
