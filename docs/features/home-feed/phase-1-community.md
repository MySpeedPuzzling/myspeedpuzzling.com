# Phase 1 - Community: the state of the puzzling world

Part of the Home feed + Community project ([README](README.md), proposal https://claude.ai/artifact/VeHj5ddMbZZmbNs61JK3kp).
Worktree `.claude/worktrees/home-feed-p1`, branch `home-feed-p1-community`, test databases `sp_hf1_test*`.

Status: **built, draft PR waiting for Jan's OK** (2026-12-08; "As built" at the end lists where the build differs). The plan was reviewed for business and design; every open question
and review point is settled in [Decisions](#decisions) at the end and folded into the body below. One decision (the
privacy floor, questions 3 and 18) is listed for Jan in the PR (marked **for Jan**); the build goes ahead with the safe
default.

## Goal

The Players page (`players` route, `/en/puzzlers`, `templates/players/index.html.twig`) becomes **Community**: it opens on
facts and numbers for the world or one country over a period, then Most active, then people - the "who and how much"
tab. Home (`templates/hub.html.twig`) loses its Statistics, Most active and Most solved blocks and keeps only the
activity feed until Phase 2.

Done when:
1. The page has a one-line header (title "Community" + World/Country picker), search (native screen in the apps), a
   Week · Month · Last month · All time switch above both Facts and Most active, fact strips per scope and period, and
   a merged Most active list whose full list has a Solo/All toggle.
2. The navigation label and the page's H1 say "Community" on the web and in the apps, in 6 locales; URLs unchanged,
   no redirects.
3. `GlobalStatistics`, `MostActiveSoloPlayers`, `MostSolvedPuzzles` are gone from Home and deleted, with every class,
   template, translation and test only they used.
4. The read-side guards cover every new surface, the statement budget holds, the cron stays fast.

Out of scope here, owned by the README's "Community follow-ups" row: Records this period, Fastest this month (and
Spotlight's "fastest, people you follow"), rotation of facts, most-finished brand, first tries and personal bests per
period, a country's fastest 500. Also out: the feed and Home's right rail (Phase 2), the `custom_pst_finished_at_solo`
index drop and the unused `community_scope_stats` columns (one release later, `docs/TODO.md`). **No dark mode** - the
site and the apps are light only; the build adds no `prefers-color-scheme`.

## What the page looks like, top to bottom

| # | Section | Today | Phase 1 |
|---|---------|-------|---------|
| 1 | Header | H1 "Speed Puzzlers", search field, scope chips + "Another country…" select (3 lines) | **One line**: H1 "Community" + scope picker (Android: a chip row under the title); then search per platform |
| 2 | Country nudge | "Add your country" (`Players:CountryNudge`) | a notice since 2026-12-24, under the header |
| 3 | Period switch | - | **Week · Month · Nov · All time** (new), above both 4 and 5 on every platform |
| 4 | Fact strips | Spotlight numbers | **Fact cards** per scope × period; "Upcoming events →" as a link line under the strip |
| 5 | Most active | Spotlight "Most active this month" + `Players:ThisWeek` | **One list** per period: 5 rows + "See all" (full list, with Solo/All) |
| 6 | People | Spotlight columns Most followed · New faces + footer links | unchanged content, its own section (`Players:People`) |
| 7 | Suggested for you | `Players:Suggestions` | unchanged |
| 8 | Countries, Country Cup | `Players:Countries`, `Players:CountryCup` | unchanged, **keep their own windows** (Countries: active in the last 30 days; Cup: this calendar month); each heading's caption names its window so nobody expects the period switch to drive them |

The country page (`players_per_country`, `/en/players-from-country/{cc}`) gets sections 3-6 with its country fixed and
no picker; `Players:Spotlight` is deleted. Its `<title>`, H1 and meta description stay as they are (they rank).

## Per platform

Since the end of December 2026 the row of the tab's places stands between the header line and the search, on every platform but the
computer ([shortcuts.md](../../design-system/shortcuts.md)).

The page is one Twig template for all three; markup branches with `is_ios()` / `is_android()` / `is_web()`
server-side (never the JS `html.native-app` class - it flashes). The guideline behind each choice is in brackets.
Every new control has a **≥ 44 pt hit area on iOS and the web, 48 dp on Android** (padding or a pseudo-element; the
scope is the shared pill of `docs/design-system/filters.md`, 36 dp visually): segments, chips, the scope button, See all, the Solo/All toggle, the
sheet's rows.

### iOS (Hotwire Native shell; in `top-bar` shells the page's `<h1>` is the large title)

- **Header line**: large title "Community" left, the scope picker as a trailing filter pill "🌍 World ⌄", as on the web,
  on the same line [HIG: a title with a trailing control; the proposal's mockup]. Overflow rule: the title never
  shrinks or truncates; the button has a max-width and ellipsizes the country name (flag and chevron always visible);
  when the two don't fit (fr "Communauté" + "🇬🇧 Royaume-Uni"), the button wraps under the title instead of squeezing
  it - checked in every locale with the longest country names (de "Vereinigtes Königreich", cs "Spojené království").
- **Scope sheet = a native modal route** (new route `players_scope`, a plain list page): path configuration
  (`NativePathConfiguration`, server-served, no app build) gives it `context: modal` with `modal_style: medium` on iOS
  (half height with grabber, swipe down, dragged to full - the `native_menu` precedent) and a modal on Android.
  Content: **World and your country first** (two taps for the most common switch), then the top 10 countries by
  puzzlers, then all countries A-Z, each with flag and count. **No filter field** in the apps (the WebView reports no
  keyboard and pans a field in a half-height sheet; ~60 countries scroll fine) [HIG sheets for a choice from a long
  list; a `UIMenu` can't be drawn by the web].
- **Search**: a field-shaped row under the title ("Search puzzlers", magnifying glass) that opens the existing native
  search screen with the Players chip chosen (`native_search?type=players`) - the stand-in for the proposal's "native
  search field under the title" (a real `UISearchController` needs a shell build, not in Phase 1). The top bar keeps
  its global Search, as on every page (Jan 2026-12-02: the same actions on every page); the row's label "Search
  puzzlers" says what differs. No in-page live field in the apps.
- **Period switch**: a segmented control, 4 segments, full width [HIG: 2-5 mutually exclusive views], styles of
  `.popular-switch-ios` with a taller hit area. **Since 2026-12-23** every switch of the page (period, Solo/All, the
  Countries order, the Cup measure) is the shared `_seg_switch.html.twig` on all platforms; only the Cup's months stay
  `.players-tabs`. The older descriptions below are history.
- **Fact strips**: one sideways-scrolling row, scroll-snap, the next card peeking [App Store / Health summary cards].
- **Most active**: inset grouped list (rank, avatar, name, value; moment chips on the name's second line), 5 rows, then
  "See all" pushes the full list [HIG lists; push for drill-down].
- **Top bar**: unchanged from today's tab root (top-bar shells: logo, Search, Messages, Notifications, ☰; older shells:
  their own buttons) - `_nav_buttons.html.twig` is not touched.

### Android (Material 3 shell, solid bars, system Back closes overlays first)

- **Header**: the H1 "Community"; under it **a scope chip row**: "🌍 World", "🇨🇿 <your country>" (one tap each, as
  today and in the mockup), "More ▾" (opens the `players_scope` modal), each the shared filter pill; under that
  **a separate period chip row**
  (4 single-select filter chips, check on the selected one). Two rows, each its own `role="group"` with an
  `aria-label`, so the selected period chip is never scrolled off-screen and the two groups never read as one
  [M3 chips; the proposal's Android mockup].
- **Search**: the app bar's search icon (global native search), as the mockup - **no in-page row** in shells with the
  `top-bar` component. Shells without `top-bar` (no Search in the bar on this root) get the field-shaped row as on iOS.
- **Back**: the scope modal is a native modal; system Back closes it.
- **Fact strips / Most active**: as iOS, filled cards (12 dp radius); press states from `_native-app.scss` on link rows
  only - no ripple, no press state on non-link cards.

### Web, phone (< 992 px)

- Header line: H1 + a scope **dropdown button** (the list behind ⋯ of `.claude/rules/components.md`, from the bottom on phones): World, your country (the guest
  guess `players_scope_guess_controller.js` fills it), then the existing country typeahead
  (`country_typeahead_controller.js`, TomSelect, flags and counts). No offcanvas sheet.
- The in-page instant search field (`Players:Search`) stays - the web has no native screen.
- Period switch in the page's existing **`.players-tabs`** look (grey track, white raised tab - the Countries / Cup
  tabs), so the page has one tab design; scrolls in its own box if it ever doesn't fit, never the page.
- Fact cards: one sideways strip below 992 px (16 px gutter, no horizontal page scroll).

### Web, desktop (≥ 992 px)

- Header line: H1 + the scope dropdown (typeahead width capped - players-page gotcha "United Kingdom of Great Britain…").
- Search field under the header at the content width; **the period switch on its own row above Facts and Most
  active**, never in a section heading.
- Fact cards in a wrapping grid (3-4 per row); Most active and People side by side.
- Navigation: the top nav item and the footer link say "Community" (new key `menu.community`).

### Breakpoints

One breakpoint, 992 px (`lg`): below it the strip, above it the grid. The scope control is per platform (apps: modal
route; web: dropdown at every width).

## Definitions

- **Periods** (`Value\CommunityPeriod`, enum `week|month|last_month|all_time`):
  - Week = the last 7 days, Month = the last 30 days (rolling: the mockup's "in 30 days", the Puzzles tab's switch, and
    never a thin default panel on the 1st of a month), Last month = the previous calendar month (a closed, stable
    month: "who led November"), All time.
  - Default shown: **Month**, always (nothing remembered per device); `?period=` opens another panel (query strings
    are already `noindex`).
  - **Labels and captions come from the stored row**, never from render-time `now`: `community_period_stats` stores
    `period_start` / `period_end`, so around midnight on the 1st (and in shared-cached guest HTML) the tab never says
    "Dec" over November's numbers. The All-time caption's start year comes from the row too.
- **Solved at**: the community definition (`CommunityStatsCalculator::resultsSql()`): `LEAST(COALESCE(finished_at,
  tracked_at), now)`; a result known to its month only is in no 7/30-day window but in its Last month; one known to its
  year only is in All time only (`docs/features/data-import/date-precision.md`). Home's Statistics used `tracked_at`, so
  period numbers change a little (a history backfill typed in today is no longer this month's puzzling).
- **Puzzles finished**: results that count as a solve (`CountsAsSolve`), **each result once** (a pair's result is one
  puzzle - Home's old definition). Exact SQL contract:
  1. A result-level set, one row per `time_id`, from all results including `player_id IS NULL` (tracker-less
     imported) - pieces, `seconds_to_solve` / seconds puzzled and solved-at come **from the result row**, so a
     country's hours are right even when only a non-tracking pair member lives there.
  2. A membership set `(time_id, country)` from the tracker and every registered member, `DISTINCT` per (time_id,
     country).
  3. The **World row from set 1 alone** (never the `()` grouping set of set 2, which would drop unregistered results and
     count pairs twice); country rows from set 2 joined to set 1, each result once per country.
  Suspicious results never. **Relay results count** like any team result (`IsRelayResult`: everywhere except the
  puzzle's own pages) - a relay's two puzzles are two results, so two puzzles in the facts and two in Most active.
- **Registered members of imported results are credited**: `resultsSql()`'s member branch changes
  `member.player_id <> t.player_id` to `IS DISTINCT FROM`, so a registered (claimed) member of a tracker-less result
  gets a person-result (Most active, their country's facts) as they already see it on their profile. Anonymous members
  are never named. This moves today's Cup and Countries numbers a little upward on deploy - said in the PR.
- **Pieces placed**: `CountsAsSolve::piecesPuzzled()` per result once (unfinished results' placed pieces count).
- **Hours on the clock**: seconds of timed results per result once (clock time, not person-hours); relax solves have no
  time and add nothing - the card says "hours on the clock".
- **Countries puzzling** (World only): distinct countries among the people with a finished result in the period.
- **New puzzlers**: accounts registered in the period - `player.user_id IS NOT NULL`, not deleted or anonymized; store
  review accounts (`CreateReviewAccountHandler`) left out if the build finds a way to recognise them (they have no
  marker today; a handful, so no new column for them). Private players counted (an aggregate). For a country: by the
  profile country now.
- **Busiest day**:
  - Week: the **date** with the most puzzles ("Sat 5 Dec", its own caption key).
  - Month and Last month: the **weekday** ranked by its average per occurrence in the window (a 30/31-day window has
    some weekdays five times; raw counts would favour them). As built, Month's weekday looks at the **last 28 full
    days** (today, not over yet, left out): every weekday exactly four times. The 30-day window starts at the run's time
    of day, so its first date holds no finished day and must not count as an occurrence. Its sentence still says "in
    the last 30 days" (the panel's window); the 28 days are inside it.
  - All time: not shown (always the weekend).
  - The day of a result is **its own finished day as entered** - `finished_at` is a calendar day at 00:00 and is never
    converted (player-timezone.md); converting it moved every result west of UTC to the day before. Only a result
    without `finished_at` falls back to its `tracked_at` moment, on the scope's calendar: UTC for the World, the
    country's main time zone (`CountryCode::defaultTimezone()`) for a country. "Today" for leaving it out is the UTC
    date, so for a country west of UTC the last of the 28 days can still be running for a few hours.
  - Only results known to their day count (`day_at`): an import known to its month stands on the 1st
    (date-precision.md) and would make that weekday the busiest. Puzzles, pieces and hours of Last month still count
    it.
- **Favourite piece count**: the piece count with the most puzzles finished in the period, with its share.
- **Country rank / share** (country only): rank among countries by puzzles finished in the period, and its share of the
  World's puzzles.
- **Most active**: person-results (the tracker plus every registered pair/team member, each once), the count of
  finished results in the period, ties by pieces in the period, then last solved, then id. **Solo** counts only solo
  results. **Public profiles only, for everybody** (the players-page rule); hidden players filtered inside the ranked
  list so ranks close up. Ranking opt-out does not remove anyone (as today). Moment chips (new best on 500, 500
  puzzles, first result) only on Week and Month, from moments inside the window.
- **Small communities - privacy floor** (**for Jan**, built with this default): for a country with **fewer than 5 people
  active in that period**, the period shows **no fact cards at all**, only one calm line ("Fewer than 5 puzzlers from
  Iceland were active this week.") - the same line for 0-4 active people, so it never tells whether anyone was active. A tiny country's weekly number is effectively one person's activity, which a
  private profile otherwise hides. It applies to every period, All time included; the World is never small. The
  existing "small and growing" note (under 15 active in 30 days, an encouragement) stays; the two thresholds do
  different jobs (privacy floor vs tone).

## The fact cards

Always: **Puzzles finished** · **Pieces placed** · **Hours on the clock**. Then:

| World | A country |
|-------|-----------|
| Countries puzzling | Rank among countries (#4 of 60) |
| New puzzlers | Share of the world's puzzles (7.6 %) |
| Busiest day (not All time) | New puzzlers |
| Favourite piece count | Busiest day (not All time) |
| | Favourite piece count |

- "Upcoming events →" is period-free: a link line under the strip, not a card.
- Dropped from the page: the solves-per-month sparkline, the "registered / active in 30 days" summary, the median best
  500 (their `community_scope_stats` columns stay computed until the follow-up release drops them, `docs/TODO.md`).
- **Card anatomy**:
  - The big value is short ("500", "38.3k", "Sat"); everything else goes into the caption ("pieces · 41 % of
    puzzles"). The locale's compact number form (`Spotlight::compactNumber()`, moved).
  - The full sentence is the card's accessible name ("38,288 puzzles finished in the last 30 days") and also a
    visually-hidden span - never only a `title`.
  - Fixed min-height, caption line-clamped to 2, so switching periods or locales never changes the strip's height.
- **Strip**: `role="list"` with an `aria-label`, keyboard-scrollable (`tabindex="0"`) on the web, cards sized
  `calc((100% - gaps) / 2.3)` so one always peeks at 320/390/430 px, `scroll-padding-inline: 16px` (an edge drag on a
  pushed iOS screen still pops it), no scrollbar.
- **Contrast** (WCAG AA): captions ≥ 12 px in `$gray-700`; links ("See all", "Upcoming events →") in a colour that
  passes on white (not `$primary` #fe696a at 12 px - use the theme's darker link colour or ≥ 14 px bold darker coral);
  a highlighted card's number passes on its tint; Android chip outlines ≥ 3:1. New SCSS uses SCSS variables or
  `--cz-*`, never `--bs-*`.
- **Empty and small states**: one calm line per panel instead of "0" cards - for a country the privacy-floor line
  covers 0-4 active people (`players.facts.below_floor`); the World's `players.facts.empty` ("No puzzles finished this
  week yet.") is for a World period with nothing in it. The panel's min-height is kept so a switch doesn't jolt the
  page. Most active's empty line is its own key.

## Data

### New table `community_period_stats` (entity `CommunityPeriodStats`, migration generated by `doctrine:migrations:diff` against a scratch DB)

One row per (scope, period), rebuilt by the existing 15-minute cron (`myspeedpuzzling:recalculate-community-stats`,
`RecalculateCommunityStats` → `CommunityStatsCalculator::recalculate()` gets a third step `recalculatePeriods()`).

| Column | Type | Meaning |
|--------|------|---------|
| `scope` | varchar, PK | `world` or the lowercase country code (as `community_scope_stats.scope`) |
| `period` | varchar, PK | `week`, `month`, `last_month`, `all_time` |
| `period_start` | timestamp | window start (for All time: the first counted result's solved-at, so "since %year%" comes from the row) |
| `period_end` | timestamp | window end (the run's `now`, or the month's end) |
| `puzzles` | int | puzzles finished (definition above) |
| `pieces` | bigint | pieces placed |
| `seconds` | bigint | time on the clock |
| `puzzlers` | int | people with a finished result in the period (the privacy floor reads it) |
| `countries` | int null | World only |
| `new_puzzlers` | int | |
| `busiest_day` | date null | Week only |
| `busiest_weekday` | smallint null | ISO 1-7, Month / Last month |
| `busiest_puzzles` | numeric null | count (Week) or average per occurrence |
| `favourite_pieces` | int null | |
| `favourite_pieces_puzzles` | int null | for the share |
| `country_rank` | int null | country only |
| `computed_at` | timestamp | bumped on every run |

Native SQL, one bulk statement, on purpose (the rule's bulk exception, as the calculator's existing comment says). The
table is small (~60 scopes × 4), so the step **upserts every row and always bumps `computed_at`**, then deletes rows with
`computed_at < :now` (stale scopes) - the `community_scope_stats` pattern. ("Write only when changed" stays the rule for
`community_player_stats`, not this table.)

### `community_player_stats`: new columns for Most active per period and kind

Present: `solves7d`, `pieces7d`, `solves30d`, `solves_last_month`, `pieces_last_month`, `solved_total`, `pieces_total`.
New: `pieces30d`, `solo_solves7d`, `solo_pieces7d`, `solo_solves30d`, `solo_pieces30d`, `solo_solves_last_month`,
`solo_pieces_last_month`, `solo_solved_total`, `solo_pieces_total` (int, default 0). The upsert keeps "rewrite only when
a value changed".

### Cost of the cron

Today 2.8 s per run on a production copy (523k results). The period step scans the same results once more (all time
included). Budget: **+1.5 s at most**, measured as the real command on a production copy before the PR leaves draft
(the gate; the review did not measure it). If All time is too slow, its counts come from per-player totals
(`community_player_stats`) where they allow it and its favourite piece count is computed hourly. No new index on
`puzzle_solving_time`.

## Code: add, change, delete

### Add

| Kind | Name | What |
|------|------|------|
| Value | `Value\CommunityPeriod` | enum + window bounds for a `now`, label/caption keys, `fromQuery()` (unknown = Month) |
| Value | `Value\MostActiveKind` | `all` / `solo` (full list toggle) |
| Entity | `Entity\CommunityPeriodStats` | the table above (written by SQL only, read by a query) |
| Service | `CommunityStatsCalculator::recalculatePeriods()` | the bulk statement |
| Query | `Query\GetCommunityFacts::forScope(CommunityScope)` | one statement: the scope's 4 rows + the World's 4 rows (for the share) |
| Results | `Results\CommunityFacts`, `Results\CommunityPeriodFacts` | DTOs: `isBelowPrivacyFloor()`, share, cards list, window labels from the row |
| Query | `Query\GetMostActivePeople::forScope(CommunityScope)` | one statement: the 4 periods' top 5 (UNION ALL over `community_player_stats`, `HiddenPlayers` inside each ranked list), moment chips for Week/Month joined for just those people |
| Query | `Query\GetPlayersDirectory` | `sort=active` gains `period` + `kind` (`PlayersDirectoryCriteria`) |
| Route | `players_scope` (controller `PlayersScopeController`) | the apps' scope sheet page (list of scopes; `noindex`), path configuration entry in `NativePathConfiguration` |
| Component | `Players:Facts` | fact cards, all 4 periods rendered, `data-tab-period` per panel |
| Component | `Players:MostActive` | the merged list, all 4 periods rendered; rows through `players/_person.html.twig` |
| Component | `Players:People` | Most followed + New faces (what is left of `Spotlight`) |
| Template | `players/_header.html.twig`, `players/_period_switch.html.twig` | header line + picker per platform, the switch (`_seg_switch.html.twig`) |
| Stimulus | reuse `players_tabs_controller.js` | group `period` on a wrapper around switch + Facts + MostActive (no request on a switch) |
| SCSS | `assets/styles/players/_facts.scss`, `_most-active.scss`, `_header.scss` (rework) | |

### Change

- `templates/players/index.html.twig` - the new order; title/H1 keys; the period wrapper; `?period=` as the initially
  shown panel.
- `PlayersController` - passes `period` (`CommunityPeriod::fromQuery()`); nothing else.
- `templates/players/_scope_switch.html.twig` → the header's picker (apps: link to `players_scope`; Android: World /
  your country / More chips; web: dropdown). Scope changes in the apps: **from the tab root a country pushes** (as
  today); **from a pushed country screen another country replaces it** (`data-turbo-action="replace"` - only tab roots
  blank on Android) **and World goes back** (recede to the root). A tap inside the `players_scope` modal dismisses it
  and visits on the screen below - the build walks push, replace and recede on both shells; if one doesn't hold, the
  fallback is a push (today's behaviour) and it is noted in the PR.
- **Native search with the Players chip** (web-side only; both shells take the page's `placeholder` in `connect`):
  `NativeSearchController` applies `?type=` only when `q` is non-empty, and `site_search_controller.js` takes the type
  from the filters row, which renders only with two or more result kinds - so `native_search?type=players` opened
  empty would start on All. Change `NativeSearchController`, `site_search/native.html.twig` (carry the type when empty,
  "Search puzzlers" as the placeholder sent by `native_search_controller.js`), `site_search_controller.js` (type from a
  data attribute); keep `SiteSearchQueryBudgetTest` green.
- `templates/components/Players/Search.html.twig` / `_search.html.twig`:
  - web: as today;
  - iOS (and Android shells without `top-bar`): a field-shaped link to `native_search?type=players`;
  - Android with `top-bar`: nothing;
  - shells without `search`: the in-page field as today;
  - with `?search=` (site search's "all players" link) every platform still renders the results with a "Results
    for …" line and a clear ✕.
- `players_per_country.html.twig` - sections 3-6 with the country fixed; titles unchanged.
- `templates/players/_directory*` / `Players:Directory` - the Most active full list, server links
  `?sort=active&period=…&kind=…` (shareable, Back-friendly, no JS). Per platform: iOS a segmented period control plus a
  small Solo/All segmented toggle; Android a period chip row and a Solo/All chip row; web `.players-tabs` for both. The
  bare, indexable `/en/puzzlers/all` and its `active=1` filter rank by **Month** (rolling 30 days, `solves30d` /
  `pieces30d`) instead of `solves_this_month`, so "See all" from the default panel shows the same list as the page.
  Each row's count and its label follow the chosen period and kind ("12 puzzles in the last 30 days", "3 solo in
  November"), never `solves_this_month`, so the list never looks mis-sorted.
- `templates/hub.html.twig` - remove the three components; the feed column becomes `col-lg-8 offset-lg-2`.
- Rename (new key, so other uses keep their word): `menu.community` "Community" in `templates/base.html.twig` (web
  nav), `templates/_footer.html.twig` and `error404.html.twig`. `menu.players` stays "Players" for
  `templates/components/GlobalSearch.html.twig:40` (the overlay older app builds still use - a heading over a list of
  people). `puzzlers.title` becomes "Community", which also makes `templates/players/card.html.twig:21`'s back link
  "← Community" (intended).
- `Services\Native\NativeSnapshotPolicy` - reasons for `players` (new sections) and `hub` (no more most active / most
  solved / statistics). The selected period survives the stage-B background morph because `native_page_refresh.js`
  keeps `aria-selected` and the panels' `hidden`: **segment, chip and tab styles key on `[aria-selected="true"]`, never
  on an `.active` class**; pinned by a `NativePageRefreshScriptTest` case.
- Docs:
  - `docs/features/players-page/README.md`: "Hub not touched" and "never list a single result" rows, the section list,
    budgets.
  - `.claude/rules/features/players.md`: the Players page entry rewritten as "Community page" (25,095 of 35,000
    characters - replace, don't append).
  - `docs/features/live-activity-feed.md` and the homepage notes, where they mention the removed blocks.
  - `docs/features/puzzle-overview/popular-puzzles.md`: decision 5 ("the home page stays as is") gets a dated note.
  - `docs/database-indexes.md`: `custom_pst_finished_at_solo` now unused.
  - `docs/features/list-difficulty-and-my-list-filter.md`: the row "Most solved puzzles (Hub)".
  - `docs/performance-optimizations.md`: its mentions.
  - `docs/features/xp-levels/ux-polish/touchpoints-audit.md`: E9.
  - `docs/TODO.md`: the `MostActiveSoloPlayers` 64-80 ms line is resolved by deletion; add the follow-up release items.
  - `Query/GetPopularPuzzles.php`: its comment citing `GetMostSolvedPuzzles::topInMonth()`.

### Delete (unused after the change - verify each with a grep before deleting)

- Components + templates: `Component/GlobalStatistics.php`, `Component/MostActiveSoloPlayers.php`,
  `Component/MostSolvedPuzzles.php`, their `templates/components/*.html.twig`; `templates/_most_active_player_row.html.twig`;
  `Component/Players/ThisWeek.php` + template + `assets/styles/players/_this-week.scss`; `Component/Players/Spotlight.php`
  + template + `_spotlight.scss`; `players_spotlight_more_controller.js` if nothing else uses it (Most active has no
  "Show more" any more).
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
| Blocked players | `GetMostActivePeople` and the directory's period/kind sort embed `HiddenPlayers::sqlExclude()` inside each ranked list; facts are aggregates | `PlayersPageCanaryTest` + `BlocklistCanaryTest`: the blocked player in no Most active list of any period, scope or kind for the blocker, present for a bystander |
| Private profiles | Most active and the full list are public-only for everybody (`p.is_private = false` raw, in `PrivateProfileQueryCoverageTest::RAW_COLUMN` with the players-page reason); no DOM id or data-* carries a masked player's id; the privacy floor hides a tiny country's period facts | `PrivateProfileCanaryTest` + `PlayersPageCanaryTest`: a private player (even with the viewer on the allow list) in no list, every period, both kinds; `CommunityFactsTest`: a country with 4 active people shows no cards |
| Suspicious times | `resultsSql()` already excludes them | `CommunityFactsTest`: a suspicious result changes no fact |
| Tracker-less results | counted in World facts; registered (claimed) members credited like any team member; anonymous members never named | `TrackerlessTimeCanaryTest::testStatisticsCountThem` extended with the World facts; a new case: a claimed member of an imported result in Most active and in their country's facts |
| Unfinished results | not a solve, their pieces/seconds count | `UnfinishedResultsAreInvisibleTest`: the facts + Most active replace the removed boards |
| Date precision | month-only results in no 7/30-day window (in their Last month), year-only in All time only | `DatePrecisionReadersTest` with the facts and Most active |
| Relays | count like any team result | `CommunityStatsCalculatorPeriodsTest`: a relay = 2 puzzles, 2 in Most active |
| Drafts | upcoming events link keeps `IsCompetitionPubliclyVisible` (`GetUpcomingEventsCount`, unchanged) | `DraftCanaryTest` already covers the page |
| Series picks, custom values, shared collections, galleries, copy photos | not read | - |
| Escaping | country and player names through the existing partials; no `|raw` with user text | `HtmlEscapingCanaryTest` if a new `|raw` translation carries a value |
| Readers classified | the new calculator statement reads `puzzle_solving_time` | `SolvingTimeReadersAreClassifiedTest` |

The Home (`/en/hub`) stays in `BlocklistCanaryTest` / `PrivateProfileCanaryTest` for its feed.

## Statement budget (`PlayersPageQueryBudgetTest`)

| Page | Today | Phase 1 |
|------|-------|---------|
| Community, guest, world | 5 | **5**: countries, facts (8 rows), upcoming events, Most active (4 lists + chips), People |
| Community, guest, country | 5 | 5 |
| Community, signed in | 10 | 10 → **9 + the suggestions frame 3** (2026-12-09: Suggested for you loads after the page) |
| Country page | 5 | ≤ 6 |
| `players_scope` | - | 1 (countries) |
| Directory, Most active full list | 2 | 2 |
| Home (hub) | the three lazy components were 3 extra requests | 0 extra requests |

Each statement reads the precomputed tables only - no aggregation over `puzzle_solving_time` per request. Timed on a
production copy, warm, median of 15 (players-page "Measured" table extended) - a gate before the PR leaves draft.

## Caching and rollout timing

- Everything listed is precomputed every 15 minutes (as today).
- **The person lists are cached** (2026-12-09, `CommunityPeopleLists`): Most active and People joined every counted
  player with the player table on every render - production, World: 19 ms and 9.5 ms of a 55 ms server time (guest,
  straight to a web container), a country 2-3 ms each. Now:
  - one entry per list and scope in `community_people_cache` (cache.app = Redis): the statement's rows with
    `SPARE_ROWS` (5) more per list, and the run's `community_period_stats.computed_at` (every table of a run carries
    the same one); key `community_people_v1_{most_active|spotlight}_{scope}` (bump `v1` with the rows' columns), an hour;
  - the cron (`myspeedpuzzling:recalculate-community-stats`) dispatches `RefreshCommunityPeopleLists` after the run
    committed: the world and every country with a registered player are rebuilt before the first visitor asks (a miss
    builds on the request - one statement, as before);
  - every render passes a read-time guard, one statement by primary key (`GetCommunityListedPlayers`, 0.05 ms for the
    world's 28 people): a cached person is listed only while public, in the scope's country and not hidden, with the
    name, code, country and avatar of now - a profile made private disappears on the next render, not at the next
    run. The same statement reads the run the database holds: an entry of another run is rebuilt on the spot;
  - the ranks close up over whoever the guard left out (RANK / ROW_NUMBER as in the statements); a list the guard left
    shorter than shown while more people may follow is read live;
  - a viewer who hides somebody never reads nor writes the cache - their lists are the live statements, filtered
    inside each ranked list (an entry never depends on who asked; `refresh()` refuses such a viewer);
  - statement counts unchanged (guest 5, country page 6); `PlayersPageQueryBudgetTest` also pins the cached path (the
    lists' own statements do not run), `CommunityPeopleListsTest` the guard, the run check, the fall-back and the
    blocklist rule.
  - Measured locally (production kernel kept warm like a worker, a copy of the dev database, p50 of 40, guest): World
    23.9 -> 11.3 ms, `?scope=cz` 25.1 -> 13.1 ms, country page 20.6 -> 14.2 ms; production's World is expected to lose
    the ~28 ms of the two statements (re-measure straight to a web container after the deploy).
- Guest HTML stays shared-cacheable (`AnonymousCacheHeadersSubscriber`, `s-maxage`): all four periods are in the HTML
  and switched in the browser; labels come from the stored rows, so cached HTML never mixes a month name with another
  month's numbers.
- Apps: `players` stays a stage-B route; rows keep stable ids (`most-active-{period}-{playerId}`,
  `fact-{period}-{key}`) for `RefreshedPageRowIdsTest`.
- **Until the first cron run after the deploy** (≤ 15 minutes) a scope without a `community_period_stats` row renders
  **neither Facts nor Most active** (the new solo/30-day columns are 0 then) - the page shows People and the rest.
  Running the recalculation as a deploy step is Jan's call (never run on production without asking); not needed.

- **Suggested for you loads after the page** (2026-12-09): `GetSuggestedPlayers` costs 25-45 ms + ~4 ms planning on
  production for every signed-in render (per viewer: blocks both ways, favorites, privacy - never shared). The page holds
  a placeholder of the section (`players/_suggestions_frame.html.twig`: the head, cards of the real cards' height, as many
  as shown at that width, no animation) in a `target="_top"` frame whose `src` is `players_suggestions?return=<page>`
  (`PlayersSuggestionsController`, `ReturnUrl` - Favorite comes back to the page); a guest gets no frame. In the apps the
  page-cache refresh never morphs a loaded `turbo-frame[src]`. When there is nobody to suggest the frame comes back
  empty and the placeholder goes - the one case where the page below moves.

## Translations (all 6: en, cs, de, es, fr, ja)

Changed values:

| Key | en today → en | cs | de | es | fr | ja |
|-----|---------------|----|----|----|----|----|
| `menu.community` (new; nav, footer, 404) | Community | Komunita | Community | Comunidad | Communauté | コミュニティ |
| `puzzlers.title` (H1, card back link) | Speed Puzzlers → Community | Komunita | Community | Comunidad | Communauté | コミュニティ |
| `puzzlers.meta.title` (`<title>`) | Speed Puzzlers Worldwide → **Community - Speed Puzzlers Worldwide** | the locale's community word + today's title | | | | |
| `puzzlers.meta.description` | rewritten for facts by period + Most active, keeps "puzzlers" | | | | | |
| `site_search.browse.players` | Players → Community (the chip opens this page) | | | | | |
| `players.directory.back` | Back to Players → Back to Community | | | | | |
| `onboarding.guide.favorites.*` | Main menu → **Players** → Main menu → **Community** | | | | | |

`menu.players` keeps "Players" (GlobalSearch heading). The community word in each locale is the apps' tab title
`native_app.titles.community` (pinned by `NativeTitlesTest`). "Players in %country%" and every "players"/"puzzlers" that
means people stay. The build re-checks the 6 catalogues with a grep for the old words.

New keys (en drafts; translated in one pass at the end, `.claude/rules/translations.md`):
- **Period labels** (`players.period.*`), written short for 4 segments at 320 px (≈ 8 characters of 13 px semibold
  each):

  | | en | cs | de | es | fr | ja |
  |---|---|---|---|---|---|---|
  | week | Week | Týden | Woche | Semana | Semaine | 週 |
  | month | Month | Měsíc | Monat | Mes | Mois | 月 |
  | last_month | the month abbreviated, ICU `LLL` ("Nov", "lis", "Nov.", "nov", "nov.", "11月") | | | | | |
  | all_time | All time | Vše | Gesamt | Todo | Tout | 全期間 |

  The full month name stays in the caption and the accessible name. Fallback: the web switch scrolls in its own box,
  never the page.
- `players.period.window.*` captions from the stored row: "in the last 7 days", "in the last 30 days", "in %month%",
  "since %year%".
- `players.facts.*`: `title`, `puzzles`, `pieces`, `hours` ("hours on the clock"), `countries`, `new_puzzlers`,
  `busiest_date` (Week), `busiest_weekday` (Month / Last month), `favourite_pieces` ("pieces · %share% % of puzzles"),
  `country_rank` ("#%rank% of %count% countries"), `world_share`, `upcoming_events`, `empty`, `below_floor` ("Fewer
  than 5 puzzlers from %country% were active %window%."). Plurals in ICU/Symfony form, checked for every count in
  every locale.
- `players.most_active.*`: `title`, `title_country` ("Most active in %country%"), `window` (the heading's caption, e.g.
  "last 30 days" / "November" / "all time"), `value` ("{1}1 puzzle|…"), `solo` "Solo", `all` "All", `full_list` **"See
  all"** (never a second "All" next to the Solo/All toggle), `chip.*` (moved from `players.this_week.chip.*`), `empty`.
- `players.scope.*`: `sheet_title` "Show numbers for", `more` "More", `your_country`, `top`, `all_countries`;
  `players.search.native` "Search puzzlers".
- Words to keep: never "rival"; "puzzlers" in es "puzzleros", fr "puzzleurs".

## Tests to add

- `tests/Value/CommunityPeriodTest.php` - windows at month boundaries, January → December of last year, `fromQuery()`.
- `tests/Services/Community/CommunityStatsCalculatorPeriodsTest.php` - fixtures with known results:
  - each period's puzzles/pieces/seconds;
  - **a pair whose tracker is from CZ and whose member is from DE: 1 puzzle in the World, 1 in CZ, 1 in DE, the same
    seconds in each**;
  - an imported result in the World; its claimed registered member credited in their country and in Most active;
  - a relay = 2 puzzles; suspicious none; unfinished: pieces and seconds yes, puzzles no;
  - busiest day: Week's date; for a month **with five Sundays**, the weekday by average per occurrence; the country's
    time zone;
  - favourite piece count; country rank;
  - the stored window: a run at the month boundary stores the new Last month with its own `period_start` /
    `period_end`;
  - stale scope deleted, an unchanged row kept (`computed_at` bumped).
- `tests/Query/GetCommunityFactsTest.php` (privacy floor at 4 vs 5 active people, labels from the row),
  `tests/Query/GetMostActivePeopleTest.php` (order, ties, solo vs all, public-only, hidden filtered inside the ranking so
  ranks close up, chips only Week/Month and only from the window).
- `tests/Controller/PlayersControllerTest.php` extended - header, all four panels present, `?period=` initial panel,
  iOS markup (search row, no live field), Android top-bar markup (no search row; World/country/More chips), `?search=`
  in the apps still lists; "See all" links carry their own period.
- `tests/Controller/PlayersScopeControllerTest.php` - World and your country first, the guest guess, `noindex`.
- `tests/Controller/HubControllerTest.php` - none of the three blocks; feed present.
- A rename test: the nav/footer say "Community" and the GlobalSearch heading still says "Players" in all 6 locales.
- Existing page tests rewritten or deleted with their sections: `PlayersSpotlightTest.php`, `PlayersThisWeekTest.php`,
  `PlayersControllerTest.php`, `PlayersPerCountryControllerTest.php`, `PlayersPageLocalesTest.php`,
  `PlayersSearchPageTest.php` (apps variant), `PlayersDirectoryControllerTest.php` (period + kind; bare list = Month).
- `NativePathConfiguration` tests for `players_scope` (iOS `modal_style: medium`, Android modal); `NativeSnapshotPolicy`
  reasons; `NativePageRefreshScriptTest` (selected period survives the morph).
- Canary and budget tests from the tables above; `RefreshedPageRowIdsTest` ids; `NativeTitlesTest` unchanged.
- Browser check (headless, iframe wrapper): **320 px and 390 px** with iOS and Android user agents, the web at 320,
  390 and 1280 px, in **all 6 locales** - switch labels without ellipsis, header line overflow rule with the longest
  country names, no horizontal page scroll, a card always peeking; iOS Larger Text (200 % text zoom) for the switch.

## Build order (inside the phase)

1. Data: `CommunityPeriod`, entity + diff migration (scratch DB), the `IS DISTINCT FROM` member fix, calculator step,
   columns, tests; measure the cron on a production copy.
2. Queries: `GetCommunityFacts`, `GetMostActivePeople`, directory period/kind; coverage allowlists.
3. Page: header + picker per platform, `players_scope` + path configuration, search per platform, period switch, Facts,
   MostActive, People; country page.
4. Home: remove the blocks, layout, delete everything unused, tests updated.
5. Rename + translations (6 locales), native snapshot reasons, docs and rule files, `docs/TODO.md` follow-ups.
6. Review: canaries, budget, browser renders per platform, scope navigation walk on both shells, cron timing - then the
   PR (draft until Jan's OK).

## Rollout

- **No feature flag** (the popular-puzzles precedent, decision 7): the PR waits for Jan's OK, a revert is the rollback.
  Nothing to add to `docs/features/feature_flags.md`; the PR says "no flag, revert = rollback".
- The migration only adds a table and columns (blue-green safe). The cron fills them within 15 minutes; until then the
  page hides Facts and Most active (above).
- One release later (`docs/TODO.md`): drop `custom_pst_finished_at_solo` (hand-written custom-index migration with
  Jan's OK, `.claude/rules/database.md`) and the `community_scope_stats` columns nothing reads any more
  (`median_best500_seconds`, `puzzlers_with500`, `solves_prev30d`, `registered_players`, `new_faces14d`, scope-level
  `monthly_solves`) with their computation - kept in Phase 1 because the old code still reads them during the
  blue-green switch. `active30d` stays (Countries, Cup).
- No app build: everything is web markup and server-served path configuration; the native search screen already
  exists (shells advertising `search`); older shells keep the in-page field.
- The PR lists for Jan: the **for Jan** decision (privacy floor), the Cup/Countries numbers moving with the member fix, numbers
  differing from Home's old Statistics, the `<title>` change (check Search Console queries per locale before merge),
  and the optional deploy-step recalculation.

## Risks

- **Cron time** with an all-time scan every 15 minutes - measured first, fallback above.
- **Numbers differ from Home's old Statistics** (solved-at instead of tracked-at; 30 days instead of the calendar
  month) - the card captions say the window.
- **Month and Last month overlap** for most of a month (rolling 30 days vs the closed previous month) - accepted:
  Last month is the stable, finished month; captions name both windows.
- **Most active becomes public-only.** Home's list showed private players masked; Community's lists never show them.
- **Home is thin until Phase 2** (feed only) - accepted by Jan.
- **Native modal → screen below navigation** (`players_scope` dismiss + push/replace/recede) - walked on both shells,
  fallback push.
- **SEO**: the H1 changes from "Speed Puzzlers" to "Community"; the `<title>` keeps "Speed Puzzlers Worldwide".

## Decisions

Decided 2026-12-08 by the phase's product lead, following Jan's 2026-12-08 decisions, CLAUDE.md and the memory rules;
platform-native, simpler and reversible options preferred. **For Jan** = built with the safe default, listed in the PR.

### The planner's questions

1. **Periods**: Week = last 7 days, **Month = last 30 days (rolling)**, Last month = the previous calendar month, All
   time; default Month. *Why*: the approved mockup says "in 30 days" on both platforms and the Puzzles tab's switch is
   rolling; a calendar month to date would make the default panel thin on the 1st-3rd and, with the privacy floor,
   blank for most countries early in every month, and a busiest weekday is undefined in a window under 7 days. The
   overlap with Last month is accepted (a stable, finished month).
2. **Puzzles finished = each result once** (pair = 1; World from all results; a country counts a result once when any
   registered person lives there); Most active = person-results. *Why*: what Home's Statistics showed; the exact SQL
   contract is in Definitions.
3. **Small countries**: below 5 active people in a period, **no fact cards at all** for that period (one calm line),
   not only busiest day / favourite / hours. **For Jan** (privacy). *Why*: a tiny country's weekly puzzles and pieces
   are one person's activity, which a private profile hides; hiding more is the safe, reversible default.
4. **Native search**: iOS gets the field-shaped "Search puzzlers" row opening `native_search?type=players`; the top
   bar's Search stays global everywhere; Android (top-bar shells) has no in-page row and uses the app bar's search, as
   in its mockup. *Why*: Jan's 2026-12-02 decision keeps the same bar actions on every page, so no per-page bar URL; the
   two mockups show exactly this; "Search puzzlers" names what the row does differently.
5. **Spotlight's other numbers** dropped (sparkline, registered/active summary, median best 500); their columns go in
   the follow-up release. *Why*: each fact card says one thing worth reading; Phase 2's "Day in numbers" carries a
   chart; the median best 500 belongs to the leaderboard.
6. **Moment chips** only on Week and Month. *Why*: moments are news; on Last month and All time they'd be stale.
7. **Country page** gets the same Facts, Most active and People with the country fixed; Spotlight deleted; its
   titles unchanged. *Why*: one look for "a country's numbers", one component less to keep alive; titles rank.
8. **Home until Phase 2**: the feed centred, `col-lg-8 offset-lg-2`, no extra card. *Why*: simplest; the right rail is
   Phase 2's (and would reuse `_community_today.html.twig` then).
9. **`<title>`**: "Community - Speed Puzzlers Worldwide" (localized); H1 "Community"; meta description keeps
   "puzzlers"; country pages keep their titles. *Why*: Jan decided the label and title become Community; keeping
   today's words after it protects the queries the page ranks for. Search Console check per locale before merge (in
   the PR).
10. **Scope change in the apps**: from the tab root a country pushes; from a pushed country screen another country
    replaces it and World goes back to the root. *Why*: no Back stack of scopes (neither HIG nor M3 treats a filter as
    history), and it avoids the blank-Android-tab-root bug (only roots blank); fallback push if the walk fails.
11. **Most active full list**: the existing directory with `?sort=active&period=…&kind=…` (server links); the bare
    indexable list ranks by Month (30 days). *Why*: one list page, filters kept; "See all" then matches the page.
12. **Remember the period**: no - always Month, `?period=` for links. *Why*: nothing stored, nothing stale, no blip.
13. **Busiest day**: UTC for the World, the country's main time zone for a country; Week shows the date, Month/Last
    month the weekday by average per occurrence, All time none. *Why*: correct without per-player cost; averages fix
    the five-Sundays bias; All time is always the weekend.
14. **New puzzlers**: every account registered in the period (`user_id IS NOT NULL`, not deleted/anonymized, review
    accounts out if recognisable), private ones counted. *Why*: matches the proposal's ~21 a day; an aggregate; the
    sandbox has its own database.
15. **Rename reach**: also the site search's browse chip, "Back to Community", the Getting started guide, the footer
    and the 404 page - through a new key `menu.community`; GlobalSearch keeps "Players". *Why*: all of them name this
    page; the GlobalSearch heading names people.

### The reviewers' questions

16. **Imported results credit their registered members** (`IS DISTINCT FROM`). *Why*: Jan decided Most active counts
    every result, and claimed imported results already show on the member's profile; imported = official. Cup and
    Countries numbers move a little - said in the PR.
17. **Month/Last month overlap**: rolling Month kept (see 1).
18. **Tiny countries' Week facts**: hidden by the privacy floor (see 3), in every period.
19. **Countries tiles and Country Cup keep their own windows**, captioned. *Why*: "the rankings" the switch drives is
    Most active; re-windowing the Cup is a separate product change.
20. **iOS scope picker = a native modal route** (`players_scope`, `modal_style: medium` on iOS, modal on Android).
    *Why*: real detents, grabber, swipe-down and Back for free; server-served path configuration, no app build; the
    `native_menu` precedent - and the untested offcanvas-under-glass case is avoided.
21. **Search entry**: see 4.
22. **One-tap scope**: Android keeps World + your country as chips plus "More ▾"; on iOS World and your country are the
    sheet's first rows; the web dropdown lists them first. *Why*: the Android mockup and today's one-tap switch; iOS
    follows its mockup (a pull-down button).
23. **The Community tab opens on World**. *Why*: as today; the own country is one tap away.
24. **Scope change from a pushed screen**: see 10.
25. **Period labels**: Week · Month · the abbreviated month (`LLL`) · All time, short words per locale (table under
    Translations); full window in captions. *Why*: fits 4 segments at 320 px; the month name keeps "Month" and "Last
    month" apart.
26. **Fact cards on a phone**: one sideways strip, peeking, "Upcoming events →" as a link under it. *Why*: the
    proposal's "small cards that scroll sideways"; a link at the far end of a strip is hard to find.
27. **Desktop switch placement**: its own row above Facts and Most active; Most active's heading names the window.
    *Why*: it reads as driving both.
28. **Full list controls**: server links; iOS segmented + small Solo/All segmented, Android two chip rows, web
    `.players-tabs`. *Why*: shareable, Back-friendly, no JS, one look per platform.

### Review points folded in (not questions)

- Relay results count (Definitions, test). Stale rows: always bump `computed_at` on `community_period_stats`.
- Exact "each result once" SQL and the CZ/DE pair test. `menu.community` new key; `puzzlers.title` back link noted.
- Busiest-day bias. Window stored in the row. "See all" period parity with the directory.
- Unowned proposal items moved to the README's "Community follow-ups" row.
- Contrast, tap targets, the header overflow rule, empty states, `.players-tabs` on the web, `aria-selected` styling,
  5 rows + "See all" (no Show more), no filter field in the apps' sheet, no ripple, `--cz-*`/SCSS variables, one 992 px
  breakpoint, `scroll-padding` for swipe-back, Most active row layout via `_person.html.twig`, no dark mode.
- Hours labelled "on the clock". New puzzlers filter. One privacy floor (5) beside the "small and growing" note (15),
  each with its job. Facts and Most active hidden until the first cron run. `SolvingTimeReadersAreClassifiedTest` and
  the rename test listed. Unused `community_scope_stats` columns dropped one release later.

## As built (2026-12-08)

Where the build differs from the plan above, and why:

- **The period switch is rendered by `Players:Facts`** (its first child), not by the page: its last-month label comes
  from the stored row, which only Facts reads. It still sits above Facts and Most active (one `players-tabs`
  wrapper, `.community-period-wrapper`, around Facts, Most active and People). Until the first cron run Facts renders
  the switch alone.
- **Most active renders before the first cron run.** The All lists read columns that already exist (`solves7d`,
  `solves30d`, `solves_last_month`, `solved_total`); only the tie-break on `pieces30d` is 0 for those minutes. The
  Solo columns of the full list are 0 until the run.
- **"Small community" note from the period facts**: shown under the period panels, on every period, for a country with
  5-14 people active in the last 30 days (`CommunityPeriodFacts::isSmallCommunity()` of the Month row, the same people
  as `active30d`) - its text names its own window, and a note inside the Month panel only made a period switch move
  the page. The "growing +N %" variant is gone - it
  needed `community_scope_stats` (a 7th statement on the country page) - and the note never shows below the privacy
  floor.
- **The scope sheet** is `/native/{_locale}/community/scope` (route `players_scope`), so its exact path pattern can't
  catch other pages. Replace / pop: a country link below a pushed country screen carries `data-turbo-action="replace"`,
  World is the root's own URL, which Hotwire Native is expected to visit as a pop back to the previous screen. **Not walked on
  the shells yet** (gate before the PR leaves draft).
- **Countries and Cup keep their windows and their captions as they were**: the Cup's tabs name the month ("December
  so far" / "November final"), the country tiles end with "Active: solved a puzzle in the last 30 days."
- **The window in words is visible** (review 2026-12-08): every Facts panel and every Most active panel starts with a
  muted line ("In the last 30 days", "In November", "Since 2019") from `community_period_window()`
  (`CommunityPeriodTwigExtension`, a plain string - handed to `trans` it is escaped once, so "jusqu'ici" never reaches
  a screen reader as `jusqu&#039;ici`). Last month's start comes from the stored row (Most active reads the world's
  `community_period_stats.period_start` in its one statement), the app's clock only before the first run.
- **Cards at 320 px**: the value shrinks (`clamp(1.25rem, 6.8vw, 1.625rem)` below 576 px) and a compact number with
  three digits before its decimal drops the decimal ("515 tis.", "1361万"); German has no short form for thousands and
  prints "514.768". From 768 px the strip's cards are 11 rem wide (four or five showing, one peeking).
- **Android chip rows wrap** (scope and period): "More" and the selected chip are never scrolled off-screen; a selected
  chip shows the check in place of its globe/flag (one leading glyph each); outlines `$gray-600` (3:1). Shells without
  `top-bar` get an M3 pill search bar, not the iOS field.
- **Moment chips in a Most active row** stay one-line pills (ellipsized, full text in `title` and for screen readers).
- **Review (store) accounts** are counted as new puzzlers - they have no marker (a handful).
- **Statement budget**: Community page 5 (guest), country page 6, the sheet 1, the directory 2 - as planned.
- **Translations**: `players.most_active.title_country` reads "Am aktivsten: %country%" / "Les plus actifs : %country%"
  in de / fr (a preposition before a country name changes with the country there).
- **Tests added**: `CommunityPeriodTest`, `CommunityStatsCalculatorPeriodsTest`, `GetMostActivePeopleTest`,
  `CommunityFactsTest` (privacy floor on the rendered page, every period, no number in the HTML),
  `PlayersScopeControllerTest`, and new cases in `PlayersControllerTest`, `HubControllerTest`,
  `GetPlayersDirectoryTest`, `PlayersPageQueryBudgetTest`, `PlayersPageCanaryTest`, `PrivateProfileCanaryTest`,
  `UnfinishedResultsAreInvisibleTest` (the world facts replace the removed Home boards). The selected period surviving
  the apps' morph is `NativePageRefreshScriptTest::testTabsAControllerSwitchedStaySwitched` (the same controller).


## Fixes and design pass (2026-12-09, Jan's feedback, straight to main)

- **Sideways scroll on phones** (c12fd697d): each fact card's sentence is a `.visually-hidden` span (`position:
  absolute`). With no positioned ancestor inside the sideways strip, those spans were placed against the page, outside
  the strip's overflow clip, so every card past the screen's edge widened the document (972 px at 390 px) and phones
  zoomed the whole page out. `.community-facts-strip` is now `position: relative`. Check: `scrollWidth` equals the
  viewport at 320/360/390 px, web + iOS + Android user agents, all 6 locales, guest and signed in.
- **Two surfaces, one rule each**: numbers sit on **grey stat tiles** (`$gray-200`: fact cards); lists
  of people and boards sit in **white cards with the site's card shadow** (mixin `white-card`, `_mixins.scss`, DESIGN.md
  "The One Box Rule"; since December 2026 the country tiles are such cards too, a coral ring on the chosen one). Jan's
  rule: a white card on the white page always gets the shadow (Suggested for you, search results too). The section
  cards (Most active, People, the Country Cup) start at **768 px (md)**; on a phone the sections stay
  flat and full width (Jan: "good call to not be card on mobile"). Never a card in a card: the country tiles are the
  cards, nothing is around them.
- **Facts on desktop**: always two full rows - `--community-fact-columns` = half the cards (rounded up), and with an
  odd count the headline card (puzzles finished) takes both rows' first cell with a 2.75 rem number.
- **Most active rows**: hairlines between rows, the count in medium weight, moment chips tinted coral (news, not
  another grey pill).
- **Country Cup months**: the tabs are just the month names ("November", "December"); the current month carries a
  pulsing coral dot + "Live" (no pulse under `prefers-reduced-motion`). Under the title a status line follows the tab:
  "Final standings · November" / "December so far · 22 days to go" (`players.cup.status.*`, "ends today" on the last
  day). The old "%month% so far" / "%month% final" texts stay as the tabs' accessible names. Days left come from the
  month the numbers were computed in (`CountryCup::getDaysLeft()`), so just after midnight on the 1st the line never
  counts down the new month over the old month's numbers. On a phone the two switches stack.
- **Contrast on grey**: the country tiles' label and trend text were tuned for white; on the grey tiles the label is
  `$gray-700` and the trend colours darker (`#16714b` / `#9a4622`, ≥ 4.9:1 on the tile and its hover). The
  directory's person cards (white on white) carry the card shadow too.

## Round 2 (2026-12-09, Jan on production)

- **Header outside, content in the card** - one rule for every section, from 768 px up (mixin
  `players-content-card`, `players/_page.scss`): the section title, its window or status line and its switches sit on
  the page; only the content - Most active's list, People's two columns, the Country Cup's board - is the white card.
  "See all", the People links and the Cup's footnote sit under the card. On a phone the content stays flat. Why: Apple's
  inset grouped lists put a section's header and footer outside the rounded group; Material treats a card as one
  subject and a card collection as cards on one plane, with the section's heading in the page's type; GitHub's Primer
  has a header inside its Box only for a titled panel, and a page section heading (Subhead) outside. So a heading with
  filters above a card that holds the result.
- **Country tiles are cards again** (as before phase 1): white, the card shadow, at every width; the section is not a
  card.
- **Nothing stretched**: Most active and People keep their own heights side by side (`align-items: start`); the facts
  grid has no double-height cell - the headline (puzzles finished) is two columns wide at every size (two tracks of
  the phone's strip, so the next card still peeks) and `Facts.html.twig` picks the column count that fills the rows
  (7 cards = 4 x 2, 8 = 3 x 3, 5 = 3 x 2).
- **Deltas against the previous window** of the same length: Week vs the 7 days before, Month vs the 30 days before,
  Last month vs the month before it, All time none. Puzzles, pieces and hours as a percent, countries and new puzzlers
  as a difference ("+3" reads better than "+150 %" on small numbers); the card's last line (arrow + amount, green up,
  warm down), the words in the card's sentence for screen readers ("…, up 12% on the 30 days before"), and the
  panel's window line says what is compared ("· compared with the 30 days before"). Stored by the cron in
  `community_period_stats.prev_*` (migration `Version20261209011124`: `prev_puzzles`, `prev_pieces`, `prev_seconds`,
  `prev_puzzlers`, `prev_countries`, `prev_new_puzzlers`, nullable; null for All time and the countries of a
  country) in the same bulk statement; the previous window's people come from the results of the last 60 days / two
  months (tracker + registered members, as `community_player_stats` counts the current ones - its `solves_prev30d`
  gives the same Month number). **Privacy**: no delta where the numbers are hidden, and none for a country whose
  previous window had fewer than 5 active people (`CommunityPeriodFacts::hasComparison()`). Cron on a prod-sized
  local copy: the period statement 2.55 s → 2.8 s, the whole run unchanged within noise (~5.3-5.8 s).
- **Like with like** (fix the same night): people log a result days after they finished it (`finished_at`
  backdated, `tracked_at` = when added - 16 % of the results finished 8-14 days ago were added in the last 7 days),
  so a previous window counted as known today had a period longer to fill up and every arrow pointed down (World week
  -17 %, month -12 % on the first production run). The previous window is counted **as the page showed it one period
  ago**: only results with `tracked_at` up to the current window's start (Week, Month) or up to one calendar month
  before now (Last month) - its puzzles, pieces, hours, active people and countries. New puzzlers need nothing: a
  registration is known the moment it happens. On a small previous value a volume changes by its difference, not a
  percent (`CommunityPeriodFacts::PERCENT_FLOORS`: fewer than 50 puzzles, 25,000 pieces or 50 hours before -
  "↑ 12" rather than "↑ 863 %"), and a percent never has more than three digits (`MAX_PERCENT`; beyond it the
  difference).
- **No sparkline**: a 7- or 30-point line in a 150 px card is decoration more than information, and it needs a daily
  series per scope and period in the row; the delta already answers "more or less than before".
- **Moments are one quiet line**, never pills: the most notable moment (`PlayerMomentChip::mostNotable()` order)
  in small muted text with a small coral icon, "+1" when there is another, one line with "…"; every Most active row
  is as tall as one with a moment. People's "joined N days ago" is the same quiet line (`_person.html.twig` `note`).
