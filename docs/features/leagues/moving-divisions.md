# Players moving between divisions, points per division, the overall table, rounds (design, 2026-12-19)

Status: **design, decided by Jan 2026-12-19, not built.** Asked by a club that runs a monthly championship: 12 dates a
year on irregular days, three divisions ("Liga 1-3"), each date one puzzle for everybody in one room, every result
ranked inside the division the player had that day, points by place from a table **per division**, the best 10 of 12
added up over **every division a player played in**. Players move up and down between dates (in their real 2026 season
about half the players played in two or more divisions, a fifth in all three); the organisers decide who moves, on the
event itself.

Principle (Jan): **everything is a setting of the league; a league that sets nothing behaves and renders exactly as
today.** No default changes for existing leagues except the event page's order of dates (part 6), which Jan asked for
as a general fix.

What the club wants to see at the end: **four tables with points - one per division and one overall across all of them.**

## What exists and what is missing

- The event already holds the truth: each entry has the division it played in that day
  (`competition_participant_round.division_id` for solo, `competition_team.division_id` for pairs and teams), a round
  uses a subset of the event's divisions (`competition_round_division`), the participants sheet has a Division column
  per round and "Fill empty with …" (shared-puzzles-and-divisions.md §3).
- The league never reads it. A league team has **one** division (`league_entrant.division_id`); a night shared by
  several divisions resolves an entry to the person's team in one of them - with a team per division the entry is a
  conflict and counts nowhere (`LeagueIdentity::resolve()`).
- Rules are one set per league: `points_table` has one table, and places past its end get 0 (the club repeats the last
  number). There is no table across divisions.
- Everything says "week" ("Week 3", "The best 10 of 12 weeks count", the Weeks tab). The wizard card ("come back every
  week") kept the organiser from choosing a league at all - her dates are irregular.
- Adding the 12 dates with "automatic" weeks puts the second date into the first week as a **make-up** when both used
  the same puzzle (`AddRoundsToLeagueHandler`, puzzle first) - in the club's 2026 data January and February did.

## Part 1 - "Can players move between divisions?" (division from the event)

**Setting** `divisionsFrom` in `league.rules` (plain setting next to `order`): `team` (default = today) | `event`.
Divisions & sides page, under the list (from 2 divisions), in the organiser's words with the category's noun:

> Can players move between divisions during the season?
> ○ No - each player stays in the division you put them in
> ● Yes - each result counts in the division it has at the event

**Which event division is which league division** - stored on the league side, never matched by name on read (a
renamed event division must not empty a table): new table `league_division_event_division` (id, `league_id` CASCADE,
`league_division_id` CASCADE, `competition_division_id` → competition_division CASCADE, `created_at`; unique
(league_division_id, competition_division_id) and (league_id, competition_division_id)). Filled by name or short label
(the `LeaguePlaceName` normaliser) when the setting is switched on and whenever nights of an event with divisions are
added; changed on the divisions page: per event that has divisions a line "Harbour Puzzle Club 2026: Liga 1 → [Liga 1 ▾]".
`league_division` gets `short_name` (≤ 12, null) = the mark in tight spaces ("L1"), prefilled from the mapped event
division's short label. One generated migration.

**Reader** (`LeagueReader`, raw SQL, the budget pinned in `LeagueReaderTest` stays - the entry's event division joins
the existing round read, the mapping joins `GetLeagueStructure`): in `event` mode a cell's division = the league
division mapped from the entry's event division, if the night is mapped to it. An entry without a division (or with
one mapped to no league division) on a night mapped to **one** league division counts there (single-division nights
keep working); on a night mapped to several it counts nowhere and the overview says so, counted per night with a link to
that round's tab of the participants sheet (warnings `result_without_division`, `event_division_not_mapped`; events the
viewer may edit are named, others counted).

**Who is who** in `event` mode: a person is **one** team for the whole league. `LeagueDivisionLinks` keys by league
instead of by division (one `linked` link per participant per league), and `LeagueIdentity::team()` skips its
`WRONG_DIVISION` check (the result's division is the event's, not the team's); switching to `event` is refused while somebody is
linked to teams of two divisions - the refusal names them with "Merge" (`MergeLeagueEntrants`). Switching back is always
allowed. The team's own division keeps its meaning for everything else (roster import by ticket type, puzzle plan sets)
and becomes **"Plays in now"** - set by the organiser on the Teams page (Jan: the club's "Liga" column is where a player
plays next, not their last date), prefilled from the division of the latest night when a team is made from entries.
Checked against the club's sheet: the latest night is right for about half the players at the end of a season - the
"now" choices below mean hand edits for the others; `played_here` needs none.

**"Add all N as new players"** (Teams page, "Not in the league yet"): today it skips every entry of a night mapped to
several divisions (`LeagueTeamsOverview`: no division to preselect) - with all nights shared by three divisions it would
offer nothing. In `event` mode it groups a person's entries across divisions (one team per person, same people or
same name as today) and gives the team the division of their latest entry.

**Division tables** (setting `divisionTables`, offered only in `event` mode, Jan: a choice):

