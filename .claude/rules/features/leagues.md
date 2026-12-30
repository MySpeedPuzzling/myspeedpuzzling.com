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
  - "src/Results/LeagueRoster/**"
  - "src/Controller/Leagues/**"
  - "src/Controller/LeagueWizard/**"
  - "src/Controller/InternalApi/*League*.php"
  - "src/Api/V1/League*.php"
  - "src/Services/Api/League*.php"
  - "src/Services/InternalApi/League*.php"
  - "src/Services/ParticipantImport/Roster/**"
  - "src/Value/Roster/**"
  - "src/FormType/League*.php"
  - "src/FormData/League*.php"
  - "src/Query/Get*League*.php"
  - "templates/league_manage/**"
  - "templates/organizer/**"
  - "templates/league/**"
  - "templates/league_roster/**"
  - "templates/league_wizard/**"
  - "templates/league_ranking/**"
  - "src/Query/Get*Ranking*.php"
  - "src/FormType/Ranking*.php"
  - "src/Message/*Ranking*.php"
  - "src/MessageHandler/*Ranking*.php"
  - "assets/styles/_league-*.scss"
  - "assets/league_*.js"
  - "templates/competition_toolkit/_card_leagues.html.twig"
  - "tests/FormType/LeagueRulesFormTest.php"
  - "tests/**/Leagues/**"
  - "tests/**/*League*Test.php"
  - "tests/**/*Roster*Test.php"
  - "tests/Services/ParticipantImport/Roster/**"
  - "tests/Entity/LeagueTest.php"
  - "tests/Value/League/**"
  - "tests/DataFixtures/LeagueFixture.php"
  - "docs/features/leagues/**"
  - "assets/controllers/league_puzzle_plan_controller.js"
  - "assets/planned_puzzles.js"
  - "assets/styles/_league-puzzle-plan.scss"
---
# Leagues

As built (delivery 2026-12, packages S1, F, CORE, ORG, ROSTER, PUB, LINK, API, WIZ, H). Design of record:
`docs/features/leagues/README.md`; per-package as-built + review fixes: `docs/features/leagues/STATUS.md`; roster
import: `docs/features/leagues/roster-import.md`; wizard: `docs/features/competitions-management/creation-wizard.md`
"A league"; loose ends: `docs/TODO.md` "Leagues". A new glob here must match a file (`ClaudeInstructionsTest`).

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
  `unknown_rule` warning, never a 500). `LeagueRules` stays pure; never filter on it in SQL. A tie-break needing times
  reads `LeagueTieBreakContext::$finishedTimes` (`median_time`), never a field on the cells.
- **Weeks are written as a whole** (`SetLeagueWeeks`) against `LeagueWeeksVersion` (409 `LeagueWeeksChanged`), or
  appended (`AddRoundsToLeague`). A round new to the league is checked (category, home, `COMPETITION_EDIT` on its
  event); a round already in the league keeps its place even outside the home.
- **Team identity** (README "Who is which team"): entry override (`league_entry_link`) > participant link (one per
  person per division, `LeagueDivisionLinks`, 409 `TWO_TEAMS_IN_DIVISION`) > same ticket (`league_entrant_ticket`,
  trim/lower) > same MSP player (one level); `refused` vetoes; names are suggestions only; conflicts are left out with
  a warning; unlinked entries are organiser-only. A team with a ticket is removed as a tombstone (`removed_at`).
- **Who played** (README "Who played"): the result's mark `competition_team.result_line_up` (event side, written by
  `RecordRoundResults` field `line_up`) - `substitute` ORs into the cell's `withSubstitute` with the Teams-page override,
  `one_missing` = `oneMissing` (always counts, `bi-person-dash` mark via `league/_one_missing_mark.html.twig` + key line, also under the overview). Rule = param `best_n.substituteNights`
  (`counts` default / `not_counted` → the calculator drops the cell first, the week is missed, `withSubstitute` stays on
  it); sentence only when not counted (`LeagueRulesInWords::substitute()`); the wizard asks nothing.
