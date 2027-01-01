# Leagues

The design of record for **leagues**: the same teams come back every week, and their results add up to a final
table. A league collects rounds of one or many events (nights, venues, make-ups) into weeks, has its own teams linked to
the events' participants, and computes a table per division - plus optional "sides" (team-of-teams, e.g. North vs
South) and award lines. Delivered in lanes (Foundation, core, organiser pages, links, public page, API, roster import,
wizard, hardening); [STATUS.md](STATUS.md) is the record of what has landed.

This is the **season** kind of league (`league.kind = season`). The second kind, **a ranking over time** of people over
a home's individual events for a rolling period, has its own record: [ranking.md](ranking.md).

**This repository is public.** Every organiser, venue, team and person name in this document, the code, the fixtures
and the tests is made up ("Brookfield Pub Puzzle Nights", "Corner Crew", "Riverbend Jigsaw Association"). A ticketing
vendor is called "the ticketing export", never by name.

Words people read: team, player, week, night, league, division, side - never "rival", "edition", "leg", "entrant" or
"standing" in league UI. In code: `LeagueEntrant` = team, `LeagueGroup` = side, `LeagueWeek` = week.

**Sides ranked on their own and a table of everybody:** [side-tables.md](side-tables.md).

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
- **J12/J16** "Versus" = sides inside one league; both sides' nights may sit in one event. Default side rule
  `sum_top_equal`: the sum of the final totals of each side's best K teams, K = the smaller side's ranked team count,
  plus each side's own top 3. Comparing two separate leagues is a later view.
- **J14** When the dropped weeks are dropped is a setting (`dropTiming`: `at_end` default, `every_week`).
- **J15** Puzzle rotation: a week's round may be a pick-1-of-N round; the counting unit stays the week, each cell carries
  the puzzle when known; a make-up is matched to a week by its puzzle first.
- **J8** Public URL `/{_locale}/leagues/{slug}` with a crumb to the home; public JSON + embed like the event standings;
  API v1 `leagues` (additive) and the internal API for everything an organiser does.
- **J9 / J18** Roster import from the ticketing exports: the tickets export or the orders export, each joined with the
  questionnaire answers on the order number; captain = the buyer, the team question = the team name, the ticket title
  = night + division when it has one (else the preview asks per team); phone, address, payment and check-in are never
  read; a re-import adds late sign-ups - into the nights not over yet only (no result recorded, start not past; a first
  import backfills every night) - and duplicates nothing; partners arrive later (sheet, teams page or a partner
  column) - [roster-import.md](roster-import.md).
- **J17** The final table is held until the awards night by keeping the last week's round results unpublished (only
  published rounds count publicly); the publish card explains it - no separate hide switch. Where an awards night has a
  date (a later week that never counts and has no night), the overview and the weeks page say it once above the last
  week's nights, from their day on until they are published or the awards day has come (`RoundAwardsNight`), and none of
  them gets the page's solid "Check and publish" (`LeagueNightsNow`); the results desk says nothing.
- **J20** Every rule family is an open **strategy** chosen by a string key (see "Rules"): a new approach = one class +
  its translations + a test, no migration, no change to the calculator, forms or API.
- Everything the organiser has not decided yet is a **setting** (`LeagueRules`), never a model choice.

Defaults of the open questions: no admin approval (public = published + home publicly visible); the slug is unique over
the whole site; the table's cells do not name their puzzle (the division's "Puzzles this season" block does - below); a side table per division; no feature flag; removing a
team with a ticket leaves a tombstone (a re-import does not bring it back; restore is one click), one without a ticket is
deleted (results stay on the events); rounds of events outside the home are taken when the acting player edits that
event (labelled on the organiser page).

## Data model

All ids UUIDv7. Repositories are plain `readonly` classes that persist only; one generated migration.

| Table / entity | Columns (→ FK behaviour) | Notes |
|---|---|---|
| `league` / `League` | id, `name` (80), `slug` (100, unique site-wide), `series_id` → competition_series (no ON DELETE), `organization_id` → organization (no ON DELETE), `category` (solo/duo/team), `description` (text, ≤ 2000), `rules` jsonb (`LeagueRules`), `published_at`, `created_at`, `created_by_player_id` → player SET NULL | Exactly one home: the constructor and `moveHome()` throw `LeagueHomeInvalid` otherwise (no CHECK in a generated migration). The slug is kept on rename. |
| `league_division` / `LeagueDivision` | id, league CASCADE, `name` (60), `position` | ≤ 12; names unique per league, case ignored. |
| `league_group` / `LeagueGroup` | id, league CASCADE, `name` (60), `position` | Sides; ≤ 12. |
| `league_week` / `LeagueWeek` | id, league CASCADE, `position`, `name` (60, null = "Week N"), `starts_on` date, `counts` bool (default true) | ≤ 60. `counts = false`: a week that never counts (an awards night kept as a week). |
| `league_week_round` / `LeagueWeekRound` | id, week CASCADE, `round_id` → competition_round CASCADE, `league_division_id` → league_division CASCADE (null = no divisions), `make_up`, `place` VARCHAR(80) null, `league_group_id` → league_group SET NULL | ≤ 400 per league. A round shared by two league divisions (both in one room) = one row per division. `place` + side: where the night is played and which side plays there when one event holds several places (J16, set by the league wizard, edited on the weeks page and the internal API); ROSTER enters a team only into its own place's nights; null = the event is the place. |
| `league_entrant` / `LeagueEntrant` | id, league CASCADE, `name` (255), `division_id` SET NULL, `group_id` SET NULL, `source` (manual/import/api), `created_at`, `removed_at` (tombstone) | The team. Division required once the league has divisions. ≤ 2000, removed teams included. |
| `league_entrant_ticket` / `LeagueEntrantTicket` | id, `league_id` CASCADE, entrant CASCADE, `external_id` (100, trimmed + lower-cased), `created_at` | A team's tickets (order numbers of the ticketing export), ≤ 20 per team; unique per league. A merge moves them. |
| `league_entrant_link` / `LeagueEntrantLink` | id, `league_id` CASCADE, entrant CASCADE, `participant_id` → competition_participant CASCADE, `kind` (linked/refused), `substitute`, `via` (organiser/import/api/suggestion), `created_at`, `created_by_player_id` SET NULL | Unique (league, participant, entrant); one `linked` per participant per league **division** (handler-enforced, `LeagueDivisionLinks`) - one person may play for a team in each division. |
| `league_entry_link` / `LeagueEntryLink` | id, `league_id` CASCADE, `participant_round_id` → competition_participant_round CASCADE **or** `team_id` → competition_team CASCADE (exactly one), `entrant_id` CASCADE (null = "not in this league"), `substitute`, `week_id` → league_week SET NULL (a make-up's week), `created_at`, `created_by_player_id` SET NULL | Entry-level override, beats every other way of finding the team; also the only way a pair/team entry without people (`t:` row) counts. Unique (league, participant_round) and (league, team). |
| `league_puzzle_set_item`, `league_planned_puzzle` | the puzzle plan: puzzles with their copies; team + night → puzzle | [puzzle-plan.md](puzzle-plan.md) |

**Why the links sit on the league side:** no competition table and no `CompetitionParticipantsLock` write path is
touched. A round's, a participant's or an entry's delete cascades its league rows in the database. A round of an event
outside the home stays in its week; the organiser page labels it (`round_outside_home`, info only).

**Homes:** `DeleteOrganizationHandler` refuses an organization with a league (`OrganizationNotEmpty::$leagueCount`),
`DeleteCompetitionSeriesHandler` refuses a series with one (`CompetitionSeriesHasLeagues`, 409) before touching
anything. No new foreign key to `competition`; the ones to `puzzle` are the puzzle plan's and `league_division_puzzle.puzzle_id` (the
organiser's choices below, `ON DELETE CASCADE` - a merged puzzle's choice goes, the division decides it automatically again).

