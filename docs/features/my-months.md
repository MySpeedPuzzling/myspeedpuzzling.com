# "My months" and the Calendar as a page of the month

Status: **a trial (27 December 2026)**, in two steps. The Calendar's list of the month works on its own. The block
"My months" stands on the own profile since 27 December 2026 (`player_profile/_own.html.twig`), after "My times". Few taps four weeks after that: the block
goes, the row "Calendar" stays. Why it is so, and what was turned down: `docs/design-system/decisions/puzzles-and-results.md` "My months".

## What a player sees

- **On the own profile only:** "My months", the three newest months with a solve. Each row has the month's name (the year only when it
  is another one), up to three pictures of its newest puzzles (two under 360 px) and "9 solves". It opens the Calendar on that month,
  "All months" opens the Calendar. From a tablet on the list ends at 480 px, so the number stays near its month.
- **On the Calendar**, on everybody's: under the grid "December 2026, 9 solves" and every solve of that month, the newest first: ten,
  then "Show more", 50 at a time, the same at every width. The heading has the full number. The grid is what it was. A chosen day
  takes the list's place, with all its rows; its × brings the month back.
- While the block stands, the own profile has no row "Calendar"; without months the row is there. Others always read the row.
- No months for a player with no solve or only one. An empty month has the line "No puzzles in the calendar this month."
  and the month switch: no grid, no streak, no weekdays, no chart (without a membership the locked card stays).

## The number is the rows

"9 solves" on the profile, in the heading and the rows under it are the same results. The number is counted in SQL, the rows come from
the player's lists, so the rule stands twice, both in `Query\GetPlayerMonths`: `latest()` and `isListed()`. `GetPlayerMonthsTest` holds
them together.

| Result | In the number and the list | On its day |
|---|---|---|
| Solo, pair, team, relax, a relay's puzzle | yes | yes |
| Needs verification | no | listed when the day is chosen, with its sign |
| Unfinished | no, it is no solve | a sign in the grid, listed when the day is chosen |
| Known to its month only | yes, last, "in December" instead of a day | on no day |
| Known to its year only | no | on no day |
| Hidden for now | no (`hidden_result` is another table) | no |

A result that needs verification is not in the month's list, because it is not counted either: whoever taps "9 solves" finds nine rows.
It stays in the list of a chosen day and on Results. A result known to its month is why the list can have more rows than the numbers
under the grid.

## Who sees what

The Calendar's own rules, nothing added: a private player's page leads back to the profile, a blocked player's is a 404, a pair's result
with somebody the viewer blocked is not listed, a picture still kept secret is not shown. A row names no other person. The block is for
the owner; the page that includes it decides that.

## In code

- `templates/activity_calendar/_my_months.html.twig` with `months` (`GetPlayerMonths::latest()` of the owner) and `player_id`; without
  months it prints nothing. Look: `_my-months.scss` on the rows of the settings.
- `ActivityCalendar` reads the month once (`GetPlayerSolvedPuzzles`, solo and pairs / teams) and takes the chosen
  day out of it. One row: `templates/activity_calendar/_solve.html.twig`.
- Cost of the block: one statement over the player's own results, by the two indexes that were there.

## To take it out again

The include on the profile (and `calendar:` beside it, which hides the row), `'months'` in `PlayerProfileController`, then the partial, `_my-months.scss`, `GetPlayerMonths::latest()`, `PlayerMonth` and `PlayerMonthPicture`.
The Calendar's list needs only `GetPlayerMonths::isListed()` and can stay or go on its own.