- **In the sheet and the desk:** "Copy people to other rounds" never makes an entry's team unclear
  (`RoundPeopleLeagueGuard`); Qualified is left out on a league night without marks (`RoundIsLeagueNight` - not a round
  an advancement step starts from).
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
- **Logo** (README "Logo"): a league's logo = its series' (`CompetitionSeries::$logo`, written by `ChangeSeriesLogo` or a
  new series' `AddCompetitionSeries`); its nights inherit it through `Value\EventLogo`. Wizard Basics card (names the
  series, shows an existing one's logo) + settings row `setting-logo` with a 32 px thumbnail (`FormPhotoStash`); a league
  in an organization without a series has none (its organization's shows with a link to its edit page, locked row). The
  rules-in-words ask strips files from its FormData.
- **Public repo:** made-up names only; "the ticketing export", never a vendor name.
- **Permissions:** `LeagueEditVoter::LEAGUE_EDIT` (subject = league id) = admin or edit rights on the home.
  `LEAGUE_DELETE` (same voter) = admin or the home's owner (`canDeleteSeries` / `canDeleteOrganization`, as deleting the
  home) - the settings page shows the danger zone only to them, others see "Only the owner of … can delete".
  "Managed by" (overview line, settings section): `GetLeagueHomeTeams`, organiser pages only. The league's own managers
  (`LEAGUE_MANAGE`, most manage routes): `.claude/rules/features/league-managers.md`.

## Public league (PUB) - as built
- **Routes:** `league_detail` (`/{_locale}/leagues/{slug}`, localized prefixes), `league_table` fragment (the
  `standing-table` frame), `public_league_state` JSON (`/api/leagues/{id}`, `league.url` + `generatedAtMs`, ETag) and
  `league_embed` (`/embed/league/{id}/{_locale}`) - JSON and embed on the stateless firewall.
- **Visibility is read on every request, never cached:** `GetLeaguePublicHead` (1 statement) - published + home public
  (`sqlHomePublic()`), member events with `IsCompetitionPubliclyVisible`; 404 otherwise (organisers too). The series'
  organization is named only when it is public itself (`sqlHomeOrganizationName()`, `GetLeagueStructure`
  `home_organization_public` - the public view drops the name). The visibility constants are used verbatim in
  subqueries of their own, never rewritten by alias.
- **Organisers' preview:** an unpublished league's page (only it - fragment/JSON/embed/live stay 404) renders for
  `LEAGUE_EDIT` via `publicView(…, preview: true)` (never the guest cache), banner + Publish (`return` here) + manage
  link, noindex, `private, no-store`, no live wiring (`LeaguePreviewTest`); published + hidden home stays 404 for all.
- **Cache:** `LeagueSnapshots` (pool `competition_standings_cache`, 60 s) - guests only; key = league generation + each
  member event's `PublicStandingSnapshots::generation()` + the member events public now. Signed-in viewers are rendered
  for them (blocklist, allow list).
- **Live:** `LeagueLiveUpdates::changed()` = new generation, forget the members' standings presence, a deferred public
  `standing.signal` on `/leagues/{id}` (public leagues only). `GetCompetitionStandingsPresence::ofRound()` counts rounds
  of a published league; `CompetitionStandingsLiveUpdates::forRound()` re-reads a league round's presence on a round
  change (else a `roundPublished` cached for 300 s silenced corrections). Event-level presence is untouched
  (`CompetitionDisplayLiveUpdatesTest`).
- **Rendering (J20):** values only through `league_manage/_value.html.twig`; every `LeagueCellStatus` renders; the key
  under each table lists only the marks it shows.
- **Page design "Scoreboard" (2026-12):** head + facts box (`LeaguePublicHead::$season` = `LeagueSeasonFacts`, subqueries
  of the head statement - regular nights of public events only, teams not removed; `DraftCanaryTest`), **choice of a
  division** (README section; `LeagueDivisionChoiceTest`) = `league/_divisions.html.twig`: 2-4 short names (`ShortNames`) the switch, else button + list + arrows, links `?division=`
  over hidden radios (the live swap keeps the chosen one, open `<details>` and scroll - `assets/live_swap_choices.js`); opens with
  the viewer's own (`LeagueOwnDivision`, never in a guest's cached answer); embed = labels in lines, per division `LeaguePublicTableState` (`LeaguePublicTablesBuilder`,
  clock-based): its season's weeks (`LeagueTable::$seasonWeekIds` / `$countedWeekIds`), gaps to the leader, next night,
  "played but not published" notices, the rules in one quiet line (`.lg-rules`: scoring `explain()`, `LeagueCountPolicy::summary()`, a missed week),
  "How scoring works" (`LeagueCountPolicy::describe()` + every `explain()`; **what a missed week does is said only by
  `LeagueRulesInWords::missedWeek()`** - scoring, count and missed-week rule together, never the rule's own `explain()`;
  settings + wizard review too; `LeagueRulesInWordsTest` holds every combination against the calculator), the "Not ranked yet" line
  from `required()` / `minWeeksToRank()` / `ranksOnlyComplete()`. Every team is a row from day one (place only when
  `LeagueRow::$rank` is set); grid with place + team pinned left; phones get one line per team, its
  season a list on a tap (`league/_phone_row.html.twig`, `_league.scss`, also imported by `standing_embed.scss`).
  Calm tables (`calm: true`, `_league-calm.scss`) on our page only, never in the embed. Words: pair/team/player
  by category; weeks that do not count are "dropped" (never "set aside" - organisers read it as "kept for a make-up",
  2026-12-18), "not ranked" (never "no place" - a place is a venue) in every league rules text; who missed a week is
  "a pair" / "a team" / "anyone" by the league's category (`missedWeek(…, RoundCategory)`, keys `….solo|duo|team`);
  with weeks the count says its total ("The best 6 of 7 weeks count", `LeagueCountPolicy::explainSeason()`).
