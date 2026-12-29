---
paths:
  - "src/Services/Leagues/LeagueWords.php"
  - "src/Services/Leagues/LeagueParts.php"
  - "src/Services/Leagues/Rules/Everybody/*.php"
  - "templates/league/_parts.html.twig"
  - "docs/features/leagues/side-tables.md"
  - "src/Twig/LeagueWordsTwigExtension.php"
  - "src/Services/Leagues/LeagueEventDivisionMapping.php"
  - "src/Services/Leagues/LeagueDivisionsFromSwitch.php"
  - "src/Services/Leagues/LeagueNightPlacement.php"
  - "src/Services/Leagues/LeagueCalculator.php"
  - "src/Services/Leagues/LeagueReader.php"
  - "src/Services/Leagues/LeagueDivisionLinks.php"
  - "src/Entity/LeagueDivision*.php"
  - "src/Message/SetLeagueDivision*.php"
  - "src/Message/SetLeagueEventDivisions.php"
  - "src/MessageHandler/SetLeagueDivision*.php"
  - "src/MessageHandler/SetLeagueEventDivisionsHandler.php"
  - "src/MessageHandler/AddRoundsToLeagueHandler.php"
  - "src/Controller/Leagues/ManageLeagueDivisionsController.php"
  - "src/Controller/Leagues/ManageLeagueAddNightsController.php"
  - "templates/league_manage/divisions.html.twig"
  - "templates/league_manage/add_nights.html.twig"
  - "templates/league/_cell.html.twig"
  - "templates/league/_division_mark.html.twig"
  - "docs/features/leagues/moving-divisions.md"
  - "tests/Services/Leagues/LeagueCalculatorEventDivisionsTest.php"
  - "tests/MessageHandler/Leagues/LeagueDivisionsFromEventHandlersTest.php"
  - "src/Services/Leagues/Rules/LeaguePointsByPlace.php"
  - "src/Services/Leagues/Rules/Scoring/PointsTableScoring.php"
  - "src/Results/League/LeaguePointsTable.php"
  - "src/FormType/LeagueRulesFormType.php"
  - "src/FormData/LeagueRulesFormData.php"
  - "assets/controllers/league_points_controller.js"
  - "templates/league/_points_table.html.twig"
  - "templates/league_manage/_rules_form.html.twig"
  - "src/Services/Leagues/Rules/LeagueOverallRule.php"
  - "src/Services/Leagues/Rules/Overall/*.php"
  - "src/Results/League/LeagueOverall.php"
  - "templates/league/_tables.html.twig"
  - "tests/Services/Leagues/LeagueCalculatorOverallTest.php"
  - "tests/Services/Leagues/LeagueCalculatorWholeRoundTest.php"
  - "src/Value/League/LeaguePointsFrom.php"
  - "tests/Controller/Leagues/LeagueOverallPagesTest.php"
---

# League divisions: players moving between divisions, points per division, the overall table (P1-P3, 2026-12-19)

Design of record + "As built: P1" / "P2" / "P3": `docs/features/leagues/moving-divisions.md`. Leagues in general: `leagues.md`.