## Rules (`LeagueRules`, `league.rules` jsonb, `v: 1`)

Read whole, never filtered in SQL. Each **rule family** is stored as `{"key": "...", "params": {...}}`; the value object
(`Value\League\LeagueRules`, `LeagueRuleChoice`) is pure: `fromArray()` checks the shape only, keeps unknown keys and
params as they are, and gives a missing family its default - a new setting needs no migration.

```json
{"v": 1, "scoring": {"key": "total_time", "params": {}},
 "count": {"key": "best_n", "params": {"n": 4, "dropTiming": "at_end", "minWeeks": 0}},
 "missedWeek": {"key": "not_counted", "params": {}}, "tieBreaks": [], "sides": {"key": "sum_top_equal", "params": {"k": null}},
 "awards": [], "penaltySecondsPerPiece": 0, "penaliseFinishedMissing": false, "order": "finished_rounds_first"}
```

| Family | Interface (`src/Services/Leagues/Rules/`) | Registry | Default | Built in |
|---|---|---|---|---|
| `scoring` | `LeagueScoringMode` | `LeagueScoringModes` | `total_time` | `total_time`, `average_time`, `points_field_size`, `points_table` (both with `participationPoints`), `percent_of_best`, `percent_of_median` |
| `count` | `LeagueCountPolicy` | `LeagueCountPolicies` | `best_n` | `best_n` (params `n` 1..60/null = all, `dropTiming` at_end/every_week, `minWeeks` 0..60, `substituteNights` counts/not_counted - "Who played") |
| `missedWeek` | `LeagueMissedWeekRule` | `LeagueMissedWeekRules` | `not_counted` | `not_counted`, `worst_of_week` (+ `extraSeconds`), `time_limit`, `fixed_penalty` (`seconds`) |
| `tieBreaks` (ordered list, ≤ 5) | `LeagueTieBreak` | `LeagueTieBreaks` | none | `best_week`, `most_week_wins`, `latest_week`, `countback`, `median_time`, `fewest_weeks` (equal totals: fewer weeks played goes first) |
| `sides` | `LeagueSideRule` | `LeagueSideRules` | `sum_top_equal` | `sum_top_equal` (param `k` 1..50/null = automatic), `avg_top_k`, `weeks_won`, `points_sum`, `none` (sides are not compared) |
| `awards` (list, ≤ 10) | `LeagueAward` | `LeagueAwards` | none | `vs_expected`, `most_improved`, `best_single_week`, `perfect_attendance` |
| (seam) | `LeagueResultSource` | - | official round results | interface only, not stored |

Plain settings next to them: `penaltySecondsPerPiece` (0..600), `penaliseFinishedMissing`, `order`
(`finished_rounds_first` / `total_only`) - they build the round score's `StandingRules`.

Every strategy (`LeagueRule`): `key()`, `translationPrefix()` (`league.rules.<family>.<key>`; under it `name`, `help`,
`params.<param>`, `choices.<param>.<value>` and the explain variants - every one in all 6 locales, pinned by
`LeagueRulesStrategiesTest`), `nameKey()` / `helpKey()`,
`paramsSchema()` (a list of `Value\League\LeagueRuleParam`: int / seconds / bool / int list / choice with default and
bounds - the settings form, the internal API and the wizard build their fields from it), `validate(params)` (fills
defaults, refuses unknown or out-of-range params with `LeagueInputRefused` field `family.param`) and
`explain(params): TranslatableMessage` (the public page's chips and "How scoring works"; the count family adds `summary()` / `describe()` for a season of M weeks). Strategies are tagged by their interface
(`#[AutoconfigureTag]`) and collected by the family's registry (`get()` throws `UnknownLeagueRule`, `has()`, `all()`).

- **Writes** validate through `LeagueRulesValidator::validate()` (`CreateLeague`, `EditLeague`): an unknown key is
  refused (field = the family), params are stored normalised.
- **Reads** resolve through `LeagueRulesResolver::resolve(): LeagueResolvedRules`, never a 500:
  - an unknown **key** (a strategy removed later) falls back to the family's default and names the family in
    `unknownFamilies` → organiser warning `unknown_rule`;
  - an unknown or invalid **param** is dropped (the default takes its place) and the strategy stays →
    `droppedParams` (`family.param`) → warning `rule_param_dropped`;
  - `v` is read (missing = 1); a newer `v` than the code knows is read as far as it goes → `newerVersion` → warning
    `rules_newer_version`. Writes refuse a newer `v` (field `v`). A future `v: 2` adds its upgrade step in
    `LeagueRules::fromArray()`.
- **Value formats:** a scoring mode names the format of its values (`valueFormat(params): LeagueValueFormat` - closed:
  `seconds`, `points`, `basis_points`, `count`, `hundredths`); tables, side tables and award lines carry it, so pages,
  JSON and the API format every value generically - nothing reads a mode key to format.
- **Add a strategy:** one class implementing the family interface (+ translations in all 6 locales + a worked example
  in `LeagueStrategiesTest`). `LeagueExtensibilityTest` (calculator + reader) and `LeagueRulesFormTest` (settings form)
  register a made-up strategy and prove nothing else needs a change.

## Scoring

**Count the best N** (the `best_n` count policy; shared with event standings, `Value\CountBest::select()`): the kept
scores are the best `min(N, counted)`; under `finished_rounds_first` a finished score is kept before any unfinished one,
then by value, then by position (a regular round before a make-up). Deterministic. `dropTiming`: `at_end` = every score
counts until every counting week is in, then the best N; `every_week` = required = max(1, counted − (counting − N)) at
every moment - both through `CountBest::required()`, one definition with the event standings. `minWeeks` = a team with
fewer weeks played is listed unranked. A team with no week played yet is a row without a place on the public page
(from day one); the organiser pages name it in a muted "Not played yet" group under the division's table (rows keep
`played` = 0, the JSON and API keep the row).

