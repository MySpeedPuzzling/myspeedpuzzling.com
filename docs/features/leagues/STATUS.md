# Leagues - status

The record of the delivery ([README.md](README.md) is the design). One lane per package; each lane updates its own row
when it lands.

| Lane | What | State | Notes |
|---|---|---|---|
| S1 | Count the best N on event standings + standings over the internal API | merged (#565) | `competition_standing.count_best`, `Value\CountBest` |
| F | Foundation: schema, values, write model, contract stubs, fixtures | built + review fixed (branch `lg/f`) | one generated migration; reader / calculator / live hook are stubs |
| CORE | League reader + calculator + organiser preview data | built (branch `lg/core`) | calculator, 18 built-in strategies, `LeagueReader` from the database, `LeaguePublicJson` |
| ORG | Organiser pages: settings, divisions + sides, weeks, publish, "Add these nights" | waiting for F | |
| ROSTER | Two-file roster import (ticketing exports joined on the order number) | waiting for F | |
| PUB | Public page, table fragment, JSON, embed, live signal, links, sitemap, canaries | waiting for CORE | fills `LeagueLiveUpdates` |
| LINK | Teams and links page | waiting for CORE | |
| API | Internal API for leagues + public API v1 `leagues` | waiting for CORE | |
| WIZ | The wizard's league path | waiting for ORG, ROSTER | |
| H | Hardening: docs, translations parity, browser walk, review | waiting for everything | |

## Foundation - as built

- Entities + plain repositories for the eight tables of the README's data model (v2: `league_entry_link`,
  `league_entrant_ticket`, `league_entrant.removed_at`; no `external_id`, no `competition_division_id`); one generated
  migration.
- `src/Value/League/`: `LeagueRules` + `LeagueRuleChoice` + `LeagueRuleParam` (rule families as `{key, params}`, J20),
  the closed enums, `LeagueLock`, `LeagueSlug`, `LeagueWeeksVersion`, the message inputs (`LeagueNamedItem(s)`,
  `LeagueWeekSetting`, `LeagueWeekRoundSetting`, `LeagueRoundToAdd`, `LeagueEntrantUpsert`, `LeagueEntrantFromEntry`).
- `src/Services/Leagues/Rules/`: the family interfaces + `LeagueResultSource` seam, one registry per family, the
  defaults `total_time`, `best_n` (n, dropTiming, minWeeks - through S1's `CountBest::required()`), `not_counted`,
  `sum_top_equal`; `LeagueRulesValidator` (writes, refuses a newer `v`) and `LeagueRulesResolver` (reads: unknown key =
  default + `unknown_rule`, unknown/invalid param = dropped + `rule_param_dropped`, newer `v` = `rules_newer_version`).
  Value formats (`LeagueValueFormat`), `LeagueTotalContext`, `LeagueTieBreakContext`, `missedWeekValue()`.
- The 20 messages + handlers of the README's write model; `LeagueEditVoter`; helpers `LeagueHomeAccess`, `LeagueRounds`
  (puzzle-first make-ups, outside-home label), `LeagueSlugs`, `LeagueEntrantPlacement` (tickets), `LeagueDivisionLinks`
  (one team per person per division), `LeagueEntries`.
- Contract stubs: `LeagueCalculator` (one empty table per division with the mode's format and weeks counted per
  (week, division) + the rules warnings; `topBySide()`), `LeagueReader` (structure, teams, people-free, organiser-only
  fields, `readAsOrganiser` per round by the viewer's `COMPETITION_EDIT`; no entries; `publicView()` checks only
  `published_at`),
  `LeagueLiveUpdates` (no-op); DTOs in `src/Results/League/`.
- Homes: an organization or a series with a league is not deleted - the delete controllers answer with a warning flash.
- Translations: blocks `league` (with `league.rules.*` for the default strategies), `league_manage`, `league_public`,
  `league_link`, `league_roster`, `league_wizard`, `league_api` in all 6 locales - each lane writes only inside its block.
- Fixtures: `LeagueFixture` v2 (rotation week, entry override, both divisions, removed team, two tickets, sides 3 vs 2).
  It adds `competition_round_puzzle` rows on PUZZLE_5000 / PUZZLE_6000 / PUZZLE_1000_05 in its own series' events.
- Tests changed outside the league ones:
  - `tests/CompetitionToolkit/RoundPuzzleFormatTest.php` - leaves the league fixture's venues out (their round puzzles are
    fixture data of another feature, not a format case);
  - `tests/Services/MessengerMiddleware/SerializedByLockMessagesTest.php` - every league write takes the league lock;
    the ones that read rounds or participants are listed in `NOT_LOCKED` with their reason.
- Import side: `ParticipantImportApplier` keeps a league's entry override when a pair/team is regrouped into one
  other team, never onto a team holding its own override (`LeagueEntryOverrideRegroupTest`). The sheet and the import
  planner regroup by re-pointing existing entries (`entryTeams`) and deleting the emptied team, which is the path the
  test drives through `applyOperations()`.
