# Leagues - status

The record of the delivery ([README.md](README.md) is the design). One lane per package; each lane updates its own row
when it lands.

| Lane | What | State | Notes |
|---|---|---|---|
| S1 | Count the best N on event standings + standings over the internal API | on main (#565) | `competition_standing.count_best`, `Value\CountBest` |
| F | Foundation: schema, values, write model, contract, fixtures | merged into `leagues` | one generated migration (`Version20261204030259`) |
| CORE | League reader + calculator + organiser preview data | merged into `leagues` | calculator, 18 built-in strategies, `LeagueReader` from the database, `LeaguePublicJson` |
| ORG | Organiser pages: settings, divisions + sides, weeks, publish, "Add these nights" | merged into `leagues` | also the teams page under LINK's names (`LeagueTeams*Controller`, `teams*.html.twig`, `league_link.*`) |
| ROSTER | Roster import (ticketing exports joined on the order number) | merged into `leagues` | [roster-import.md](roster-import.md) |
| PUB | Public page, table fragment, JSON, embed, live signal, links, sitemap, canaries | merged into `leagues` | live JS walked in H |
| LINK | Teams and links page | merged into `leagues` | extends ORG's teams page: needs a look, set by hand + Undo, linked automatically, weeks played, partner not linked yet, add all per division |
| API | Internal API for leagues + public API v1 `leagues` | merged into `leagues` | 34 internal endpoints, v1 `leagues`, openapi |
| WIZ | The wizard's league path | merged into `leagues` | "A league" card → 6 steps in the organiser's words, composites over existing messages; nights carry place + side (ROSTER per place; place review fixed on `lg/wiz2`: one `LeaguePlaceName`, rename per place, no venue from make-ups or unplaced nights); walked in H |
| H | Hardening: docs, translations parity, canaries, browser walk, review | built (branch `lg/h`) | see "Hardening" below |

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
- The contract (`LeagueCalculator`, `LeagueReader`, `LeagueLiveUpdates`, DTOs in `src/Results/League/`) shipped as
  stubs here; CORE and PUB filled them with the signatures kept.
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
- Open (docs/TODO.md "Leagues"): event delete warnings do not mention leagues.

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
  `best_week`, `most_week_wins`, `latest_week`, `countback` (played weeks' values, dropped too, compared one by one from the best,
  more played weeks first when one list runs out; a missed week's value never in it; 2026-12-19), `median_time` (lower median of the finished solving times; 2026-12-19),
  `fewest_weeks` (fewer weeks played first; 2026-12-19); sides `avg_top_k`, `weeks_won`, `points_sum`; awards `vs_expected`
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
  stored links with "Not this team", "Not in the league yet" with "Add as new teams" and "Counts for team …", all from
  `LeagueReader::organiserView()`; LINK added the rest (below).
- Review fixes (review-org.md): "Not this team" refuses a participant of an event the league does not hold
  (`UnlinkLeagueParticipantHandler`, as the link handler); a refused home move says the rest is saved; a refused weeks
  save keeps what was typed; the publish card says when the home is not public (`LeagueHome::$publiclyVisible`); the
  weeks page offers only nights within 8 weeks of the league's own (or of now). Deleting a league is owner-only like
  deleting its home (Jan 2026-12-04): `LeagueEditVoter::LEAGUE_DELETE` = admins + the home's owner.

## Teams and links (LINK) - as built

- `LeagueTeamsOverview` (+ `Results\LeagueManage\LeagueTeamsPage`) adds to `LeagueReader::organiserView()` on the teams
  page: "Needs a look" (conflict, wrong division, played twice, removed team from CORE's warnings; a conflict / wrong
  division names its entry and offers "Counts for team …"; make-up results to place - only those that make up for
  nothing yet (counted nowhere, or next to another result of their week), showing where they count now, their team
  preselected, with "Counts for week …"), "Set by hand" (`GetLeagueEntryOverrides` - every `league_entry_link` with
  Undo = `LinkLeagueEntry` `clear`, a make-up's week changeable), "Linked automatically" per team (derived through
  the view's `LeagueIdentity::teamsOf()` - `LeagueView::$identity`, organiser only, never read twice or
  re-implemented - minus the stored links; "by the ticket …" / "the same MySpeedPuzzling player"; "Not this team"
  stores a refusal), weeks played (`LeagueRow::$played`), the partners not linked yet (from `partner_not_linked`, once
  per person, with "Link" and "Link N partners to their teams" - `LinkLeaguePartners`, 2026-12-17; the link to the
  event's participants sheet - J18 - only for pairs with one person), and "Add all N as new teams" per division (the night's division
  preselected; one team per group of entries with the same people or the same name, carrying every entry of the
  group - `LeagueEntrantFromEntry::$alsoEntries`; nameless entries never). The team select lists only the night's
  divisions' teams.
- `AddLeagueEntrantsFromEntriesHandler`: an item links the people of all its entries to the one new team (a team row
  without people gets an override); idempotent - an item whose people all play for a team of its division already
  (and no row waits for an override) adds nothing, so a double click never makes a second team.
- Privacy: people are named only from events the viewer may COMPETITION_EDIT (`GetLeagueLinkParticipants` is asked
  for those events only); a stored link of another organiser's participant is masked by one rule,
  `LeagueTeamsOverview::maskLinks()`, on the teams page and the team page.
- Make-ups per (round, division) mapping, as the reader decides (`LeagueViewRound::$makeUpDivisionIds`):
  `LinkLeagueEntryHandler` takes a week only for an entry of a make-up night of the team's division
  (`LeagueLinkRefused::NOT_A_MAKE_UP`) and only an earlier week than the night's own (`NOT_AN_EARLIER_WEEK`, J15),
  both 422; the forms offer just those weeks, and "makes up for" only on a make-up night.
- No empty sides: `LeagueSideScores::present()` keeps only the sides with a team in the division, so no side rule
  (`sum_top_equal`, `avg_top_k`, `weeks_won`, `points_sum`) lists a side of another division.
- A round counts (publicly and for the organiser's week completeness) only when `published && recorded`
  (`LeagueReader`, README "Scoring" 2): a published night without results holds its week publicly; the organiser
  sees it `waiting_for_night`, its teams' cells `waiting` (styled, hourglass), and a "published but has no results -
  the week waits for it; switch off Counts for this week if nobody played" note.
- No player-facing part: the plan's LINK package has none.
- Tests: `LeagueTeamsLinkSectionsTest` (incl. grouped add-all sent twice, the privacy of the new sections with venue B
  in another organiser's hands), `ManageLeagueWaitingNightTest`, `LeagueEntryHandlersTest` (make-up week, division,
  earlier week, grouped + idempotent), `LeagueReaderTest` (published empty night), `LeagueTeamsPageBudgetTest` (8
  statements).
## Roster import (ROSTER) - as built

- The record is [roster-import.md](roster-import.md): the export registry (tickets export, orders export,
  questionnaire - one class each), the pure `RosterJoin`, the column whitelist (`RosterField`), the stash, the event
  path (the participants sheet's import) and the league path (`league_roster_import` → preview → choices → confirm,
  `ImportLeagueRoster` under the league lock, then every venue's participants lock).
- Decision ROSTER #1: a single file goes the roster way only when it is a tickets or orders export beyond doubt
  (`recognisedAlone()`); every other single file keeps today's participant import path exactly.
- Changed outside its new files (BC-checked): `ColumnMapping`, `ParticipantImportRowData`, `ParticipantImportPlanner`,
  `ParticipantImportStash` (`leagueScope()`, `keepRoster()`), `ParticipantFileReader`, the import controllers +
  preview template, `participant-import-preview.md` "As built: ticketing roster".

## Internal API + API v1 (API) - as built

- Internal API `/internal-api/leagues/*` (34 endpoints): everything the organiser pages do, through the same messages
  with `actingPlayerId` null; refusals → `LeagueApiRefusal` codes (every one tested in `LeaguesInternalApiTest`); rules
  prechecked by `LeagueRulesInput`; the roster upload/preview/choices/confirm over `LeagueRosterApi`; `GET …/standings`
  = the organiser view (`LeagueOrganiserJson`). Docs: `docs/features/internal-api.md` "Leagues", openapi.
- Public API v1 `GET /api/v1/leagues` (`GetApiLeagueList`, one statement) + `/api/v1/leagues/{id}`: the public view for
  the token's player (blocklist + allow list like the rest of v1 - review decision B1), typed DTO whitelist, values raw
  in the table's `format` + `*_text` (`LeagueValueText`). Docs: `docs/features/api/README.md` "Leagues"; "For
  developers" endpoints table.
- Guards: `LeaguesInternalApiTest`, `LeaguesApiV1Test`, canaries (Blocklist, PrivateProfile, Draft) for v1.

## Public league (PUB) - as built

- **Surfaces** (`src/Controller/Leagues/`): `league_detail` (cs `/ligy/{slug}`, en `/en/leagues/{slug}`, es `/es/ligas`, ja `/ja/リーグ`, fr `/fr/ligues`, de `/de/ligen`; crumb Events → the home), `league_table` fragment (`/{_locale}/league-table/{id}`, the `standing-table` frame, noindex), `public_league_state` JSON (`/api/leagues/{id}`: `LeaguePublicJson` + `league.url` in `?locale=` + `generatedAtMs`; ETag/304, CORS `*`, 404 `{"error":"not_found"}`) and `league_embed` (`/embed/league/{id}/{_locale}`, `?theme=dark`, `frame-ancestors *`). JSON and embed are on the stateless firewall.
- **Visibility**: `GetLeaguePublicHead` (1 statement, every request, never cached): the league, its home with `IsSeriesPubliclyVisible` / `IsOrganizationPubliclyVisible`, its member events with `IsCompetitionPubliclyVisible`, and whether a week counts publicly (`sqlHasCountedWeek()` - the page's robots rule and the sitemap share it). 404 unless published and the home public (organisers too - they have the preview).
- **Rendering**: `templates/league/_tables.html.twig` (+ `_cell`): rules line from each strategy's `explain()` (`LeaguePublicTablesBuilder`), a division pill nav of anchors, provisional/final badge (Q24), every `LeagueCellStatus` (dropped struck through, `*` substitute, `↺` make-up), week columns from lg and a compact week line below, sides with each side's top 3 (J16), award lines, legend. Values through ORG's `league_manage/_value.html.twig` (`LeagueValueFormat` only, J20). Profile links only where the reader says `linkProfile` (`LeagueViewPerson::playerId`, a CORE file change).
- **Cache + live**: `LeagueSnapshots` (pool `competition_standings_cache`, 60 s) caches guests' table HTML, embed and JSON under league generation + each member event's standings generation + the member events public now; signed-in viewers are rendered for them. `LeagueLiveUpdates::changed()` = new generation, forget the member events' standings presence, one deferred public Mercure `standing.signal` on `/leagues/{id}`. `GetCompetitionStandingsPresence::ofRound()` counts rounds of a published league (event-level presence untouched - `CompetitionDisplayLiveUpdatesTest`), so round results bump the member event's generation; the rest heals in 60 s. The page listens to the league topic + its public events' `/competition-standings/{id}` topics (`assets/standing_live.js` splits a space-separated topic list).
- **Links**: event/edition, series and organization pages list the public leagues (`GetLeaguePublicHead::sqlPublicLeaguesJson()`, +0 statements; `templates/league/_links.html.twig`). Sitemap: `league_detail` for leagues with a counted week.
- **Budgets** (`LeaguePagesQueryBudgetTest`): guest cold 4 (head + 3 reader), warm 1 on page / fragment / JSON / embed; signed in: page 8, fragment 6.
- **Guards**: `LeaguePublicPagesTest`; canaries in `BlocklistCanaryTest` (page + fragment + API v1 - the token's player is the viewer; JSON / embed a documented no-viewer exemption), `PrivateProfileCanaryTest`, `DraftCanaryTest` (draft home, unpublished league, draft member event also after caching, sitemap). Native: `league_embed` is external and sessionless.
- **Deviations from the plan:** divisions are stacked sections with a pill nav of anchors (`target="_self"` - the embed
  has `<base target="_blank">` and no JS), not tabs. `provisional`, `weeksCounted`, `weeksCounting` are per table in the
  JSON (divisions), not under `league` - package API copies `LeaguePublicJson`'s shape.
- **Review fixes (2026-12-04):** no organization name of a draft/unapproved organization; legend only for what is shown;
  league round presence re-read on a round change; no signal for a league that is not public; explicit visibility SQL.
  Open: `LeagueSnapshots::key()` reads one member generation per event (fine for one series; a league over dozens of
  one-night events would want a batched read in `PublicStandingSnapshots`).

## League wizard (WIZ) - as built
- Record: `docs/features/competitions-management/creation-wizard.md` "A league". Entry card `EventWizardEntryChoice::League`
  → `EventWizardPath::League` (no event wizard steps) → `league_wizard_basics`; steps `LeagueWizardStep`
  (`src/Controller/LeagueWizard/`, `templates/league_wizard/`), state read from the league (`GetLeagueWizardState`).
- Composites (all `LeagueLock::key` first, in `SerializedByLockMessagesTest`): `StartLeagueWizard` (draft series +
  `CreateLeague`), `SetUpLeagueWizardPlaces` (J16: places as sides = ONE draft event holding every place's nights,
  named by place; no sides = one draft event per place, J5; a night per week per place per division in the place's own
  zone; divisions, sides, weeks - a no-op once the league has weeks; planned by `LeagueWizardPlacesPlanner` and previewed
  before it is sent), `SetUpLeagueWizardPuzzles` (also each event's `CompetitionParticipantsLock`;
  weekly puzzle or a pool as "pick 1"), `PublishLeagueWizard` (draft home series, the league's draft events, the league).
  Handlers reset `GetCompetitionPermissions` after creating a series / events so the league messages see the new rights.
- Review fixes (review-wiz.md): every place has a time zone (multi-zone countries must choose), clock-change start times
  are a 422; only events the player may COMPETITION_EDIT are read, changed or published (others masked, "managed by
  someone else"); truthful publish message; typed puzzles idempotent; one up-front row lock for all nights' rounds;
  solo/pair leagues say players/pairs.
- #9 + the shared-weekday risk (orchestrator decision): `league_week_round.place` + `league_group_id` (migration
  `Version20261204073508`). The wizard sets both on every night; the weeks page and the internal API show and edit them
  (the API keeps them when a client leaves them out); ROSTER treats each place of an event as a venue of its own (its
  nights only, the place's side as default); the reader exposes `place` / `sideId` on `LeagueViewRound` (organiser
  JSON). The public page lists no nights, so it shows no place yet.
- Deviations from plan v2: the time
  limit is asked with the nights (stored on each night), the penalty per piece with the scoring; make-up nights and the
  awards night (J17) are explained, not created; "Bring your teams" only links ROSTER's import and the teams page.

## Hardening (H) - as built

- Docs: README as built (built-in strategies per family, surfaces, J8/J9/J17/J18), this file, `leagues.md` final with
  globs for every league file (checked by script against the diff), CLAUDE.md row, `docs/TODO.md` "Leagues",
  `.claude/rules/translations.md` league words.
- Translations: every key the delivery added (league blocks + `series.flash.has_leagues`,
  `competition.participants.import.add_partner_on_sheet`, `organization.flash.not_empty`) in 6 locales with the same
  placeholders; no forbidden word in English; plurals by `PluralMessagesTest`.
- Canaries: + `DraftCanaryTest::testTheLeagueOfADraftOrUnapprovedOrganizationHomeIsNotThere` (an organization home,
  public / draft / pending - page, fragment, JSON, embed, API v1 detail + list). `SeriesEditionResolverTest`: two venue
  editions with the same puzzle on one night stay series-level (plan #38).
- Independent review (public leaks, privacy, Turbo, worker mode, authorization): one finding fixed - the two-teams
  refusal and the divisions flash named people of events the organiser does not manage; now counted
  (`LeagueTeamRefusals::names()`, `LeagueTeamsLinkSectionsTest`).
- Browser walk (own container + Mercure hub, Selenium Chrome, 390 px and 1280 px, en/cs/de/ja; screenshots outside the
  repo): organiser pages, teams page (Needs a look, Add as new team), settings with an out-of-range param (422 on the
  field), divisions + weeks saves, add nights, roster import with the tickets export + questionnaire (xlsx) and the
  orders export + questionnaire (csv, known and new orders), the public page, fragment, JSON, embed light + dark, and
  live updates (`assets/standing_live.js`: a league write and a member event's standings signal both refetch the
  table without a reload). Fixed: Czech roster paths (`/sprava-ligy/{id}/soupiska…`), long team names wrapping
  (public table, side top lists, teams page, roster preview), selects widened by long names on a phone, the embed's
  division nav (a bulleted list without the site CSS), dark embed contrast of the league's headings/sides/podium
  (inline in the league embed), the compact week line listing weeks not played yet.
- After the walk (orchestrator's list): a roster re-import enters a late sign-up only into nights not over (no result
  recorded and start not past - `LeagueRosterPlanner` with the clock, `GetLeagueRosterTargets` `recorded` +
  `roundsOfTicket`; a known team keeps the nights it is in; none left = added to the league at no night, "Joins no night yet" (lg/h2); first import unchanged),
  the preview says "Joins from Week N" and "the name from the file replaces …" for a participant renamed by ticket;
  a team with 0 weeks played is listed in a muted "Not played yet" group under the table (public + organiser
  templates, `LeagueRow::$played`). Tickets keep their trimmed + lower-cased spelling: the unique index
  (`league_id`, `external_id`) would have to become a functional `lower()` index - a schema change, left in TODO.
- Wizard walk (after the WIZ merge; 390 px + 1280 px, en + cs): the organiser's shape (3 places, two sides, Mon + Tue,
  6 weeks, a pool of puzzles) from basics to publish, a solo one-place weekly league, the weeks page's place / side
  fields (save + revert), the roster import into places (a place named in the ticket title is picked, two places on
  the same Monday are asked, a re-import finds each team at its place). Fixed: the review counted a night per day per
  event, so two places on one evening were one night (now a day at a place, `LeagueWizardNightState::$place`); the
  roster preview repeated "only 1 of 2 people" for every night of a captain-only team (dropped - the row says
  "partner later"; other teams hear it once) and the venue card listed the one-person pairs once per night (left to
  the "only their captain so far" count).
- Polish (lg/h2): the places step's text says all places share one event when sides are on; the time zone list puts
  the answered country's zones first and drops a zone filled in for another country (US → asked again, nothing
  chosen; a one-zone country gets its zone); renaming a place in the weeks page's "Places" card renames it in the
  nights' titles too (only a " - " segment that is exactly the old name, through `EditCompetitionRound`, fail-open);
  the overview's "not public yet" is one line per event with its count of nights; a late sign-up with every night at
  its venue over is added to the league at no night ("Joins no night yet - add nights on the weeks page") instead of
  being refused.

## Puzzles per division (2026-12) - as built

- "Puzzles this season" per division on the public page and fragment (`templates/league/_puzzles.html.twig`, inside
  `_tables.html.twig` behind `with_puzzles` - the embed leaves it out), with the 3 fastest teams per puzzle (switch
  `league.puzzle_top_times`, default on). Resolver `LeagueDivisionPuzzles` (pure), entity `LeagueDivisionPuzzle`
  (migration `Version20261208223158`), message `SetLeagueDivisionPuzzles`, read as columns of `GetLeagueStructure`
  (statement budgets unchanged: `LeagueReaderTest`, `LeaguePagesQueryBudgetTest`); guest cache key `v2`.
- Organiser tab "Puzzles" (`league_puzzles`, `/en/manage-league/{id}/puzzles`, cs `/sprava-ligy/{id}/puzzle`): a
  select per division and puzzle (Automatic / Shown / Not shown, under an Automatic one a muted "Shown now" / "Not shown
  now" / "Not assigned yet"; on phones one block per puzzle with a line per division), the top-times
  switch, one Save (303 / 422, CSRF). Overview: warning `puzzles_not_assigned` + a "Nights" card.
- "Enter times" (`live_results`, `data-turbo="false"`) next to each night the viewer may `COMPETITION_EDIT` - the
  overview's "Nights" card (one line per night per week, a shared night once with the divisions its name does not
  already say) and the weeks page (a row per division, the link once per night).
- Public cards: on phones one per row laid out sideways (picture left, the fastest teams full width below), 4 per row
  from md, 5 from xl; pieces · brand as every puzzle line of the site (`_pieces_brand.html.twig`), the Puzzles tab too.
- Internal API `GET|PUT /internal-api/leagues/{id}/puzzles`.
- A merged puzzle's choice is deleted with it (cascade, `PuzzleMergeForeignKeyCoverageTest`), not moved to the survivor.
- Tests: `LeagueDivisionPuzzlesTest`, `SetLeagueDivisionPuzzlesHandlerTest`, `LeaguePuzzlesPagesTest`,
  `LeaguePuzzlesInternalApiTest`; canaries in `BlocklistCanaryTest`, `PrivateProfileCanaryTest`, `DraftCanaryTest`.

## Puzzle plan (2026-12) - as built

- Who works on which puzzle on which night ([puzzle-plan.md](puzzle-plan.md)): tab "Puzzle plan" (`league_puzzle_plan`, cs
  `/sprava-ligy/{id}/plan-puzzli`), sets with copies, `LeaguePuzzlePlanner`, print, "Add the puzzles to the nights", the planned
  puzzle already chosen in the live entry, the results desk and the participants sheet, internal API. Migration
  `Version20261216221425` (two tables).
- Tests: `LeaguePuzzlePlannerTest`, `LeaguePuzzlePlanHandlersTest`, `LeaguePuzzlePlanPagesTest`,
  `PlannedPuzzlesInEntryTest`, `LeaguePuzzlePlanInternalApiTest`, `tests/participants-sheet-round/puzzles.mjs`.
- Walked in Chrome (1280 px and 375 px, made-up leagues). Left: `docs/TODO.md` "Leagues".
- "Who sees the plan" (2026-12-17): organisers only (default), a team's own puzzle from its night's start, or before it -
  "Your puzzle" on the league's page (puzzle-plan.md "Who sees the plan"). Migration `Version20261217074649`. Players who only
  picked their own names are confirmed there or on the Teams page ("Confirming a picked name").

## An organiser sets it up alone (2026-12-16) - as built

- Wizard's places step: weeks without puzzling, an awards night with its own date, sides asked first in plain words,
  start times as typed, the answered country on the events - creation-wizard.md "Season, sides and start times".
- `LeagueReader` leaves out a week that neither counts nor has a night, so the awards night adds no empty column to the
  tables, JSON, embed or API v1 (`LeagueAwardsNightTest`).
- Ways back to a league (Manage on the public page, "Your leagues", "Manage events", "Enter times" returning) - README
  "The way to your leagues".
- Left: the public page does not show the awards night's date (docs/TODO.md).