**Round score** = the event standings' rule (`StandingCalculator::scoreOf()`): time + penalty; unfinished = limit × 60 +
penalty × missing pieces. The league never re-implements it.

1. **Week cell** of a team in a week and division: its best score over the week's rounds mapped to that division in
   which an entry resolves to it. Ties: finished first, then a regular round before a make-up. More than one entry =
   played twice (organiser warning). A did-not-start or no result is a missed week.
2. **Field** of (week, division) = every team's cell. A week counts once its field is non-empty and it `counts`
   (public: published rounds of public events; organiser: anything recorded). A round is ready only when it is
   published **and** something of it is recorded - in both views (§3.2.4): a published night without any result holds
   its week (the organiser sees it waiting, with "switch off Counts for this week if nobody played"), never a week
   every team of the night missed. Provisional = weeks counted < weeks that
   count. Different puzzles in one field → organiser warning (the puzzles are never shown).
3. **Missed week** (a team that appeared at least once in the division, no cell in a counted week): `not_counted` = no
   value; `worst_of_week` = the field's worst; `time_limit` = limit × 60 + penalty × pieces of the week's round (no
   limit = no value). Points and % modes: 0 - through the mode's `missedWeekValue()` hook (it gets the rule's value
   and the field and returns the week value; total_time passes the rule's value on, points modes return 0), so the
   calculator has no per-mode branch.
4. **Week value per mode** (places shared 1, 2, 2, 4):

   | Mode | Week value | Total | Order | Complete |
   |---|---|---|---|---|
   | total_time | scoreSeconds | sum of the kept | asc | weeks played ≥ `required` |
   | average_time | scoreSeconds | average of the kept | asc | weeks played ≥ `required` |
   | points_field_size | F − place + 1, place in the field by `OfficialResultsRanking::compare()` (finished by time, unfinished by pieces placed - no limit needed) | sum of the kept | desc | everyone |
   | points_table | `table[place-1] ?? 0` (place as above) | sum of the kept | desc | everyone |
   | percent_of_best | 10000 × fieldBest ÷ value (basis points; finished only, unfinished = 0) | sum of kept ÷ min(N, counted) | desc | everyone |
   | percent_of_median | 10000 × the field's median finished score ÷ value (basis points; unfinished and missed = 0) | sum of kept ÷ `required` | desc | everyone |

   For points and % the selector runs `total_only` (`comparesInField()`), higher is better. `required` =
   `CountBest::required()` with `dropTiming`. The field of a mode that compares is the teams on the same puzzle when
   every cell of the week names its puzzle (J15), else the week's field + the organiser warning `different_puzzles`.

5. **Ties** share a place; the tie-break list (in order) separates equal totals first.
6. **Hidden rows** (blocklist): a team is hidden for a viewer when any of its entries in a counted round is
   `hiddenFromViewer` (`LeagueEntrantInput::$hiddenFromViewer`); its row drops after ranking, never renumbered. Award
   lines and each side's top 3 skip hidden teams (the next moves up in the list, never in rank).
7. **Side tables**, one per division where sides have teams (a side rule). `sum_top_equal` (default): the sum of the
   final totals of each side's best K ranked teams, K = the smaller side's ranked team count (capped by `k`); only sides
   with a team in the division take part, and when one of them has no ranked team yet there is no side score (K = 0).
   Each side's top 3 is the calculator's (`LeagueCalculator::topBySide()`, ranked rows in table order, hidden teams
   skipped). Other rules (CORE): `avg_top_k`, `weeks_won`, `points_sum` with K = 3 unless set; `none` = no side table. Side scores are computed
   before hidden rows drop (they name nobody).
8. **Awards**: time against expected (the puzzle's median for the category from `puzzle_statistics`, ≥ 10 times -
   read only when the award is on), most improved (pieces per minute, last vs first finished week, ≥ 2 such weeks),
   best single week and perfect attendance; top 3 per division, hidden teams skipped.

## Who is which team

One read covers every participant of every event holding a league round. In this order:

1. **entry override** (`league_entry_link`): the entry's team (or "not in this league"), its substitute mark and, for
   a make-up, its week.
2. **participant → team**: (a) a `linked` link (one per division); (b) the same ticket (any of the team's tickets,
   trimmed + lower-cased); (c) the same MSP player as a participant resolved by a non-substitute (a)/(b) - one level,
   never transitive. (b) and (c) are derived on every read; a `refused` link vetoes them for that pair; an explicit link
   beats them. Removed participants and removed teams are left out.
- **entry → team**: solo = the participant's; pair/team = the union over its members: exactly one → it (marked "with a
  substitute" only when a link or the override says so); two or more → left out with a warning; none →
  organiser-only "Not in the league yet" (+ "Add as a new team", `AddLeagueEntrantsFromEntries`).
- **A partner without a link** counts with the pair through the linked one; linking them makes a night count for the team
  also when they come without the other. Offered on the teams page (`LinkLeaguePartners`), one line on the overview.
