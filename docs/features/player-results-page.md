# A player's results, a page of its own

Status: **part 1 of the profile's redesign, being built (26 December 2026)**. Why it is so, and what was turned down:
`docs/design-system/decisions/puzzles-and-results.md` "The profile and its page Results".

## What a player sees

- **Results** (`player_results`, `/en/player-results/{id}`, an address in each of the six languages): the list that stood on
  the profile, with everything it can do - search, filters, order, Solo / Pair / Team, 50 rows and more. It opens
  **newest first**; an address that names an order keeps it.
- **Tabs** (`docs/features/player-header.md`): Profile · Results · Statistics · Insights (own only) · Library.
- **The profile** starts with the five latest results, the button "All results" under them. Only a notice stands above
  them, and "Getting started" does not: it is folded under them. Then, where they apply: hidden results, achievements, the ways in to Achievements, Calendar, Pairs & teams and the people the player follows, the
  average time, the standing, photos, galleries, personal info, referrals.
- **For two weeks** a signed-in player reads, where all five are shown, "Search and filters are on Results now" under the button
  (`NewPageBadgeTwigExtension::RESULTS_MOVED_UNTIL`; the date of the going live + 14 days).

| | Profile | Results |
|---|---|---|
| No result, own | the way to the first one, "Getting started" folded, then the rest | the way to the first one |
| No result, somebody else's | "No puzzles here yet.", no Calendar row | "No puzzles here yet." |
| Few results | five at most | no filters (`isWorthFiltering`, as before) |
| Private, viewer not let in | the notice, no tabs, no counts | the same notice (`player_profile/_private.html.twig`) |
| Blocked by the viewer | 404 | 404 |

## Rules

- **Two orders on purpose.** The profile's five are the latest **saved** (`GetRecentActivity`, the feed's order), Results
  is the newest **solved**. They differ after an import of old results (docs/TODO.md).
- **A place only beside the time that earned it** (`PlayerSolvedPuzzles::placeOf()`): the ranking's place belongs to the
  fastest time. Newest first shows the latest attempt, which can be slower; then the row has no place. No query of its own:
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
- **Achievements row:** only where no achievements card with "Show all" stands on the profile
  (`PlayerProfileController::hasAchievementsRow()`), and never where the page is not open to the viewer.
- **Own pages behind the profile** (Calendar, Achievements, the people the player follows) mark the tab "Profile"
  (`<twig:PlayerHeader tab="profile" :within="true">`): the tab leads back up, it is not the page.
- **Statements:** both pages are pinned per viewer in `PlayerProfileQueryBudgetTest`. Neither may cost what the old
  profile did.

## Tests

`PlayerResultsControllerTest` (addresses, redirects, robots, the private notice, ways in, the place), the canaries of the
list (`BlocklistCanaryTest`, `PrivateProfileCanaryTest`, `DraftCanaryTest`, `TrackerlessTimeCanaryTest`,
`SeriesPickCanaryTest`, `CustomValuesPrivacyCanaryTest`, `CopyPhotosPrivacyCanaryTest`, `WaitingEventLinkCanaryTest`,
`HiddenResultCanaryTest`) ask both addresses, `KeptRowsTest` for Back.

## Not in part 1

Short head on phones, the average time and the cards of the skill tier and MSP Rating on Statistics, three numbers and
"about" on top for visitors, hidden results as one line on Results, numbers in the rows.
