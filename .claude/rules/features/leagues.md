---
paths:
  - "src/Entity/League*.php"
  - "src/Message/*League*.php"
  - "src/MessageHandler/*League*.php"
  - "src/Exceptions/*League*.php"
  - "src/Repository/League*.php"
  - "src/Security/League*.php"
  - "src/Services/Leagues/**"
  - "src/Value/League/**"
  - "src/Results/League/**"
  - "src/Results/LeagueManage/**"
  - "src/Controller/Leagues/**"
  - "src/FormType/League*.php"
  - "src/FormData/League*.php"
  - "src/Query/Get*League*.php"
  - "templates/league_manage/**"
  - "templates/competition_toolkit/_card_leagues.html.twig"
  - "tests/FormType/LeagueRulesFormTest.php"
  - "tests/**/Leagues/**"
  - "tests/Entity/LeagueTest.php"
  - "tests/Value/League/**"
  - "tests/DataFixtures/LeagueFixture.php"
  - "docs/features/leagues/**"
---
# Leagues

Skeleton (package F, 2026-12); the final as-built summary comes with the hardening package. Design of record:
`docs/features/leagues/README.md`; delivery record: `docs/features/leagues/STATUS.md`. Later lanes add their globs
(`src/**/LeagueWizard/**`, `templates/league*/**`) when their first file exists - every glob must match a file
(`ClaudeInstructionsTest`).

## Must-knows
- **A league is its own object with exactly one home** - a series or an organization (`League` constructor /
  `moveHome()` throw `LeagueHomeInvalid`). A home with a league is not deleted (`OrganizationNotEmpty::$leagueCount`,
  `CompetitionSeriesHasLeagues`).
- **Nothing of an event is written by a league.** Links live on the league side (`league_entrant_link`); a round's or
  participant's delete cascades the league rows in the database. Never add a league column to a competition table.
- **Every league write = a message under `LeagueLock::key($leagueId)`**, never `CompetitionParticipantsLock`. Handlers
  check everything before changing anything (a refused message must leave no entity half changed in the unit of work).
  Those that read rounds/participants are listed in `SerializedByLockMessagesTest::NOT_LOCKED` with a reason.
- **Rule families are open strategies** (J20): `league.rules` jsonb (`v: 1`) stores `{key, params}` per family; a new
  approach = one class implementing the family interface in `src/Services/Leagues/Rules/` (tagged automatically) +
  `league.rules.<family>.<key>.*` in all 6 locales + a test - no migration, no enum, no calculator/form/API change.
  Writes validate via `LeagueRulesValidator`, reads resolve via `LeagueRulesResolver` (unknown key = default +
  `unknown_rule` warning, never a 500). `LeagueRules` stays pure; never filter on it in SQL.
- **Weeks are written as a whole** (`SetLeagueWeeks`) against `LeagueWeeksVersion` (409 `LeagueWeeksChanged`), or
  appended (`AddRoundsToLeague`). A round new to the league is checked (category, home, `COMPETITION_EDIT` on its
  event); a round already in the league keeps its place even outside the home.
- **Team identity** (README "Who is which team"): entry override (`league_entry_link`) > participant link (one per
  person per division, `LeagueDivisionLinks`, 409 `TWO_TEAMS_IN_DIVISION`) > same ticket (`league_entrant_ticket`,
  trim/lower) > same MSP player (one level); `refused` vetoes; names are suggestions only; conflicts are left out with
  a warning; unlinked entries are organiser-only. A team with a ticket is removed as a tombstone (`removed_at`).
- **One league write runs outside `LeagueLock`:** `ParticipantImportApplier` re-points a regrouped team's
  `league_entry_link` (under the event's lock).
- **"Not this team" is a stored `refused` link** (never a delete), so nothing derives the pair again; a merge relinks it.
- **Values are generic:** cells, totals, side and award values are one `value` + a closed `LeagueValueFormat` from the
  scoring mode - never format by mode key. Rules reads never 500: unknown key = default, unknown param = dropped, newer
  `v` = warning (`LeagueRulesResolver`).
- **`organiserView($leagueId, $viewerPlayerId)`** reads a round as organiser only when the viewer may
  `COMPETITION_EDIT` its event (`LeagueViewRound::$readAsOrganiser`); null = internal API. Every other round goes
  through the public gate there too (drafts hidden but hold their week, blocklist); organiser reads = one statement.
- **`LeagueReader` reads raw SQL only** (`GetLeagueStructure`, `GetLeagueParticipantEntrants`,
  `GetLeaguePuzzleExpectations` + the round reads); its statement budget is pinned in `LeagueReaderTest` - a new read
  joins an existing statement. Pieces = `LeaguePieces` (parity with `GetStandingResults`); round scores =
  `StandingCalculator::scoreOf()` - never re-implemented. A public week counts only when every regular round mapped to
  the division is published and of a public event.
- **Contract:** `LeagueCalculator::compute(LeagueResolvedRules, LeagueInput)` (pure, static, resolved strategies), `LeagueReader::organiserView()` / `publicView()`,
  `LeagueLiveUpdates::changed()` after every league write controller's dispatch; closed lists `LeagueWarningKind`,
  `LeagueCellStatus` (enums only for closed facts).
- **Words people read:** team, player, week, night, league, division, side - never "rival", "edition", "leg",
  "entrant", "standing". Each lane writes translations only inside its own `league*` block, in all 6 locales.
- **Public repo:** made-up names only; "the ticketing export", never a vendor name.
- **Permissions:** `LeagueEditVoter::LEAGUE_EDIT` (subject = league id) = admin or edit rights on the home.