- **Who played** (2026-12-18, official-results.md "Who played"): the result's own mark on the event side
  (`competition_team.result_line_up`) - "With a substitute" means the same as the Teams page's override ("Played with
  a substitute"): the reader ORs them into the cell's `withSubstitute`. "One was missing" is `oneMissing`: it always
  counts, with a mark (a muted person with a minus, `bi-person-dash`, a thin space after the time and as big as the ↺ make-up mark, its words for screen readers - never a character: ½ read as part of the time, † as "died") on the public table and the organiser overview, where the marks hang right of the digits; the key lines under both tables; a league that does not count a substitute night says so in a rule chip above its public table ("Substitute nights don't count"). The desk asks with a three-part switch like the judge card's (the judge card in short words, `line_up.short.*`); the sheet column is as wide as its longest choice.
  The league rule is a param of the count family, `best_n.substituteNights` (`LeagueCountPolicy::substituteNightCounts()`;
  a param, not a family of its own - a new family touches every place that lists the families): `counts` (the default)
  or `not_counted` - the calculator then takes the cell out before anything else, the week is a missed week for the
  missed-week rule, and the week cell keeps `withSubstitute` so the page says why ("*" on a missed week, its own legend
  line). Said as a sentence only when it does not count (`LeagueRulesInWords::substitute()` - settings page, "How
  scoring works", the rules list of the public JSON); the settings form shows the choice from the param schema; the
  wizard asks nothing (its steps are frozen). JSON: `oneMissing` next to `withSubstitute` (public JSON, internal API,
  API v1 `LeagueCellResponse`).
- **Names are suggestions only** (folded like `ParticipantNameKey`); the organiser confirms.
- **Division**: an entry counts for its team's division only when its round is mapped to that division in that week;
  otherwise it is left out with a warning.

## Visibility

Public = the league is published **and** its home is publicly visible; anything else → 404 (also for its team, who
have the organiser preview). One exception: an **unpublished** league's page is shown to whoever may edit it
(`LEAGUE_EDIT` - admins and the home's editors) as a preview of what the public will see (`LeagueReader::publicView`
with `preview`, rendered for them, never through the guest cache), under a banner "Preview - this league is not
published yet…" with Publish (the manage page's POST, back to the page; to the manage page while the home is not public)
and "Back to managing the league"; `noindex, nofollow`, `Cache-Control: private, no-store`, no live wiring. The
fragment, JSON, embed and live signal stay 404 / silent, a published league of a hidden home stays 404 for everybody,
and the manage page's publish card links "Preview the public page" / "View the public page". A week round counts publicly only when its event is publicly visible and its results are
published; entries come only through `OfficialEntrantsView::forRounds(…, keepHidden: true[, asGuest])`. Shown: the
organiser's team names and the people of the entries, masked as there. Never shown: team ids, participant ids, tickets
or links.

## Write model

Every write is a message handled under `LeagueLock::key($leagueId)` (`league:{id}`, `SerializedByLock`); none takes
`CompetitionParticipantsLock` - nothing of an event is written (`SerializedByLockMessagesTest` lists the ones that read
rounds or participants in `NOT_LOCKED`). Every handler checks everything before it changes anything. Refusals are
exceptions in `src/Exceptions/League*` (`LeagueInputRefused` and `LeagueRoundRefused` 422 with a `reason`,
`LeagueWeeksChanged` / `LeagueSlugTaken` / `LeagueExternalIdTaken` / `LeagueCategoryLocked` / `LeagueDivisionsInUse`
409, `LeagueLinkRefused` 422 or 409 (`TWO_TEAMS_IN_DIVISION`), `UnknownLeagueRule` 422, `LeagueAccessDenied` 403,
`LeagueNotFound` / `LeagueEntrantNotFound` 404).

| Message | What it does |
|---|---|
| `CreateLeague` | an unpublished league under one home; the acting player must edit the home (null = internal API; admins always); slug from the name, numbered while taken |
| `EditLeague` | name, slug (null = kept), description, category (refused once it has rounds), rules |
| `MoveLeagueHome` | another home, with the acting player's rights on it |
| `PublishLeague` / `UnpublishLeague` / `DeleteLeague` | publish keeps the first moment; delete cascades everything of the league |
| `SetLeagueDivisions` / `SetLeagueGroups` | the whole list (existing by id, new without); removing a division in use, or adding the first one while week rounds have none, needs `confirmClearing`; under it a person linked to two teams that now share "no division" keeps one link - a regular one before a substitute one, then the team already without a division, then the earliest division, then by name - the handler returns the unlinked participant ids |
| `SetLeagueWeeks` | the whole list of weeks + their rounds, with `expectedVersion` = `LeagueWeeksVersion::of(LeagueWeeksVersion::settingsOf($weeks, $weekRounds))` as read (409 otherwise) |
| `AddRoundsToLeague` | rounds into a named week; without one, a make-up first by its puzzle (the earlier week whose regular rounds of the division had that puzzle, when the current week's did not) - joined as `make_up`, unless the season rotates (the same set on nights of the division in three or more weeks by date, the league's and the message's together, and nothing else that week or in three such weeks: then the date decides); returns the nights that became make-ups; else into the week its local day falls in (`starts_on` ≤ day < `starts_on` + 7), else a new week placed by date |
| `AddLeagueEntrant` / `EditLeagueEntrant` | a team with its whole list of tickets (unique per league, trimmed + lower-cased); a division change that would give a person two teams of one division is refused (`LeagueLinkRefused::TWO_TEAMS_IN_DIVISION`, 409, with the participant ids) |
| `RemoveLeagueEntrant` / `RestoreLeagueEntrant` | a team with a ticket becomes a tombstone (`removed_at`, links and tickets kept); without one it is deleted; restore re-checks the one-team-per-division rule |
| `MergeLeagueEntrants` | one team into another: links (a duplicate dropped; a `linked` link beats a `refused` one of the same person, which is relinked), entry overrides and tickets move, the other is deleted; never into a removed team |
| `UpsertLeagueEntrants` | teams by tickets: creates late sign-ups, renames, adds tickets, fills (never clears) division and side; a row matching a removed team or two teams is skipped and reported (`LeagueEntrantsUpserted`, the handler's return value) |
| `LinkLeagueParticipant` / `UnlinkLeagueParticipant` | one `linked` link per participant per division (replaces a link to another team of that division); "Not this team" always ends in a `refused` link for the pair (an explicit link turns into one, a derived one gets one), so neither a ticket nor the same MSP player derives it again; linking lifts it; a removed team takes no link |
| `LinkLeaguePartners` | "Link N partners to their teams": people who are in a team's pairs on the sheet but linked to no team, read again under the lock (`LeagueUnlinkedPartners`) and linked through `LinkLeagueParticipant`, all or none. Left out and named: a refused pair, somebody who played with two teams, a third person of a pair (one by one: "Link" / "Link as a substitute"). Never by itself when people are copied to other rounds: the copy is a change of the event under its own lock with its own undo, which would not take the links back |
| `LinkLeagueEntry` | sets, changes or clears (`clear`) an entry override: team or "not in this league", substitute, make-up week |
| `AddLeagueEntrantsFromEntries` | "Add as a new team" from unlinked entries (bulk): one team per entry, its people linked; an entry without people gets an entry override; all-or-nothing |

**Entry overrides survive a regroup:** when the participants import or sheet deletes a pair/team whose people now
form exactly one other team of the round, `ParticipantImportApplier` moves every league's override of it to that team
(`LeagueEntryLink::regroupedInto()`) - unless that team holds an override of its own in the league (one per team),
which stays; otherwise the override goes with the team (foreign key cascade). This is the one league write outside
`LeagueLock`: it runs under the event's `CompetitionParticipantsLock`, inside the import's transaction, and only
re-points existing rows. A solo entry is
removed only when the person leaves the round, and its override goes with it.

A **series or organization that is a league's home** is not deleted: `CompetitionSeriesHasLeagues` /
`OrganizationNotEmpty` → the delete controllers redirect with a warning flash (`series.flash.has_leagues`,
`organization.flash.not_empty`).

A round new to the league must be of its category and - with an acting player - of an event that player can edit
(`COMPETITION_EDIT`); an event outside the home is fine (labelled `round_outside_home`). A round the league holds
already keeps its place.

**Permissions** (a league's own managers, `LEAGUE_MANAGE`: [managers.md](managers.md)): `LeagueEditVoter::LEAGUE_EDIT` (subject = league id): admins, `COMPETITION_SERIES_EDIT` on a series
home, `ORGANIZATION_EDIT` on an organization home. Deleting the league is narrower: `LeagueEditVoter::LEAGUE_DELETE` =
admins and the home's owner only - the same people who may delete the home itself (`COMPETITION_SERIES_DELETE` /
`ORGANIZATION_DELETE`); the home's co-editors manage the league but see "Only the owner of … can delete this league"
instead of the danger zone. The internal API `DELETE /internal-api/leagues/{id}` stays admin-level by its token.

**Who manages it is said on the league's own pages** (2026-12-22, organiser pages only - a team is not public): the
overview ends with "Managed by …" (five names, then how many more) and the settings have "Who manages this league" - one
row per team that may edit it (`GetLeagueHomeTeams`: the series' team, and its organization's; or the organization's), the
creator first, with "Change organisers" for who may (`COMPETITION_SERIES_EDIT` / `ORGANIZATION_EDIT`) and the way back. In a league
"team" is who plays: the people of the home are its **organisers** in every text. Admins are not listed. A person
with a private profile is named to whom they allowed and to themselves, else shown as `#CODE`; a blocked one stays in the
list (rights must be seen to be taken away).

## Contract (what the lanes build on)

- `LeagueCalculator::compute(LeagueResolvedRules $rules, LeagueInput $input): LeagueResult` - pure, static
  (`src/Services/Leagues/`). It receives **resolved strategy objects** (`LeagueResolvedRule` = strategy + validated
  params per family, the round score's `StandingRules`, `unknownFamilies`), never keys. DTOs in `src/Results/League/`:
  `LeagueInput` (weeks, divisions, groups, entrants with `hiddenFromViewer`, cells with puzzle and entry ref,
  `limitsByWeekDivision` and `countedByWeekDivision` keyed by `LeagueInput::weekDivisionKey()`;
  `isCounted(week, divisionId)` = the week counts at all and for that division - per (week, division), not per week),
  `LeagueResult` (tables with `format` → rows → week cells with one generic `value` (+ the table's `format`),
  `puzzleId` / `makeUpForWeekId`; side tables with `k`, `format` and `topBySide`; award lines `LeagueAwardLine` with
  `format`; warnings with `family` and `param`).
- Strategy contexts: `LeagueScoringMode::total(LeagueTotalContext $context, array $params): int` (`keptValues`,
  `played`, `counted`, `counting`, `required` - participation points need `played`),
  `missedWeekValue(null|StandingRoundScore $missed, array $field, array $params): null|int`;
  `LeagueTieBreak::compare(LeagueRow $a, LeagueRow $b, LeagueTieBreakContext $context, array $params): int`
  (`weekIds`, every row of the table, `lowerIsBetter`, `divisionId` - e.g. head-to-head or best week need them -, and
  `finishedTimes`: per team the solving seconds of every finished result its row shows, dropped weeks too, carried
  beside the cells so no output changes - `median_time` reads it, in points modes and the overall too);
  `LeagueSideRule::valueFormat(modeFormat, params)`, `LeagueAward::valueFormat(params)`.
- `LeagueReader::organiserView(string $leagueId, null|string $viewerPlayerId): LeagueView` and `publicView(string
  $leagueId, null|string $viewerPlayerId, bool $asGuest = false): LeagueView`. In the organiser view, rounds of events
  the viewer may neither `COMPETITION_EDIT` nor enter results of as the league's manager read as public (published results only); `LeagueViewRound::$readAsOrganiser`
  says which (null viewer = internal API, and admins: every round). `LeagueView`: id, name, slug, category, description, rules,
  published, `home` (`LeagueHome`: series/organization, id, name, slug, organization name), `weeks`
  (`LeagueViewWeek` → `LeagueViewRound`: event, round, start, published, make-up, division, `outsideHome`), divisions,
  groups, `teams` (`LeagueViewTeam` keyed by id, with `removed` and `people`), `result`; organiser-only (empty in the
  public view, which also leaves removed teams and warnings out): `unlinked` (`LeagueUnlinkedEntry`), `removedTeams`,
  `tickets`.
- Closed lists: `LeagueWarningKind`, `LeagueCellStatus`, `LeagueLinkKind`, `LeagueLinkVia`, `LeagueEntrantSource`.
  Rule families are open (see "Rules").
- `LeagueLiveUpdates::changed(string $leagueId)` - called by every league write controller after its dispatch.

## Surfaces (as built - details in [STATUS.md](STATUS.md))

- **Organiser** (`LeagueEditVoter`, noindex, `src/Controller/Leagues/ManageLeague*`, `LeagueTeams*`, `templates/league_manage/`):
  your leagues, new league, overview (preview of the organiser view + warnings + publish), settings (the generic rules
  form), divisions and sides, weeks (a night's "Edit" also sets its date and start time - `LeagueNightStarts`, the
  event's own `EditCompetitionRound` after the weeks are saved, every other field kept; checked first, a 422 on the night
  for a date or time that cannot be, said at its field with what was typed kept - the browser keeps an unreadable time
  too instead of emptying it, `keepUnreadableTime()`; the help says "18:00 or 6 pm" as the refusal does; a date outside
  the week's 7 days or the event's days is said under the field before saving; another division's night at the same
  place on the same day is offered "Also move …", ticked, and follows at its own time; the message names each night by
  place + division; a new start that would show a secret puzzle earlier keeps the old one and a warning sends the
  organiser to the night's own page, which asks; the night stays in its week whatever the date), add nights, teams (needs a look, not in the league yet, set by hand, linked
  automatically, removed teams), roster import ([roster-import.md](roster-import.md)). Entry points: the event /
  series / organization ⋯ menus, the series page, the toolkit hub's league card, and the event wizard's "A league" card.
- **Public** (`templates/league/`): `/{_locale}/leagues/{slug}` (localized prefixes), the table fragment, the JSON
  `/api/leagues/{id}` and the embed `/embed/league/{id}/{_locale}` (`?theme=dark`); live through Mercure
  (`/leagues/{id}` + the member events' standings topics, `assets/standing_live.js`); links from event, series and
  organization pages; the sitemap lists a league once a week counts publicly. Each division shows "Puzzles this
  season" (above). The page (design "Scoreboard", 2026-12):
  crumb, title + category, clamped description, season facts box (dates, "every Saturday from 12:30" only for a season that really is weekly - `LeagueSeasonFacts::isWeekly()` -, places, teams in
  divisions, home - public nights only), the choice of a division (below), progress line ("X of N weeks counted. Next night …"),
  the rules in one quiet line (`.lg-rules`, a `.facts-line`), a notice for a week played but not published yet, the grid from day one (every team a row, set-aside
  weeks struck, gap to the leader, ties share a place, teams without a place last), a key of the marks shown and
  "How scoring works" in plain words from the rules; phones: one line per team, its season as a list on a tap. The table part is one partial for the page, the live fragment and the no-JS embed. A linked name opens the player card (`docs/features/players-page/README.md`), in the embed the profile (`with_card: false`).
- **API**: internal API `/internal-api/leagues/*` (create, edit, home, divisions, sides, weeks, rounds, teams, links,
  entry links, roster upload + confirm, standings, rules list - `docs/features/internal-api.md`) and public API v1
  `GET /api/v1/leagues` + `/api/v1/leagues/{id}` (the token's player is the viewer, like the rest of v1).
- **Puzzle plan** (organiser tab, print, used where results are entered): [puzzle-plan.md](puzzle-plan.md).

## Logo (2026-12-19)

A league's logo is **its series' logo** (`CompetitionSeries::$logo`); every night's event without a logo of its own
shows it, else the organization's (`Value\EventLogo`, organizations/README.md "Logos"). Nothing is copied to the
nights.

- **Wizard, Basics**: a "Logo (optional)" card with the shared upload (`_competition_logo_field.html.twig`, "JPG, PNG,
  GIF or WebP, up to 5 MB."), shown for a new series or an existing series as the home (`organizer_form_controller.js`
  parts); a new series is created with it (`AddCompetitionSeries`), an existing series' logo is replaced
  (`ChangeSeriesLogo`). The card names the series it goes on: an existing series with a logo shows it ("This is the
  logo of X - every event in it without its own logo shows it. A file you choose replaces it.", the logo from
  `LeagueHomeChoice::$logo`), one without says "It becomes the logo of X …". Back on Basics with `?league=`, a league
  with a series gets the same card with its current logo.
- **Settings**: a "Logo" row (`setting-logo`) for a league with a series: the row says whose logo shows with a 32 px
  thumbnail ("Logo of X" / "Uses the logo of Y." / "No logo", `_edit_row.html.twig` `value_logo`), the open panel
  the logo and the upload without repeating that line (`inherited_line: false`), and "Use the logo of Y instead" when the series has its own
  logo and its organization one (`ChangeSeriesLogo(remove: true)` clears the column only; ticked: "Saving removes the
  logo of X. A new file you choose wins."). The ask for the rules in words leaves the file out
  (`league_rules_controller.js`).
- **A league in an organization without a series** has no logo of its own: its nights show the organization's logo,
  unless a night's event has one of its own. The wizard's card for an organization home and the settings' locked row
  show that logo (32 px) and name, with "Change it on the organization's page" linking to its edit page for its team
  (`ORGANIZATION_EDIT`). Giving such a league its own logo would need a series (moving its home to one).
- `FormPhotoStash` keeps a chosen file across a refused save on both pages (field `logo`).

## The way to your leagues
An organiser gets to her league from where she already looks for her things (2026-12-16):
- the **public page** of a published league shows "Manage this league" to people who may edit it (`LEAGUE_EDIT`), never
  in the guest copy of the page;
- **"Your leagues"** stands in the events page header and on "Manage events", for players who manage a league;
- the **account menu** (web dropdown, the apps' "You" page) has one entry, "Manage events", for players who manage a
  league or an organization. `ViewerOrganizing` answers it from the session; opening the events page, "Manage events" or
  an organization asks the database again, so a player made a manager elsewhere sees it there first;
- an **organization's page and the player's own profile** are one click apart: the organization in the own profile's
  header, "Your profile" on the organization's page (web only - in the apps the Me tab is one tap away);
- **"Enter times"** opens the live entry with `?return=` back to the league page it came from; switching to another night
  there keeps the way back;
- an **event's divisions** are one click from its More page ("Divisions", with how many it has) and from the league's
  Divisions page ("Divisions at your events": every event of the league's nights that the viewer edits - another
  organiser's event is not named), both with the way back (2026-12-22). The league's page says they are optional - or
  needed, when it takes its divisions from the events (`divisionsFrom`).
Tests: `LeagueWayBackLinksTest`, `LiveEntryShellScriptsTest`.

## A night whose day is not known yet (2026-12)
Some places play one evening a week but not always on the same weekday. The wizard's weekday list has one more choice
appended after Sunday, **"Varies"** (`LeagueWizardPlaceFormData::DAY_CHANGES` = 8, never read as a weekday; short so
it fits the Day select at 375 px in every language - its meaning is the heading of the place's days below, "Lantern
Loft: the day changes from week to week").
- **Stored:** `competition_round.day_known` (default `true`). `false` = the night is played on one of the 7 days from
  its start, which one is not known yet. Its start is the **week's first day at the place's time** - a real moment in its
  week, never passed off as its day. `RoundDay` holds the one rule: the **latest start** = start + 144 hours (PHP
  `latestStart()`, SQL `sqlLatestStart()`; across a clock change it is an hour off, on purpose: a safe upper bound).
- **Clock-driven things read the latest start:** the automatic reveal of secret puzzles (`RoundPuzzleReveal`,
  `CompetitionRound::automaticRevealAt()`, `SecretRevealPreview`), puzzles visible now, "has begun" / "missed" in the
  puzzle plan and "Your puzzle", the public page's next night and "played but not published", the night's state on the
  organiser pages, hidden results released with the round, the roster import's late sign-ups. **Sorting, edition days
  and matching results to rounds keep the stored start** (the week's first day is the lower bound). Hidden-until round
  pickers and the add form's "When was it?" event day never offer such a round.
- **Shown:** everywhere the night's date appears it says "Week of 18 Jan" (`RoundWeekOf`, Twig `week_of()` /
  `week_first_day()`, `OrganizerMoment` with `dayKnown`): the round page head, event and edition pages (timeline leaf =
  the week's range), the series' dates list, organiser lists (the day box is the week as a range, "WED–TUE / 7–13 /
  OCT" as the events page's leaf, dashed with the number muted - `organizer/_day.html.twig` `week`), the weeks page and
  overview, the puzzle plan screen, print and cards ("Week of 19 Jan" beside "Tue, 19 Jan" - one style on a sheet),
  "Your puzzle", the public league page, the competitor page, the wizard's preview (one line: "Nights in the weeks of
  18 Jan – 8 Feb, at 19:00, Central Time (Chicago)"). The season facts box names no common weekday while one night's day is unknown.
- **Set later:** the weeks page shows an empty date ("Not known yet", the calendar limited to that week) and a quiet
  **"Set the day"** after the night's facts (also on the overview) that opens its Edit with the calendar open. Another
  division's night at the same place in the same week whose day is not known either is offered "Same day for
  Competitive too", ticked, and follows at its own time (`LeagueNightStarts::withPartners()`); the message names each
  night by place + division. Left empty, only the time changes (the week's first
  day at the new time); a date picked makes the day known. Moving such a night to another week moves its start to that
  week's first day (`LeagueNightStarts::withWeekMoves()`). The round's own form asks "The day is not known yet" while it
  is not (untick = the date given is the day) - only such a round asks; while ticked its start field is labelled "Week
  starts on" and reads "Week of 7 Oct, 14:00" (`round_day_unknown_controller.js`). A day picked earlier than the latest start moves
  a secret puzzle's automatic reveal earlier: the weeks page keeps the start and sends the organiser to the round form,
  which asks first (as for any earlier start).
- **APIs:** internal API round GET `dayKnown`, `PATCH /internal-api/rounds/{id}` `dayKnown` (with `startsAt` only;
  left out = kept), the league organiser JSON and puzzle plan JSON `dayKnown`; API v1 competition rounds and managed
  rounds `dayKnown`. The public league JSON, embed and API v1 leagues carry only week dates.
- **Left out on purpose:** a night cannot be made "not known" again on the weeks page (only on its round form, or a new
  league from the wizard); brackets and advancement steps (event stages, never league nights) show the stored date;
  community times on the round page wait for the week's last day unless the day is set.
- Tests: `LeagueNightDayNotKnownTest` (every surface + "Set the day"), `LeagueWizardCompetingPlacesTest` ("The day
  changes"), `LeagueWizardSeasonTest`, `RoundDayTest`.

## Puzzles per division (2026-12)

Each division's tab shows "Puzzles this season" - the puzzles its teams work on - with the 3 fastest teams per puzzle
(the organiser's hand-made "top 3 by puzzle" tab, built in). A card has the facts of every puzzle list (`puzzle/_row_facts`:
the usual solo time, how often solved), read with the structure and the same for everybody - guests share the part, so it has no
own time, tick or heart; none beside a picture that is kept back. Nothing in an event says which puzzle is whose when one
night is shared by several divisions (a "pick 1 of 10" rotation), so the league decides it:

- **Resolver** `Services\Leagues\LeagueDivisionPuzzles::resolve()` (pure, static, `LeagueDivisionPuzzlesTest`), per
  division over the league's nights (regular + make-up): (1) a puzzle of a night mapped to this division only = shown
  (`night`); (2) a puzzle of a night this division shares with others = shown once a team of this division has a cell on it
  (`results`; a time from a division not sharing the night never moves it - publicly
  only the cells the public view has: published nights of public events); (3) the organiser's Shown / Not shown wins
  (`choice`); a choice for a puzzle no night holds any more is ignored; (4) a shared-night puzzle nobody decided - shown
  nowhere, no time on it, no organiser choice in any division - = "not assigned yet" (organiser page + an overview
  warning; publicly in no division); one kept out on purpose gets no badge and no warning.
  Order: first night, then the round's puzzle order (`position NULLS LAST, name`). A league without divisions shows every puzzle.
- **Hidden puzzles** are never revealed: the round puzzle rule of the event pages (`RoundPuzzleReveal::sqlHidden()` /
  `sqlImageHidden()` + `hide_mode` + the puzzle's `hide_until` / `hide_image_until`, parity with `RoundPuzzlesVisibleNow`
  in `LeaguePuzzlesPagesTest` for every reveal mode, `SecretPuzzleRoutesTest`) - hidden = left out (a puzzle any of
  its rounds hides); picture kept = name without picture or link. Organisers included: the "Puzzles" tab, the overview
  warning and the internal API leave a secret out too until its reveal (an early reveal would be a disaster).
- **Fastest teams** (`LeagueDivisionPuzzles::topTimes()`): finished cells only, the round score the league counts
  (`StandingRoundScore::$scoreSeconds`), one row per team (its best), ties share a place, the earlier night first, at
  most 3; every team ranks, then one the viewer may not see (blocklist) is left out and the next moves up keeping its
  place (like the table and the sides' best teams); team names only (never people). `league.puzzle_top_times`
  (default true, not in `rules`) switches them off.
- **Storage**: `league_division_puzzle` (league, division, puzzle - all `ON DELETE CASCADE`, `shown`, unique (division,
  puzzle)); a row = an explicit choice, no row = automatic. Write `SetLeagueDivisionPuzzles` (under `LeagueLock`; the
  pairs listed change, `shown: null` = back to automatic; `unknown` / `duplicate` refusals before any change).
- **Read**: the round puzzles, the choices and the flag are columns of `GetLeagueStructure` (no statement more);
  `LeagueView::$puzzles` (`LeagueSeasonPuzzles`). Surfaces: the public page + fragment (`league/_puzzles.html.twig`
  inside the live-swapped table part, `with_puzzles`), the organiser tab "Puzzles" (`league_puzzles`), internal API
  `GET|PUT …/leagues/{id}/puzzles`. Not in the embed, the JSON or API v1 yet (`docs/TODO.md`).

## The table part, polished (2026-12-19)

Two design reviews of a real 12-round club championship (75 players, 3 divisions they move between, points per division,
best 10 of 12, an overall table). One template for every league: `templates/league/_tables.html.twig` + `_league.scss`.

**Cells.** A missed week is a light "–", also when it is dropped (a struck dash, its title and screen-reader words say it
does not count) - never a struck 0. A struck *number* is only a real result that does not count. A dropped cell came from a
missed week when its `roundId` is null, so the cells, the JSON and the APIs stayed as they were. A week played in another
division is a pill "in L2". The key shows each symbol itself, says by which count
rule a struck number does not count, and names the tie rule only when it decided between two equal totals.

**Grid** (sm up). Place and name pinned left, "Behind" and Total right; the total has a width of its own per value format
(`--lg-total-width`) because "Behind" is pinned beside it. It opens at the latest counted week and shows a soft edge while
weeks lie under a pinned column: a line right after each grid (`league/_grid_start.html.twig`) scrolls it while the page is
still being read, as the site's script comes after the first paint; `assets/league_grid.js` does the same sum for a tab opened
later and after a swap. The grid's box is `position: relative` - the cells' hidden texts are absolutely placed and otherwise make
the page up to 1,760 px longer. More than 20 rows scroll in a box of their own, so the header row stays: as high as the screen
with a mouse, 60 % of it for a finger (the page must stay within reach), no box on a phone held sideways; the embed keeps its
natural height (its frame scrolls). Pairs and teams under 992 px: a narrower name column and "Behind" scrolls with the weeks.

**Phone rows** (`league/_phone_row.html.twig`, since 2026-12-19 the same for every season length). Closed: place, flag + name,
under it the division played in most (overall table), the side and "2 of 12 rounds played"; right the total. While the season
runs the latest counted week joins that second line, named ("7. Iulie: 47"), only when the team played it; never in a final
table. Opened (native `<details>`; the line has no link): the people of a pair or team, then a line per week with a result in
the season's order - name + day as in the grid's header, the division's mark in its own column (overall table with marks:
every line), the value; a result over the best N is struck and says "not counted"; waiting and "in L2" weeks keep their line.
Missed weeks are one line ("Missed: 10 rounds"), with their values when the rules give some. Then the gap in words ("435
points behind first place") and "View profile". The list is a CSS table, so marks and values stand in columns.
With large letters (own page only, `_league-calm.scss`) a team's name is never cut, and where the line is narrow the total stands under the
name; the same for the table of one date. The season's grid pins a wider name in the apps, a quarter at most.

**Who has no place.** While the season runs: rows with "–" and the key line "Not ranked yet: fewer than 6 weeks played so
far". Once the table is final (`$allCounted`) they are folded away under it - "Not ranked: fewer than 6 rounds played",
"3 players", with weeks played and totals (`data-league-unplaced`; "Jump to my row" opens it, the live swap keeps it open) - and
left out of the tab's count. Never when nobody is ranked: then they stay the table. The number said is the one the rows bear
out (`LeaguePublicTablesBuilder::missedTheMinimum()`), else "not enough rounds played"; divisions from the event say "… played
in this division". The organiser overview keeps the rows, with the same words under the table.

**Overall.** A team's usual division (`LeagueOverall::usualDivisions()`: most values, a tie = its own division) is a pill after
its name; only values earned elsewhere are marked,
on a line of their own under the number (`.lg-cell-mark`, 0 wide for the column: marks neither move nor widen it). Its tab makes the embed's label "Tables".

**Never played here.** Divisions from the event: a row of a division table with nothing played there is folded away under
it and left out of the tab's count, which says "N players played here". Only with `divisionTables` `played_here`: the two
"now" choices list who is in the division now, everybody a row. Somebody whose only night had a substitute that does not count
was there (`LeagueRow::neverPlayed()`) - a row with "–*".

**First places.** On top of the table part, "First place after all 12 rounds": who is first in every table, once every table
with nights has all weeks counted and no night is ahead (a make-up too) or waits for its results
(`LeaguePublicTableState::$allCounted`, also the "All 12 rounds counted." line). Never "winner" or "final": nothing records how
long a season is planned, a league may add its dates one by one. Else "Round 7 results are in" and the next night (a table
repeats the next night only when its own is another one). No statement more.

**My row.** A row carries `data-league-players` = the ids its profile links already show; a masked person has neither. The
page (never the shared table part) has a `<style>` that tints the viewer's rows: plain CSS, so it is there with the first
paint (a second one for the dark look). The word "You" stands in the row itself, only in a viewer's own answer (`own` of
`league/_team.html.twig`), never in the shared one. In the viewer's own division the place line of the lists of times (`times/_my_place.html.twig`: place, value, "My row")
stands above the table; `league_table_controller.js` scrolls - the box under the site's header, then the row inside the box.

**The choice of a division** (`league/_divisions.html.twig`, page and its fragment; `docs/design-system/decisions/` `ldiv`).
- Two to four short names (`ShortNames`) = the shared switch; anything else = a button with the list and an arrow on each
  side (`league/_choice_button.html.twig`). The sides follow the same rule, the dates stay pills. One division = nothing to choose. The button counts divisions only
  ("Your division · 11 of 12"); the overall table is none, it says who is in it ("72 pairs").
- Every name is a link `?division=<number of the table, or overall>`, so it works without the script. With it
  `league_table_controller.js` shows the table in place (every table is in the answer), writes the address without a step in
  the history and `followDivision()` brings the choice up to date. A division the league does not have = as if none was asked.
- **Opened:** the address, else the viewer's own division, else the organiser's first table. Their own = where they
  have their latest result (`LeagueOwnDivision`; two in that week = the first in the organiser's order; nothing played = where
  they are listed), only for linked people.
- **Never for others:** the own division is rendered only in a signed-in viewer's own, uncached answer. A guest's cached answer
  has the division of the address in its key (`LeagueShown::cacheKey()`) and nothing about a person; the live push carries no
  HTML, each page fetches its own fragment. A fragment does not know the address, the browser keeps what is chosen.
- A live update waits while the list is open (`standing_live_controller.js`).
- The embed keeps the names in lines and its own script (`standing_embed.js`).

**Live swap.** Whatever the browser writes into the table part must be copied in `carryChoices()`, or every signal looks like
a change. An open `<details>` is found by its table, kind and team, a closed tab's grid gets its place back when the tab is
opened. `LeaguePublicRenderer` drops the templates' indentation - half the weight of a big league.

| Platform | What it shows |
|---|---|
| Web, 576 px up | the grid; the switch, or the button whose list opens beside it (two columns from seven names) |
| Phones, web and both apps | the list; the switch, or the button whose list is our sheet; nothing native changes |
| Embed | the names in lines, light and dark, no "my row"; header and link in the page's deeper coral (4.5:1) |

Guards: `LeagueTablePartTest`, `LeagueDivisionChoiceTest` (a league in memory, `MadeUpLeague`), `LeagueGridScriptTest`, the league canaries.

## Fixtures

`tests/DataFixtures/LeagueFixture.php` (see its class comment and `.claude/fixtures.md`): the Brookfield series with
two venues × 5 weeks × 2 divisions of pairs rounds + a make-up round (week 2 Competitive on one puzzle; week 5
Competitive a pick-1-of-3 rotation week); "Brookfield Frost Pairs League" (published, best 4 of 5, two divisions,
sides 3 vs 2 in Competitive only, eight live teams + a removed one with its ticket, a team with two tickets, a linked
substitute, an entry override, a person on teams in both divisions, a conflict, a walk-in pair, the same player at the
second venue, a team played twice, a private and blocked member); an unpublished league under the Riverbend
organization; a published league under the draft Quiet Pines series.