- Tests run for the review fixes (2026-12-04): every league test (103), the canary / guard / coverage tests,
  `SerializedByLockMessagesTest`, `RoundPuzzleFormatTest`, `ClaudeInstructionsTest`, `SystemClockCoverageTest`, the
  participants import and sheet tests, `EventsAdminReturnTest`; phpstan on the changed files, phpcs,
  `doctrine:schema:validate`, migration diff against the committed migrations: empty.
- Open: event delete flags do not mention leagues.

## CORE - as built

- `LeagueCalculator::compute()` for real (plan §3.2): the week cell = a team's best cell of the (week, division)
  (finished first, then the value, a regular round before a make-up; two cells = `played_twice`); same-puzzle fields
  when every week cell of the week names its puzzle, else the week field + `different_puzzles` (J15); a missed week
  only for a team that played some counted week of the division; `CountBest::select/required` (S1) with `dropTiming`;
  ranks share places, then the tie-break chain; incomplete rows after, unranked; sides via the side rule + `topBySide`;
  award lines. The selector order is `total_only` for a mode that compares in a field (`comparesInField()`), the round
  order otherwise. Never switches on a key.
- Strategies (one class + `league.rules.<family>.<key>.*` in 6 locales + a worked example in `LeagueStrategiesTest`):
  scoring `average_time`, `points_field_size`, `points_table` (both with `participationPoints`), `percent_of_best`,
  `percent_of_median`; missed week `worst_of_week` (+ `extraSeconds`), `time_limit`, `fixed_penalty`; tie-breaks
  `best_week`, `most_week_wins`, `latest_week`; sides `avg_top_k`, `weeks_won`, `points_sum`; awards `vs_expected`
  (marker `LeagueAwardNeedsExpectations` - the reader loads usual times only then), `most_improved`,
  `best_single_week`, `perfect_attendance`. Minimum weeks stays `best_n`'s `minWeeks` (no own class).
- `LeagueReader` (signatures kept): `GetLeagueStructure` (1 statement) + `GetLeagueParticipantEntrants` (1 statement:
  teams, tickets, participants of the league's events with `deleted_at IS NULL`, links, entry overrides - the plan's
  `GetLeagueEntrants` folded in) → `Value\League\LeagueIdentity` (§3.3: override > link per division > ticket > same
  MSP player one level; `refused` vetoes; substitute links never seed; conflict / wrong division / removed team /
  partner not linked / team without people / unlinked with name suggestions). Rounds of events the viewer may
  `COMPETITION_EDIT` with anything recorded through `GetLeagueRoundEntries` (one statement for all of them), all
  others - in the organiser view too - through exactly the public gate: `OfficialEntrantsView::forRounds(keepHidden:
  true, asGuest)`, published results of public events only, the viewer's blocklist (a hidden entry keeps its score,
  its people are not shown); a round of a non-public event the viewer does not edit is not shown and holds its week. Cell scores through `StandingCalculator::scoreOf()`,
  pieces through `LeaguePieces` (= `GetStandingResults`, `LeaguePiecesParityTest`), make-up weeks through
  `LeagueMakeUpWeek` (override > puzzle > mapping). Counting per (week, division): publicly every regular round
  published and of a public event (a draft event's round is not shown and holds its week); the organiser anything
  recorded, while a round of an event they do not edit holds the week until published, as publicly - its nights not recorded yet are `waiting_for_night`
  warnings, `LeagueViewRound::$recorded` false, and their teams' cells `waiting` (no missed-week score). M
  (`weeksCounting`) is per division: a counting week with regular rounds of other divisions only is outside its
  season (`LeagueInput::$outsideSeasonByWeekDivision`). A shared round mapped to two divisions: the team all linked
  members share wins (`LeagueIdentity`); `LeagueViewRound::$divisionIds` lists every mapping. Public: unpublished league or non-public home =
  `LeagueNotFound`; hidden teams ranked, then dropped; no warnings, no puzzle per cell. People = members of the kept
  cells, masked like `OfficialEntrantsView`.
- Budget (`LeagueReaderTest`): public guest 3 statements; organiser 5 - flat, whatever the season's size (pinned again
  with a 6th week). `GetLeaguePuzzleExpectations` +1 only with `vs_expected` (median of the category, ≥ 10
  times, `puzzle_statistics` already leaves out times needing verification).
- `LeaguePublicJson::of(LeagueView)`: guest whitelist - names only, the league id is the only id, no puzzle, ticket or
  round (`LeaguePublicJsonTest`). PUB adds the URL and `generatedAtMs`.
- J20: `LeagueExtensibilityTest` registers a made-up scoring mode (one class) that the resolver, calculator and reader
  use with no other change.
- Changed outside CORE's new files: `LeagueWeekLimit` + `penaltySecondsPerPiece` (additive, for `time_limit`);
  additive after the review: `LeagueInput::$waitingByWeekDivision` / `$outsideSeasonByWeekDivision`,
  `LeagueViewRound::$recorded` / `$divisionIds`, `LeagueWarningKind::WaitingForNight`, `LeagueCellStatus::Waiting`;
  `LeagueContractTest` asserts the fixture's two organiser notes instead of none.