| Choice | Rows | Cells |
|---|---|---|
| `played_here` (default) "Everyone who played in it, with the points earned in it" | every team with a result in the division (+ teams now in it, from day one) | results in this division; a date played in another division = that division's mark, muted, no value (0 for points) |
| `now_all` "The players in it now, with all their points" | teams whose division now is this one | every result, from any division, each with its division's mark |
| `now_here` "The players in it now, with the points earned in it" | teams whose division now is this one | results in this division; other dates as in `played_here` |

A team with no division now is in no "now" table (warning, as today for a team without a division).

## Part 2 - points per division

- **Setting** `divisionScoring` in `league.rules`: `{"<divisionId>": {<the scoring mode's params>}}` - one scoring mode
  for the league (values stay comparable for the overall and sides), its params per division. Works in both modes and
  for every mode with params (also `participationPoints`). Validated per division against the mode's schema; a
  division id that no longer exists is dropped on read with `rule_param_dropped` (never a 500); choosing another mode
  clears it. `LeagueRulesResolver` gives `LeagueResolvedRules::scoringFor(?divisionId)`.
- **`points_table` param `afterTable`**: `zero` (default) | `last` - "Places after the table get: 0 points / the last
  number again". Explain: "Points by place: 50, 47, … 31; every later place 31".
- **Settings UI**: "Same points for every division / Each division has its own" (from 2 divisions). The points editor
  replaces the comma text for a points list: desktop = rows per division, columns per place, as the club's own sheet,
  "+ place", a last column "Later places: 0 / the same"; phones = places down, divisions across (3 narrow inputs fit
  375 px). Pasting a row copied from a spreadsheet (tabs, spaces or commas) fills it. Live "in words" line under it
  (`league_rules_controller.js`, as today).
- **Public**: "How scoring works" shows the points table (the same orientation rules, read only).

The club's table, as they would enter it:

| Place | 1 | 2 | 3 | 4 | 5 | 6 | 7 | 8 | 9 | 10 | 11 | 12 | later |
|---|---|---|---|---|---|---|---|---|---|---|---|---|---|
| Liga 1 | 50 | 47 | 45 | 43 | 41 | 39 | 37 | 35 | 33 | 31 | | | the same (31) |
| Liga 2 | 29 | 27 | 25 | 23 | 21 | 19 | 18 | 17 | 16 | 15 | | | the same (15) |
| Liga 3 | 14 | 13 | 12 | 11 | 10 | 9 | 8 | 7 | 6 | 5 | 4 | 3 | 2 (13th on) |

## Part 3 - the overall table (new rule family `overall`, J20)

