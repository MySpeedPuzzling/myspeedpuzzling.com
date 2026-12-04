# Leagues

The design of record for **leagues**: the same teams come back every week, and their results add up to a final
table. A league collects rounds of one or many events (nights, venues, make-ups) into weeks, has its own teams linked to
the events' participants, and computes a table per division - plus optional "sides" (team-of-teams, e.g. North vs
South) and award lines. Delivered in lanes (Foundation, core, organiser pages, links, public page, API, roster import,
wizard, hardening); [STATUS.md](STATUS.md) is the record of what has landed.

**This repository is public.** Every organiser, venue, team and person name in this document, the code, the fixtures
and the tests is made up ("Brookfield Pub Puzzle Nights", "Corner Crew", "Riverbend Jigsaw Association"). A ticketing
vendor is called "the ticketing export", never by name.

Words people read: team, player, week, night, league, division, side - never "rival", "edition", "leg", "entrant" or
"standing" in league UI. In code: `LeagueEntrant` = team, `LeagueGroup` = side, `LeagueWeek` = week.

## Decisions (binding)

- **J1** A league is its own object with exactly one home: a series **or** an organization. Existing events, series,
  standings and API answers stay byte-identical.
- **J3** Scoring modes: total time of the best N weeks, average time, placement points (by field size and by a fixed
  table), % of the week's best; "time against expected" and "most improved" as award lines; sides with a configurable
  rule.
