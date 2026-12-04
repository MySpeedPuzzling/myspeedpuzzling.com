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
  - "src/Controller/LeagueWizard/**"
  - "src/FormType/League*.php"
  - "src/FormData/League*.php"
  - "src/Query/Get*League*.php"
  - "templates/league_manage/**"
  - "templates/league/**"
  - "templates/league_wizard/**"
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

## Public league (PUB) - as built
- **Routes:** `league_detail` (`/{_locale}/leagues/{slug}`, localized prefixes), `league_table` fragment (the
  `standing-table` frame), `public_league_state` JSON (`/api/leagues/{id}`, `league.url` + `generatedAtMs`, ETag) and
  `league_embed` (`/embed/league/{id}/{_locale}`) - JSON and embed on the stateless firewall.
- **Visibility is read on every request, never cached:** `GetLeaguePublicHead` (1 statement) - published + home public
  (`sqlHomePublic()`), member events with `IsCompetitionPubliclyVisible`; 404 otherwise (organisers too). The series'
  organization is named only when it is public itself (`sqlHomeOrganizationName()`, `GetLeagueStructure`
  `home_organization_public` - the public view drops the name). The visibility constants are used verbatim in
  subqueries of their own, never rewritten by alias.
- **Cache:** `LeagueSnapshots` (pool `competition_standings_cache`, 60 s) - guests only; key = league generation + each
  member event's `PublicStandingSnapshots::generation()` + the member events public now. Signed-in viewers are rendered
  for them (blocklist, allow list).
- **Live:** `LeagueLiveUpdates::changed()` = new generation, forget the members' standings presence, a deferred public
  `standing.signal` on `/leagues/{id}` (public leagues only). `GetCompetitionStandingsPresence::ofRound()` counts rounds
  of a published league; `CompetitionStandingsLiveUpdates::forRound()` re-reads a league round's presence on a round
  change (else a `roundPublished` cached for 300 s silenced corrections). Event-level presence is untouched
  (`CompetitionDisplayLiveUpdatesTest`).
- **Rendering (J20):** values only through `league_manage/_value.html.twig`; every `LeagueCellStatus` renders; the rules
  line is each strategy's `explain()`; the legend lists only what the tables show.
- **No-viewer exemption:** the JSON and embed are the guest view for everybody (no blocklist/allow list) - documented in
  `BlocklistCanaryTest`; the page and fragment apply them.
- **Guards:** `LeaguePublicPagesTest`, `LeaguePagesQueryBudgetTest` (guest cold 4, warm 1), canaries in
  `BlocklistCanaryTest`, `PrivateProfileCanaryTest`, `DraftCanaryTest`.

