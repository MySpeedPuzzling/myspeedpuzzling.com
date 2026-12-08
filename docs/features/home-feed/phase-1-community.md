# Phase 1 - Community: the state of the puzzling world

Part of the Home feed + Community project ([README](README.md), proposal https://claude.ai/artifact/VeHj5ddMbZZmbNs61JK3kp).
Worktree `.claude/worktrees/home-feed-p1`, branch `home-feed-p1-community`, test databases `sp_hf1_test*`.

Status: **plan, waiting for review and decisions** (the numbered open questions at the end). Recommendations are marked
"Recommended"; everything else is either Jan's decision of 2026-12-08 or follows from the code as it is.

## Goal

The Players page (`players` route, `/en/puzzlers`, `templates/players/index.html.twig`) becomes **Community**: it opens on
facts and numbers for the world or one country over a period, then Most active, then people - the "who and how much"
tab. Home (`templates/hub.html.twig`) loses its Statistics, Most active and Most solved blocks and keeps only the
activity feed until Phase 2.

Done when:
1. The page has a one-line header (title "Community" + World/Country picker), search (native screen in the apps), a
   Week · Month · Last month · All time switch, fact strips per scope and period, and a merged Most active list with
   a Solo/All toggle on its full list.
2. The navigation label and the page title say "Community" on the web and in the apps, in 6 locales; URLs unchanged,
   no redirects.
3. `GlobalStatistics`, `MostActiveSoloPlayers`, `MostSolvedPuzzles` are gone from Home and deleted, with every class,
   template, translation and test only they used.
4. The read-side guards cover every new surface, the statement budget holds, the cron stays fast.

Out of scope (later phases or follow-ups): Records this period, "Fastest this month", the feed, rotation of facts,
Home's desktop right rail (Phase 2), the `custom_pst_finished_at_solo` index drop (a later release, see "Rollout").

## What the page looks like, top to bottom

| # | Section | Today | Phase 1 |
|---|---------|-------|---------|
| 1 | Header | H1 "Speed Puzzlers", search field, scope chips + "Another country…" select (3 lines) | **One line**: H1 "Community" + scope picker; then search (web field / native screen in the apps) |
| 2 | Country nudge | "Add your country" (`Players:CountryNudge`) | unchanged, under the header |
| 3 | Period switch | - | **Week · Month · Last month · All time** (new), drives 4 and 5 |
| 4 | Fact strips | Spotlight numbers (registered, active 30 d, solves 30 d ±%, pieces this month, median best 500, upcoming events, sparkline) | **Fact cards** per scope × period (below) |
| 5 | Most active | Spotlight column "Most active this month" + `Players:ThisWeek` (On a roll, 7 days, moment chips) | **One list** per period: 5 rows + Show more to 10 + "All →" full list with Solo/All |
| 6 | People | Spotlight columns Most followed · New faces + footer links | unchanged content, its own section (Spotlight without numbers and Most active) |
| 7 | Suggested for you | `Players:Suggestions` | unchanged |
| 8 | Countries, Country Cup | `Players:Countries`, `Players:CountryCup` | unchanged |

The country page (`players_per_country`, `/en/players-from-country/{cc}`) renders `Players:Spotlight` today. Recommended:
it gets the same sections 3-6 with its country fixed (one look for "a country's numbers", no second Spotlight to keep
alive) - open question 7.

## Per platform

The page is one Twig template for all three; markup branches with `is_ios()` / `is_android()` / `is_web()`
server-side (never the JS `html.native-app` class - it flashes). The guideline behind each choice is in brackets.

### iOS (Hotwire Native shell, `top-bar` shells: the page's `<h1>` is the large title)

- **Header line**: large title "Community" left, the scope picker as a trailing pull-down-style button "🌍 World ⌄"
  on the same line [HIG: a title with a trailing control; the proposal's mockup]. Tapping opens a **sheet** (detents
  medium/large, grabber) listing World, your country, then every country by puzzlers with flag and count and a filter
  field on top [HIG sheets for a choice from a long list - a `UIMenu` can't be drawn by the web and ~80 countries are
  too many for a menu].
- **Search**: a field-shaped row under the title ("Search puzzlers", magnifying glass) that opens the existing **native
  search screen** (`native_search`, `UISearchBar`, keyboard up at once) with the Players chip chosen
  (`?type=players`) [HIG search field under the large title, as Mail/Settings; reuses the shell's screen - no new app
  build]. No in-page live field in the apps.
- **Period switch**: a **segmented control** (4 segments, full width) [HIG: segmented control for 2-5 mutually exclusive
  views of the same content; the popular-puzzles switch precedent `.popular-switch-ios`].
- **Fact strips**: one horizontally scrolling row of cards with scroll-snap and the next card peeking [App Store / Health
  summary cards]; no scrollbar.
- **Most active**: inset grouped list look (rank, avatar, name, value, chips), "Show more" reveals rows already in the
  page; "All →" pushes the full list [HIG lists; push for drill-down].
- **Top bar buttons**: as today on the Community tab root (Messages + avatar); the top bar's own Search stays the global
  search.

### Android (Material 3 shell, solid bars, system Back closes overlays first)

- **Header**: the H1 "Community" as the page title; the scope and the period are **one scrolling row of M3 chips**:
  first an assist/filter chip with a dropdown arrow "🌍 World ▾" (opens an **M3 modal bottom sheet** with the country
  list and a filter field), then the four period chips as single-select filter chips with a check on the selected one
  [M3 chips; the proposal's Android mockup; the popular-puzzles precedent `.popular-switch-android` - four long labels
  don't fit 360 dp as segmented buttons].
- **Search**: the same field-shaped row as on iOS under the chip row, opening the native search screen with
  `?type=players` (`MspSearchFragment`, which takes the page's `placeholder` from `connect` - checked in
  `SearchComponent.kt` / `MspSearchFragment.kt`, no shell change). If open question 4 decides that the top app bar's
  search icon on this tab root opens the players search too [M3: search lives in the top app bar], the in-page row goes
  away on Android; if the icon stays global, the row stays.
- **Back**: the country bottom sheet is an overlay - the `overlay` bridge component closes it on system Back before the
  page leaves [Android back navigation; native-chrome.md].
- **Fact strips / Most active**: as iOS, M3 cards (filled, 12 dp radius), list items with ripple.

### Web, phone (≤ 575 px)

- Same structure as the apps (one shared template): header line with the scope button opening a bottom sheet
  (`offcanvas-bottom`, as the puzzle filters sheet), the **in-page instant search field** stays (`Players:Search` - the
  web has no native screen), the period switch as a segmented button group, horizontally scrolling fact cards, no
  horizontal page scroll (16 px gutter).

### Web, desktop

- Header line: H1 + the scope picker as a dropdown with the existing country typeahead (`country_typeahead_controller.js`,
  TomSelect, flags and counts) - the select's width capped (players-page gotcha: "United Kingdom of Great Britain…").
- Search field under the header at the content width; the period switch right-aligned on the same row as the "Facts"
  heading.
- Fact cards in a wrapping grid (3-4 per row, no horizontal scroll); Most active and People side by side
  (two columns ≥ 992 px).
- Navigation: the top nav item "Players" (`bi-people`) becomes "Community" (`menu.players`), the footer link too.

## Definitions (Recommended - open questions 1-3, 5)

- **Periods** (`Value\CommunityPeriod`, enum `week|month|last_month|all_time`):
  - Week = the last 7 days, Month = the last 30 days (rolling, like the popular puzzles' `week` / `month` and the
    proposal's "38,288 puzzles finished in 30 days"; never an empty first of the month),
  - Last month = the previous calendar month, labelled by its name on the tab ("November") so it never reads as the
    30 days before,
  - All time.
  - Default shown: **Month**.
- **Solved at**: the community definition (`CommunityStatsCalculator::resultsSql()`): `LEAST(COALESCE(finished_at,
  tracked_at), now)`; a result known to its month only is in no 7/30-day window, one known to its year only is in no
  month (`docs/features/data-import/date-precision.md`). Home's Statistics used `tracked_at` - period numbers therefore
  change a little (a history backfill typed in today no longer counts as this month's puzzling); all-time totals stay.
- **Puzzles finished**: results that count as a solve (`CountsAsSolve`), **each result once** (a pair's result is one
  puzzle) - what Home's Statistics showed. Suspicious results never. Tracker-less imported results count in the World
  (as `GetStatistics::globally()` and `TrackerlessTimeCanaryTest` pin today). **For a country**: a result counts once
  when at least one of its registered people is from that country; a result of unregistered people only counts in the
  World. Relay results: follow `CountsAsSolve` / the relay rule (`IsRelayResult`) - confirm in the build that a relay
  result is not a solve here.
  Found while planning: `resultsSql()`'s member branch has `member.player_id <> t.player_id`, which is NULL for a
  tracker-less (imported) result, so the **registered members of an imported team result get no person-result** today
  (no country, no Most active credit). Phase 1 keeps that (imported results: World facts only) and pins it with a test
  case; changing it would also change the existing Spotlight/Cup numbers - a separate decision.
- **Pieces placed**: `CountsAsSolve::piecesPuzzled()` per result once (unfinished results' pieces placed count).
- **Hours puzzling**: `CountsAsSolve::secondsPuzzled()` per result once - clock time, not person-hours.
- **Countries puzzling** (World only): distinct countries among the people with a finished result in the period.
- **New puzzlers**: players registered in the period (accounts, `player.registered_at`; private ones counted - an
  aggregate; matches the proposal's "614 new puzzlers in 30 days" ≈ 21 a day). For a country: by the profile country
  now. Today's "New faces" list (public, with a result) stays a list of people - open question 14.
- **Busiest day**: the weekday with the most puzzles finished in the period; the World by UTC days, a country by its
  main time zone (`CountryCode::defaultTimezone()`) - open question 13. Week shows the day name and its count, longer periods the weekday.
- **Favourite piece count**: the piece count with the most puzzles finished in the period, with its share ("500 · 41 %").
- **Country rank / share** (country only): rank among countries by puzzles finished in the period, and its share of the
  World's puzzles.
- **Most active**: person-results (the tracker plus every registered pair/team member, each once - the community
  definition), the count of finished results in the period, ties by pieces in the period, then last solved, then id.
  **Solo** counts only solo results. **Public profiles only, for everybody** (the players-page rule: nobody is ranked
  differently for different viewers); hidden players filtered inside the ranked list so ranks close up. Ranking opt-out
  does not remove anyone (as today).
- **Small communities**: a country with fewer than 5 people active in the period shows only Puzzles, Pieces and New
  puzzlers plus the existing "small and growing" note - busiest day, favourite piece count and hours would describe one
  or two people (open question 3).

## The fact cards

Always: **Puzzles finished** · **Pieces placed** · **Hours puzzling**. Then:

| World | A country |
|-------|-----------|
| Countries puzzling | Rank among countries (#4 of 60) |
| New puzzlers | Share of the world's puzzles (7.6 %) |
| Busiest day | New puzzlers |
| Favourite piece count | Busiest day |
| | Favourite piece count |
| Upcoming events → (period-free, last) | Upcoming events → (period-free, last) |

Period-free cards sit at the end with no period wording. Recommended to drop from the page: the solves-per-month
sparkline (Phase 2's "Day in numbers" card carries a chart), "registered / active in 30 days" summary (Puzzlers active
could be a card instead) and the median best 500 (it is an all-time fact about bests, it fits the leaderboard). Open
question 5. A number uses the locale's compact form on the card (`Spotlight::compactNumber()`, moved), the exact
value in `title`.

## Data

### New table `community_period_stats` (entity `CommunityPeriodStats`, migration generated by `doctrine:migrations:diff` against a scratch DB)

One row per (scope, period), rebuilt by the existing 15-minute cron (`myspeedpuzzling:recalculate-community-stats`,
`RecalculateCommunityStats` → `CommunityStatsCalculator::recalculate()` gets a third step `recalculatePeriods()`).

| Column | Type | Meaning |
|--------|------|---------|
| `scope` | varchar, PK | `world` or the lowercase country code (as `community_scope_stats.scope`) |
| `period` | varchar, PK | `week`, `month`, `last_month`, `all_time` |
| `puzzles` | int | puzzles finished (definition above) |
| `pieces` | bigint | pieces placed |
| `seconds` | bigint | time puzzling |
| `puzzlers` | int | people with a finished result in the period |
| `countries` | int null | World only |
| `new_puzzlers` | int | |
| `busiest_weekday` | smallint null | ISO 1-7 |
| `busiest_weekday_puzzles` | int null | |
| `favourite_pieces` | int null | |
| `favourite_pieces_puzzles` | int null | for the share |
| `country_rank` | int null | country only |
| `computed_at` | timestamp | |

Native SQL, one bulk statement per step, on purpose (the rule's bulk exception, as the calculator's existing comment
says). Per-result country membership is built once per run from `resultsSql()` joined to `player.country`, then
`GROUPING SETS` give the country rows and the World row (the World from all results, so unregistered/imported ones are
in). Stale scopes deleted like `community_scope_stats`.

### `community_player_stats`: new columns for Most active per period and kind

Present: `solves7d`, `pieces7d`, `solves30d`, `solves_last_month`, `pieces_last_month`, `solved_total`, `pieces_total`.
New: `pieces30d`, `solo_solves7d`, `solo_pieces7d`, `solo_solves30d`, `solo_pieces30d`, `solo_solves_last_month`,
`solo_pieces_last_month`, `solo_solved_total`, `solo_pieces_total` (int, default 0). The upsert keeps "rewrite only when
a value changed". (If open question 1 picks calendar months, `solves_this_month` / `pieces_this_month` serve Month and
the 30-day solo columns become `solo_*_this_month`.)

### Cost of the cron

Today 2.8 s per run on a production copy (523k results). The period step scans the same results once more (all time
included). Budget: **+1.5 s at most**, measured as the real command on a production copy before the PR leaves draft; if
All time is too slow, it is computed in the same statement from per-player totals (`community_player_stats`) for the
counts that allow it, and the busiest day / favourite piece count for All time hourly. No new index on
`puzzle_solving_time`.

## Code: add, change, delete

### Add

| Kind | Name | What |
|------|------|------|
| Value | `Value\CommunityPeriod` | enum + window bounds for a `now`, label key, `fromQuery()` (unknown = Month) |
| Value | `Value\MostActiveKind` | `all` / `solo` (full list toggle) |
| Entity | `Entity\CommunityPeriodStats` | the table above (repository not needed - written by SQL only, read by a query) |
| Service | `Services\Community\CommunityStatsCalculator::recalculatePeriods()` | the bulk statement |
| Query | `Query\GetCommunityFacts::forScope(CommunityScope)` | one statement: the scope's 4 rows + the World's 4 rows (for the share) |
| Results | `Results\CommunityFacts`, `Results\CommunityPeriodFacts` | DTOs, `isSmall()`, share, cards list |
| Query | `Query\GetMostActivePeople::forScope(CommunityScope)` | one statement: the 4 periods' top 10 (UNION ALL over `community_player_stats`, each ranked list cut before ranking, `HiddenPlayers` inside), moment chips joined for just those people (`player_moment` in the period's window; none for All time - open question 6) |
| Query | `Query\GetPlayersDirectory` | `sort=active` gains `period` + `kind` (`PlayersDirectoryCriteria`), the full list |
| Component | `Players:Facts` | fact cards, all 4 periods rendered, `data-tab-period` per panel |
| Component | `Players:MostActive` | the merged list, all 4 periods rendered |
| Component | `Players:People` | Most followed + New faces (what is left of `Spotlight`) |
| Template | `players/_header.html.twig`, `players/_period_switch.html.twig`, `players/_scope_sheet.html.twig` | header line, switch (`.community-period-ios|android|web`), country sheet |
| Stimulus | reuse `players_tabs_controller.js` | group `period` on a wrapper around switch + Facts + MostActive (no request on a switch, no blip) |
| SCSS | `assets/styles/players/_facts.scss`, `_most-active.scss`, `_header.scss` (rework) | |

### Change

- `templates/players/index.html.twig` - the new order; title/H1 keys; the period wrapper; `?period=` honoured as the
  initially shown panel (any query string is already `noindex`).
- `PlayersController` - passes `period` (`CommunityPeriod::fromQuery()`); nothing else.
- `templates/players/_scope_switch.html.twig` → the header's picker (sheet / dropdown); the guest country guess
  (`players_scope_guess_controller.js`) keeps working (it fills the "your country" row of the sheet).
- **Native search with the Players chip** (web-side only, both shells already take the page's `placeholder` in
  `connect`): today `NativeSearchController` applies `?type=` only when `q` is non-empty, and
  `site_search_controller.js` takes the type from the filters row, which renders only with two or more result kinds - so
  `native_search?type=players` opened empty would start on All. Change `NativeSearchController`,
  `site_search/native.html.twig` (carry the type when empty, "Search puzzlers" as the placeholder sent by
  `native_search_controller.js`), `site_search_controller.js` (type from a data attribute, not only the filters row);
  keep `SiteSearchQueryBudgetTest` green.
- `templates/components/Players/Search.html.twig` / `_search.html.twig` - web: as today; apps: a field-shaped link to
  `native_search?type=players`, and when the page has `?search=` (site search's "all players" link) the results still
  render with a "Results for …" line and a clear ✕ - that link must keep working in the apps.
- `players_per_country.html.twig` - sections 3-6 with the country fixed (open question 7).
- `templates/players/_directory*` / `Players:Directory` - Most active full list: period chips + Solo/All.
- `templates/hub.html.twig` - remove the three components; the feed column becomes `col-lg-8 offset-lg-2` (readable
  width, nothing empty beside it) - open question 8.
- `templates/base.html.twig` (web nav), `templates/_footer.html.twig` - label via `menu.players` (value changes, key kept).
- `Services\Native\NativeSnapshotPolicy` - reasons for `players` (new sections, the switch's selected panel must
  survive the stage-B background morph: audit `players_tabs_controller` under `native_page_refresh.js` - class/hidden of
  a controller's element are kept, a Stimulus value is not) and `hub` (no more most active / most solved / statistics).
- `templates/native/_nav_buttons.html.twig` - only if open question 4 chooses the per-page search URL.
- `docs/features/players-page/README.md` - "Hub not touched" and "never list a single result" rows updated, section
  list, budgets; `.claude/rules/features/players.md` - the Players page entry rewritten as "Community page" (the file
  is 25,095 of 35,000 characters - replace, don't append); `docs/features/live-activity-feed.md` / homepage notes if
  they mention the removed blocks; `docs/features/puzzle-overview/popular-puzzles.md` decision 5 ("the home page
  stays as is") gets a dated note; `docs/database-indexes.md` (`custom_pst_finished_at_solo` now unused);
  `docs/features/list-difficulty-and-my-list-filter.md` (row "Most solved puzzles (Hub)"); `docs/performance-optimizations.md`
  mentions; `docs/features/xp-levels/ux-polish/touchpoints-audit.md` E9; `docs/TODO.md` line about `MostActiveSoloPlayers`
  64-80 ms (resolved by deletion); `Query/GetPopularPuzzles.php` comment that cites `GetMostSolvedPuzzles::topInMonth()`.

### Delete (unused after the change - verify each with a grep before deleting)

- Components + templates: `Component/GlobalStatistics.php`, `Component/MostActiveSoloPlayers.php`,
  `Component/MostSolvedPuzzles.php`, their `templates/components/*.html.twig`; `templates/_most_active_player_row.html.twig`;
  `Component/Players/ThisWeek.php` + template + `assets/styles/players/_this-week.scss`; `Component/Players/Spotlight.php`
  + template + `_spotlight.scss` once `People`/`Facts` replace it (and `players_spotlight_more_controller.js` if
  `People` uses the generic show-more).
- Queries/results: `Query\GetMostActivePlayers` (incl. the unused `mostActivePlayersQuery()`), `Query\GetMostSolvedPuzzles`,
  `Results\MostActivePlayer`, `Results\MostSolvedPuzzle`, `GetStatistics::globallyInMonth()` (keep `globally()` and
  `countPlayers()`: `PuzzleTrackerAppController`, `HomepageStatistics` use them), `Query\GetPlayersOnARoll` +
  `Results\PlayerOnARoll` (moved into `GetMostActivePeople`; `PlayerMomentChip` stays), `GetCommunityScopeStats::forScopeWithWorld()`
  if nothing reads it any more (`countries()` stays: the picker, tiles and Cup).
- Tests: `tests/Component/MostActiveSoloPlayersTest.php`, `tests/Query/GetMostActivePlayersTest.php`,
  `tests/Query/GetMostSolvedPuzzlesTest.php`, `DifficultyOnThumbnailsTest::testMostSolvedPuzzles`, the
  `MostActiveSoloPlayers` loop in `PrivateProfileCanaryTest` (~line 416), the two components in
  `RefreshedPageRowIdsTest`, the `GetMostActivePlayers` / `GetMostSolvedPuzzles` entries in
  `UnfinishedResultsAreInvisibleTest`, `DatePrecisionReadersTest`, `PrivateProfileAccessTest`, and the coverage
  allowlists (`TrackerlessTimeQueryCoverageTest` lines 108-109, `PrivateProfileQueryCoverageTest`,
  `BlocklistQueryCoverageTest`, `SuspiciousTimeQueryCoverageTest`, `DatePrecisionCoverageTest` - each entry replaced by
  the new query with its reason). `tests/native-page-refresh-harness.mjs` uses "MostSolvedPuzzles" only as a component
  name in a fixture string - rename to a living component.
- Translations no longer used (all 6 locales): `hub.statistics`, `hub.most_active_solo_players`,
  `hub.most_solved_puzzles` (+ its sub-keys), `hub.this_month` / `hub.last_month` / `hub.all_time` if nothing else uses
  them, `players.this_week.*` except the chip texts (moved to `players.most_active.chip.*`), the `players.spotlight.*`
  number keys. Check with a grep of `templates/` and `src/` per key.

## Read-side rules and canary tests

| Rule | How it holds | Test |
|------|--------------|------|
| Blocked players | `GetMostActivePeople` and the directory's period/kind sort embed `HiddenPlayers::sqlExclude()` inside each ranked list; facts are aggregates (unfiltered, as every aggregate) | `PlayersPageCanaryTest` + `BlocklistCanaryTest`: the blocked player in no Most active list of any period, scope or kind for the blocker, present for a bystander |
| Private profiles | Most active and the full list are public-only for everybody (`p.is_private = false` raw, listed in `PrivateProfileQueryCoverageTest::RAW_COLUMN` with the players-page reason); no DOM id or data-* carries a masked player's id | `PrivateProfileCanaryTest` + `PlayersPageCanaryTest`: a private player (even with the viewer on the allow list) in no list, every period, both kinds |
| Suspicious times | `resultsSql()` already excludes them | new `CommunityFactsTest`: a suspicious result changes no fact |
| Tracker-less results | counted in World facts, never named | `TrackerlessTimeCanaryTest::testStatisticsCountThem` extended with the World facts (+2 puzzles, pieces, seconds), nobody listed |
| Unfinished results | not a solve, their pieces/seconds puzzled count | `UnfinishedResultsAreInvisibleTest`: the facts + Most active replace the removed boards |
| Date precision | month-only / year-only results in no 7/30-day window, year-only in no month | `DatePrecisionReadersTest` with the facts and Most active |
| Drafts | upcoming events card keeps `IsCompetitionPubliclyVisible` (`GetUpcomingEventsCount`, unchanged) | `DraftCanaryTest` already covers the page |
| Series picks, custom values, shared collections, galleries, copy photos | not read | - |
| Escaping | country and player names through the existing partials; no `|raw` with user text | `HtmlEscapingCanaryTest` if a new `|raw` translation carries a value |

The Home (`/en/hub`) stays in `BlocklistCanaryTest` / `PrivateProfileCanaryTest` for its feed.

## Statement budget (`PlayersPageQueryBudgetTest`)

| Page | Today | Phase 1 |
|------|-------|---------|
| Community, guest, world | 5 (countries, spotlight numbers, upcoming events, spotlight people, this week) | **5**: countries, facts (8 rows), upcoming events, Most active (4 lists + chips), People (followed + new faces) |
| Community, guest, country | 5 | 5 |
| Community, signed in | 10 | 10 |
| Country page | 5 | ≤ 6 (open question 7) |
| Directory, Most active full list | 2 | 2 |
| Home (hub) | the three lazy components were 3 extra requests | 0 extra requests |

Each statement reads the precomputed tables only - no aggregation over `puzzle_solving_time` per request. Timed on a
production copy, warm, median of 15 (players-page "Measured" table extended).

## Caching

- Everything listed is precomputed every 15 minutes (as today); no app cache needed.
- Guest HTML stays shared-cacheable (`AnonymousCacheHeadersSubscriber`, `s-maxage`): all four periods are in the
  HTML and switched in the browser, so a period never varies the response; the guest country guess stays
  client-side.
- Apps: `players` stays a stage-B route (copy on Back + background morph) - the selected period panel must survive the
  morph (pinned by a case in `NativePageRefreshScriptTest` or the controller re-applying its selection on
  `connect`); fact/Most active rows keep stable ids (`most-active-{period}-{playerId}`, `fact-{period}-{key}`) for
  `RefreshedPageRowIdsTest`.

## Translations (all 6: en, cs, de, es, fr, ja)

Changed values (keys kept):

| Key | en today → en | cs | de | es | fr | ja |
|-----|---------------|----|----|----|----|----|
| `menu.players` | Players → Community | Komunita | Community | Comunidad | Communauté | コミュニティ |
| `puzzlers.title` (H1) | Speed Puzzlers → Community | Komunita | Community | Comunidad | Communauté | コミュニティ |
| `puzzlers.meta.title` (`<title>`) | Speed Puzzlers Worldwide → see open question 9 | | | | | |
| `puzzlers.meta.description` | names "most active this month", "on a roll this week" → rewritten for facts by period + Most active | | | | | |
| `site_search.browse.players` | Players → Community (the chip opens this page) - open question 15 | | | | | |
| `players.directory.back` "Back to Players" | Back to Community | | | | | |
| `onboarding.guide.favorites.*` "Main menu → **Players**" | Main menu → **Community** | | | | | |

The word in each locale is the apps' tab title `native_app.titles.community` (pinned by `NativeTitlesTest`), so web and
apps say the same. "Players in %country%" (the directory's back link) and every "players"/"puzzlers" that means
people stay. The full list of strings naming the page is re-checked in the build with a grep of the 6 catalogues for
the old words.

New keys (en drafts; translated in one pass at the end, `.claude/rules/translations.md`):
- `players.period.label` "Period", `players.period.week` "Week", `players.period.month` "Month",
  `players.period.last_month` "%month%" (the month's name, ICU `LLLL`), `players.period.all_time` "All time",
  `players.period.window.*` for the card captions ("in the last 7 days", "in the last 30 days", "in %month%", "since
  2019").
- `players.facts.title` "Facts", `players.facts.puzzles`, `.pieces`, `.hours`, `.countries`, `.new_puzzlers`,
  `.busiest_day`, `.favourite_pieces` ("%pieces% pieces · %share% %"), `.country_rank` ("#%rank% of %count% countries"),
  `.world_share`, `.upcoming_events`, `.small` (the small-community line) - plurals in ICU/Symfony form, checked for
  every count in every locale.
- `players.most_active.title` "Most active", `.title_country` "Most active in %country%", `.value` "{1}1 puzzle|…",
  `.solo` "Solo", `.all` "All", `.full_list` "All", `.chip.*` (moved from `players.this_week.chip.*`), `.empty`.
- `players.scope.sheet_title` "Show numbers for", `players.search.native` "Search puzzlers".

Words to keep: never "rival"; "puzzlers" in es "puzzleros", fr "puzzleurs" (popular-puzzles words).

## Tests to add

- `tests/Value/CommunityPeriodTest.php` - windows at month boundaries, January → December of last year, `fromQuery()`.
- `tests/Services/Community/CommunityStatsCalculatorPeriodsTest.php` - fixtures with known results: each period's
  puzzles/pieces/seconds; a pair counted once in the World and once in each member's country; an imported result in
  the World only; suspicious none; unfinished: pieces and seconds yes, puzzles no; busiest day in the country's time zone;
  favourite piece count; country rank; a second run writes nothing new; stale scope deleted.
- `tests/Query/GetCommunityFactsTest.php`, `tests/Query/GetMostActivePeopleTest.php` - order, ties, solo vs all,
  public-only, hidden filtered inside the ranking (ranks close up), chips only from the period.
- `tests/Controller/PlayersControllerTest.php` extended - header, all four panels present, `?period=`
  initial panel, apps markup (iOS/Android user agents) without the in-page field, `?search=` in the apps still lists.
- `tests/Controller/HubControllerTest.php` (exists) - none of the three blocks; feed present.
- Existing page tests rewritten or deleted with their sections: `PlayersSpotlightTest.php`, `PlayersThisWeekTest.php`
  (→ Facts / MostActive tests), `PlayersControllerTest.php`, `PlayersPerCountryControllerTest.php`,
  `PlayersPageLocalesTest.php`, `PlayersSearchPageTest.php` (apps variant), `PlayersDirectoryControllerTest.php`
  (period + kind).
- Canary and budget tests from the two tables above; `RefreshedPageRowIdsTest` ids; `NativeTitlesTest` unchanged.
- Browser check (headless, iframe wrapper at 390 px, iOS + Android user agents and the web at 390 and 1280 px), all
  6 locales for the switch labels (de "Letzter Monat" → the month name, fr "Mois dernier", ja "先月" - fit at 360 dp).

## Build order (inside the phase)

1. Data: `CommunityPeriod`, entity + diff migration (scratch DB), calculator step, columns, tests; measure the cron on
   a production copy.
2. Queries: `GetCommunityFacts`, `GetMostActivePeople`, directory period/kind; coverage allowlists.
3. Page: header + picker sheet, search per platform, period switch, Facts, MostActive, People; country page.
4. Home: remove the blocks, layout, delete everything unused, tests updated.
5. Rename + translations (6 locales), native snapshot reasons, docs and rule files.
6. Review: canaries, budget, browser renders per platform, cron timing - then the PR (draft until Jan's OK).

## Rollout

- **No feature flag** (Recommended; the popular-puzzles precedent, decision 7): the PR waits for Jan's OK, a revert is
  the rollback. Nothing to add to `docs/features/feature_flags.md`; the PR says "no flag, revert = rollback".
- The migration only adds a table and columns (blue-green safe: the old code ignores them). The cron fills them within
  15 minutes of the deploy; until the first run the facts section renders nothing (no empty cards) - or the deploy
  runs `myspeedpuzzling:recalculate-community-stats` once (Jan's call; never run on production without asking).
- `custom_pst_finished_at_solo` (only `mostActiveSoloPlayersInMonth()` used it) is dropped **one release later** (the
  old code still runs during the blue-green switch) - a `docs/TODO.md` item, hand-written custom-index migration with
  Jan's OK (`.claude/rules/database.md`).
- No app build needed: everything is web markup inside the shells; the native search screen already exists
  (shells advertising `search`); older shells without it keep the in-page field.

## Risks

- **Cron time** with an all-time scan every 15 minutes - measured first, fallback above.
- **Numbers differ from Home's old Statistics** (solved-at instead of tracked-at; 30 days instead of the calendar
  month) - someone comparing screenshots will see different numbers; the card captions say the window.
- **Most active becomes public-only.** Home's list showed private players masked ("Hidden puzzler" with their counts);
  Community's lists never show them. A private top puzzler disappears from the board - consistent with the players-page
  rule, but visible.
- **Home is thin until Phase 2** (feed only) - accepted by Jan; the desktop layout is the open question 8.
- **Segmented control widths** in 6 locales at 360 dp - the month name keeps "Last month" short; Android uses chips.
- **Stage-B morph** in the apps could reset the selected period (a Stimulus value is not kept) - pinned by a test.
- **Scope change in the apps** is a push today (a new screen per country). Switching to `replace` on a tab root blanks
  on Android (mobile-apps rule) - keep the push in Phase 1 (open question 10).
- **SEO**: the page is indexable; changing its `<title>`/H1 from "Speed Puzzlers" can move its ranking (open question 9).
- **Small countries**: weekly facts for a country with one or two active people describe those people (open question 3).

## Open questions

1. **Periods**: Week = last 7 days, Month = last 30 days (rolling, as the mockup's "in 30 days" and the Puzzles tab's
   switch), Last month = the previous calendar month shown by its name ("November"), All time; default Month - or Month
   as the calendar month to date (what Home's Statistics did)?
2. **"Puzzles finished"**: count each result once (a pair's result = 1 puzzle, Home's old definition, imported results
   in the World), with a country counting a result once when any of its registered people lives there - or count
   person-results (a pair = 2, what the old Spotlight's "solves" did)? Most active stays person-results either way.
3. **Small countries**: hide busiest day, favourite piece count and hours when fewer than 5 people were active in the
   period (Recommended), or show every fact for every country?
4. **Native search in the apps**: the Community page shows a field-shaped row that opens the native search screen with
   the Players chip chosen (`native_search?type=players`, no app build) - and should the top bar's Search icon on the
   Community tab root also open it with `type=players` (a page-level change in `_nav_buttons.html.twig`), or keep the
   global search there? A true `UISearchController` under the iOS large title would need a new shell build - not in
   Phase 1.
5. **Spotlight's other numbers**: drop the solves-per-month sparkline, the "registered · active in 30 days" summary and
   the median best 500 (Recommended), or keep any of them as cards?
6. **Moment chips on Most active** (from This week: new best on 500, 500 puzzles, first result): keep them for Week and
   Month (moments inside the window), none for Last month and All time (Recommended)?
7. **Country page** (`/en/players-from-country/cz`): give it the same facts + Most active + People as the Community
   page with that country (Recommended, Spotlight deleted), or keep the old Spotlight there?
8. **Home layout until Phase 2**: the feed centred at a readable width (`col-lg-8`, Recommended), or keep the half
   width and add a small "This month in the community: N puzzles · M puzzlers → Community" card beside it (one
   precomputed statement)?
9. **Page `<title>` for search engines**: "Community" alone, or something like "Speed Puzzling Community: Puzzlers,
   Numbers and Rankings" (keeps "puzzlers" for the query it ranks for)? The H1 becomes "Community" per the decision.
10. **Scope change in the apps**: keep today's behaviour (choosing a country opens a new screen with Back - Recommended,
    safe on Android) or replace the screen in place (needs a fix for the blank Android tab root first)?
11. **Most active full list**: extend the existing directory (`/en/puzzlers/all?sort=active&period=…&kind=solo`,
    Recommended - one list page, the filters stay) or a page of its own?
12. **Remember the period?** Always open on Month (Recommended, nothing stored), or remember the last period per
    viewer (localStorage, per device)?
13. **Busiest day's clock**: UTC days for the World and the country's main time zone for a country (Recommended), or
    UTC everywhere, or each result's player's own time zone (costlier, more correct)?
14. **"New puzzlers"**: every registration in the period (Recommended, the proposal's number), or only players with
    at least one result (like New faces), or only public ones?
15. **How far the rename goes**: Jan decided the nav label and the page title. Also rename the site search's browse
    chip "Players" (`site_search.browse.players`), the directory's "Back to Players" (`players.directory.back`) and the
    Getting started guide's "Main menu → Players" (Recommended - all three name this page), or leave them?