- **J6** Team identity: a league team + links from event participants; any linked member identifies the team; derived
  only from the exact ticket (external id) or the same MSP player; names are suggestions only; a substitute counts for
  the team (marked); a conflict is left out with an organiser warning; an unlinked entry is organiser-only ("Not in the
  league yet").
- **J7** A week holds one or more rounds per division; one score per team per week = its best, with a warning when it
  played twice.
- **J10** Event standings get "count the best N" too, with the same selection rule (`Value\CountBest`, package S1).
- **J12** "Versus" = sides inside one league. Comparing two separate leagues is a later view.
- Everything the organiser has not decided yet is a **setting** (`LeagueRules`), never a model choice.

Defaults of the open questions: no admin approval (public = published + home publicly visible); the slug is unique over
the whole site; the public page does not name the weekly puzzles; a side table per division; a side with fewer than K
teams in a week has no score that week; no feature flag; removing a team is a hard delete (results stay on the events);
a pair/team entry without people cannot be linked; rounds of events outside the home are refused.

## Data model

All ids UUIDv7. Repositories are plain `readonly` classes that persist only; one generated migration.

| Table / entity | Columns (→ FK behaviour) | Notes |
|---|---|---|
| `league` / `League` | id, `name` (80), `slug` (100, unique site-wide), `series_id` → competition_series (no ON DELETE), `organization_id` → organization (no ON DELETE), `category` (solo/duo/team), `description` (text, ≤ 2000), `rules` jsonb (`LeagueRules`), `published_at`, `created_at`, `created_by_player_id` → player SET NULL | Exactly one home: the constructor and `moveHome()` throw `LeagueHomeInvalid` otherwise (no CHECK in a generated migration). The slug is kept on rename. |
| `league_division` / `LeagueDivision` | id, league CASCADE, `name` (60), `position` | ≤ 12; names unique per league, case ignored. |
| `league_group` / `LeagueGroup` | id, league CASCADE, `name` (60), `position` | Sides; ≤ 12. |
| `league_week` / `LeagueWeek` | id, league CASCADE, `position`, `name` (60, null = "Week N"), `starts_on` date, `counts` bool (default true) | ≤ 60. `counts = false`: a week that never counts (an awards night kept as a week). |
| `league_week_round` / `LeagueWeekRound` | id, week CASCADE, `round_id` → competition_round CASCADE, `league_division_id` → league_division CASCADE (null = no divisions), `competition_division_id` → competition_division CASCADE (null = every entry), `make_up` | ≤ 400 per league. One round may serve two league divisions through the event's divisions. |
| `league_entrant` / `LeagueEntrant` | id, league CASCADE, `name` (255), `division_id` SET NULL, `group_id` SET NULL, `external_id` (100, unique per league), `source` (manual/import/api), `created_at` | The team (ticket). Division required once the league has divisions. ≤ 2000. |
| `league_entrant_link` / `LeagueEntrantLink` | id, `league_id` CASCADE, entrant CASCADE, `participant_id` → competition_participant CASCADE, `kind` (linked/refused), `substitute`, `via` (organiser/import/api/suggestion), `created_at`, `created_by_player_id` SET NULL | Unique (league, participant, entrant); one `linked` per participant per league. |

**Why the links sit on the league side:** no competition table and no `CompetitionParticipantsLock` write path is
touched. A round's or a participant's delete cascades its league rows in the database. A round moved to an event
outside the home stays in its week; the organiser page warns (`round_outside_home`).

**Homes:** `DeleteOrganizationHandler` refuses an organization with a league (`OrganizationNotEmpty::$leagueCount`),
`DeleteCompetitionSeriesHandler` refuses a series with one (`CompetitionSeriesHasLeagues`, 409) before touching
anything. No new foreign key to `competition` or `puzzle`.

## Rules (`LeagueRules`, `league.rules` jsonb, `v: 1`)

Read whole, never filtered in SQL; `fromArray()` gives a missing key its default, so a new setting needs no migration.

| Setting | Default | Range / values |
|---|---|---|
| `scoring` | `total_time` | `total_time`, `average_time`, `points_field_size`, `points_table`, `percent_of_best` |
| `countBest` | null (all) | 1..60 |
| `missedWeek` | `not_counted` | `not_counted`, `worst_of_week`, `time_limit` |
| `penaltySecondsPerPiece` | 0 | 0..600 (as the event standings) |
| `penaliseFinishedMissing` | false | |
| `order` | `finished_rounds_first` | `finished_rounds_first`, `total_only` |
| `pointsTable` | null (= 25, 18, 15, 12, 10, 8, 6, 4, 2, 1) | 1..50 whole numbers 0..10000, never rising |
| `tieBreak` | `none` | `none`, `best_week` |
| `groupRule` | `avg_top_k` | `avg_top_k`, `weeks_won`, `points_sum` |
| `groupTopK` | 5 | 1..50; null (every team) only with `points_sum` |
| `showVsExpected` / `showMostImproved` | false | award lines, never ranking inputs |

## Scoring

**Count the best N** (shared with event standings, `Value\CountBest::select()`): the kept scores are the best
`min(N, counted)`; under `finished_rounds_first` a finished score is kept before any unfinished one, then by value, then
by position (a regular round before a make-up). Deterministic.

**Round score** = the event standings' rule (`StandingCalculator::scoreOf()`): time + penalty; unfinished = limit × 60 +
penalty × missing pieces. The league never re-implements it.

1. **Week cell** of a team in a week and division: its best score over the week's rounds mapped to that division in
   which an entry resolves to it. Ties: finished first, then a regular round before a make-up. More than one entry =
   played twice (organiser warning). A did-not-start or no result is a missed week.
2. **Field** of (week, division) = every team's cell. A week counts once its field is non-empty and it `counts`
   (public: published rounds of public events; organiser: anything recorded). Provisional = weeks counted < weeks that
   count. Different puzzles in one field → organiser warning (the puzzles are never shown).
3. **Missed week** (a team that appeared at least once in the division, no cell in a counted week): `not_counted` = no
   value; `worst_of_week` = the field's worst; `time_limit` = limit × 60 + penalty × pieces of the week's round (no
   limit = no value). Points and % modes: 0.
4. **Week value per mode** (places shared 1, 2, 2, 4):

   | Mode | Week value | Total | Order | Ranked |
   |---|---|---|---|---|
   | total_time | seconds | sum of the best `min(N, counted)` | lower first | played ≥ required |
   | average_time | seconds | average of the best `min(N, played)` | lower first | played ≥ 1 |
   | points_field_size | field size − place + 1 | sum of the best N | higher first | everyone |
   | points_table | `table[place − 1] ?? 0` | sum of the best N | higher first | everyone |
   | percent_of_best | 10000 × week's best ÷ value (basis points) | average of the best N | higher first | everyone |

5. **Ties** share a place; `best_week` first orders equal totals by their best single week.
6. **Hidden rows** (blocklist) are dropped after ranking, never renumbered.
7. **Side tables**, one per division where sides have teams. Per week: `avg_top_k` = mean of the side's K best week
   values; `weeks_won` = the week's best `avg_top_k` wins 1 (ties all win); `points_sum` = field-size points of the
   side's best K (all when K is null). Fewer than K values = no side score that week. Season: mean / count / sum.
   Computed before hidden rows drop (they name nobody).
8. **Awards**: time against expected (the puzzle's median for the category, only with enough data, one-puzzle rounds)
   and most improved (pieces per minute, last vs first finished week, ≥ 2 such weeks; top 3 per division).

## Who is which team

One read covers every participant of every event holding a league round:

- **participant → team**: (a) a `linked` link; (b) the same ticket (`trim/lower(external_id)`); (c) the same MSP player
  as a participant resolved by (a)/(b) - one level, never transitive. (b) and (c) are derived on every read; a
  `refused` link vetoes them for that pair; an explicit link beats them. A pair/team entry without people can never be
  linked ("Not in the league yet" + "Add a person to this team").
- **entry → team**: solo = the participant's; pair/team = the union over its members: exactly one → it (marked "with a
  substitute" when a member resolves to nothing or its link has `substitute`); two or more → left out with a warning;
  none → organiser-only "Not in the league yet".
- **Names are suggestions only** (folded like `ParticipantNameKey`); the organiser confirms.
- **Division**: an entry counts for its team's division only when its round is mapped to that division in that week;
  otherwise it is left out with a warning.

## Visibility

Public = the league is published **and** its home is publicly visible; anything else → 404 (also for its team, who
have the organiser preview). A week round counts publicly only when its event is publicly visible and its results are
published; entries come only through `OfficialEntrantsView::forRounds(…, keepHidden: true[, asGuest])`. Shown: the
organiser's team names and the people of the entries, masked as there. Never shown: team ids, participant ids, tickets
or links.

## Write model

Every write is a message handled under `LeagueLock::key($leagueId)` (`league:{id}`, `SerializedByLock`); none takes
`CompetitionParticipantsLock` - nothing of an event is written (`SerializedByLockMessagesTest` lists the ones that read
rounds or participants in `NOT_LOCKED`). Every handler checks everything before it changes anything. Refusals are
exceptions in `src/Exceptions/League*` (`LeagueInputRefused` and `LeagueRoundRefused` 422 with a `reason`,
`LeagueWeeksChanged` / `LeagueSlugTaken` / `LeagueExternalIdTaken` / `LeagueCategoryLocked` / `LeagueDivisionsInUse`
409, `LeagueAccessDenied` 403, `LeagueNotFound` / `LeagueEntrantNotFound` 404).

| Message | What it does |
|---|---|
| `CreateLeague` | an unpublished league under one home; the acting player must edit the home (null = internal API; admins always); slug from the name, numbered while taken |
| `EditLeague` | name, slug (null = kept), description, category (refused once it has rounds), rules |
| `MoveLeagueHome` | another home, with the acting player's rights on it |
| `PublishLeague` / `UnpublishLeague` / `DeleteLeague` | publish keeps the first moment; delete cascades everything of the league |
| `SetLeagueDivisions` / `SetLeagueGroups` | the whole list (existing by id, new without); removing a division in use, or adding the first one while week rounds have none, needs `confirmClearing` |
| `SetLeagueWeeks` | the whole list of weeks + their rounds, with `expectedVersion` = `LeagueWeeksVersion::of(LeagueWeeksVersion::settingsOf($weeks, $weekRounds))` as read (409 otherwise) |
| `AddRoundsToLeague` | rounds into a named week, or into the week their local day falls in (`starts_on` ≤ day < `starts_on` + 7), else a new week placed by date |
| `AddLeagueEntrant` / `EditLeagueEntrant` / `RemoveLeagueEntrant` | teams; the ticket is unique per league, case and outer spaces ignored |
| `UpsertLeagueEntrants` | teams by ticket: creates late sign-ups, renames, fills (never clears) division and side |
| `LinkLeagueParticipant` / `UnlinkLeagueParticipant` | one link per participant per league; unlink removes an explicit link or writes a `refused` veto for a derived one |

A round new to the league must be of its category, of an event under its home (a series home: its editions; an
organization home: its one-time events and the editions of its series) and - with an acting player - of an event that
player can edit. A round the league holds already keeps its place.

**Permissions:** `LeagueEditVoter::LEAGUE_EDIT` (subject = league id): admins, `COMPETITION_SERIES_EDIT` on a series
home, `ORGANIZATION_EDIT` on an organization home.

## Contract (what the lanes build on)

- `LeagueCalculator::compute(LeagueRules, LeagueInput): LeagueResult` - pure, static (`src/Services/Leagues/`). DTOs in
  `src/Results/League/`: `LeagueInput` (weeks, divisions, groups, entrants, cells, `limitsByWeekDivision` keyed by
  `LeagueInput::weekDivisionKey()`), `LeagueResult` (tables → rows → week cells, side tables, awards, warnings).
- `LeagueReader::organiserView(string $leagueId): LeagueView` and `publicView(string $leagueId, null|string
  $viewerPlayerId, bool $asGuest = false): LeagueView`.
- Closed lists: `LeagueWarningKind`, `LeagueCellStatus` (the core produces them, the pages translate them).
- `LeagueLiveUpdates::changed(string $leagueId)` - called by every league write controller after its dispatch.

## Fixtures

`tests/DataFixtures/LeagueFixture.php` (see its class comment and `.claude/fixtures.md`): the Brookfield series with
two venues × 5 weeks × 2 divisions of pairs rounds + a make-up round; "Brookfield Winter Pairs League" (published,
best 4 of 5, two divisions, two sides, six teams with tickets, a linked substitute, an unlinked substitute, a conflict, a
walk-in pair, the same player at the second venue, a team played twice, a private and blocked member); an unpublished
league under the Riverbend organization; a published league under the draft Quiet Pines series.
