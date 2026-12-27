# The body of a player's profile

Status: **the own profile (part B2a), 27 December 2026**; somebody else's keeps its old body until part B2b. Why it is so, and what
was turned down: `docs/design-system/decisions/puzzles-and-results.md` "My own profile: my times first". The head and the
tabs: `docs/features/player-header.md`. All results: `docs/features/player-results-page.md`.

## The own profile (`templates/player_profile/_own.html.twig`)

In this order on a phone; from 1200 px the parts marked ▸ are a second column of 390 px beside the results and "About you" is its
last part (`_profile-page.scss`).

1. One notice at most (`WhatStandsAboveTheContent`).
2. **Your latest results**: five, the latest saved, "All 168 results" beside the name. Under them, where it applies: new
   achievements to reveal (`_reveal.html.twig`, its button is the page's coral one and Share in the header is white), the line about
   what left the page, "Getting started" folded (below 1200 px it comes after the rows), "Hidden for now".
3. ▸ **My times** (`_times.html.twig`): two sizes at most, each opens these results.
4. ▸ **The rows** (`_rows.html.twig`): Achievements with three medals and how many, Calendar, Pairs & teams, People you follow. No
   row for what there is none of.
5. **MSP Rating over time** (only on the ladder), **Photos**, **Galleries** (only with a gallery).
6. ▸ **About you** (`_about_you.html.twig`) with "Edit".

| | What stands there |
|---|---|
| No result | the empty place with "Add a time", "Getting started" folded, About you |
| One result | the result, "Add a time", "Getting started" folded, About you |
| From two | everything above |
| Only pairs or teams, or never with a clock | "My puzzles" in place of "My times": how many at a size and with whom, no columns of times |

## The numbers

Read fresh with the page, the own page only.

- **`GetProfileNumbers`** (one statement): every result per kind and size, exactly the rows `GetPlayerSolvedPuzzles` lists.
  "All 168 results" = Solo + Pair + Team on Results, the number at a size = Solo there with this size as the filter. Changing
  one of them means changing the other (`OwnProfileTest::testTheNumbersAreThoseOfTheResults`).
- **A size** is a class of piece counts (500 = 495-505, `PiecesRange`). It has its line from the 3rd timed solo solve. "Usually" is the
  median and needs more than five, as in the link preview (`ProfileCardFacts::MEDIAN_NEEDS_MORE_THAN`); below that a dash, and
  no column while no size has one. "Solo" beside the name says whose times these are, only when the player has results with others too.
- **A result that waits for verification**, one without a time and an unfinished one are counted, never timed.
- **`GetProfilePeople`** (one statement): pairs, teams and people as their pages list them, a blocked or deleted one left out.
- **Achievements** (`Services\Xp\AchievementsOfProfile`): the badges are read for the page already. Without a membership a grey
  line in the row, no lock.

## One true thing about the newest result

`Services\NewestResultFact`, one line in green under the newest result, for its owner only and free for everybody. One at most, the
first of these that is true, otherwise none:

1. a round number of results: 100, 250, 500, then every 500;
2. the fastest so far at this size, from the third time there;
3. faster than the first time on the same puzzle;
4. faster than the last time on it.

A pair or a team is compared with its own results only, an unboxed time never with a boxed one on the same puzzle. Nothing
about a time that waits for verification, about a day known to its month or year only, nor about an old solve added now.

**An old solve added now** (solved more than 30 days before it was saved, `RecentActivityItem::isAddedLater()`) stands on top,
because the list goes by the day of saving; its row says both days, on the own profile only (a computer has a column for the day of saving: "Solved on 12 May 2024").

## For a while

One line under the results says what left the page: search and filters (`RESULTS_MOVED_UNTIL`, last day 10 January 2027) and,
for members, who alone knew it here, the average time (`AVERAGE_TIME_MOVED_UNTIL`, last day 15 January). One sentence for both
while both are due.

## Tests

`OwnProfileTest` (states, sizes, the numbers against the pages they lead to, the fact, both days, achievements),
`PlayerProfileQueryBudgetTest` (statements), `BadgeArtSurfacesTest` (which medals), `PlayerProfileControllerTest` (About you).
