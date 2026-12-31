---
paths:
  - "src/**/*Popular*"
  - "src/Component/PuzzleSearch.php"
  - "src/Controller/PuzzleSearchItemsController.php"
  - "src/Controller/PuzzlesController.php"
  - "templates/puzzles.html.twig"
  - "templates/components/PuzzleSearch.html.twig"
  - "templates/puzzle/_popular_*"
  - "templates/puzzle/_row_*"
  - "templates/_puzzle_item.html.twig"
  - "templates/_puzzle_library_item.html.twig"
  - "assets/styles/_puzzle-row.scss"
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

- **The tab's places** (`_shortcuts.html.twig`, `docs/design-system/shortcuts.md`): one sliding row under the title in the apps and
  wherever the computer's top bar does not stand; there the head has its three buttons instead. `ShortcutsTest`
- **One `PuzzleSearch` tag with its own id** (`puzzle-search`), deferred or not: the apps' refresh after Back finds the list by its
  id, and two tags in an `{% if %}` on the address have two (`docs/features/mobile-apps/native-chrome.md`). Deferred only on a new
  visit with a filter: on Back (`X-Kept-Rows`) the rows come with the page, or its old place is not there yet (`PuzzlesController`)
- **Popular now** (PR 1, 2026-12-07): with no term and no filter `PuzzleSearch` opens on the strips **Trending**, then
  **At events this week**, then "Popular" with the switch **This week | This month | All time** (10 rows + "Show more"
  20 at a time from the cached top 100, then "Browse all puzzles" → All time), then the catalogue-browse section -
  **guests only** (`PuzzlesController`, Jan 2026-12-08; `CatalogueCrossLinksTest`) (Jan 2026-12-07: Rising renamed Trending and put on top; New in the catalogue and Most wanted removed, not useful).
  All time = the most-solved list, on the starting view under the hard rule below
  (`initial_puzzles_v8` built by `PopularPuzzles::computeAllTime()`, its "Show more" = `SearchPuzzle` `startingView`,
  the thin fallback too). Search, filters and their results are unchanged (site-wide search rule). No sort control on
  week / month. Trending never shows one of the **default view's** first 10 rows (the week or its thin fallback),
  whichever window is shown - the strips are the same in every window (32 stored for it). A row with an event chip has
  no "Used at N competitions"; the chip shows the event's shortcut (full name in `title`).
