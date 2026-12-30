# Player statistics page

`/{locale}/player-statistics/{playerId}` (`PlayerStatisticsController` → Live component `PlayerStatistics`). Redesigned
2026-12-11 (Jan, decisions D1-D5 below). It replaced the month/year dropdown, the doughnut charts (their legends got
cut off with 7+ brands and colours repeated, MSP #216 / F77) and the screenshot placeholders for free viewers.

## What the page is for (vs Insights)

- **Statistics = your raw data**, counted, charted and filtered. The page does the counting. Reading the numbers is
  up to the player.
- **Insights = what we think about it**: difficulty, skill, predictions. Statistics never shows a prediction. Insights
  never repeats a statistics table. The player's own tier and place moved here with "How fast" (2026-12-27).
- The owner gets a small cross-link to Insights as the page's last line, like brand ↔ puzzle pages.

## Free vs members (D1, D2, D5)

| | Free (and guests) | Members (and trial) |
|---|---|---|
| Period | Month · Year · All time, stepper, picker | the same + **own dates** (from/to) |
| Scope | All · Solo · Pair · Team, the shared switch (`_seg_switch.html.twig`) | the same |
| Tiles | puzzles, pieces (+ distinct), time, active days | the same + **change vs the period before** |
| Streak | longest streak of the period | the same |
| Sizes | top 3, counts only | every size: count bar, relax, best, average, pieces |
| Brands | top 3 | every brand with bars and the brands new to the player |
| Activity chart | - | puzzles / time / pieces per day, month or year; a bar opens its month/year |
| Personal bests | - | new fastest times per size in the period, with the time they beat and the puzzle's picture: the ones that beat an earlier time first (5, the rest behind "Show N more"), the first timed solves of a size folded into one line; when only first timed solves exist they are listed the same way |
| How the puzzles were solved | - | 1st tries, unboxed, at events, relax, with a photo; a row filters the page |
| Records | - | biggest puzzle, busiest day, most solved puzzle (with its picture), different puzzles, as the shared numbers (`_numbers.html.twig`, `bare`) - from 3 solves in the period (`PlayerStatisticsReportBuilder::RECORDS_FROM_SOLVES`) |
| How fast | the MSP Rating card, before the lock | average time by month, skill tier, MSP Rating |
| Filters | - (locked button opens the members modal) | size, brand, 1st tries, unboxed, events/home, timed/relax - every chip with its count |

- Deltas (D2) only on the volume tiles: more is not always "better" for times, so no colours on times. No delta when
  the period before had 0 of it (a "+19" from nothing says nothing).
- **A running month or year is compared with the same days of the one before** (`StatisticsPeriod::comparison()`):
  12 December against 1-12 November ("vs November 1–12"), 2026 so far against 2025 up to the same date ("vs same time
  2025"). The window is built from the previous period's start + the days so far, clamped to its end (31 March
  against all of February - never `now - 1 month`). A finished period is compared with all of the one before;
  `isCut()` tells the template which label to print. The activity chart's running bar is drawn lighter and its
  tooltip title says "so far".
- **A period's dates are calendar days**: `to` is 23:59:59 of the server (UTC), so the template prints `from` and `to`
  without a change of zone (`|date('j', false)`, `|format_date(…, timezone: false)`). Twig's own zone is Europe/Prague
  for everybody, there it is the next day already; `result_date()` always changes the zone too, never use it for `to`.
- **Sizes on a phone** (`stats.size_row`): fastest and average share a line as long as 12 px stay between them, the averages under
  each other; else the average goes under the fastest time. No fixed distance and no breakpoint: a longer word or a time over an
  hour ate it and the two touched. "1 relax" beside the average is a `.facts-line`, no line begins or ends with its dot. A
  size solved only relax says "relax only", without the count again.
- **Two cards beside each other from 720 px** (a small tablet held upright; before from 992). Half of a tablet is as wide as a phone,
  so the sizes stay the phone's list up to 991 px, with the pieces on a line of their own, and are the table from 992.
  "Records" has a row of its own under both columns when there are personal bests; without them (all time) it is the second card.
- **Sizes as a table**: the first column is as wide as the longest size in the reader's language. Rows are grids of their own, so
  each one and the head hold that size unseen (`data-longest`, `.pstats-size__room`); the bar gives way.
- While filters are on, every member card says so under its title ("Filtered: 1st tries, 500 pc"); the activity
  card's title carries the period.
- **The members' teaser is made up**: the shape of the members-only locks (`members_only/_preview.html.twig`,
  membership-page.md "How a lock looks") without text or numbers, `aria-hidden`, over the list of what members see.
  Never the viewer's real data behind a blur - the HTML of a free view holds none of it (pinned by
  `PlayerStatisticsTest`).
- Members-only URL values (own dates, filters) are stripped on the server and the props reflected back, so the URL
  is what the page shows. A free report reads no history before the period (`$withHistory = false`).

## Period (D4)

- Segmented Month · Year · All time, ‹ › stepper (bounded by the first result and now), and a picker: year chips +
  a 12-month grid with a dot on months that have results (`GetPlayerSolvedPuzzles::countSolvesPerMonth()`), "Whole
  year", "Custom dates" for members. All time reads "Since <month year>" (`statistics.page.since_pattern`, an ICU
  pattern per locale).
