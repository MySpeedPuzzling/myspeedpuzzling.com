# A player's results, a page of its own

Status: **part 1 of the profile's redesign, live (26 December 2026)**. Why it is so, and what was turned down:
`docs/design-system/decisions/puzzles-and-results.md` "The profile and its page Results".

## What a player sees

- **Results** (`player_results`, `/en/player-results/{id}`, an address in each of the six languages): the list that stood on
  the profile, with everything it can do - search, filters, order, Solo / Pair / Team, 50 rows and more. It opens
  **fastest first** (`PlayerSolvedPuzzles::DEFAULT_SORT`), all sizes together, results without a time at the end; an address that
  names an order keeps it. "All results" on the profile opens it like the tab. The links after an import and after official times
  were added ask for the newest (`sort` = `LATEST_FIRST`): there one wants to see what was just added.
- **Tabs** (`docs/features/player-header.md`): Profile · Results · Statistics · Insights (own only) · Library.
- **The profile** starts with the five latest results and "All results" beside their name. The rest of it, and the line that says for a
  while what left it: `docs/features/player-profile.md`.

| | Profile | Results |
|---|---|---|
| No result, own | the way to the first one, "Getting started" folded, About you | the way to the first one |
| No result, somebody else's | "No puzzles here yet.", no Calendar row | "No puzzles here yet." |
| Few results | five at most | no filters (`isWorthFiltering`, as before) |
| Private, viewer not let in | the notice, no tabs, no counts | the same notice (`player_profile/_private.html.twig`) |
| Blocked by the viewer | 404 | 404 |

## Rules

- **Solo / Pair / Team stands first**, with the numbers of **results** in it, also with filters on: a puzzle solved three times is three, and its one row
  says "Solved 3×". So Solo + Pair + Team is "All 168 results" of the profile (`docs/features/player-profile.md`).
  "First tries" and "Unboxed" count the attempts that are one; under a placing filter a puzzle is one result, a place belongs to the
  fastest time alone. The count is not repeated above the list; a screen reader hears it after a filter
  (`#solved-puzzles-count`). Only solo results: the switch stays with "Pair 0" and "Team 0" switched off, so the number is there.
- **"Show more" brings only the next 50 rows** (`player_results_rows`, `PlayerSolvedPuzzles::openNextRows()`,
  `result/_solved_rows.html.twig`), so a tap costs the browser the same however long the list is by then. It is the marketplace's way
  (`docs/features/marketplace/01-marketplace.md`), with the same script. Its own: the filters by a collection and by "My fields" are
  never in the address, the request says them in the header Back uses; whoever has another list by now gets 409 and the component draws
  its own. In the apps the copy kept for Back has the added rows; the component on it is told its size again (`data-grown`), so the
  refresh in the background brings all of them, quietly and at the same row. A new filter goes into `filtersInTheAddress()` and
  `takeFilters()` (`PlayerResultsRowsTest` names a missing one).
- **My own best time** stands in grey in every solo row of somebody else's results (`getMyBestTimes()`, one statement for the
  rows shown, signed-in viewers only). Not beside a pair or a team: a time of one is not compared with a time of two.
- **Two kinds of latest on purpose.** The own profile's five are the latest **saved** (`GetRecentActivity`, the feed's order),
  somebody else's profile and "Newest" on Results the newest **solved**. They differ after an import of old results.
- **A place only beside the time that earned it** (`PlayerSolvedPuzzles::placeOf()`): the ranking's place belongs to the
  fastest time. "Newest" shows the latest attempt, which can be slower; then the row has no place in its column and says "best 01:02:11 · #204 of 1391" instead (`result-row.md`). No query of its own:
  the ranking read with the page carries its time.
- **Old addresses.** A profile address with a parameter of the list (`Value\PlayerResultsAddress::PARAMETERS`) answers 302
  to Results with the whole query. A new `url` prop of `PlayerSolvedPuzzles` goes into that list
  (`PlayerResultsControllerTest` compares the two).
- **Search engines:** the plain address of a public player with results may be found. With any of the list's parameters,
  for somebody without a result and for a private player it is `noindex`. It is not in the sitemap; the profile is.
- **Guests** get one page for all of them, the same cache headers as the profile. Nothing on it depends on who asks
  before they signed in, so the line about the move is not on it.
- **Ways back.** Changing a result from the list returns to Results, deleting one and letting go of a place in an event
  too. In the apps Results is refreshed like the profile (`NativeSnapshotPolicy::REFRESH_ROUTES`).
- **Achievements row:** always on the own profile; on somebody else's once there is one, and never where the page is not open to
  the viewer (`AchievementsOfProfile`).
- **Own pages behind the profile** (Calendar, Achievements, the people the player follows) mark the tab "Profile"
  (`<twig:PlayerHeader tab="profile" :within="true">`): the tab leads back up, it is not the page.
- **"Remember my filters"** on one's own results: `docs/design-system/filters.md`.
- **Statements:** both pages are pinned per viewer in `PlayerProfileQueryBudgetTest`. Neither may cost what the old
  profile did.

## Tests

`PlayerResultsControllerTest` (addresses, redirects, robots, the private notice, ways in, the place), the canaries of the
list (`BlocklistCanaryTest`, `PrivateProfileCanaryTest`, `DraftCanaryTest`, `TrackerlessTimeCanaryTest`,
`SeriesPickCanaryTest`, `CustomValuesPrivacyCanaryTest`, `CopyPhotosPrivacyCanaryTest`, `WaitingEventLinkCanaryTest`,
`HiddenResultCanaryTest`) ask both addresses, `PlayerResultsRowsTest` (page after page is the list asked for at once),
`NativePageRefreshScriptTest` for the apps, `KeptRowsTest` for Back, `SomebodysProfileTest` for the numbers in the switch and my own time.

## Not in part 1

Short head on phones, hidden results as one line on Results.
