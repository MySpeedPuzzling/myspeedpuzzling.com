# Leagues - status

The record of the delivery ([README.md](README.md) is the design). One lane per package; each lane updates its own row
when it lands.

| Lane | What | State | Notes |
|---|---|---|---|
| S1 | Count the best N on event standings + standings over the internal API | in progress | `competition_standing.count_best`, `Value\CountBest` |
| F | Foundation: schema, values, write model, contract stubs, fixtures | built (branch `lg/f`) | one generated migration; reader / calculator / live hook are stubs |
| CORE | League reader + calculator + organiser preview data | waiting for F, S1 | replaces the `LeagueCalculator` / `LeagueReader` stubs |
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
  defaults `total_time`, `best_n` (n, dropTiming, minWeeks), `not_counted`, `sum_top_equal`; `LeagueRulesValidator`
  (writes) and `LeagueRulesResolver` (reads, default + `unknown_rule` warning).
- The 20 messages + handlers of the README's write model; `LeagueEditVoter`; helpers `LeagueHomeAccess`, `LeagueRounds`
  (puzzle-first make-ups, outside-home label), `LeagueSlugs`, `LeagueEntrantPlacement` (tickets), `LeagueDivisionLinks`
  (one team per person per division), `LeagueEntries`.
- Contract stubs: `LeagueCalculator` (one empty table per division + `unknown_rule` warnings), `LeagueReader` (structure,
  teams, people-free, organiser-only fields; no entries; `publicView()` checks only `published_at`),
  `LeagueLiveUpdates` (no-op); DTOs in `src/Results/League/`.
- Homes: an organization or a series with a league is not deleted.
- Translations: blocks `league` (with `league.rules.*` for the default strategies), `league_manage`, `league_public`,
  `league_link`, `league_roster`, `league_wizard`, `league_api` in all 6 locales - each lane writes only inside its block.
- Fixtures: `LeagueFixture` v2 (rotation week, entry override, both divisions, removed team, two tickets, sides 3 vs 2).
  It adds `competition_round_puzzle` rows on PUZZLE_5000 / PUZZLE_6000 / PUZZLE_1000_05 in its own series' events; changed
  tests: none outside `tests/**/Leagues/**` (see the F report).
- Open: `SetLeagueDivisions` with `confirmClearing` can leave a person linked to two teams of one (cleared) division -
  CORE's resolver treats it as a conflict; event delete flags do not mention leagues.