- **Polish (UI2, 2026-12):** every table headed / captioned "Division: …" (one
  division = no choice, the heading shown). **A team's people from day one:** after who played its kept cells, its own
  participants of the league's public events (`LeagueIdentity::teamsOf()`, substitute links name nobody) as the event
  page's participant list may show them - `GetLeagueParticipantEntrants::read(withPeople:)` in the same statement:
  `CompetitionParticipantGoing`, `IsCompetitionPubliclyVisible`, `HiddenPlayers` (a blocked person dropped, not the
  team), private masked via `OfficialEntrantsView::entrant()` (stricter than the event list: organiser's name only);
  guest view = raw setting, no blocklist. Canaries: "Fresh Starters" + `LeagueFixture::addRosterPerson()`.
- **The table part, polished (2026-12-19, README section of that name):** missed = "–", a struck number = a real result only
  (a dropped cell with `roundId` null came from a missed week - no new cell field); "Behind" + total pinned right; > 20 rows
  scroll in their own box; opens at the latest week (`assets/league_grid.js`); phones: a `<details>` per team, no
  grid; "First place after all N" strip only when nothing is ahead (`$allCounted`), never "winner" / "final"; never played in a division (event mode, `played_here` tables only, `LeagueRow::neverPlayed()`) = folded, not counted. **The viewer's rows are tinted by a `<style>` of the
  page keyed on `data-league-players`** (linked people only, masked rows have no id); "You" only in a viewer's own answer (`own`); "My row" = `times/_my_place.html.twig`, above every table with
  their row, the overall one too.
  What a script writes into the table part is copied in `carryChoices()`, else every live signal looks like a change.
  Guards: `LeagueTablePartTest` (`MadeUpLeague`, no database), `LeagueGridScriptTest`.
- **Puzzles this season (2026-12):** per division a block in the table part (`league/_puzzles.html.twig`, page +
  fragment only, `with_puzzles`) - resolver `LeagueDivisionPuzzles`: a night of one division, then results of a
  division sharing the night, the organiser's `league_division_puzzle` choice wins, else "not assigned yet". Hidden
  round puzzles are left out by the event pages' rule for everybody (organiser tab + internal API too). Top 3 teams
  per puzzle (finished, best per team, rank then skip hidden teams, `league.puzzle_top_times`); data = columns of
  `GetLeagueStructure` (no statement more). README "Puzzles per division".
- **No-viewer exemption:** the JSON and embed are the guest view for everybody (no blocklist/allow list) - documented in
  `BlocklistCanaryTest`; the page and fragment apply them.
- **Guards:** `LeaguePublicPagesTest`, `LeaguePagesQueryBudgetTest` (guest cold 4, warm 1), canaries in
  `BlocklistCanaryTest`, `PrivateProfileCanaryTest`, `DraftCanaryTest`.

## Organiser pages + teams (ORG, LINK) - as built
- Routes (all `LEAGUE_EDIT`, noindex, private no-store; cs paths under `/sprava-ligy/…`): `league_list`, `league_new`
  (`?series=` / `?organization=` / `?competition=`), `league_manage` (organiser preview, warnings, publish card with the
  J17 explainer), `league_settings` (generic rules form + home move + delete, the delete `LEAGUE_DELETE`), `league_divisions_groups`,
  `league_weeks` (one form, `LeagueWeeksVersion`, stale save = 409), `league_add_rounds` + `league_add_event`
  ("Add these nights", "Choose for me"), `league_teams` + `league_team_edit` and the teams POSTs.
- **Look** = the organiser pages' shared parts (`docs/features/organizer-pages.md`, `templates/organizer/`, `mng-`
  classes). Head and publishing on every tab = `league_manage/_layout.html.twig` over `league_head()` (one statement).
