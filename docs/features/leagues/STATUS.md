# Leagues - status

The record of the delivery ([README.md](README.md) is the design). One lane per package; each lane updates its own row
when it lands.

| Lane | What | State | Notes |
|---|---|---|---|
| S1 | Count the best N on event standings + standings over the internal API | merged (#565) | `competition_standing.count_best`, `Value\CountBest` |
| F | Foundation: schema, values, write model, contract stubs, fixtures | built + review fixed (branch `lg/f`) | one generated migration; reader / calculator / live hook are stubs |
| CORE | League reader + calculator + organiser preview data | waiting for F, S1 | replaces the `LeagueCalculator` / `LeagueReader` stubs |
| ORG | Organiser pages: settings, divisions + sides, weeks, publish, "Add these nights" | built (branch `lg/org`) | also the teams page under LINK's names (`LeagueTeams*Controller`, `teams*.html.twig`, `league_link.*`) - LINK adds the derived links / people once CORE lands |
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

## Organiser pages (ORG) - as built

- Routes (all `LeagueEditVoter`, `noindex`, private no-store): `league_list` (`/my-leagues`, `?series=` /
  `?organization=`), `league_new` (`?series=` / `?organization=` / `?competition=` - an event without a home gets
  "put it into your organization first"), `league_manage` (preview of the organiser view, warnings, publish card with
  the J17 explainer), `league_settings` (basics, home move, the generic rules form, delete), `league_divisions_groups`
  (divisions + sides; "in use" asks first; the unlinked participants of `SetLeagueDivisions` are named in a flash),
  `league_weeks` (one form for every week; `LeagueWeeksVersion` - a stale save answers 409; every stored mapping
  round-trips), `league_add_rounds` (the nights of one event not in the league yet; "Choose for me" = automatic
  placement, puzzle-first make-up) and `league_add_event` (the event's leagues, the ones holding it first).
- The rules form is generic (J20): `LeagueRuleFamilies` + `LeagueRulesFormType` + `LeagueRulesFormData` walk the
  registries and `paramsSchema()`; labels come from each strategy's translation prefix. `LeagueRulesFormTest`
  registers a made-up strategy and proves it is offered and saved without a form change. A refusal of the validator
  lands on the field it names, with the param's bounds.
- Entry links: the event ⋯ menu (series, organization → its leagues; event → "Add these nights to a league"), the
  series page's Leagues button, the toolkit hub's league card.
- "Add a make-up night" = the event's own add-round page, then "Make-up" on the week it makes up for (no new event
  write).
- Teams page (built here under LINK's names): add / edit (name, division, side, tickets) / remove + restore / merge,
  stored links with "Not this team", "Not in the league yet" with "Add as new teams" and "Counts for team …". It shows
  what `LeagueReader::organiserView()` gives - derived links, people per team and the unlinked entries arrive with
  CORE.
- Review fixes (review-org.md): "Not this team" refuses a participant of an event the league does not hold
  (`UnlinkLeagueParticipantHandler`, as the link handler); a refused home move says the rest is saved; a refused weeks
  save keeps what was typed; the publish card says when the home is not public (`LeagueHome::$publiclyVisible`); the
  weeks page offers only nights within 8 weeks of the league's own (or of now). Still LINK's (not delivered here):
  the list of entries set by hand with Undo (`LinkLeagueEntry` `clear`), "Needs a look", "Linked automatically",
  "partner not linked yet", weeks played per team, and "Add all N as new teams" per division. Open question for Jan:
  should deleting a league be owner-only like deleting its home (today every home editor may)?