- **One ranking definition** `PopularPuzzles` (`GetPopularPuzzles` SQL): distinct players whose result was entered AND
  solved in the window, ≥ 3 players, top 100 per window, chip event > trending (≥ 10 players, ≥ 3 × its usual week;
  "New this week" with nobody before) > new. **Events count only where they took place in the window**
  (`sqlTookPlaceInWindow()`, doc "Events that took place in the window", Jan 2026-12-11): a dated event (its dates + rounds'
  local days, ±1 day) must overlap it; an undated one / a series-level pick keeps a puzzle only while more players
  solved it there (undated rows) in the window than before; an event card's puzzle needs ≥ 2 players (`EVENT_PUZZLE_MIN_PLAYERS`). Payloads `popular_puzzles_cache` (`popular_puzzles_v4_week|month` hold
  the chip enum and the previous window's places, `popular_strips_v4` Trending's baseline + the events' logo, place,
  day, online - bump the key whenever a payload's shape changes): 2 h lifetime, refreshed every 10 min by cron (lily.srv
  `5-59/10`, `myspeedpuzzling:refresh-popular-puzzles` → `RefreshPopularPuzzles`, overwrites in place), a request never
  computes unless the cache is empty (then `CacheInterface::get()`'s lock, one computation) - `LIFETIME_SECONDS`. Thin fallback: under 10 rows (`THIN_BELOW`) the default view
  opens on the next wider window; the switch marks the window **shown** (`PopularPuzzlesView::$window`); a picked empty
  window says so in one line and offers the next.
- **Secret puzzles never appear** (unapproved, `hide_until` / `hide_image_until` ahead, any hidden round row):
  `PopularPuzzleVisibility::sqlVisible()` in every statement + the read-time guard on every server render (one statement
  over the cached puzzle ids, one over the events and the cached tags - `GetTags::sqlMayBeNamed()`). Not re-rendered
  = what that viewer already saw: strips kept across a switch, the apps' kept copy, a guest page in a shared cache
  (60 s). Every new surface of this view goes into `PopularPuzzlesSecretTest`
  (it renders `/en/puzzle` anonymous and signed in, every window, every "Show more" page).
- **`period` LiveProp** (`null|string`, `url: true`): normalised in `normalizeState()` - unknown, `week`, or any term/filter
  = null (Live drops null from the URL); `changePeriod` action. `puzzles.html.twig` defers the component only for query
  keys other than `period` - keep it so. The switch (`puzzle/_popular_switch.html.twig`, the shared
  `_seg_switch.html.twig`) is links + `popular_period_controller.js` (marks the choice, runs the action
  under `data-msp-quiet-render` - no spinner, no blip). `data-msp-quiet-render` hides `[data-loading]` on the web too.
- **"Remember my filters"** (`RemembersFilters`, `docs/design-system/filters.md`): the window is kept like an order; its tap marks the quiet render `tapped`, or nobody
  would write it down. The filters come with the page's request, so the component then loads at once instead of deferring.
- **Look: direction A · Chart** (Jan 2026-12-07, doc "Visual direction A"): chart rows `puzzle/_popular_row.html.twig`
  for week, month and All time on the starting view (`_search_result_items` `starting_view: true` + `rank_offset`, from
  the component and both `puzzle_search_items` branches; search/filter results keep `_puzzle_item.html.twig`): the shared
  puzzle row (`.puzzle-row`, below) with the place and its movement in one pill on the picture
  ("3 ▲ 2", All time the place alone; must end before the tick disc - measured, doc "Rank movement"); facts on week
  and month = time, "N puzzlers" in words (people, never "×"); one chip; movement = `PopularMove` (against the previous window
  of the same length, ranked in the refresh under today's visibility rule, `.lb-move-*` look); All time = time + "N×",
  no movement; a borderless ⋯ on the name's line (Android ⋮); the whole row opens the
  puzzle (stretched name link; brand, chip, menu above). In an app with `link-menu` the name link carries
  `data-native-link-menu-actions` (the ⋯ menu's Add solving + Stopwatch) - a long press offers them natively. On the desktop web the list sits in one white card with the homepage's shadow. Trending tiles:
  square grey picture boxes as in recent activity (124/128/132 px web/iOS/Android), reason line ("N puzzlers · new" / "N · usually
  M a week", `usualWeek()`); event cards: logo or initials, Online / Series / "City · day", 3 covers, whole card links
  the event. Platform looks branch in Twig (`popular-rows-ios|android|web`, `popular-strip-ios|android|web`), never by
  a user-agent class in CSS.
- **A puzzle in a list ("Facts with icons", Jan 2026-12-23; `docs/features/puzzle-search-filters.md` "A puzzle in a list")**:
  `.puzzle-row` (`_puzzle-row.scss`) + the partials `puzzle/_row_picture` (84 px, discs on the corners: place, mark,
  difficulty for members), `_row_mark` (the **viewer's** tick, else heart, never the list owner's), `_row_facts` (own time in coral, else the usual solo
  time, then "N×"). A list keeps its own wrapper, links and menu. Used by the rows here
  and `_puzzle_item.html.twig` in `.row.puzzle-rows` (search, brand, pieces, artist, event: plain rows, two beside each other from 744 px, cards from `lg`). The mark says Solved / Wishlist, so the styles hide those pills
  by `data-status` (`puzzle/_badges`; both = tick + Wishlist pill). An action that changes statuses sends
  `puzzle/_row_mark_stream.html.twig` beside the badges. Scope a change of `.diff-corner` to `.puzzle-row` - the feed and
  the marketplace share it.
- **The library's cards are rows too** (`_puzzle_library_item.html.twig`): facts from `ResolvePuzzleListInsights::forRows()`, one call
  per page (viewer's best times + statuses); a card replaced by a stream gets all its page would give it from `ResolveReplacedRow` (`replaced_row()`):
  **what a page newly gives its rows goes in there too** (`ReplacedRowTest` compares the two). It is for one row: a page
  passes `forRows()` once, never a loop over it. `puzzle_statuses` there is the owner's: the mark takes `viewer_statuses`. The own
  best time once per row (My times / Practice / an estimate led by it win). `LibraryRowsTest`.
- **Rows**: ids `puzzle-list-item-<puzzleId>` (statuses span `puzzle-badges-<id>` = the streams' target); Trending cards `popular-trending-<puzzleId>`,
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
  data, platforms, strip order, Trending skips the first rows, sort hidden, chip shortcut, places + movement + menu,
  reason line, event card), `PopularPuzzlesSecretTest` (every case on every
  surface incl. All time with `puzzle_statistics` seeded, the computed payloads alone, the thin fallback, tags of an event
  turned draft, a puzzle secret now in the previous week's ranking), `DraftCanaryTest::testThePuzzleDatabaseStartingViewNamesNoDraftEvent`
  (also the card's place and logo, draft and unapproved), `HtmlEscapingCanaryTest::testPuzzleDatabaseStartingView`,
  `PopularCardsTest` (usual week, movement, initials), `PopularPuzzlesRankingTest` +
  `RefreshPopularPuzzlesHandlerTest`; seeding `PopularPuzzlesSeeding` (`quietFixtures()`, `seedPopularWeek()` - 14
  rows so Trending keeps 4 after the first 10, `seedAllTimeSolvedCount()`, clear the cache first and last).
- Open (PR 2): "From your favourite puzzlers" strip, "Popular this week" sort for filtered views.
