# The body of a player's profile

Status: **the own profile (part B2a) and somebody else's (part B2b), 27 December 2026**. Why it is so, and what was turned down:
`docs/design-system/decisions/puzzles-and-results.md` "My own profile: my times first" and "Somebody else's profile: an
overview first". The head and the tabs: `docs/features/player-header.md`. All results: `docs/features/player-results-page.md`.

## The own profile (`templates/player_profile/_own.html.twig`)

In this order on a phone; from 1200 px the parts marked ▸ are a second column of 390 px beside the results and "About you" is its
last part (`_profile-page.scss`).

Under the tabs, before everything: tier, place and karma (`<twig:PlayerStanding>`, `docs/features/player-header.md`).

1. One notice at most (`WhatStandsAboveTheContent`).
2. **Your latest results**: five, the latest saved, "All 168 results" beside the name. Under them, where it applies: new
   achievements to reveal (`_reveal.html.twig`, its button is the page's coral one), the line about
   what left the page, "Getting started" folded (below 1200 px it comes after the rows), "Hidden for now".
3. ▸ **My times** (`_times.html.twig`): two sizes at most, each opens these results.
4. ▸ **My months** (`docs/features/my-months.md`, a trial): the three newest months, each opens the Calendar.
5. ▸ **The rows** (`_rows.html.twig`): Achievements with three medals and "11 of 16 · 640 AP" under the word (on every
   device; the numbers of the achievements page), Pairs & teams, People you follow; Calendar only
   while there is no month to show. No row for what there is none of.
6. **MSP Rating over time** (only on the ladder), **Photos**, **Galleries** (only with a gallery).
7. ▸ **About you** (`_about_you.html.twig`) with "Edit", own organizations and "Private profile".

| | What stands there |
|---|---|
| No result | the empty place with "Add a solve", "Getting started" folded, About you |
| One result | the result, "Add a solve", "Getting started" folded, About you |
| From two | everything above |
| Only pairs or teams, or never with a clock | "My puzzles" in place of "My times": how many at a size and with whom, no columns of times |

## Somebody else's profile (`templates/player_profile/_others.html.twig`)

In this order on a phone; from 1200 px the parts marked ▸ are the second column.

1. ▸ **The overview** (`_overview.html.twig`): "40 solves · 3 events · here since 2024", then "You both solved 7 puzzles" (a signed-in
   viewer, to their comparison) and how long the player usually takes for 500 and for 1000 pieces.
2. **Latest results**: five, the last **solved** (`forPlayer(byDaySolved: true)`), with the day; my own best time in grey in a
   solo row. "All 168 results" beside the name.
3. ▸ **The rows**: Achievements (once there is one), Calendar, Pairs & teams - the player's results as a pair, or as a
   team when there is no pair.
4. **MSP Rating over time**, **Photos**, **Galleries**, each only when there is something.
5. ▸ **Personal info** (`_about.html.twig`): their words, their place and links on a card; the place alone is a line; nothing filled in is
   nothing.
6. Who came through the player (referral program), the last thing on the page.

| | What stands there |
|---|---|
| No result | "No puzzles here yet." and what they say about themselves: no zeros, no Calendar |
| Private, the viewer not let in | the notice (`_private.html.twig`); nothing of the page is read |
| Private, the viewer let in | everything but the year |

- **Never the fastest time.** The usual one is what somebody can plan with; who looks for the fastest finds it on Results.
- **"3 events"** (`CountEventsOfPlayer`) are the events the achievement Competitor counts, so both say the same number: public ones,
  in one place, over, where the player was on the list or has a result. **Online events are not in it**: "at an event" says that people met,
  and an online event has its own places (the achievements, the player's results). A draft, an event that is not approved
  or was turned down is never counted, for nobody. With none the part is left out, never "0 events". Do not count them in another way
  elsewhere.
- **"Here since"** is the year of the registration, never told of a private player: `GetPlayerProfile::byId()` does not read
  it then.
- **"You both solved"** is the number of the comparison it leads to (`GetPlayerCard`, `bothSolvedCount`): solo, with a time.

## The numbers

Read fresh with the page.

- **`GetProfileNumbers`** (one statement): every result per kind and size, exactly the rows `GetPlayerSolvedPuzzles` lists.
  "All 168 results" = Solo + Pair + Team on Results, the number at a size = Solo there with this size as the filter. Changing
  one of them means changing the other (`OwnProfileTest::testTheNumbersAreThoseOfTheResults`,
  `SomebodysProfileTest::testTheNumbersAreTheOnesInTheSwitch`). It counts the pairs and teams with a result too, for the row on
  somebody else's profile.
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

`OwnProfileTest` (states, sizes, the numbers against the pages they lead to, the fact, both days, achievements), `SomebodysProfileTest`
(the overview, which events count, the order, what the two have in common, a private player, the numbers of the switch),
`PlayerProfileQueryBudgetTest` (statements), `BadgeArtSurfacesTest` (which medals), `PlayerProfileControllerTest` (About you).