- Keys: `none` (default) | `all_results` ("One table of every result from every division"). Params (Jan: all four):
  `name` (text ≤ 40, empty = "Overall" - needs the new `LeagueRuleParam::text()` type, generic form + internal API),
  `n` (best N that count here, empty = the league's count rule; drop timing as the count rule),
  `minWeeks` (dates needed for a place here, over all divisions; empty = the league's own minimum; since 2026-12-19),
  `position` (`first` | `last` tab), `marks` (bool, default on: the division's short mark under each result).
- No division column (Jan).
- Offered from 2 divisions, in both modes (a combined ranking of fixed divisions is also a use); one division =
  warning `overall_needs_divisions`, nothing public.
- Rows: every team. A date played nowhere is a missed date for the overall (points modes: 0; a time rule uses the field
  of the team's division now, else of its latest earlier result's division).
- **Which weeks it has**: the overall's season = every week that counts for at least one division; a week is counted in
  the overall once it is counted for every division that has a regular night in it (each by today's rule: published and
  recorded, public events only in the public view). The count policy (`at_end` / `every_week`, `required()`), the
  progress line and "Not ranked yet" read these two numbers, as a division table reads its own.
- **Sides** stay per division table: a side table is built from the rows its division table shows, so it follows the
  `divisionTables` choice in `event` mode.
- Tie-breaks: the league's list. Awards stay per division.
- Surfaces: a tab on the page and fragment, the embed, the public JSON, API v1 and the internal API (all additive:
  `overall` next to the division tables). A new public surface = `BlocklistCanaryTest`, `PrivateProfileCanaryTest`,
  `DraftCanaryTest`.

## Calculator: score once, show many times

`LeagueCalculator` first computes every cell's **week value once**, in its own field = the (week, division) of the
result, with that division's scoring params (`scoringFor()`). Every table - the division tables of either mode, the
three `divisionTables` choices and the overall - then only picks its rows and which of those values it shows and keeps
(count policy, total, rank, tie-breaks). So the four tables can never disagree about a date. In `team` mode a division
table picks exactly what it picks today (the team's division, the division's cells): byte-identical results, the
existing calculator tests stay untouched.

Places are counted among the league's results (as today): a result not in the league yet moves everybody below it up.
The overview already counts results "not in the league yet"; in `event` mode it says that points depend on it.

## Part 4 - "Week" or "Round"

- **Setting** `seasonWord`: `week` (default) | `round` (Jan). Settings page: "Each date of the season is called: Week /
  Round"; internal API. The wizard keeps creating week leagues.
- A closed choice with its own keys, never a typed word (Czech, Japanese… decline it): every league text that says
  week gets a `round` twin in all 6 locales, reached only through one helper (`LeagueWords`, PHP + Twig). Guard
  `LeagueSeasonWordTest`: every such key has its twin with the same placeholders; templates of `league/` and
  `league_manage/` never translate a week key directly. Scope: public page, rules sentences (`explain`, `summary`,
  `describe`, `LeagueRulesInWords`), organiser tabs and pages, embed, JSON/API `*_text` - roughly 200 texts × 6.
  "Round" here is the league's word for one date; the event's rounds stay "nights" in league texts, as today.
- **Wizard card + intro** (all 6 locales), neutral about the rhythm: "The same players or teams take part on several
  dates, and their results add up to a final standing." (`event_wizard…league_help`), and the leagues intro without
  "every week".

## Part 5 - adding the dates of an existing event

- "Add these nights" preselects **All divisions** for a night whose event divisions are all mapped to the league's.
- **"Where it goes" before saving**: each night shows the automatic placement - "Round 2 (new)" or "Make-up for Round 1
  (same puzzle as 17 Jan)" - with the week select to change it. The placement is the handler's own rule extracted into a
  pure planner used by both (no rule change; the page shows what today happens silently).
- The select gets the choice **"A new week of its own"**: `LeagueRoundToAdd` gains `newWeek` (a new week from the
  night's day, never a make-up) - today the message knows only a named week or automatic, so a puzzle played twice could
  not be put into a week of its own while the weeks are still being made.

```
Add these nights                                         (desktop; phones: one card per night, same fields stacked)
☑ 17 Jan  #1 January    [All divisions ▾]  [Automatic: Round 1 (new)          ▾]
☑ 28 Feb  #2 February   [All divisions ▾]  [Automatic: make-up for Round 1 ⚠ ▾]   Same puzzle as 17 Jan.
                                            options: Automatic · A new week of its own · Round 1 · …
☑ 21 Mar  #3 March      [All divisions ▾]  [Automatic: Round 3 (new)          ▾]
```

## Part 6 - event page: dates in order (all multi-date events)

For an event whose rounds form more than one session (`OccurrenceDates::sessions()`): **"Coming up"** (live, next -
highlighted - and later, soonest first), then **"Past"** newest first; the fold keeps its rule (with a next round, the
past beyond the latest folds behind "Show N earlier rounds"). A finished season starts with its last date. One-session
events (a competition day) keep the day's order. Event and edition pages alike (`RoundsTimelineBuilder`, one partial);
the apps get the same markup (native `<details>`), no extra controls. Test: `RoundsTimelineBuilderTest` both shapes.

## Part 7 - points by the place in the whole round (2026-12-29)

An organiser asked for points "regardless of the division": all divisions do the same puzzle, and who is third of the whole
evening gets the points for place 3, whichever division they play in. Each division keeps a table of its own.

- **A third answer to "Points for each division"** (it REPLACES the division points; both at once is not
  built): "Same points for every division / Each division has its own / **By the place in the whole round**". One list of
  points, the place among everybody. Every answer has a line that says what it does.
- **Setting** `pointsFrom` = `division` (default) | `whole_round` in `league.rules`, stored only when `whole_round`, so every
  other league's rules, JSON and API answers stay as they were. Not next to `divisionScoring` (422 / dropped on read).
  Only for a mode that gives its value by the place and has params (`LeagueRuleFamilies::scoresByPlace()`:
  `points_table`, `points_field_size`); another mode or fewer than two divisions takes it away.
- **Example** (10, 8, 6, 4, 2): Division 1 Ana 40 min, Cora 45, Eva 55; Division 2 Ben 42, Dan 50 → Ana 10, Ben 8, Cora 6,
  Dan 4, Eva 2. Division 1's table: Ana 10, Cora 6, Eva 2; Division 2's: Ben 8, Dan 4.
- **Calculator**: only the field changes - `LeagueCalculator::wholeRound()` = the week cells of every division together, a
  team once a week. Ties share the place, unfinished puzzles stand behind the finished ones, best N, the minimum, moved
  players and the overall table work as with the other two answers. Different puzzles are compared per puzzle, as in the
  table of everybody. A result that counts in no division takes no place.
- **An unfinished date** is the table of everybody's rule: the date counts for a division once it counts for every one
  (`LeagueReader`), or a place could still change. `LeagueReaderPartsTest` compares the two cell by cell.
- **The line above the table** says it with the points ("Points 10 → 2 by the place in the whole round"): somebody first in
  their division sees at once why they have the points of a later place.
- **Sides ranked apart** (`side-tables.md`): the whole round = that side's round.
- **Changing it in a running league** counts every date again; the settings page says so before the save, once another
  answer than the saved one is ticked (CSS only) and a date has been played.
- Wizard: "Whose place brings the points?" on the scoring step (from two groups, only with a way to score by place; its own
  words, group and night). Points of each division's own stay on the settings page.

## Per platform

- **Web**: tabs Overall + Liga 1-3 as today's CSS tabs (overall first or last); 12 dates = the pinned grid (place and
  player left, total right, dates scroll); the usual division after the name, a mark only beside a value earned elsewhere (2026-12-19).
- **Phones (web and both apps)**: the tab row scrolls sideways when 4 tabs do not fit (a segmented row would squeeze
  "Clasament general" + three names into 375 px; a scrolling chip row is what both platforms' own apps use for 4+ peer
  views - Material 3 scrollable tabs, iOS scrolling segmented/chip rows in Apple's own apps); a season over 8 dates
  is a line per player that unfolds its dates (since 2026-12-19, README "The table part, polished"); the points editor turns places down. iOS and Android show the web page -
  nothing native changes, no release.
- No blips: the overall is part of the same table fragment, swapped live like the division tables.

```
Desktop - Overall tab (marks on)
 Divisions: [ Clasament general ] [ Liga 1 ] [ Liga 2 ] [ Liga 3 ]
 #   Player              R1   R2   R3   R4   …   R12  | Total
 1   Mara Vlad           47   47   50   –    …   50   | 480
                         L1   L1   L1        …   L1
 8   Ilinca Dobre        37   37   25   –    …   31   | 272     ← 25 earned in Liga 2, marked L2
                         L1   L1   L2        …   L1
     dropped results struck through, as today; ties share a place (8, 8, 10)

Desktop - Liga 2 tab, "Everyone who played in it"
 #   Player              R1   R2   R3   R4   …   R12  | Total
 3   Ilinca Dobre        ·L1  ·L1  25   –    …   ·L1  | 54      ← ·L1 = played in Liga 1 that date, muted, no value

375 px phone
 [Clasament general][Liga 1][Liga 2][Li→        (chip row scrolls)
 ┌──┬───────────────┬─ R1 ─ R2 ─ R3 … ─┬──────┐
 │ 1│ Mara Vlad     │ 47   47   50  …  │  480 │   place + name pinned left, total pinned right,
 │  │               │ L1   L1   L1     │      │   dates scroll sideways (season > 8 dates)
 └──┴───────────────┴──────────────────┴──────┘

Points editor - desktop (as the club's sheet)
            1    2    3   …   10   11   12   +  | Later places
 Liga 1   [50] [47] [45]  … [31]            [+] | [the same ▾]
 Liga 2   [29] [27] [25]  … [15]            [+] | [the same ▾]
 Liga 3   [14] [13] [12]  … [5]  [4]  [3]  [2] [+] | [the same ▾]   (13th place and later: 2)
 Paste a row from your spreadsheet into its first box.

Points editor - 375 px phone (places down, divisions across)
 Place  Liga 1  Liga 2  Liga 3
 1      [50]    [29]    [14]
 2      [47]    [27]    [13]
 …
 Later  same ▾  same ▾  same ▾
```

## A finished season moved into a league - the organiser's way (each step: works today / needs)

The organiser does this herself; we write nothing on production. Her event: one event, 12 solo rounds, each round's
entries carry their division, the first round (a classification) none.

| # | Step | State |
|---|---|---|
| 1 | Event's divisions page: switch the divisions on for the first round; participants sheet, its tab: "Sort by rank", a division per entry | works today (no refusal for a round with published results; its public page then shows division ranks) |
| 2 | Event ⋯ → "Add these nights to a league": name, players on their own, her organization as home | works today (`league_new?competition=`) |
| 3 | Divisions page: Liga 1-3, "Can players move between divisions?" Yes, the event's divisions mapped by name, which division tables | needs P1 |
| 4 | Add nights: all 12, All divisions, each its own week (the second date is shown as a make-up - she picks "A new week of its own") | needs P1 (Part 5) |
| 5 | Settings: Round; points per division (paste three rows), later places the same; best 10; overall on (name, best 10, first, marks) | needs P2, P3, P4 |
| 6 | Teams: "Add all N as new players"; "Plays in now" for the players who moved at the end of the season | needs P1 |
| 7 | Overview: no result without a division, none outside the league; preview; publish | needs P1 (warnings) |

**Parity check before she publishes** (outside the repo - real names): her sheet as a file → a script compares every
player's points per date and best-10 total with the league's organiser view (internal API, read only). Checked by hand
on 2026-12-19 for 8 players on every date: identical once the first round has its divisions. Ties share a place (her
sheet numbers two equal totals 8 and 9; the league shows 8, 8, 10 unless she adds a tie-break).

## Proof that nothing changes for others

- Existing calculator, reader, page and API tests stay untouched and pass.
- Before and after the deploy, every live season league is compared: the public JSON for published ones and the internal
  API's standings for the others, ignoring `generatedAtMs`.
- `LeagueRulesInWordsTest` gets every new combination; `LeagueRulesStrategiesTest` the new family and param.

## Build order

1. **P1 Division from the event** - settings, mapping table + migration, short mark, reader, identity, calculator
   refactor (score once), division table choices, warnings, divisions + Teams + Add nights pages (incl. Part 5).
2. **P2 Points per division** - `divisionScoring`, `afterTable`, the points editor, the public points table.
3. **P3 Overall** - family, `text` param, tab, marks, JSON / embed / API v1 / internal API, canaries.
4. **P4 Week or Round** - last, it touches every league text; wizard card + intro copy.
5. **P5 Event page order (Part 6)** - independent, any time.

Each: all 6 locales, `bin/worktree checks`, a browser walk (web desktop + phone width, iOS and Android simulators for
the public page) before merge. The as-built summary goes into a new rule file `.claude/rules/features/league-divisions.md`
(leagues.md is at 31.9 of 35 KB), and "round" joins the league's words in `.claude/rules/translations.md`.

## As built: P1 (2026-12-19)

Built: Part 1, Part 5 and "Calculator: score once, show many times". Not built: Parts 2, 3, 4, 6. Summary for sessions:
`.claude/rules/features/league-divisions.md`.

- **Settings**: `divisionsFrom` (`team` | `event`) and `divisionTables` (`played_here` | `now_here` | `now_all`) are plain
  fields of `league.rules` (`LeagueRules`, validator, resolver - unknown = default, stored only when set), on the
  divisions page ("Moving between divisions", `SetLeagueDivisionSettings`), the settings form keeps them, internal API
  `PATCH rules`.
- **Mapping**: `league_division_event_division` + `league_division.short_name` (migration `Version20261219013918`,
  generated). `LeagueEventDivisionMapping::fill()` = name or short label (`LeaguePlaceName::key()`), exactly one
  candidate; on the switch, on `SetLeagueDivisions`, on `AddRoundsToLeague`. Edited per event on the divisions page
  (`SetLeagueEventDivisions`) and `GET|PUT /internal-api/leagues/{id}/event-divisions`.
- **Reader**: the entry's event division comes with the existing round entries statement (`GetLeagueRoundEntries`) and
  the mapping with `GetLeagueStructure` - budget unchanged (`LeagueReaderEventDivisionsTest`). A night of one division
  falls back to it.
- **Identity**: switching on is refused (`LeagueLinkRefused::TEAMS_IN_SEVERAL_DIVISIONS`, 409 in the API, 422 on the
  page naming the people + "Open Teams") while somebody is linked to teams of two divisions; in event mode a link to a
  team replaces the person's link to any other team of the league.
- **Calculator**: `score()` per division once, `table()` picks rows/values; `LeagueCellStatus::PlayedElsewhere`.
  Team mode byte-identical: every existing calculator/reader/page test passes unchanged.
- **Add nights**: `LeagueNightPlacement` (extracted from `AddRoundsToLeagueHandler`, same rule) gives the page its
  "Goes into Week 3" / "Starts a new week" / "A make-up for …" line; "A new week of its own"; "All divisions" preselected.

Decisions the design left open (made while building, change freely):
- A "played elsewhere" week is worth what a missed week is worth (`missedWeekValue()`): 0 in points modes, nothing in
  time modes - the count rule treats it as missed.
- An entry whose event division maps to a league division that is not on the night: the night's only division if it
  has one, else `event_division_not_mapped`.
- A team playing in two divisions in one week: each division keeps its own week; `now_all` shows the team's own
  division's value first; the `played_twice` warning names it.
- The organiser read leaves out event divisions the round does not use (as `OfficialEntrantsView` reads them).
- The mapping is filled in team mode too (on add nights / divisions save) - read only in event mode, so switching on
  later finds it ready.
- `LeagueNightPlacement` is a service (it reads rounds and puzzles through `LeagueRounds`), side-effect free; all
  placement refusals now come before the category/access checks of a new round.
- Substitute links count as "a team in another division" for the switch (as `LeagueDivisionLinks` already did).
- A person in Tea & Tiles' night with somebody linked to another team is a conflict in event mode (one team per person
  for the whole league) - `LeagueReaderEventDivisionsTest` pins it.

## As built: P2 (2026-12-19)

Built: Part 2 (points per division). Summary for sessions: `.claude/rules/features/league-divisions.md`.

- **Setting**: `LeagueRules::$divisionScoring` (`divisionScoring` in `league.rules`, stored only when set; a wrong shape
  goes to `unreadSettings`, never a 500). `withChoice()` clears it when the scoring mode changes, `withDivisionScoring()`
  sets it. `LeagueRulesValidator::validate($rules, $divisionIds)` checks each division's params against the mode's
  schema (field `divisionScoring.<id>.<param>`, an unknown division `divisionScoring.<id>`); `LeagueRulesResolver::resolve($rules,
  $divisionIds)` reads each into `LeagueResolvedRules::$divisionScoring` and drops (`rule_param_dropped`
  `scoring.divisionScoring`) an unknown division, a mode without params or an unknown mode. `scoringFor(?divisionId)`
  = the division's, else the league's. A division named nowhere scores with the league's params.
- **`points_table.afterTable`** = `zero` (default) | `last` (`PointsTableScoring::AFTER_TABLE_*`): `weekValue` = the
  table's place, else 0 / the last number. Explain keys `explain_last` / `explain_participation_last` - the default
  texts are unchanged. Same keys under `league_ranking.rules.scoring.points_table` (the ranking reuses the strategy).
  A mode with a points list implements `LeaguePointsByPlace` (list param, later param, `pointsByPlace()`).
- **Calculator**: nothing new - `score()` already scored each (week, division) with `scoringFor($divisionId)`;
  `LeagueCalculatorPointsPerDivisionTest` = the club's three tables with players moving in event mode.
- **Settings**: `LeagueRulesFormType` option `divisions` (id => name); from 2 divisions the scoring family gets
  `perDivision` (`same` | `own`) and `divisions[<id>][<mode>][<param>]` (a division without its own starts at the
  league's). `LeagueRulesFormData::fieldPath()` lands a refusal on the division's field. Removing divisions
  (`SetLeagueDivisionsHandler`) drops their points (all of them below 2 divisions).
- **Points editor** (`league_points_controller.js`, `.mng-points` in `_organizer.scss`): over the plain fields - the
  text input stays the submitted field, so the form works without JavaScript. Desktop rows = divisions, columns =
  places, "+ place", "Later places"; phones (< 576 px) places down, divisions across; pasting a spreadsheet row (tabs,
  spaces, commas) fills the row, several lines fill the rows below. Writes back "a, b, c" and fires `input`, so the
  live "in words" (`league_rules_controller.js`) keeps working. In words: one line per division
  (`league.rules.together.division_scoring`) + "Each division has its own points" among the choices.
- **Public**: "How scoring works" shows `league/_points_table.html.twig` (`LeaguePointsTable`, rows per division wide,
  places down on phones, the shown division marked) only when divisions have their own points (other leagues render
  as before); also in the embed. Each division's tab says its own scoring (chips, explain).
- **APIs**: internal API rules carry `divisionScoring` (only when set; `PATCH` takes it whole, cleared by another mode
  unless sent, unknown param 422 `unknown_rule_param` with `family` + `division`); API v1 `rules.division_scoring` =
  `[{division: name, params}]`, left out when not set (`#[Context(skip_null_values)]`, now honoured by
  `ApiDtoNormalizer` for nested DTOs). The public JSON shows no rules.
- **P1 review fixes**: a night placed in the same add (a chosen week or a new week of its own) counts as a regular
  night for a later night's make-up check (`LeagueNightPlacement`); `EditLeague` runs every check before the switch
  maps anything; a cell's `divisionId` (internal API) / `division` (API v1) only when set; removing a division and
  adding one of the same name in one save maps its event divisions to the new one (the mapping row re-pointed); the
  switch also refuses a person who is a team of two divisions through the ticket or the same MSP player
  (`LeagueIdentity::participantsInSeveralDivisions()`).

## As built: P3 (2026-12-19)

- **Rule family `overall`** (`LeagueOverallRule`, registry `LeagueOverallRules`, `Overall/NoOverall` +
  `Overall/AllResultsOverall`), a single family in `LeagueRuleFamilies::SINGLE`; `LeagueRules::$overall` stored only
  when not `none` (a league without it stores, renders and answers exactly as before - checked by dumping the page, the
  fragment, the embed, the JSON, API v1 and the internal API before and after). `FROM_TWO_DIVISIONS` = families the
  settings form offers only from 2 divisions (absent = the stored choice kept).
- **`LeagueRuleParam::text($name, $default, $maxLength)`**: a string, whitespace collapsed + trimmed, at most N
  characters (`mb_strlen`); generic form = a text field with `params_help.<name>`, refusal `league_manage.rules.errors.text`,
  internal API strategy listing `maxLength`.
- **Count**: `AllResultsOverall::count()` swaps its `n` into the league's count rule (drop timing, minimum weeks and
  substitute nights kept); `n` empty or a count rule without `n` = the league's. `LeagueResolvedRules::countOfOverall()`
  / `forOverall()` (a copy whose `count` is the overall's - for the public state, chips and "Not ranked yet").
- **Calculator** (`LeagueCalculator::overall()`): after the division tables, from the scored weeks already computed
  (score once). Season / counted weeks as designed above. Per team and week: the value of the team's division now first,
  else the first other division holding a value (its `divisionId` = the mark; a second value = `playedTwice`); else
  waiting when any division waits for that week; a week never played = missed without value; otherwise the missed-week
  rule over the field and limits of the **reference division** (a week outside its season: not counted - review fixes) (division now, else the latest earlier result's, else
  the earliest later one's), no mark. Format, totals and tie-breaks of the league's scoring mode; ranked by the shared
  `ranked()`; the table's `divisionId` null. Fewer than 2 divisions = warning `overall_needs_divisions` (family
  `overall`), no table. Steps 4-5 of `table()` moved into `built()`, shared by both (the 333 older tests unchanged).
- **Result**: `LeagueResult::$overall` (`LeagueOverall`: table, name, first, marks) - next to `$tables`, never inside,
  so every existing loop over the division tables is untouched. `LeagueReader::publicResult()` drops hidden teams' rows
  and puzzles from it as from a division table.
- **Page / fragment / embed** (`league/_tables.html.twig`): one list of panels (divisions by position, the overall first
  or last); the overall's radio / panel ids `…tab-overall` / `…overall` (the divisions keep `…tab-N` / `…N`, so anchors
  and the live swap's chosen tab survive - `live_swap_choices.js` matches radios by id, no change). Its tab label =
  the organiser's name, else `league_public.overall.name`; escaped text. `lg-board--overall`: the tab row scrolls
  sideways on phones (Material 3 scrollable tabs); marks first under, then beside the value, since 2026-12-19 under it again (README "Overall") and only outside the usual division, key line `overall_mark`; no puzzles, sides or awards there. "How scoring works" + chips:
  `LeagueRulesInWords::overall()` first, then the scoring (each division's when they have their own points,
  chip `league_public.overall.chip_own_points`). Up to 12 divisions + the overall (`$lg-tabs-max: 13`).
- **JSON / APIs**: public JSON `overall` = `{name, position, marks}` + the table's shape without `division` (cells with
  `division`); API v1 `rules.overall` + top-level `overall` (`LeagueOverallResponse`, rows as a division table's), both
  left out when none; internal API rules `overall` (absent when none; `PATCH` validates, 422 `overall.<param>`), the
  strategies listing (`default` `none`), standings `overall` (organiser JSON, `LeagueOrganiserJson`).
- **Words**: `LeagueRulesInWords::choices()['overall']`, `together()` adds the overall sentence only with 2 divisions.
- **P2 review fix**: choosing another scoring mode on the settings page clears `divisionScoring`, as the internal API
  does - a division field of the new mode that the organiser changed in that same save stays (its fields only showed the
  league's values before). `LeaguePointsPerDivisionPagesTest`'s mode switch now expects `divisionScoring` gone.
- **Tests**: `LeagueCalculatorOverallTest` (3 divisions, moving players, own points, best 10 of 12, ties, team mode,
  one division), `LeagueOverallRulesTest` (text param, validator, resolver, words), `LeagueOverallPagesTest` (tabs
  first/last, ids, marks, phone rows, Czech default name, JSON / API v1 / internal API, settings from 2 divisions),
  canaries `testATeamWithABlockedMemberIsNotInTheOverallTable`, `testTheOverallTableNeverNamesHer`, Draft "overall table"
  cases; `LeaguePagesQueryBudgetTest` unchanged (nothing is read for it).
- **Since 2026-12-19** the organiser overview (`league_manage/_overview_tables.html.twig`) has the overall table too (README "The table part, polished");
  awards on the overall stay "Later".

## As built: a club's yearly table (2026-12-19)

"Play at least half of the rounds to be in the yearly results; equal totals: fewer rounds first, then the most best
results, then the median time." All options - no league's defaults or answers change.

- **`overall.params.minWeeks`** (1-60, empty = the league's own): `AllResultsOverall::count()` swaps it, like `n`, into the
  league's count rule for this table only - 3 + 4 rounds in two divisions are 7 here, and both division tables keep ranking.
  Stored only when set. `LeagueOverallRule::minWeeks()` tells the page: a chip "At least 6 rounds played", said once in
  "How scoring works". `LeagueRuleParam::int(..., withHelp: true)` = a help text under a number field (`params_help.<name>`).
- **Tie-break `fewest_weeks`**: `LeagueRow::$played`, the lower one first; every mode, division and overall tables.
- **Rules as sent** (`PATCH /internal-api/leagues/{id}`):
  `{"rules": {"overall": {"key": "all_results", "params": {"n": 10, "minWeeks": 6}}, "tieBreaks": [{"key": "fewest_weeks"}, {"key": "countback"}, {"key": "median_time"}]}}`
  (API v1 says `min_weeks`; `overall` is replaced whole, every other family stays: send `name`, `position`, `marks` again when they are not the defaults).
- Who misses it, the phone rows and the marks: README "The table part, polished".

## As built: P4 (2026-12-19)

- **Setting** `seasonWord` (`LeagueSeasonWord` week | round) - a plain field of `league.rules` like `divisionsFrom`:
  stored only when `round` (a week league's rules, pages and answers unchanged), kept by every `with*()` copy, an
  unknown stored value = week + `unreadSettings`. Settings page: the first row of the rules, "Each date of the season is
  called" Week / Round (`LeagueRulesFormType` field `seasonWord`, landing `rule-seasonWord`). Internal API: `rules.
  seasonWord` on PATCH (another value = 422 `invalid_rule` on `seasonWord`), in the answer only when round.
  `GetLeaguePublicHead` / `ManagedLeague` carry it (no statement more). The wizard keeps making week leagues.
- **Twins**: 189 texts × 6 locales under `league_round.<key>` (league.rules 85, league_manage 70, league_public 22,
  league_link 8, league_roster 2, league_wizard 2 - the settings' "Your nights are around …" line), at the end of
  each `messages.<locale>.yml`. A key is twinned when its text says week in any locale (placeholders aside); a few are
  twinned for one locale only (cs warnings "v týdnu %week%", ja 週), the others copy their source. Words: en Round (R3),
  cs kolo (3. kolo, K3), de Spieltag (ST3 - "Runde" is an event round there), es jornada, fr journée (J3), ja 節 (第3節).
  Calendar weeks become "in the 7 days from …" / "around …".
- **One helper**: `LeagueWords` (`id()`, `message()` - also the TranslatableMessages inside parameters, so strategies
  and `LeagueRulesInWords` produce what they always did - `trans()`), Twig `|league_trans` (`LeagueWordsTwigExtension`;
  the word from `season_word` in the context or `word:`; missing = a Twig error in debug, week in prod). Set by
  `league_manage/_layout` (from `league_head()`), `league/_tables`, `league/detail`, `weeks`, `puzzle_plan_print`;
  passed into every macro and `with_context: false` include that translates. PHP callers: weeks change + rows, add
  nights, divisions flash, overview, settings' rules in words, team refusals (`LeagueTeamRefusals::message($refused,
  $leagueId)`), rules form labels (option `season_word`; `strategyParams(…, key:)`).
- **Not twinned on purpose**: `league_wizard.*` (week leagues; except the counting line), `league_ranking.*`, texts
  without one league (`league_manage.new.rules_later`), the "Week of …" of a night without a known day (the event's
  calendar week). JSON and API v1 carry no translated week text (labels are the organiser's names, `*_text` values).
- **Copy, all 6 locales**: wizard card `league_help` "The same players or teams take part on several dates, and their
  results add up to a final standing.", `league_manage.list.intro` and `hub.help` without "every week", and
  `league_ranking.kind.season_help` the same way (the kind choice said "every week" too).
- **Byte-identical week leagues**: three fixture leagues × 6 locales (public page guest/owner, fragment, embed, every
  organiser page, JSON, internal API) dumped before and after - only the list intro and the new settings row differ.
- **Tests**: `LeagueSeasonWordTest` (twins in every locale with the same placeholders and plural intervals and no
  week stem; every `league*` text saying week in any locale has its twin (allow-list `WEEK_WITHOUT_TWIN`); no template `|trans` of a twinned key, literal, concatenated prefix or ternary; the Brookfield pairs
  league switched to round: page, fragment, embed, JSON, every organiser page in English and the busiest ones in the
  other 5 locales never say week - text, title, labels, script sentences in `data-*` - the organisers' typed names aside; settings back to Week + the API's 422),
  `LeagueRulesTest` (stored/read/kept). Existing tests changed: `LeagueWizardTest` expects the new card text; three
  direct renders (`LeagueRulesFormTest`, `LeaguePublicPagesTest::testEveryCellStatusRenders`) pass `season_word`.
- **Left**: "(as a missed week)" on event pages (`line_up.not_counted_in` - may name several leagues), `LeagueNightName`
  strips only week words from a night's own name.

## Review fixes (2026-12-19, after P4)

- **Points editor keeps a place left empty**: clearing a box in the middle writes a gap ("50, , 45") instead of moving
  the later places up, and a paste at place k fills from k (places before it the list does not reach stay empty);
  only empty places at the end are dropped. The form (`LeagueRulesFormType` INT_LIST) reads commas/semicolons as place
  separators (spaces and tabs inside a piece still part numbers) and refuses a gap on that field: "Place N has no
  points" (`league_manage.rules.errors.int_list_gap`). `LeaguePointsEditorScriptTest`, `LeagueRulesFormTest`.
- **Short marks only in event mode**: `LeagueEventDivisionMapping::fill()` copies an event division's short label onto
  a league division without one only when divisions come from the event - with a new mapping, and over every mapping
  made earlier when the mode is switched on (`switchingOn`, the league's rules still say team mode then). A plain
  league's divisions never change on a divisions save or add nights; its mapping rows are still made ready.
- **Overall: a week outside the team's division's season is not counted for it** (decision): a week its reference
  division has no night in and it played nowhere is `NotCounted` for that team - neither missed nor required; its count
  rule asks for the weeks of that division's season (+ weeks it played elsewhere), so with "every week counts" and a
  time mode a team of a shorter division is ranked. A week its division has but it played nowhere stays missed.
  Checked before Waiting (the team's own division has nothing to wait for that week). `LeagueCalculatorOverallTest`.
- **`afterTable` stored only when `last`** (`PointsTableScoring::validate()`; absent = `zero`): a points_table league
  re-saved without touching "Later places" stores and answers (API v1, internal API) exactly what it did before; the
  resolved params lack the key too (`afterTableLast()` reads absent as zero, the form fills the default).
  `LeaguePointsPerDivisionPagesTest::testASettingsSaveOfAPlainPointsTableLeagueStoresNoLaterPlacesChoice`.
- **"Later places" in short words** (`league_manage.rules.points_editor.later_short.zero|last`: en "0" / "Last again",
  each locale its own; the option's title and the rules in words keep the sentence). Desktop: the last column, as wide
  as its words. Phones (< 576 px): a column per division is ~42 px at 375 px with 3 divisions, too narrow for any
  select, so the grid's selects hide there and "Later places" is a line per division under the boxes (name, select;
  the select drops under a long name) - both selects follow the radio. Division names in the phone grid are smaller and
  hyphenated. Walked at 375 px with 3 divisions and at 1280 px: nothing cut, the card's scroll width = its width.
- **Add nights: the selects fit their words** (`mng-row-choices--fit`): from md each select is as wide as its longest
  option, on phones the name sits above a full-width select; "All divisions (shared night)" shorter in cs/de/es/fr/ja
  ("Todas (noche compartida)" …) so it fits a 375 px phone too - measured in all 6 locales, nothing cut.
- **Who plays by the league's category on the organiser pages**: the head, the leagues list, the divisions page and the
  delete warning count with `league_public.facts.<solo|duo|team>` through `|league_trans` (the public page's switch, `category`) - "24 players"
  in a solo league, "8 pairs" in a pairs one (`league_manage.list.teams` removed). "Can players move …? No" says
  "Everyone keeps one division all season" (no noun). The rest of the organiser texts saying team: docs/TODO.md.
- **"Plays in now" help per the division tables setting**: `plays_in_now_help_played_here` ("… they show in the table of
  every division they played in") / `plays_in_now_help_now` ("… in this division's table only"), no noun, no week word.
  `LeagueMovingDivisionsPagesTest::testTheOrganiserPagesCountByTheLeaguesCategoryAndThePlaysInNowHelpFollowsTheTables`.

## Later (docs/TODO.md "Leagues")

- Wizard: a season on dates the organiser picks (the series wizard's "picked days") - today's places step is weekly.
- Awards on the overall table.
- A "Fill by rank" helper on the sheet for classification nights (Jan: not now - the organiser sets 36 entries once).
