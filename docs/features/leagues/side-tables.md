# Sides ranked on their own, and a table of everybody (2026-12)

A league played in several towns wants two things at once: a winner in each town that nobody in another town can take
away, and one table where everybody meets. Both are optional and off for every league that does not choose them. A league
that sets neither renders, scores and answers byte-identically.

## The two settings (`league.rules`)

| Setting | Values | Where |
|---|---|---|
| `sideTables` ("Sides in the tables") | `together` (default) / `own` | League settings, internal API; the wizard sets `own` for "Each place has its own ranking" |
| `everybody` ("A table of everybody") - a rule family (J20) | `none` (default) / `own_points` / `league_scoring` | League settings, internal API |

- Both are stored only when set. They are offered from two sides on (`LeagueRuleFamilies::isOffered()`); `everybody` also
  from two divisions on.
- `own_points`: on every date everybody is ranked together and a place earns the points of this table only (`table`,
  `participationPoints`, `afterTable` as in the points table). `league_scoring`: the same field, scored as the league scores.
- Both take `name` (empty = "Everybody" in the reader's language), `n` and `minWeeks` (empty = as in the league) and
  `position` (first / last).

## Parts

A league with either setting is shown in **parts** (`LeagueParts`): one per side, or the league's own tables ("By
division") when the sides stay together, plus everybody. **Each part is the same `LeagueReader` / `LeagueCalculator` run
over a filtered season** - never a second calculation. A side's part = its own teams and the nights of its side; everybody
= one field without divisions.

- Address: `?table=<key>` (slug of the side's name, `everybody`, `divisions`; an unknown key = the first part) and, for
  everybody, `?round=<week position>` = that date's ranking with times and points (published dates only).
- Page, fragment, embed, public JSON (`part`, `parts`, `roundRanking`) and API v1 (`part`, `parts`, `round_ranking`) all
  answer a part. `publicView()` without a key = the first part. The organiser overview and
  `GET /internal-api/leagues/{id}/standings` without `?table=` = the whole league as always.
- The parts are the shared switch when their names are short, else one button with the list and an arrow on each side
  (`league/_choice_button.html.twig`, README "The choice of a division"); the dates are pills. The embed keeps pills for both.
- Teams are found through the night's real divisions also in everybody (`$identityDivisions`), so a person linked in one
  division is the same team there.
- A night without a side counts in no side's table: warning `night_without_side`.
- **A side's table is of who plays there**: a team of another side that comes to one of its nights is ranked with the
  people it sat with, that night only; its own side's table does not get that night (everybody's does).
- A week only other sides play is no week of a side's season (else its table never gets final); a week without any night
  yet stays.
- A puzzle that any night of the league still keeps secret is left out of **every** part (`LeagueReader::seasonPuzzles()`
  reads the whole league's rounds, whatever part is shown - `SecretPuzzleRoutesTest`).
- One date of everybody (`?round=`) is made of the results the table counts (no substitute's night that does not count).
  Where the puzzles differ the points are given per puzzle (J15), so the place is too: `placedByPuzzle`, a line above the
  ranking, `rankedByPuzzle` in the JSON / `ranked_by_puzzle` in API v1.
- **Sides are not compared** = the side rule `none` (`NoSides`, family `sides`): no table of side against side anywhere. The
  wizard sets it with "Each place has its own ranking"; a league that sets `own` in its settings keeps its rule.
- Moving between parts keeps the chosen division (`league_table_controller.js` `partComing()`); a team of another side
  carries its side's pill in a side's table.
- Sides together in a league without divisions: the part's key is `league` ("League table"), not `divisions`.
- Guests' cache (`LeagueSnapshots`): a variant per part and date (`LeagueShown::cacheKey()`). Live updates fetch the part shown.
- Blocked players: ranked, then left out for the viewer, in every part (`BlocklistCanaryTest`, `LeaguesApiV1Test`).

## The wizard's two optional answers (places step)

- **"Each place has its own ranking"** under "Do your places compete against each other? No": every venue becomes a side
  (one venue on two weekdays = one side) and `sideTables` = `own`. Still an event per place (J5). Nothing with one venue.
- **"All groups share one results list"** under the groups: one round a night instead of one per group. The event gets the
  groups as its divisions, every round takes all of them, and the league takes a result's division from the event
  (`divisionsFrom: event`, moving-divisions.md). The puzzles step then asks once for all groups.
- The preview says how many results lists the answers make. Without the second answer 10 dates x 5 places x 5 groups are 250.
- `League::MAX_WEEK_ROUNDS` counts a round shared by several divisions once.

## Tests

`LeagueReaderPartsTest`, `LeaguePartsPagesTest`, `LeaguesApiV1Test::testALeagueShownInParts()`,
`LeagueWizardTest::testTownsRankedApartWithTheGroupsOnOneResultsList()`, `BlocklistCanaryTest`.
