# Leaderboards: MSP Rating first, Records, tabs

Redesign of the leaderboards (proposal 2026-12-10, Jan's decisions in the proposal artifact). Built now: everything
except the rank model. **Deferred:** seasons vs all-time rating vs tiers vs a global rank, and how a members' perk fits in.
Until that is decided nothing on these pages talks about seasons.

## Navigation

- `templates/_leaderboards_nav.html.twig`: one row of tabs, styled like the profile header's tabs (`.player-tabs`,
  `scroll_tabs_controller.js`). It sticks under the site header (`top: var(--header-height)`, 0 in the apps that have
  the button bridge). Tabs: **MSP Rating · Records**, then Level / Achievement Points / Karma behind
  `xp_system_visible()`. In the apps a tab replaces the page (`data-turbo-action="replace"`) instead of stacking.
- A tab carries the filters its board accepts (`leaderboards_nav_controller.js` `carryFilters`). The country goes to
  Records only for members.
- `/ladder` answers **301 → MSP Rating**. `/ladder/country/{cc}` answers **301 → that country's 500-piece solo Records**
  (a preset board's country is a path open to everybody). The site menu, the footer, the apps' More tile and every
  "leaderboard" link point at the rating. Links that mean "the fastest times" point at `ladder_solo_500_pieces`.

## MSP Rating page

- Header: the title, Beta, and chips for "500 pieces", "Last 24 months" and "Next update mm:ss" (the 15-minute
  countdown). One line explains it, with a link to the methodology.
- The "Season 0 · Season 1 starts on …" line is gone, and so are its marker on the rating charts, the constants in
  `MspRatingTimeline` and the texts `msp_rating.season.*` / `msp_rating.chart.season_marker`.
- "Get your MSP Rating" (the qualification bars) is a `<details>` that folds to one line showing the counts
  ("12/20 first attempts · 30/50 total solves"). Folding it, by its button or its summary line, is remembered
  (`HintType::MspRatingQualification`, `collapsible_hint_controller.js` `toggled`). Open, it links to the Puzzle
  Picker's rating preset.

## Records

The former Times boards, as one page with filters. `RecordsController` → `templates/records/index.html.twig` →
`LadderTable` (full board).

- **Paths.** The preset boards keep their own indexed paths: `ladder_{solo|pairs|groups}_{500|1000}_pieces[_country]`,
  plus the new solo presets **300** and **2000** (`RecordsFilter::PRESETS`). Any other state is
  `/records?type=&pieces=&…` (cs `/rekordy`, de `/rekorde`, ja `/記録`). A `/records` URL that names a preset board with
  no filters redirects to that board's path.
- **Filters** (all links, every state is a URL):
  - Solo · Pairs · Teams (segmented control).
  - Pieces: chips for 500, 1000, 300, 200, 1500 and 2000, plus "Other", where any count can be typed in (1-100,000).
  - Period: All time, this year, last year and the last 12 months for everybody; "Dates" (a custom range) for members.
  - Members only: country (the country typeahead), first tries only, unboxed only.

  Members' filters are locks for everybody else, opening the members modal. A members' filter asked by a URL is dropped
  for a non-member, and the page says so (`lockedAsked` → `records.locked_note`). **Exception:** a preset board's country
  path stays public, as those pages always were.
- **SEO.** Only a preset board without filters is indexed. Every other state answers `X-Robots-Tag: noindex, follow`,
  links to it carry `rel="nofollow"`, and its canonical is the board without its filters. The sitemap lists the 16
  preset boards (`SitemapStaticController`). Nothing links to the 2000-piece boards but the chips and the sitemap.
- **Statement.** `TimesBoardFilter` (from `RecordsFilter::boardFilter()`) adds conditions to the pool and to the pick of
  each entry's best time in `GetFastestPlayers/Pairs/Groups::window()`:
  - **Period:** on `COALESCE(finished_at, tracked_at)`. A month- or year-precise date counts only when its whole month
    or year lies inside the range.
  - **First tries / unboxed:** `first_attempt`, `unboxed`.

  A filtered board reads live, without the shared snapshot. The guest cache key includes the filter. Measured on
  production (2026-12-11, read-only): 500 solo for the year 2026 took 79 ms, first tries 69 ms, unfiltered 91 ms, and
  500 pairs this year 39 ms. No new index.
- **Reveals.** "Show more" and the gap row carry the filters (`LadderTable::$filterParams` → `revealParamsOf()`), and
  `LadderRowsController` reads them back through `RecordsFilter::fromRequest()` (members' gate included). It accepts any
  piece count. Opened as a page, it redirects to `RecordsFilter::link()`.
- **Apps.** `records` and every preset path are class B in `NativeSnapshotPolicy` (refreshed in place).

## Membership benefits

`membership.benefits.items.ladder_filters` = "Records filters: by country, first tries only, unboxed only and any dates
you pick". It links to the 500-piece solo board.

## Level this month

The Level (XP) board has a period select next to its country filter: **All time** (the XP in total, the default)
or **This month** (`?period=month`, `XpBoardPeriod`): the XP earned since the 1st of the month (UTC). The level stays
the secondary line, and a line under the filters says "XP earned since 1 December". A long all-time list is hard to
climb for a newcomer; a monthly list starts empty every month, so one busy month can top it (the reason fitness apps
and language apps keep monthly or weekly boards next to the totals).

- **What counts:** the ledger lines with `in_weekly_delta` (the live XP of solves, the same slice the weekly digest
  reads), so neither the launch backfill nor the later difficulty/speed settlements land in "this month". One
  statement, an index-only scan of `custom_xp_entry_weekly_delta`; 28 ms on production (2026-12-11, 27k lines and
  2.1k players by the 11th).
- **Who is on it:** the same rule as the all-time board (public, not opted out of levels and achievements, the
  viewer's blocks left out). A viewer with nothing this month reads "Log a solve this month to get on this list."
- **Not a tab:** the old weekly-delta tab was removed as noise next to the all-time boards
  (docs/features/xp-levels/README.md). The month is a filter of the same board, all time by default.

## Not built yet (from the proposal)

- "What counts" on the rating card: separate PR (#740, docs/features/msp-rating-history.md "What counts").
- Polish of Karma / Achievements boards (medals).
- The rank model and seasons (deferred, see the top).