- **Weeks page** = `LeagueWeekRows` (a night shared by several divisions is ONE row, posted as `divisionIds[]`; `week` =
  moved to that week's index; a refused save marks what differs from the saved season `open`) + `LeagueNights` (state and
  counts only for events the viewer may `COMPETITION_EDIT`, puzzles via `RoundPuzzlesVisibleNow`, `LeagueNightName` = what
  a night's own name says beyond week, day, place and division). One form, saved whole, every input always in the page.
  A night's "Edit" carries its date + start time (`LeagueNightStarts`): checked before the save, written after it by the
  event's own `EditCompetitionRound` (keep every other field; a secret revealed earlier = kept + warning), the week stays.
  A refusal is said at its field (typed text kept; an unreadable time is never emptied in the browser either -
  `keepUnreadableTime()` in `datepicker_locale.js`); "Also move <division>" (`LeagueNightStarts::withPartners`) moves
  the evening's other nights along; a date outside the week / the event's days is said before saving.
- **Settings** tell the rules as sentences (`LeagueRulesInWords`: `choices()` per family, `together()` for the whole; an
  unfinished puzzle too - the penalty per missing piece matters only where times are added up);
  while a choice is changed `league_rules_controller.js` posts the form with the header `X-League-Rules-In-Words` and gets
  the sentences as JSON - nothing is saved. **Divisions and sides**: removing one in use asks first
  (`data-league-divisions-confirm`).
- **The rules form is generic** (J20): `LeagueRuleFamilies` + `LeagueRulesFormType` walk the registries and
  `paramsSchema()`; a validator refusal lands on the field it names (`LeagueRulesFormTest`). No strategy's field - a ranking's
  settings too - carries a rule the browser checks (hidden ones would hold Save back silently): league-divisions.md.
- **Teams page** = `LeagueTeamsOverview` over `organiserView()` (`LeagueView::$identity`, never re-derived): Needs a
  look, Not in the league yet (+ Add all per division, idempotent), Set by hand (`GetLeagueEntryOverrides`, Undo),
  Linked automatically, weeks played. **Partners not linked yet** = `LeagueUnlinkedPartners` (the `partner_not_linked`
  warnings as people, once each): "Link N partners to their teams" + "Link" per person = `LinkLeaguePartners` (through
  `LinkLeagueParticipant`, all or none; refused / of two teams / a pair's third person left out and named); the
  overview has one line with their count. "Add the partner" on the sheet only for pairs with one person. **People are named only from events the viewer may
  `COMPETITION_EDIT`** - `maskLinks()` on the pages, `LeagueTeamRefusals::names()` in refusals and flashes (others
  counted, `league_link.errors.others_elsewhere`). Make-ups move only to an earlier week (`NOT_AN_EARLIER_WEEK`).
- Tab "Puzzles" (`league_puzzles`, `SetLeagueDivisionPuzzles`: pairs listed change, null = automatic) - a switch per division over the select, back to the
  automatic value = automatic again (`league_puzzles_controller.js`); overview warning
  `puzzles_not_assigned` + "Nights" card; "Enter times" (`live_results`) next to a night only when the viewer may
  `COMPETITION_EDIT` its event (overview + weeks page).
- **The first division takes the nights out of their weeks** (`SetLeagueDivisionsHandler`): the page answers with a notice
  (`ManageLeagueWeeksController::NOTICE_FLASH`) "Put the nights back"; while every week is empty the overview and the
  weeks page (a link per event) count the nights that could fill them (`LeagueCandidateRounds::forEmptyWeeks()` - the home's events first, the season's days).
- A team without a division in a league that has them is in no table: named on the overview, teams page and puzzle plan.
- A round counts only when published **and** recorded; a published empty night holds its week (`waiting_for_night`).
- The results desk says what a result that did not finish counts as in the league (`LeagueUnfinishedTimes`: `scoreOf()` +
  `weekValue()` for 1 and 2 missing, the script extends the line - never a formula of its own; results-desk.md).

## Puzzle plan (2026-12) - as built
- Organiser tab "Puzzle plan" (`league_puzzle_plan`, `docs/features/leagues/puzzle-plan.md`): sets with copies
  (`league_puzzle_set_item`, one for the league or one per division), team + night → puzzle (`league_planned_puzzle`).
  `LeaguePuzzlePlanner` is pure and seeded, never makes a conflict; a hand-made one is saved, marked, listed. Copies count
  per night (event + place + start), a result is a fact, a missed night keeps its puzzle and uses no copy.
- One night's puzzles on others: `PuzzleCopyNights` = who may take them, `RoundPuzzleSet` = what goes along (puzzle-plan.md).
- **Who sees the plan** (`league.plan_visibility`, default organisers only; `LeaguePlanVisibility`): when opened, a
  signed-in player linked to a team (no substitute; not by only picking a name from the list, `isConfirmed()`) sees **their own team's one puzzle** in "Your puzzle" on the league's
  page - from the night's start, or before it. One rule for the block and the organiser's "what teams see now" line:
  `TeamPuzzlesNow`. The block sits **outside** the table part (guests' `LeagueSnapshots`, fragment) and makes the answer
  `private, no-store`; never in the fragment, JSON, embed, live push or API v1, not even that there is a plan. Secret
  puzzles, non-public events and leagues: nothing. No people named. Canaries + `LeagueYourPuzzleTest`.
- **Confirm a picked name**: the card lists teams whose only linked players picked their own names (`LeagueNamesToConfirm`),
  the Teams page has the same "Confirm": `ConfirmParticipantLinks` makes the link the organiser's. Only people of events the
  viewer may edit are named, others counted; forms carry `ParticipantToConfirm::formValue()`, never a player id.
- In the organiser's plan a secret puzzle is its letter; templates and JSON write `LeaguePuzzlePlanPuzzle::$key`, never `$id`.
- Print: sheets per night, the season, or **cards for the boxes** (`?part=cards`, 8 to a US Letter / A4 sheet by language +
  switch, by puzzle or team); a night's date on paper only through `puzzle_plan/_night_day.html.twig`.
- Entry surfaces get `plannedPuzzles` ("pick 1" rounds, `PlannedRoundPuzzles`, absent when none) and only **start** from it
  (`assets/planned_puzzles.js`): saved record > draft > proposal > planned; never saved without a result, never "replaced".
  On a make-up night = the puzzle the team missed that week (`MissedNightPuzzles`, per team, nothing when unsure).
- "Add the puzzles to the nights" goes through the round-puzzle messages, all nights or none, never a secret - nor one a
  night nearby hides on its own pages only (`GetPuzzlesKeptByRelatedRounds`).
- Merging puzzles or teams moves the plan (`ApprovePuzzleMergeRequestHandler`, its revert, `MergeLeagueEntrantsHandler`).

## Roster import (ROSTER) - as built
- Ticketing exports joined on the order number: tickets export or orders export + the questionnaire (`RosterJoin`,
  pure); one class per export shape in `src/Services/ParticipantImport/Roster/Format/`; `RosterField` is the column
  whitelist (phone, address, payment, check-in never read). A single file goes the roster way only when
  `recognisedAlone()`; otherwise today's participant import path, unchanged. A participant list (`ParticipantListFormat`:
  League = ticket type, captain, e-mail, team name; no order #) is a roster alone - ticket `list-<hash of e-mail, else
  captain name, + League>` (`RosterJoin::listTicket()`), so a re-import updates.
- League: `league_roster_import` → preview (`LeagueRosterPlanner`, choices per team / ticket type / bulk) → confirm
  (`ImportLeagueRoster`: league lock first, then every venue's participants lock - the one lock order league → events;
  never dispatch a league message under an event lock). Teams are matched by ticket (`UpsertLeagueEntrants`); no link
  rows are written - the ticket links. Preview tokens are scoped to the league (`ParticipantImportStash::leagueScope`).
- Late sign-ups (planner, with the clock - never in `LeagueRosterEvent::roundsOf()`): a first import (no team yet)
  enters every night; once the league has teams nobody is added to a night that is over (a result recorded or its
  start past) - a new team "Joins from Week N", a known team keeps the nights it is in, none left = added to the league at no night (`joinsNoNight`, no participant
  at the venue - the organiser adds nights on the weeks page).

## Internal API + API v1 (API) - as built
- Internal: every organiser action over the league messages with `actingPlayerId` null (`.claude/rules/internal-api.md`
  "Leagues"); refusals → `LeagueApiRefusal` codes; rules prechecked in `LeagueRulesInput`.
- v1: `GET /api/v1/leagues` + `/{id}` = `publicView()` for the token's player (blocklist + allow list like the rest of
  v1), typed DTO whitelist, values raw + `*_text` (`LeagueValueText`) - `.claude/rules/api.md` "Leagues".

## Wizard (WIZ) - as built
- "A league" card in the event wizard → `src/Controller/LeagueWizard/` steps in the organiser's words; composites
  (`StartLeagueWizard`, `SetUpLeagueWizardPlaces`, `SetUpLeagueWizardPuzzles`, `PublishLeagueWizard`) take
  `LeagueLock` first; places as sides = ONE event for all places (J16), else one event per place (J5); each place has
  its own time zone; only events the player may `COMPETITION_EDIT` are touched. Record: creation-wizard.md "A league".
- Nights carry `league_week_round.place` + `league_group_id` (the wizard sets both; the weeks page and the internal
  API edit them). ROSTER treats each place of an event as a venue of its own (choice key `"<event id>|<place>"`, its
  nights only, the place's side as the default side; make-ups and nights without a place are no venue; a re-import
  keeps a team at the place it is entered at); the reader exposes `place` / `sideId` on `LeagueViewRound`. One place
  name normaliser (`LeaguePlaceName`, compared case/space-insensitively); the weeks page picks a night's place from a
  dropdown and its "Places" card renames a place for all its nights and in their titles (a title segment between
  " - " that is exactly the old name, `EditCompetitionRound` with every other field kept, events the player may edit,
  fail-open); a night without a place in an event holding places is a warning. The places step's text follows
  "sides" (one shared event / an event each); the time zone list puts the answered country's zones first and drops a
  zone of another country (the country's one zone, else empty). The overview says "not public yet" once per event
  with its count of nights (grouped in `league_manage/manage.html.twig`; the reader still emits one per night).

- Look (2026-12-17): the event wizard's frame and parts (`docs/features/organizer-pages.md` "Wizards"); the order and the
  words of the places step's fields are in a guide organisers have - never move or rename one.
- Puzzles step: what the nights hold is read as sets (`LeagueWizardPuzzleGroup`), a save only adds, and takes out only what
  the page listed and was unticked; nights that differ stay ("keep"); a night's secret puzzle stays on it. The home series
  of an unpublished league never opens the series' dates step (`EventWizardSeriesAccess::unfinishedLeague()`).
- **A night whose day is not known yet** (README section of that name): `competition_round.day_known = false`, start =
  the week's first day at the place's time; everything clock-driven reads `RoundDay` latest start (+144 h), dates show
  "Week of …" (`week_of()`, `RoundWeekOf`) - never the stored day as the night's day; weeks page "Set the day"; wizard
  choice "Varies" (`DAY_CHANGES` = 8, appended last, never a weekday; short for 375 px). Day box = the week's range,
  dashed. "Same day for … too" moves the other unknown-day division of the evening. Guard: `LeagueNightDayNotKnownTest`.
- Places step (2026-12-16, creation-wizard.md "Season, sides and start times"): skipped weeks and week numbers come from
  `LeagueWizardSeason::calendar()` only; the awards night = a last week with `counts = false` and no nights (no column of
  its own), so anything counting weeks counts the counting ones; typed times through `TypedClockTime` + its JS twin.
- "How many of the N nights count?" (scoring step) and the settings' "Which weeks count" row name the N nights:
  `LeagueCountingWeekDays` = the first regular night of each counting week (no awards night, no skipped week; a week
  without a night = its first day; none when a counting week has no day); places on different weekdays = "in the weeks
  of"; a whole week between two = "(no puzzling in the week of 8 Feb)". One sentence for both pages:
  `league_wizard/_counting_nights.html.twig`. **An event per place says so** (`EventLeaguePlacesNotes`, Twig
  `event_league_places()`, Overview + Details tab, and "For <place> only" under Location, Logo and Registration URL):
  "These are the <place> nights of <league>", other events linked only with `COMPETITION_EDIT` (else counted), the
  league with `LEAGUE_EDIT`; nothing when the event holds every place or its nights have no place (`LeagueWizardTest`).
  Every other event and a series lead to the league and its table (`event_leagues()`, `LEAGUE_MANAGE`): organizer-pages.md.

## The way to a league (2026-12-16)
- Public page: "Manage this league" for `LEAGUE_EDIT` only, outside the guest cache. "Your leagues" in the events header
  and on "Manage events"; one menu entry "Manage events" for players managing a league or an organization
  (`ViewerOrganizing`, Twig `viewer_organizing`, remembered in the session - the menu must not query on every page).
- "Enter times" carries `?return=` + `?return_title=`; the live entry's back arrow keeps it when the round is switched
  (README "The way to your leagues", `LeagueWayBackLinksTest`).

## Hardening (H) - checks that stay
- Translations: every `league*` key in 6 locales with the same placeholders; words per `.claude/rules/translations.md`.
- Canaries cover page, fragment, JSON, embed, API v1, sitemap and links (draft series/organization/unapproved
  organization home, draft member event, unpublished league, blocklist, private profiles).
- A team with 0 weeks played is a row without a place on the public page (from day one); the organiser templates name
  it in a muted "Not played yet" group (`LeagueRow::$played`); JSON/API keep the row.
- Long team names wrap everywhere (`text-break`; selects `mw-100`); the embed styles its own parts for `?theme=dark`
  inline (the shared `standing_embed.scss` dark title/podium contrast is a TODO).

## A ranking over time (part K, 2026-12-17) - as built
- Design + as built: `docs/features/leagues/ranking.md` (venue-parts.md §8). `league.kind` = `season` (default) /
  `rolling`; a ranking keeps lines of points (`league_ranking_point`, people `league_ranking_person`), its own pure
  calculator (`RankingCalculator`), rule book (`RankingRuleBook`: field-comparing scorings + "We give the points",
  periods, best N + minimum), reader (`RankingReader`, one table statement) and pages (`ranking_*` routes,
  `templates/league_ranking/` organiser, `templates/league/ranking/` public, `rk-` classes).
- **`LeagueKindGuard` is the one place deciding the kind** of every league message and route (season / ranking / both);
  a new league message or route goes into one of its lists or `LeagueKindGuardTest` fails. Never filter seasons out of a
  season reader by hand elsewhere; the season readers that list leagues say `l.kind = 'season'` (API v1, internal API).
- Lines are written only by `RankingRounds` (`RecalculateRanking`, `RecalculateRankingRound`, async, `LeagueLock`):
  triggers = `CountRankingsWhenRoundResultsPublished` + `RankingsFollowingResults` (from `CompetitionDisplayLiveUpdates`,
  gated by a cached "any rankings"), nightly `myspeedpuzzling:recalculate-rankings`.
- **Repairs hold** (ranking.md): `RankingSettlement` (pure) is the one place giving lines to people - `RankingPeople`
  writes it, `RankingDryRun` previews it. A list brought again is compared (`RankingListComparison`), never deleted and
  rebuilt; people keep their ids; every answer is remembered for all lines of everybody involved (`RankingAnswers`).
  Guard: `RankingRepairsTest` (every repair, then the same file, a corrected one, the nightly check).
- **Who is who** (`RankingWhoIsWho`, pure): account (wins over an earlier answer - the rest is asked, never an exception;
  one account = one person in one write) > answer > the same name twice in one event = two people and a shared name >
  contradicting evidence waits > agreeing evidence joins > a full name alone joins "by name", a first name alone never,
  names in another order are asked. Waiting lines count for nobody. E-mails/tickets compared, never stored or shown.
- **One event from two sources** (`RankingDoubles`, `league_ranking_event_pair`): only the same words + numbers on the same
  day count once before an answer (results > the list brought later, by its UUIDv7 id); a similar name, a day apart or the
  same people at another name = both count and asked; a number or "final"/"semi"/"round" only one has = another event.
  An answer is for the whole event: the side that does not count counts for nobody, also those only it has (`out:*`
  double keys). Answers move with an event put right in a list. A person's public name is set only by a public source. **What counts as one event**
  (`RankingEventCounts`): preset once with the best round - a "once" = the event + the round's puzzles (`sqlCountKey()`,
  2026-12-20: each solo round with its own puzzle set counts, the same set once, no set = adds none) -, or every round (words say "results").
- Never one bound parameter per entry (65,535): select by league or pass one JSON parameter (`GetPlayerIdsOfCodes`).
- Public: rows at every width, a person's lines in a lazy frame addressed by the ranking person's id (never a player id),
  private = the recorded name without link/code/id, blocked = left out for the viewer (lines 404), drafts never counted
  (`GetRankingRounds::sqlInRanking()` on every read). Imported names are public list by list (`league_ranking_import.names_public_at`).
