# Leaderboards: MSP Rating first, Records, tabs

Redesign of the leaderboards (proposal 2026-12-10, Jan's decisions in the proposal artifact). Built now: everything
except the rank model. **Deferred:** seasons vs all-time rating vs tiers vs a global rank, and how a members' perk fits in.
Until that is decided nothing on these pages talks about seasons.

## Navigation

- `templates/_leaderboards_nav.html.twig`: one row of the shared tabs (`_tabs.html.twig`). It sticks under the site header (`top: var(--header-height)`, 0 in the apps that have
  the button bridge). Tabs: **MSP Rating · Records**, then Level / Achievements / Karma behind
  `xp_system_visible()` (short tab names, Jan 2026-12-10; each page's heading still names what it ranks). In the apps a tab replaces the page (`data-turbo-action="replace"`) instead of stacking.
- A tab carries the filters its board accepts (`leaderboards_nav_controller.js` `carryFilters`), but none from last time: each board has its own "Remember my filters". The country goes to
  Records only for members.
- `/ladder` answers **301 → MSP Rating**. `/ladder/country/{cc}` answers **301 → that country's 500-piece solo Records**
  (a preset board's country is a path open to everybody). The site menu, the footer, the apps' More tile and every
  "leaderboard" link point at the rating. Links that mean "the fastest times" point at `ladder_solo_500_pieces`.

## MSP Rating page

- Header (`_page_head.html.twig`): the title, Beta, and its line of facts: "500 pieces", "Last 24 months" and
  "Next update mm:ss" (the 15-minute countdown). One more line explains it, with a link to the methodology.
- The "Season 0 · Season 1 starts on …" line is gone, and so are its marker on the rating charts, the constants in
  `MspRatingTimeline` and the texts `msp_rating.season.*` / `msp_rating.chart.season_marker`.
- "Get your MSP Rating" (the qualification bars) is a `<details>` that folds to one line showing the counts
  ("12/20 first attempts · 30/50 total solves"). Folding it, by its button or its summary line, is remembered
  (`HintType::MspRatingQualification`, `collapsible_hint_controller.js` `toggled`). Open, it links to the Puzzle
  Picker's rating preset.

## Records

The former Times boards, as one page with filters. `RecordsController` → `templates/records/index.html.twig` →
`LadderTable` (full board). The rows are a list of times with the puzzle in each row: `list-of-times.md`.

- **Paths.** The preset boards keep their own indexed paths: `ladder_{solo|pairs|groups}_{500|1000}_pieces[_country]`,
  plus the new solo presets **300** and **2000** (`RecordsFilter::PRESETS`). Any other state is
  `/records?type=&pieces=&…` (cs `/rekordy`, de `/rekorde`, ja `/記録`). A `/records` URL that names a preset board with
  redirects to that board's path, its filters as the query (the filters' sheet is a form sent to `/records`).
- **Top** (`rtop`, `docs/design-system/decisions/puzzles-and-results.md`): the h1 is short (`records.heading.*`, with a country or a
  period `records.heading.narrowed.*` + those), `<title>` and the description keep the long words (`ladder.meta.records.*`). What the
  page is for (`records.subtitle`) stands under the board. A new text here: one line at 390 px, 358 px wide at 22 px medium.
- **Filters** (all links, every state is a URL):
  - Solo · Pairs · Teams (the shared `_seg_switch.html.twig` with icons).
  - Pieces: chips for 500, 1000, 300, 200, 1500 and 2000, plus "Other", where any count can be typed in (1-100,000).
  - Period: All time, this year, last year and the last 12 months for everybody; "Custom dates" for members.
  - Members only: country, first tries only, unboxed only.

  **Layout per width** (Jan 2026-12-11: on a phone the filters took a whole screen): phones get no card, compact
  chips (36 px), the piece counts as one line scrolling sideways (`scroll_tabs_controller.js` scrolls the chosen count
  into view, `data-scroll-tabs-current` on the "Other" form, the hidden edge fades). From md up: the card, the piece counts
  wrapping. Period and the members' filters are pills with the shared sheet (`docs/design-system/filters.md`,
  `RecordsFilterPills`): a choice under one pill counts at once, the sheet with all of them has "Show"; the members' dates
  appear once "Custom dates" is chosen.
- **"Remember my filters"** (30 December 2026, off at first, for whoever is signed in): period, country, first tries and unboxed, one switch
  for every type and piece count; Level, Achievement Points and Karma have one each. A guest's page and what is indexed stay as they
  were (`docs/design-system/filters.md`).
- **Lenient query.** `RecordsFilter::fromRequest()` reads every value leniently: an empty or odd value is the default,
  never a 400 (the "Other" count submitted empty gave an error page, 2026-12-11; the field is `required` too).

  Members' filters are lines with a padlock for everybody else, opening the members modal. A members' filter asked by a URL is dropped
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

## Progress boards: Level, Achievements, Karma (2026-12-11)

The three boards share one template (`templates/xp_leaderboard.html.twig`) and look like the MSP Rating page; the rows of all four:
`list-of-times.md` "Boards of players".


- **Their own heading** (`xp.leaderboard.board.<board>.heading`: Level, Achievement Points, Karma) with the one-line
  subtitle and "How progress works" / "How karma works" under it (`.lb-board-head`). The page said "Leaderboards"
  before - the tab row already says that.
- **The period is a segmented switch** (`leaderboards/_segmented.html.twig` on the shared `_seg_switch.html.twig`: radio buttons in the board's GET form,
  auto-submitted like the select it replaces, works without JavaScript): Level All time · This month, Karma All time ·
  Last 12 months. Two short choices belong in sight; the country
  and Favorites only are pills under it with the shared sheet. On Karma so is what counts (new puzzles, fixes & merges, moderation).
- **Medals for the top 3 on every board:** the progress boards had them; the MSP Rating (`MspRatingLadder`) and the
  Records rows (`leaderboards/_times_board_row.html.twig`) now use the same `lb-rank-podium` circles.
- **Achievements: each row shows the player's rarest achievement** right after the name (28 px seal, its name, tier and
  "N % of puzzlers" in the title and for screen readers), so the board says *what* somebody hunted, not only how many
  points it brought. `GetRarestAchievements::ofPlayers()` = one statement for the rows on screen (badges of those ids,
  already filtered by the board); rarity from the cached shares (`AchievementRarityProvider`, 15 min). Tiered
  achievements only: Supporter (membership - everybody on this members' board) and the secret Santa Claus say nothing
  about hunting. Rarest = smallest share of puzzlers, then the higher tier, then BadgeType order. The board's budget
  went from 12 to 14 statements in the test (the second is the rarity aggregate on a cold cache).
- Not done: "your place as a card" from the proposal - the position line ("#4 of 12 worldwide · top 34 % · 613 XP to
  the top 3") already says it in one line on every board.

## Not built yet (from the proposal)

- The rank model and seasons (deferred, see the top).
