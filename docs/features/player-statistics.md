# Player statistics page

`/{locale}/player-statistics/{playerId}` (`PlayerStatisticsController` → Live component `PlayerStatistics`). Redesigned
2026-12-11 (Jan, decisions D1-D5 below). It replaced the month/year dropdown, the doughnut charts (their legends got
cut off with 7+ brands and colours repeated, MSP #216 / F77) and the screenshot placeholders for free viewers.

## What the page is for (vs Insights)

- **Statistics = your raw data**, counted, charted and filtered. The page does the counting. Reading the numbers is
  up to the player.
- **Insights = what we think about it**: difficulty, skill, predictions, rating. Statistics never shows a prediction
  or a rating. Insights never repeats a statistics table.
- The owner gets a small cross-link to Insights under the page, like brand ↔ puzzle pages.

## Free vs members (D1, D2, D5)

| | Free (and guests) | Members (and trial) |
|---|---|---|
| Period | Month · Year · All time, stepper, picker | the same + **own dates** (from/to) |
| Scope | All · Solo · Pair · Team chips | the same |
| Tiles | puzzles, pieces (+ distinct), time, active days | the same + **change vs the period before** |
| Streak | longest streak of the period | the same |
| Sizes | top 3, counts only | every size: count bar, relax, best, average, pieces |
| Brands | top 3 | every brand with bars and the brands new to the player |
| Activity chart | - | puzzles / time / pieces per day, month or year; a bar opens its month/year |
| Personal bests | - | new fastest times per size in the period, with the time they beat and the puzzle's picture |
| How the puzzles were solved | - | 1st tries, unboxed, at events, relax, with a photo; a row filters the page |
| Records | - | biggest puzzle, busiest day, most solved puzzle (with its picture), different puzzles |
| Filters | - (locked button opens the members modal) | size, brand, 1st tries, unboxed, events/home, timed/relax |

- Deltas (D2) only on the volume tiles: more is not always "better" for times, so no colours on times.
- **The members' teaser is made up** (`_member_preview.html.twig`): fixed bars and rows, blurred, `aria-hidden`.
  Never the viewer's real data behind a blur - the HTML of a free view holds none of it (pinned by
  `PlayerStatisticsTest`).
- Members-only URL values (own dates, filters) are stripped on the server and the props reflected back, so the URL
  is what the page shows. A free report reads no history before the period (`$withHistory = false`).

## Period (D4)

- Segmented Month · Year · All time, ‹ › stepper (bounded by the first result and now), and a picker: year chips +
  a 12-month grid with a dot on months that have results (`GetPlayerSolvedPuzzles::countSolvesPerMonth()`), "Whole
  year", "Your own dates" for members. All time reads "Since <month year>" (`statistics.page.since_pattern`, an ICU
  pattern per locale).
- URL: `?year=&month=`, `?show-all=1`, `?from=&to=` (members). Live updates it with `replaceState` - no new screen in
  the apps. Malformed or future periods redirect in the controller; a page without a period opens on the newest
  result's month.
- Activity buckets: month → days, year → months, own dates ≤ 62 days → days, ≤ 36 months → months, else years.

## Scope and filters (D3, D5)

- `StatisticsScope` (All/Solo/Pair/Team) narrows every number. Sizes' times come from the scope's own times (All and
  Solo = solo times, Pair = duo, Team = team). The chips show only when the player has more than one kind.
- `StatisticsFilters` (members): sizes and brands (by name) as chips, first tries, unboxed, where (events/home),
  timing (timed/relax). Their options come from the period before any filter. Sheet `#pstats-filters-modal`
  (fullscreen on phones), changes apply live, the active ones show as pills over the tiles.
- **The owner's own fields** (members, the signed-in owner only - `own-field-filters.md` F5, F6): `?f[<field id>]=…`
  keeps only the results `OwnFieldMatches` returns (`StatisticsFilters::$onlyResults`, never from the URL itself);
  the "My fields" card after "How the puzzles were solved" counts each countable field's values over the period's
  solves with every other filter (facet counts, `PlayerStatisticsReport::$resultIdsBeforeOwnFields`), each chip a
  `toggleOwn` LiveAction; the chosen values show as a pill and count on the Filters button. Stripped for anybody else.
- One-of choices (scope, where, timing) are buttons + LiveActions, not `data-model` radios: Live never matches a
  radio's `""` with a null prop, so "All" never looked chosen.

## Counting rules (unchanged from before)

- `PlayerStatisticsReportBuilder` loads the player's solo + group results once and counts in PHP (reusing
  `PerCategoryStatistics` / `OverallStatistics`).
- Suspicious results count nowhere. Unfinished results are not solves, but their pieces placed and time count.
- Relax solves count for every size and in "Puzzles solved"; the time tile notes how many have no time
  (`relax-solves.md`).
- The date is `finished_at ?? tracked_at`. Month/year-precision dates sit on no day: day buckets and the time
  per bar take only day-precision results (so the bars add up to the time tile), month buckets leave out year
  precision.
- The page names no other player. A private profile redirects as before. The page is `noindex, nofollow`, and every link to it carries `rel="nofollow"`.

## Platforms

- Mobile-first: 2×2 tiles, sizes as rows, a fullscreen filter sheet on phones. From md up: 4 tiles, a sizes table next
  to brands, bests next to the mix.
- The apps use the same in-page sheet for filters (a native sheet is a TODO). The chart draws without animation under
  reduced motion.

## "New" badge

`statistics_page_is_new()` (`StatisticsPageTwigExtension::NEW_UNTIL`, 2027-01-11) shows "New" on the account
menu's "My statistics", the profile's Statistics tab and the membership benefit. Remove the function and its three
uses after that date.

## Files

- `src/Component/PlayerStatistics.php`, `templates/components/PlayerStatistics.html.twig`, `templates/player_statistics/*`
- `src/Services/Statistics/PlayerStatisticsReportBuilder.php`, `src/Value/Statistics/*`
- `assets/controllers/statistics_activity_controller.js` (Chart.js bar, lazy), `assets/styles/_player-statistics.scss`
- Tests: `tests/Component/PlayerStatisticsTest.php`, `tests/Services/Statistics/PlayerStatisticsReportBuilderTest.php`,
  `tests/Controller/PlayerStatisticsControllerTest.php`