- **Two plain settings in `league.rules`** (not rule families): `divisionsFrom` = `team` (default, today's behaviour) /
  `event` (a night counts in the division of the result's event division), `divisionTables` = `played_here` (default) /
  `now_here` / `now_all`. Read leniently (`LeagueRulesResolver`, unknown = default), stored only when set. Written by
  `SetLeagueDivisionSettings` (divisions page) or `EditLeague` (settings, internal API `PATCH rules`).
- **Switching to `event`** goes through `LeagueDivisionsFromSwitch::beforeChange()`: refused with `LeagueLinkRefused`
  `teams_in_several_divisions` (+ participant ids, named via `LeagueTeamRefusals::names()`, page offers the Teams page
  to merge) while somebody is a team of two divisions - linked (substitute links count) or through the ticket / same
  MSP player (`LeagueIdentity::participantsInSeveralDivisions()`); `EditLeague` runs it last; otherwise the event divisions
  are mapped first. In event mode a person is ONE team for the whole league: `LeagueIdentity::$oneTeamPerLeague`,
  `LeagueDivisionLinks` keyed by the league, `LinkLeagueParticipant` replaces the link to any other team.
- **Mapping** `league_division_event_division` (event division → league division, one row per event division, nothing
  on the event side). `LeagueEventDivisionMapping::fill()` matches by `LeaguePlaceName::key()` of the name or short
  label, exactly one candidate or nothing; runs on the switch, on `SetLeagueDivisions` and on `AddRoundsToLeague` (in
  team mode too - harmless, read only in event mode); never overwrites a saved row. Edited per event on the divisions
  page (`SetLeagueEventDivisions`, all checked first) and internal API `GET|PUT …/event-divisions`.
- **`league_division.short_name`** (≤ 12, null) = the division's mark in cells; prefilled from the event division's
  short label when mapped - in event mode only (also over the older mappings on switching on), never in team mode. `LeagueNamedItem::$shortName` false = keep.
- **Reader**: an entry's event division (`GetLeagueRoundEntries`) → league division inside the existing statements
  (`LeagueReaderTest` budget unchanged); a night of one division falls back to it; else warnings
  `result_without_division` / `event_division_not_mapped` (with `count`, a link to the sheet's round tab for events
  the viewer may edit, others counted).
- **Calculator: score once, show many times** - `LeagueCalculator` scores each (week, division) once
  (`score()`), tables pick rows and values by `divisionTables`. Team mode stays byte-identical (the old
  tests pass unchanged). `LeagueCellStatus::PlayedElsewhere` = a week the team played in another division: no value
  (missed-week value), a pill "in L2", its key line; rendered by every cell template (`league/_cell.html.twig`,
  organiser overview, embed, public JSON + API v1 `division` name, internal API `divisionId`). Two divisions in one week = each keeps its own,
  `played_twice` warning.
- **Add nights**: `LeagueNightPlacement::plan()` is the one placement rule (page preview and `AddRoundsToLeagueHandler`);
  "A new week of its own" = `LeagueRoundToAdd::$newWeek`; "All divisions" preselected when every event division of the
  round maps (≥ 2 distinct).
- **Teams page** in event mode: "Plays in now" (the division of the latest entry; its help by `divisionTables`), "Add
  all" groups a person's entries across divisions. Organiser counts of who plays say pair/team/player by category
  (`league_public.facts.<category>`), as the public page.
- **Points per division (P2)**: `rules.divisionScoring` = `{divisionId: params of the one scoring mode}`, validated per
  division (`divisionScoring.<id>.<param>`), resolved into `LeagueResolvedRules::scoringFor(?divisionId)` (unknown
  division / mode without params dropped as `scoring.divisionScoring`), cleared by another mode and by removing the
  division. `points_table.afterTable` `zero`|`last` (`LeaguePointsByPlace`; stored only when `last`, absent = zero). Settings: `perDivision` same/own +
  `divisions[id][mode]` fields; `league_points_controller.js` draws the editor over plain text inputs ("Later places" in short words `points_editor.later_short.*`; phones: a line per division under the boxes) (works without
  JS, paste of a sheet row; a cleared middle box stays a gap "50, , 45" = refusal `int_list_gap` on save, never a shift). Public "How scoring works" + embed: `LeaguePointsTable` only when divisions have their own.
  Internal API `divisionScoring`, API v1 `division_scoring` (left out when not set - `ApiDtoNormalizer` honours
  `#[Context(skip_null_values)]` on nested DTOs).
- **A strategy's fields never carry a rule of the browser's** (league and ranking settings, `LeagueRulesFormType::strategyParams()`):
  no `required`, `min`, `max` or `type="number"` (`WholeNumberTextType`) - the page hides the strategies not chosen, and a
  browser holds the form back for a wrong hidden field without a word (2026-12-20). The strategy checks on the server; a
  choice without a stored value shows the param's default as chosen. What hidden fields sent is kept for the next look at
  the page, or put back when the strategy would refuse it (`withHarmlessLeftovers()`), never a reason to refuse the save.
  A wrong field in a closed `<details>` opens it (`assets/invalid_field_opener.js`).
- **Overall table (P3)**: rule family `overall` (`none` | `all_results`: `name` text ≤ 40 via `LeagueRuleParam::text()`,
  `n`, `minWeeks` (own minimum for a place here, stored only when set; division tables keep the league's), `position`,
  `marks`), stored only when not `none`, offered from 2 divisions (`LeagueRuleFamilies::FROM_TWO_DIVISIONS`;
  one division = warning `overall_needs_divisions`). `LeagueCalculator::overall()` picks the already scored week values
  (division now first; missed = the reference division's field; a week outside that division's season and played nowhere = `NotCounted` for the team, its count asks only its division's weeks), `LeagueResult::$overall` beside `$tables` (never in
  it); public view drops hidden rows. Page/fragment/embed: a tab first/last with ids `…tab-overall` / `…overall` (the
  divisions keep theirs), the usual division after the name (`LeagueOverall::usualDivisions()`), marks only on values from
  elsewhere (under the value, `.lg-cell-mark` adds no column width; in an unfolded phone row on every value), phones scroll the tab row; on the organiser overview too. JSON / API v1 / internal API add `overall` only
  when set. Another scoring mode on the settings page clears `divisionScoring` (as the internal API).
- **Who has no place (2026-12-19):** running = rows + "Not ranked yet … so far"; final (`$allCounted`) and somebody ranked =
  folded under the table (`data-league-unplaced`, count/jump/live swap know it), words from
  `LeaguePublicTablesBuilder::missedTheMinimum()` (a number only when the rows bear it out). Tie-break `fewest_weeks`.
- **Week or Round (P4)**: plain `league.rules` setting `seasonWord` (`LeagueSeasonWord`, stored only when `round`;
  settings row `rule-seasonWord`, internal API field; the wizard makes week leagues). Every league text that says week
  has its twin `league_round.<key>` in all 6 locales (cs kolo, de Spieltag, es/fr jornada/journée, ja 節), reached only
  through `LeagueWords` (PHP: `trans()` / `message()` maps nested TranslatableMessages, strategies untouched) and Twig
  `|league_trans` (word from `season_word` in the context or `word:`; missing = error in debug). Every include
  `with_context: false` / macro that translates passes `season_word`. A week league renders byte-identically (the twin
  is picked only for round). New text saying week = add its twin; `LeagueSeasonWordTest` (twins + placeholders + plural
  forms per locale, every `league*` text saying week twinned, no template `|trans` of a twinned key, a round league's pages in 6 locales never say week).
- **Sides not compared** = side rule `none` (`NoSides`; `LeagueSideRule::sides()` null = no table of side against side): set by the
  wizard's "Each place has its own ranking", by hand in the settings - `sideTables` = `own` alone does not switch it on. Switching
  parts keeps the division, the address and the language links (`league_table_controller.js`).
- **Parts (`side-tables.md`, 2026-12)**: two settings, stored only when set - `sideTables` = `own` (each side ranked on its
  own) and rule family `everybody` (`own_points` | `league_scoring`). `LeagueParts` = a part per side / "By division" /
  everybody, each the SAME reader + calculator run over a filtered season, never a second calculation. `?table=<key>`
  (unknown = first), `?round=<week position>` only in everybody; on page, fragment, embed, JSON, API v1, organiser overview,
  internal standings (organiser reads without a key = the whole league). A new surface showing tables passes the part on
  and joins the blocklist canary. Wizard: "Each place has its own ranking" (venues = sides), "All groups share one
  results list" (one round, event divisions, `divisionsFrom: event`).
- **Points by the place in the whole round (Part 7)**: third answer of `perDivision` (`whole`) = `rules.pointsFrom` `whole_round`
  (`LeaguePointsFrom`), stored only when set, never next to `divisionScoring`, only for modes of
  `LeagueRuleFamilies::scoresByPlace()`. `LeagueCalculator::wholeRound()` = one field of all divisions, a week counts for a
  division once it counts for all (`LeagueReader`), exactly as the table of everybody (`LeagueReaderPartsTest`). Wizard has
  words of its own (`league_wizard.scoring.division_points`: group, night - never "round").
- Not built yet (P5): event page order.
