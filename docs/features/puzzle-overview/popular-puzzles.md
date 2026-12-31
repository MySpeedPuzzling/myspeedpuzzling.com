# Puzzle database: popular now (default view of `/puzzle`)

Design of record and delivery plan. Proposal with production numbers and mockups:
https://claude.ai/artifact/FmxVh4AsrTMNpbDvzitmi4 (2026-12-07).

## Why

`/puzzle` opens on the all-time most solved list, which barely changes. Production, 2026-12-07 (read-only): 9-11 of the
weekly top 20 (by players) change every week, only 8 of this week's top 20 are in the all-time top 20, and the weekly
list surfaces puzzles from competitions and online series (Kites at Dusk: #1 this week, #1,662 all time, 39 of its 43
players through the Euro Jigsaw Jam online series).

## Jan's decisions (2026-12-07)

1. Scope C: popular list + one "why" chip per row + "At events this week" strip + strips Rising, New in the catalogue,
   Most wanted, From your favourite puzzlers + "Popular this week" as a sort for filtered/search views. *(Later the same
   day: New in the catalogue and Most wanted removed, Rising renamed Trending - "Strips and order" below.)*
2. Default window 7 days rolling. Switch: **This week | This month | All time** ("All time" = today's list, unchanged).
3. No "Today" tab.
4. Count **distinct players**.
5. The home page (`MostSolvedPuzzles`, hub) stays as is - the hub gets its own rework later. **2026-12-08:** that rework
   started (Home feed + Community, `docs/features/home-feed/`): Phase 1 removed Most solved from Home - this Popular
   chart covers it.
6. Layout: search + filters (unchanged) → "At events this week" strip → Popular list, **10 rows first + "Show more"** →
   the other strips → the existing catalogue-browse section. *(Changed the same day: the strips on top - "Strips and
   order" below.)*
7. No feature flag - straight to everyone; a revert is the rollback.
8. Refresh often (every 10 minutes), never tell the user how often - no "refreshed every…" caption.
9. **Secret, hidden-until and unreleased puzzles must NEVER appear anywhere in this feature** - covered by tests (below).
10. Performance is critical: the first load must stay fast; measure the cold cache too. Clean UI and UX.

Search, filters and their results behave exactly as today. Only the starting view (no search term, no filter) changes.

### Fix round decisions (2026-12-07, after the code review, the secret audit and the browser check)

- **All time on the starting view follows the hard rule too** (the audit proved it listed secret puzzles): its first
  page (`initial_puzzles_v8`, built by `PopularPuzzles` with `SearchPuzzle` `startingView: true` =
  `PopularPuzzleVisibility::sqlVisible()`), its "Show more" pages (`puzzle_search_items` with default criteria) and the
  thin-window fallback; the cached ids are re-checked on every render with the same guard as the popular lists. A
  search or a filter keeps the site-wide search rule (`hide_until` only) - out of scope.
- **Tags are re-checked at read time**: a row's "Used at N competitions" (`title` names the tags) comes from the cached
  payloads, so the guard re-checks every cached tag with the rule it was loaded by (`GetTags::sqlMayBeNamed()` - a
  tag of an event that is not public is not named) - popular lists and All time's first page.
- **The starting view's count is cached apart** (`puzzle_starting_count_v1`, the same rule): week and month never
  compute All time's list.
- **"Show more" never repeats a row**: the guard leaving a puzzle out shifts the next pages, so the client skips a
  fetched row whose id the grid holds already.
- **UI**: no sort control on a popular window (week / month; All time, search and filters keep it); the strips repeat
  nothing the list shows first (now: Trending skips the default view's first 10 rows - "Strips and order"); a row with an
  event chip has no "Used at N competitions" line; the event chip shows the event's shortcut when it has one (full name
  in `title`).
- **Words**: es "N puzzleros", fr "N puzzleurs" (the site's words; fr uses `%count%` in both forms - French's
  singular covers 0 and 1).

### Strips and order (Jan 2026-12-07, after the browser check)

- **Most wanted and New in the catalogue removed, not useful; Rising kept** - their queries, cached fields,
  templates and words are gone (`popular_strips_v2`). The chips "New" (approved inside the window, from the ranking rows)
  and "New this week" (from the trending query) never depended on them and stay.
- **Rising renamed Trending, on top; events strip second; Popular list last.** The rule is unchanged (≥ 10 players and
  ≥ 3 × the puzzle's usual weekly number). Words: en "Trending", cs "Trendy", de "Im Trend", es "Tendencia", fr
  "Tendances" (the row chip "Tendance"), ja "トレンド" - the strip title and the row chip. Internal names follow
  (`PopularChipKind::Trending`, `GetPopularPuzzles::trending()`, `data-popular-chip="trending"`, `popular_puzzles.*.trending`;
  the enum case is in the cached rankings, so `popular_puzzles_v2_week|month`).
- **Trending never shows a puzzle among the first 10 rows of the default view** (the week, or its thin-window fallback),
  whichever window is shown: the strips are the same in every window (a switch keeps them), so a page opened on
  `?period=month` shows the same Trending cards as a switch to it. One read-time guard covers the week, the picked window
  and the strips (still 2 statements). 32 Trending cards are stored so 12 remain after the skip and the guard.

### Visual direction A · Chart (Jan 2026-12-07)

**Jan 2026-12-07: visual direction A, ladder-style movement, pictures in their own shape like recent times, all three
data extras, advent days not collapsed.** Clean, compact, minimal (on a phone at least). Design of record: the canvas
"A · Chart" (web 375, desktop 1280, iOS, Android artboards).

- **Rows** (`puzzle/_popular_row.html.twig`, week, month **and** All time on the starting view; search and filter
  results keep `_puzzle_item.html.twig`): place (13 px, grey, tabular) + the movement under it, the cover at its own
  shape, the name (2 lines; 1 on a desktop), "Brand · N pieces" (muted; the brand links its hub, quietly), "N puzzlers"
  (bold; All time: the completed count) + the one chip (+ "Used at N competitions" when the chip names no event, cut with
  …), the viewer's best time, the statuses (`puzzle-badges-<id>`, only when some), and a quiet ⋯ menu (Android ⋮ 48 dp)
  with the card's actions. The whole row opens the puzzle (the name's link stretched over it; the brand, the chip and
  the menu above). Top 3 not styled apart. Desktop: two columns, "N puzzlers" in its own right column.
- **Rank movement** (the extra 1): against the previous window of the same length - the week against the 7 days before
  it, the month against the 30 days before - ranked in the 10-minute refresh by the same statement
  (`GetPopularPuzzles::ranking()` with `:now` = the window's start, counted as it was then) **under today's visibility
  rule** (`visibleAt` = now: a puzzle secret now ranks for nobody there either), top 100. Stored as
  `PopularRankingPayload::$previousRanks` (only the ranking's own puzzles), turned into `PopularMove` per row
  (`PopularPuzzle::$rank` = the place shown after the read-time guard). Ladder look (`puzzle/_popular_move.html.twig`
  reusing `.lb-move-up|down|new`): ▲ N green, ▼ N quiet grey (a player's lost rating is red, a puzzle's place is not a rating), "New" violet (not in the previous top 100), nothing for the
  same place; a sentence for screen readers (`popular_puzzles.move.week|month.*`). **All time: no movement** (no
  earlier list is kept; the most-solved order barely moves in a week).
  Since 2026-12-23 it stands behind the place in the pill on the picture (`puzzle/_row_picture` `move`). The pill must end
  before the tick or heart disc on the other corner: 72 px from its left edge. Measured in all languages, the widest are
  "88 Nuevo" 67 px and "100 Nuevo" 69 px (place 100 has less padding, `.puzzle-row-place-long`); French says "Nouv."
  because "Nouveau" touched the disc at place 1 (the sentence for screen readers has the whole word). A new language or
  another word for `popular_puzzles.move.new`: measure again.
- **Pictures at their own shape everywhere on this view** (rows, Trending, event covers): `lazy_puzzle_image(...,
  shaped: true)` sizes the wrapper - and its grey placeholder - to the picture's computed box (`lazy-img-shaped`, the
  picture fills it, rounded corners clip it); without a ratio it stays the square. Row covers through
  `_puzzle_row_image.html.twig` `shaped: true` (80 px, scaled ×0.9 = 72 px below 380 px with `zoom`, never squeezed
  into the square). No shadows, no gradient washes.
- **Section heads**: h2 19 px / 600 (22 px from `lg`); a muted subtitle beside Trending ("Taking off compared with a
  usual week") and the events ("Where puzzlers met") on a desktop only.
- **Trending tiles** (the extra 2): picture bottom-aligned in a row as tall as the tile is wide (names line up), name (2
  lines), brand, the green reason - "N puzzlers · new" (nobody in the 4 weeks before) or "N · usually M a week", M =
  the 4 weeks before / 4 rounded, "usually under 1 a week" below 4 in those weeks (`PopularStripPuzzle::usualWeek()`,
  `before` in `popular_strips_v4`). Tile width: web 124, iOS 128, Android 132 (M3 carousel corners 28 dp; widened 2026-12-08). Advent days
  stay separate tiles.
- **Event cards** (the extra 3): the logo (`logo|thumbnail('puzzle_small')`, 40 px rounded square) or the name's
  initials on a soft coral square (`PopularEvent::initials()`), the name (2 lines), one meta line - Online / Online
  series / Series / "City · 5 Dec" of a one-time event (`events_date('MMMd')`) - up to 3 covers at their own shape
  (64 px, 72 on a desktop), "N puzzlers this week ›"; the whole card opens the event. Logo, location, first day and
  online ride in `popular_strips_v4` (the secret and draft rules unchanged). iOS: filled cards (#f2f2f7, 16 px corners);
  Android: outlined, 12 dp corners, round logo.
- **Heights at 375 px** (preview data, guest): "Popular" at 787 px (was 717 - the strips grew by the reason line and
  the event card's meta + covers), the 10th row ends at 1,723 px (was 2,185); 360 px: 787 / 1,742. Signed in with a
  status on every one of the 10 rows (the worst case - a 4th line of compact badges): 1,948 px. CLS: 0.0004 (375) /
  0.0003 (1280) with warm caches; 0.003-0.009 of this view on a cold first load (text of the strips while fonts settle).
  A cold first load in the measuring iframe also shows a 0.35 shift of the site header (`main-content` + navbar) on
  every page - `/en/recent-activity` the same - not this view's.

### Polish after launch (Jan 2026-12-08)

- **Signed-in players see no catalogue block under the list** (the database in numbers, "By brand", "By size"):
  `PuzzlesController` loads it for guests only (`catalogue` null otherwise) - guests and crawlers keep the links
  (`CatalogueCrossLinksTest`).
- **Trending pictures in a square grey box**, the picture centred in it, as in the rows of recent activity
  (`lazy_puzzle_image`'s own wrapper and its #e9ecef placeholder, no longer `shaped`); tiles a bit wider: web 124,
  iOS 128, Android 132 (the helper's `lazy-img-100` cap is lifted for this box).
- **Event cards and, on a desktop web page, the Popular list are the site's white card (`white-card`)**; the events
  scroller leaves room for the shadow. iOS and Android event cards are white with the same lift (no grey fill, no
  outline).
- **The row's ⋯ is a small outlined button** (until 2026-12-23, "Facts with icons"; coral, like the puzzle cards' actions menu; Android: a round M3 outlined
  icon button in its 48 dp target). **"Show more" is the shared end of a list** (`_show_more.html.twig`, DESIGN.md "The Show More Rule").

### Facts with icons (Jan 2026-12-23)

The rows took the look every puzzle in a list gets (`docs/features/puzzle-search-filters.md` "A puzzle in a list"). It replaces the row
described under "Visual direction A" and the outlined ⋯ above; ranking, movement, chips and the ids stay.

- **The place and its change are one small white pill on the picture's top left corner** ("3 ▲ 2", "12 ▼ 14", "1 New"; the
  same place and All time: the number alone) - no column of its own, the names start further left. Behind "121 puzzlers" the
  arrow read as "three more puzzlers" (Jan 2026-12-23). Top right the viewer's tick or heart, bottom right the difficulty (members only).
- **Under the name**: "500 pieces · Brand", then one line of facts. Week and month: the viewer's best solo time or the
  usual one, "N puzzlers" **in words** (they count people, not solves), the chip.
  All time: the time and the completed count, "2,127×".
- **The ⋯ has no border** and stands on the name's line (44 px target; Android ⋮ 48).
- Lines go from edge to edge of the list on every platform (iOS had them inset to the name). On a computer the rows
  stay in their one white card, two columns, two rows side by side end on one line.
- "Used at N competitions" stays on a computer only.

## Ranking rules (one definition, `PopularPuzzles`)

A result counts when it is: finished (`CountsAsSolve`), not suspicious, **entered** in the window (`tracked_at >= since`)
**and solved** in it (`COALESCE(finished_at, tracked_at) >= date_trunc('day', since)` - a finish date entered as a day
only compares as a date). About 16 % of a week's results are late entries; they must not make a puzzle look popular now.

- Score = distinct players: `COUNT(DISTINCT player_id) + COUNT(*) FILTER (WHERE player_id IS NULL)` (an imported result
  without a player counts as one).
- Minimum 3 players. Ties: results desc, then puzzle id (stable pages). Keep the top 100 per window.
- Windows: `week` = 7 days, `month` = 30 days. `all-time` is the most-solved list as before, but on the starting view
  under the hard rule below (`initial_puzzles_v8`, see "Fix round decisions").
- **Thin window fallback:** the default view opens on `week`; if the week has fewer than 10 ranked puzzles (sandbox,
  local DB, tests, a quiet week) it opens on `month`, and below 10 there on `all-time`. The switch shows the window
  actually shown. An explicitly chosen window shows what it has (an empty week says so in one line and offers This month).

### Why chip (at most one per row; priority event > trending > new)
- **Event:** the event or series (series pick: `COALESCE(c.series_id, pst.competition_series_id)`) that at least 5
  players AND at least a third of the puzzle's players in the window came through. Only publicly visible events/series
  (`IsCompetitionPubliclyVisible`, `IsSeriesPubliclyVisible`), and only results of an event that took place in the window
  ("Events that took place in the window" below). Text = the event/series name, linked to its page.
- **Trending** (week only; "Rising" until 2026-12-07): players this week ≥ 10 and ≥ 3 × the weekly average of the 4
  weeks before (`players / ((prev28 + 4) / 4.0)` style smoothing so 0 → 0 is not infinite). Text "New this week" when
  prev = 0, else "Trending".
- **New:** the puzzle was approved (`COALESCE(approved_at, added_at)`) inside the window.

## Strips (computed with the week ranking, same cron)

| Strip | Rule | Size |
|---|---|---|
In page order, on top of the starting view:

| Strip | Rule | Size |
|---|---|---|
| Trending | trending rule above, ordered by lift; identical (brand, name) collapsed to one (advent calendars); never one of the default view's first 10 rows | ≤ 12 |
| At events this week | events/series that **took place this week** (below) with ≥ 5 counted players over the puzzles they used, ordered by players; each with its puzzles of ≥ 2 players there (≤ 3 shown, 8 stored) | ≤ 6 events |
| From your favourite puzzlers (PR 2) | signed-in only: puzzles the viewer's favourite puzzlers solved in the last 7 days (count rule above), by how many favourites | ≤ 12 |

Removed 2026-12-07 (Jan: not useful): New in the catalogue, Most wanted.

### Events that took place in the window (Jan 2026-12-11)

"At events this week" means the events that happened this week and the puzzles they used - never a past event because
somebody logs it now: a late entry left at today's date, or new players backfilling a championship of last year. A
tester saw an undated online listing and a series show a third puzzle each that they had used weeks before (one result
each, logged with today's date). Production, last 12 weeks: backfills of dated past events (world championships of earlier
years, a national championship from 2023, one player logging nine puzzles of a year-old marathon) and a dozen old
puzzles of undated events with 3-12 players each (a championship's puzzles the week after it).

One rule, `GetPopularPuzzles::sqlTookPlaceInWindow()`, over the counted results of the window - the strip and the
event chip alike:

1. **The event has a day span** - the competition of the result (an explicit link, or a series pick's matched edition):
   its dates and its rounds' local days, the span of the series matching rule (`SeriesEditionMatch::sqlRoundLocalDay()`).
   The result counts only when the span, widened by one day each side, overlaps the window's days. A past event never
   comes back, however many players log it now.
2. **No span** - an undated listing without rounds, a series-level pick (most online series' results): the puzzle counts
   for that event only when more players solved it there in the window than before it (solved before the window's
   first day) - like against like: both sides count players of the event's undated rows, never a dated edition's
   results (those are judged by its own days). An event's puzzle of weeks ago stays out; a new one is in from its
   first result.
3. **A puzzle on an event's card needs ≥ 2 players there** (`EVENT_PUZZLE_MIN_PLAYERS`) - one stray result is never a
   cover; the card's "N puzzlers this week" and the event's 5-player bar count only the puzzles kept, so an event left
   with none drops off.

Known effect (Jan accepted): a one-day competition that players keep tagging weekly instead of its series' editions
drops out - fixed in the data (make it a series, pick the edition), never by an exception.

A puzzle strip with fewer than 4 items is not shown. "From your favourite puzzlers" is per viewer: favourites the viewer may not
see are skipped (`HiddenPlayers` both ways, `PrivateProfileAccess`); it shows a count ("2 of your favourites"), no names.

## Secret puzzles - the hard rule

A puzzle is **never** shown by this feature (list, chip, strip, events strip, load more, favourites, any JSON) when:
`puzzle.approved = false`, or `hide_until > now`, or `hide_image_until > now` (unreleased / embargoed, secret competition
puzzles, unboxed rounds, Ravensburger Puzzle Month placeholders - `SecretPuzzleHides` keeps both columns in sync for
round rows that hide a puzzle everywhere), **or any competition round row of it is still hidden** - name or picture
(`RoundPuzzleReveal::sqlHidden()` / `sqlImageHidden()` over `competition_round_puzzle` + `competition_round`): a round's
own secret (`hideUntilRoundStarts` without `hidesEverywhere`) leaves the columns alone, and naming such a puzzle next to
its event would reveal the round. Not "image hidden" - **the whole puzzle is left out**. One SQL helper
(`PopularPuzzleVisibility::sqlVisible(puzzleAlias, nowParameter)`) carries the rule for every statement and the guard.

The filtered/search "Popular this week" sort keeps today's result set and count (search rules unchanged); a puzzle failing
the rule above simply has **no score** there (sorted with the unscored ones), re-checked at read time.

Enforced twice:
1. At compute time in every statement (`WHERE` on the three columns, `:now` from `ClockInterface`).
2. **At read time on every request**: the cached payload is filtered by one cheap statement over its ids
   (`SELECT id FROM puzzle WHERE id = ANY(:ids) AND <visible now>`), and event/series ids likewise through the public
   visibility rules, and the cached tags by the rule they were loaded by. The guard runs on **every server render** (the
   page, a Live re-render, every "Show more" answer), so a puzzle made secret (or an event turned back into a draft)
   after the cache was built is gone from the next render, not 10 minutes later. What is not re-rendered keeps what the
   viewer already saw: the strips are kept across a window switch (`data-live-ignore`), the apps' kept copy of the page
   shows what it showed, and a guest's page may be kept by a shared cache up to 60 s (`AnonymousCacheHeadersSubscriber`)
   - never anything that viewer had not seen.

Tests (must exist before merge, in one file `tests/PopularPuzzlesSecretTest.php` or similar): fixture puzzles - one per
case (hide_until ahead, hide_image_until ahead, unapproved, a round puzzle before its reveal) - each with ≥ 5 players'
counted results in the window, so they would otherwise rank high. Assert none of them (by name AND by id) appears in:
the ranking, every strip, chips, the events strip, the rendered `/en/puzzle` HTML (anonymous and signed in), the
load-more answer, the filtered "Popular this week" sort, the favourites strip. Plus the late case: warm the cache, then
set `hide_until` ahead, render again → absent. Register new routes taking a puzzle id in `SecretPuzzleRoutesTest` /
`SecretPuzzleRouteCanaryTest`. New surfaces also go into `DraftCanaryTest` (event chips/strip), `SeriesPickCanaryTest`,
`TrackerlessTimeCanaryTest`, and for the favourites strip `BlocklistCanaryTest` + `PrivateProfileCanaryTest`.

## Caching and performance

- One shared app-cache entry per payload (Redis `cache.app`, keys versioned: `popular_puzzles_v4_week`,
  `popular_puzzles_v4_month` (v3: the previous window's places), `popular_strips_v4` (v3: Trending's baseline, the
  events' logo, place, day, online), All time's first page `initial_puzzles_v8`, the starting view's count
  `puzzle_starting_count_v1`; the last bump: each puzzle's usual solo time, `PuzzleOverview::$usualTimeSolo`), **fully
  hydrated** (rows, tags, offer
  counts, difficulty data, chip data) so the warm page costs the same statements as today plus the read-time visibility
  guard (1-2 PK statements). **2 h lifetime, refreshed every 10 min by cron (lily.srv `5-59/10`), a request never
  computes unless the cache is empty** (Jan 2026-12-07: was 30 minutes - a skipped cron run must never make a visitor
  compute; the cron's Sentry monitor alerts long before 2 h run out). One constant, `PopularPuzzles::LIFETIME_SECONDS`.
- Refreshed every 10 minutes by `myspeedpuzzling:refresh-popular-puzzles` (console command → message
  `RefreshPopularPuzzles` → handler recomputes and overwrites the entries; prints the time per payload). Cron row in
  `~/www/lily.srv/apps/myspeedpuzzling/cron.d` like `recalculate-community-stats` (an offset minute, e.g. `5-59/10`).
- A miss (cold Redis, first deploy) computes on the request through `CacheInterface::get()` (its lock keeps a burst to
  one computation). That cold path is measured and must stay acceptable (target: whole cold render < 500 ms on
  production data; warm default view not slower than today).
- Favourites strip (PR 2): per viewer, lazy-loaded (`loading="lazy"` component) so it never slows the first paint; the
  player side (blocks, private profiles, removed favourites) is checked on every request, never cached; at most a cached
  candidate list of puzzle ids, filtered by the read-time guard.
- The refresh handler **overwrites** the entries in place (compute, then `get()` with beta `INF` or a `save()`), never
  deletes first - readers always find the old value until the new one is written. Verify the console container and the
  web container share the cache namespace (same image, `cache.prefix_seed` / `kernel.project_dir`): a test or a check that
  the entry written by the command is the one the component reads. Test env: `cache.app` is a filesystem pool per
  `TEST_TOKEN`, so "warm, then make secret, then render" really hits the cache.
- Filtered "Popular this week" sort: reads the cached week scores (all puzzles with ≥ 1 counted player, not only the top
  100 - store a compact `puzzleId => players` map, ~4k entries) and orders the filtered query by it
  (`LEFT JOIN unnest(:ids::uuid[], :players::int[])`), puzzles without a score after, by most solved. No aggregate on
  `puzzle_solving_time` per request.
- Services holding per-request state implement `ResetInterface` (FrankenPHP worker mode).
- Query budget test for the anonymous and signed-in default view (`PuzzlesPageQueryBudgetTest`: warm, every window = 2
  statements for a guest - the read-time guard over the puzzle ids and over the events + tags - and 8 signed in).

## UI (as built, PR 1)

Plan first, then what the build did where it differs. The look of the rows, the strips and the heads is direction A
("Visual direction A · Chart" above).

- Reuse the existing puzzle row/card markup of the list (`PuzzleSearch` templates) - same look as today; the row's count
  shows "N players" for week/month (existing "solved" count for All time). The chip sits on the row's meta line.
  **As built (direction A):** chart rows of their own, `puzzle/_popular_row.html.twig`, for week, month and All time on
  the starting view (`_search_result_items.html.twig` `starting_view: true` + `rank_offset`, passed by the component and
  by both `puzzle_search_items` branches; search and filter results keep `_puzzle_item.html.twig`). The figure says "N
  puzzlers" (`popular_puzzles.figure.puzzlers`, the site's word for players) next to the one chip (its icon hidden);
  "Used at N competitions" only from `lg` and only when the chip names no event. The row id is the list's own
  `puzzle-list-item-<puzzleId>`; the viewer's statuses (`puzzle-badges-<id>`, a line of their own only when some) and
  best times are loaded for the shown rows as on the All time list. Not on these rows (they stay on the cards): the
  second-language name line and the members' difficulty lock for non-members (members see the tier on the cover's
  corner, as on every thumbnail).
- The window switch belongs to the `PuzzleSearch` component (`LiveProp` `period`, URL-mapped, **omitted from the URL when
  `week`**, ignored as soon as a search term or a filter is set). A non-default period must not switch the page to
  `loading="defer"` (the template's `app.request.query.count > 0` check ignores it), and `isDefault()` stays true.
  **As built:** `period` is `null|string`, normalised in `normalizeState()` (an unknown value, `week`, or any term or
  filter = null; Live's URL builder drops null props); a picked week that has 10 rows is stored as null too. The switch
  is plain links (`?period=month`, work without JS) whose `popular-period` controller marks the choice at once and calls
  the `changePeriod` action under `data-msp-quiet-render` (no spinner - the action is one cache read). `puzzles.html.twig`
  defers the component only for query keys other than `period`. **Thin fallback**: the switch marks the window shown
  (`PopularPuzzlesView::$window`), not the one asked for; an explicitly chosen empty window shows one line
  (`popular_puzzles.empty.*`) and a link to the next window. All time = the most-solved rows, the "Total found" line
  and its own "Show more", under the hard rule (`initial_puzzles_v8`).
- 10 rows first; "Show more" appends 20 at a time from the cached top 100 (the existing client-side append through
  `puzzle_search_items`, extended with the period), then a "Browse all puzzles" link (switches to All time).
  **As built:** `puzzle_search_items?period=week|month&offset=N` answers rows from `PopularPuzzles::list()` only while
  the criteria are default (a filter = the old path, period ignored); its last page carries `endHtml` (the "Browse all
  puzzles" link) which `puzzle_load_more_controller.js` puts into the footer. "Browse all puzzles" and the empty window's
  offer scroll the new list's start (`#puzzle-search-popular-head`) into view. **Appended rows are marked
  `data-msp-appended` and removed on the component's `render:started`**: the library keeps an element a script added,
  unmorphed, when the new HTML has one with the same id - after "Show more" then All time, puzzles of both lists kept
  their popular row. The result wrappers carry stable ids (`puzzle-search-results`, `puzzle-search-count`, ...) so the
  morph never pairs the popular list's wrapper with another element.
- Strips: horizontal native scrollers (`overflow-x:auto`, `scroll-snap`), small cards (picture, name, brand, one figure),
  previous/next buttons on desktop pointers, never auto-advancing. Strip heading links nowhere new (no new pages).
  **As built:** `puzzle/_popular_strip.html.twig` / `_popular_events_strip.html.twig` (grid with column flow, snap,
  hidden scrollbar, bleeding to the screen edge below `lg`), cards `popular-trending-<puzzleId>` /
  `popular-event-<kind>-<id>`; previous/next (`popular_strip_controller.js`, lazy) only under `(hover: hover) and
  (pointer: fine)` and hidden while the strip fits. Strips are `data-live-ignore`: a window switch never re-renders them
  (pictures stay loaded); they are rebuilt with the page. The library never removes a live-ignore element, so they sit in
  wrappers rendered always whose id says starting view or search (`#puzzle-search-strips-on|off` = Trending, then
  `#puzzle-search-events-strip-on|off`), both above `#puzzle-search-popular-head` - a changed id replaces the wrapper's
  content, so a filter or a term drops them. Event cards: the whole card links the event (series →
  `competition_series_detail`, competition → `event_detail`; no slug = no link), up to 3 covers (not links of their
  own), the puzzlers this week. **On top since 2026-12-07, so nothing may move the list**:
  rendered with the page, every picture box sized, the strip head as tall as its previous/next buttons
  (`min-height`, the controller hiding them for a strip that fits moves nothing), Trending's first 4 pictures load at once
  (the page's first content; the first with `fetchpriority=high`), the rows under the strips lazily. "Browse all puzzles" still scrolls to `#puzzle-search-popular-head`.
- Platforms (`is_ios()` / `is_android()` / `is_web()`): iOS - the switch styled as a segmented control (HIG); Android -
  Material 3 single-select filter chips in a scrolling row (four long labels don't fit 360 dp as segmented buttons);
  web - Bootstrap button group. No spinner on a switch (one cache read), no blips, row DOM ids = puzzle ids (stable for
  the apps' background refresh - `NativeSnapshotPolicy` class B entry for `puzzles` updated if needed).
  **As built:** `puzzle/_popular_switch.html.twig` = the shared switch `_seg_switch.html.twig` since 2026-12-23 (one look on
  the web and iOS, connected segments on Android - three labels fit 360 dp; `data-skip-morph`, `aria-current` on the
  shown window). `data-msp-quiet-render` now hides
  `[data-loading]` on the web too (`_native-app.scss`). Ids pinned in `RefreshedPageRowIdsTest`.
- SEO: default view stays server-rendered (crawlable links in the first HTML); robots and canonical unchanged.
- Translations: new keys in all 6 locales (en first, then cs, de, es, fr, ja) - `.claude/rules/translations.md`.
  **As built:** block `popular_puzzles.*`; plurals are Symfony's pipe form like the rest of the catalogue (cs three
  forms, ja one).
- Styles: `assets/styles/_popular-puzzles.scss` (SCSS variables only, no `--bs-*`).

## Delivery

Two PRs, so the only surface showing other players' activity gets its own review.

- **PR 1 (core)** - branch `feature/popular-puzzles`, worktree `.claude/worktrees/popular-puzzles`: ranking rules,
  week/month cache + refresh command/message/handler, read-time guard, chips, the switch, Trending, "At events this
  week" (New in the catalogue and Most wanted were built, then removed by Jan the same day), UI on all three platforms,
  translations, docs + rule file, secret tests.
- **PR 2** - "From your favourite puzzlers" strip + "Popular this week" sort for filtered/search views.

Steps per PR: backend agent → UI agent (same worktree, one after another) → parallel review (code + rules; secret +
privacy audit; performance: cold/warm, production read-only EXPLAIN; browser check at 375 / 768 / 1280 px with iOS and
Android user agents on a date-shifted preview database) → fixes → CI green → Jan's OK → merge → deploy → **then** the
cron row in `~/www/lily.srv` (the command must exist first) → run the refresh once on production, record the cold
timings, check Sentry.