- URL: `?year=&month=`, `?show-all=1`, `?from=&to=` (members). Live updates it with `replaceState` - no new screen in
  the apps. Malformed or future periods redirect in the controller; a page without a period opens on the newest
  result's month.
- Activity buckets: month → days, year → months, own dates ≤ 62 days → days, ≤ 36 months → months, else years.

## "How fast" (2026-12-27, from the profile)

- The last part (`#how-fast`, `player_statistics/_how_fast.html.twig`): the average time by month with its own filters,
  then `player_profile/_standing_cards.html.twig` (skill tier, MSP Rating). It counts all of the player's times; the line under
  its title says the period above does not change it. It stands **outside** the page's component, so another period neither
  renders nor asks for it again (the chart is not rebuilt).
- "Average time month by month ↓" in the card of the sizes leads there - only where that card shows solo times, for the chart
  counts nothing else.
- Without a membership: no title and no covered chart. The rating card stands inside the component before the one lock, also
  in a period without a puzzle; as a component of its own Live leaves it alone when the period changes. The lock's list names
  the average time and the skill tier.
- Out of the rankings or private: only the owner sees the two cards, with the reason. Not on the ladder: no card for others.
- With 10 counting puzzles and no tier yet the tier's card has no bar, only "… shows up within 15 minutes": the puzzles are counted
  live, the tier comes with the batch.
- A player without any result has no such part. Cost: 5 statements for a member (chart 2, tier 2, rating 1), 1 for everybody
  else (`PlayerProfileQueryBudgetTest::testTheStatisticsCost`).

## Scope and filters (D3, D5)

- `StatisticsScope` (All/Solo/Pair/Team) narrows every number. Sizes' times come from the scope's own times (All and
  Solo = solo times, Pair = duo, Team = team) - so on "All" a size solved timed only in a pair or a team says "no solo
  time", and "relax only" is kept for a size without any time. The switch shows only when the period has more than one
  kind (`PlayerStatisticsReport::$typesInPeriod`, before any filter - so filters that match nothing keep it, next to
  the empty place's "Clear all"). A period without any puzzle says so instead, whatever filter is on.
- `StatisticsFilters` (members): sizes and brands (by name), first tries, unboxed, where (events/home),
  timing (timed/relax) - the site's filter row and sheet (`docs/design-system/filters.md`; `PlayerStatistics::getFilterPills()`,
  `player_statistics/_filters.html.twig`). Their options and counts come from the period before any filter, in every scope
  (`PlayerStatisticsReport::$optionCounts`, the same basis as the sizes and brands); a filter that can narrow nothing in
  the period is not offered unless it is on. Over 20 brands: the 12 most solved and every chosen one, the rest behind
  "Show 9 more brands". Everybody else has one "Filters" pill with the padlock.
- "Custom dates" is a period, not a filter: a part of the same sheet without a pill, opened from the period's picker too.
- **The owner's own fields** (members, the signed-in owner only - `own-field-filters.md` F5, F6): `?f[<field id>]=…`
  keeps only the results `OwnFieldMatches` returns (`StatisticsFilters::$onlyResults`, never from the URL itself);
  the "My fields" card after "How the puzzles were solved" counts each countable field's values over the period's
  solves with every other filter (facet counts, `PlayerStatisticsReport::$resultIdsBeforeOwnFields`), each chip a
  `toggleOwn` LiveAction; the same chips are a part of the sheet, and the chosen values a pill with its ×
  (`PlayerStatistics::$ownChosen`). Stripped for anybody else.
- The scope is buttons + a LiveAction, not `data-model` radios.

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

- Mobile-first: 2×2 numbers in one card (`docs/design-system/numbers.md`; a long time breaks as "15 Std." / "51 Min."), sizes as rows, the
  scope switch as wide as the page, the filter row under it. From
  md up: the 4 numbers in a row, a sizes table next to brands (fixed column floors, so rows line up in the half-width card), bests
  next to a column of the mix and records; without bests, mix and records side by side. The period picker closes
  after a choice (`statistics_picker_controller.js`: Live would re-open a menu Bootstrap opened).
- The chart draws without animation under
  reduced motion.

## "New" badge

`statistics_page_is_new()` (`NewPageBadgeTwigExtension::NEW_UNTIL`, 2027-01-11) shows "New" on the account
menu's "My statistics", the profile's Statistics tab and the membership benefit. Remove the function and its three
uses after that date.

## Files

- `src/Component/PlayerStatistics.php`, `templates/components/PlayerStatistics.html.twig`, `templates/player_statistics/*`
- `src/Services/Statistics/PlayerStatisticsReportBuilder.php`, `src/Value/Statistics/*`
- `assets/controllers/statistics_activity_controller.js` (Chart.js bar, lazy), `assets/styles/_player-statistics.scss`
- Tests: `tests/Component/PlayerStatisticsTest.php`, `tests/Services/Statistics/PlayerStatisticsReportBuilderTest.php`,
  `tests/Controller/PlayerStatisticsControllerTest.php`
