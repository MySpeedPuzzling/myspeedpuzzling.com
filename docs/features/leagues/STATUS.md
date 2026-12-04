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

- Entities + plain repositories for the seven tables of the README's data model; one generated migration.
- `src/Value/League/`: `LeagueRules`, the enums, `LeagueLock`, `LeagueSlug`, `LeagueWeeksVersion`, the message inputs
  (`LeagueNamedItem`, `LeagueWeekSetting`, `LeagueWeekRoundSetting`, `LeagueRoundToAdd`, `LeagueEntrantUpsert`).
- The 16 messages + handlers of the README's write model; `LeagueEditVoter`; `src/Services/Leagues/` helpers
  (`LeagueHomeAccess`, `LeagueRounds`, `LeagueSlugs`, `LeagueEntrantPlacement`, `LeagueNamedItems`).
- Contract stubs: `LeagueCalculator` (one empty table per division), `LeagueReader` (structure from the repositories, no
  entries; `publicView()` checks only `published_at`), `LeagueLiveUpdates` (no-op); DTOs in `src/Results/League/`.
- Homes: an organization or a series with a league is not deleted.
- Translations: empty blocks `league`, `league_manage`, `league_public`, `league_link`, `league_roster`,
  `league_wizard`, `league_api` (one key each) in all 6 locales - each lane writes only inside its block.
- Fixtures: `LeagueFixture`.
