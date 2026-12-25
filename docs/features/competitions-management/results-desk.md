# Results desk, results overview and advancing the qualified

The organiser's desk-side tools for official round results (design of record of the data and the write path:
[official-results.md](official-results.md)). Desktop/tablet-first; the phone-first live entry and the seating page are
their own tools, linked from here. Every write goes through the official results JSON endpoints - these pages add no
write path of their own.

Scenario 3 of the official results decision: **who qualified between rounds** - the WJPC rush: four group rounds of
50-100 people finish, the best 50 of each advance into two semifinals, which have to be seated minutes later, with
several organisers clicking at once. Correctness first (every change carries the value the organiser saw; advancing
applies only the plan the organiser reviewed), then the speed of the common path.

## Pages

| Page | Route | What |
|---|---|---|
| Results desk (per round) | `results_desk` (`/en/manage-round-results/{roundId}`) | ranked table, inline edits, qualified marks + helpers, advance, publish, export |
| Export | `results_desk_export` (`…/{roundId}/export/{csv\|xlsx}`) | the round as one CSV file / one XLSX sheet |
| Results overview (per event) | `competition_results_overview` (`/en/manage-event-results/{competitionId}`) | the event's tab "Results": every round's progress, the one thing to do there, its tools in ⋯, advance across rounds |

All three: `IS_AUTHENTICATED_REMEMBERED` + `CompetitionEditVoter` on the round's competition, `noindex, nofollow`,
`Cache-Control: private, no-store`. Both pages stand in the event's frame (`event_manage/_layout.html.twig`,
[organizer-pages.md](../organizer-pages.md)). Linked from: the round list (`manage_competition_rounds`: per round "Live entry",
"Results desk", "Seating" + "Results overview" at the top), the event edit page and the series' editions list (one
"Results overview" button), the overview's rows, the desk itself (round switcher, the other tools of the round), the
seating page and the stopwatch control page (the round's tools), the live entry ("Results desk"), and - for the event's
organisers only - the public round page once its results are published (`official_results/_organiser_round_links.html.twig`,
included by that page; an untouched round page asks nobody's permissions).
One name everywhere: **Results desk**.

`templates/official_results/_round_tool_links.html.twig` is the **one** place a round's tools are linked
(`live_results` - "Enter times" in a ⋯ menu -, `results_desk`, `round_seating` - Seating only for in-person events, marked "not used" while the
round goes without table numbers; `with_stopwatch` adds the stopwatch control page, on the overview). The "Tables: x / y
assigned" line is `seating/_readiness.html.twig` (`compact` here) and shows by the one rule of
[seating.md](seating.md#the-seating-step-one-rule) (`SeatingReadiness`, `overview.showsTablesReadiness` / JSON
`tablesReadiness`): a round under way or over never nags. It is a recommendation, never a block.

`OfficialResultsRounds` (service) joins the round list's rounds (`GetCompetitionRoundsForManagement`: badge colours,
the zone a start is shown in) with their progress (`GetRoundResultsOverview`) and the public round page
(`OfficialRoundPageUrl`) into `OfficialResultsRound` - its JSON is the overview's JSON plus `color`, `textColor`,
`timezone`, `publicUrl`. The round list pays one more statement for it.

## The desk (`results_desk_controller.js`)

The page bootstraps exactly what `official_results_round_state` answers (plus the colours and the public URL) - its
live updates token included (see "Live updates" below). Columns: rank, table (hidden for online events and rounds without
table numbers), entrant (flags before the name; team: members with flags and #CODE), result, entered by · at (a result online
timing recorded by itself reads "Automatic (online) · at" - `OnlineAutomaticResult`, join-link.md 2026-12-12), Qualified.
Entries without a result and did-not-start are listed (organisers only). Search by table number (exact), names,
member names and #CODE (accent-insensitive); filter all / without a result / qualified / not saved yet. "Entered at"
and "published since" are shown in the round's zone (like the export), not the device's - the time alone only when the
moment falls on the round's own day and that day is today, else with the date ("12 Dec, 17:05"; the year when it is not
this year), `assets/official_results_desk_moment.js` (2026-12-12: results of a test run made on 12 Dec for a round on
16 Jan read as if entered on the 16th).

- **The look** (2026-12-17, presentation only): the first card says whether the results are public, "9 of 21 entered" and
  carries the one solid button - "Enter times" until all are in, then "Publish results" (`renderCounts()` moves the
  colour). A round with online timing whose clock is over: until it is published "Publish" is the solid one, on the page and in the
  question, whoever is missing - the control room takes no more times (`nobodyEntersTheRest()`); published with a result missing it reads "Published, 1 time missing" and "Enter times" stays solid; Unpublish is
  quiet text. One toolbar: search, filter, the saved pill, "Qualified" (the marking helpers +
  Advance; on a league's night in the ⋯ menu) and ⋯ (Excel, CSV); division chips under it. A column nobody has anything in
  is left out with classes on the table (`no-tables`, `no-entered` - the cells stay, so a row being edited
  keeps its shape); "Give a table number" in the row's ⋯ brings the Table column back. Every row has the ⋯: "Correct the result" where there is one, "Take out of this round"
  (greyed with the reason while there is a result). An editor opened on a saved result says what is saved now and is red only
  after something was typed; after a correction a message says the new place and the row is scrolled to. Below 992 px an entry is a row of its own lines (`_results-desk.scss`), an editor or a refusal takes its whole
  width; from 992 px the columns have set widths and stand still while one types.
- **Divisions** (shared-puzzles-and-divisions.md D2, a round that uses divisions only): the division's pill under the
  names (no column of its own since 2026-12-17: it left the names 88 px), the rank cell "S 1 · 3 overall" (the division's short label - else its name - and the rank within it, then the
  overall rank: `rankParts()`, the same form as the participants sheet since 2026-12-16;
  `rankEntries()` computes `divisionRank` in the browser like `OfficialResultsRanking::rankWithin()`), chips All / each
  division / No division above the table (a client filter), and "N without a division" in the counts line. The page
  renders the chips and the texts only for a round that has divisions when it loads (divisions added while it is open
  show after a reload). Entries are put into a division on the event's divisions page / the internal API - the desk
  has no Division editor yet (v2, `docs/TODO.md`); walk-ins recorded at the desk get none.
- **Qualified on a league night** (2026-12-16): the column, its filter option and "N qualified" are left out while nobody
  is marked in a round that is a night of a league (the round state's `leagueNight`, `RoundIsLeagueNight` - not a round
  an advancement step starts from); "Pre-select: Top N" stays and brings them back with the first mark. The header's title
  says what the mark is for. **The same for a round nobody goes on from** (2026-12-21, host quick wins): an online event
  with no advancement steps and no other round of the round's category starting at or after it (`nothing_goes_on` in
  `ResultsDeskController`, no statement more; value `nothingGoesOn` of `results_desk_controller.js`) - and in both cases
  the "Qualified" button's helpers stand in the ⋯ menu instead.
- **Swap two tables**: a table number held by another entry comes back refused (`table_number_taken`) with "Table 6 is
  Ben's · Swap them": the holder gets this entry's old number and both changes go in **one** request - the server
  checks the numbers after the whole set, so 5 ↔ 6 works (one at a time it never could).
- **Take out of this round** (an entry without a result or a qualified mark - a mistaken advance, the wrong group):
  confirmation, then `official_results_take_out` (`TakeEntryOutOfRound`): a person leaves the round (not the event), a
  pair/team leaves with its members' places in the round. The other pages fetch the round again
  (`official_results.refresh`). Refused for official data on the server too.

- **Ranking in the browser** (`assets/official_results_ranking.js`) - the same rules and order as
  `OfficialResultsRanking` + `GetRoundResultEntries`, pinned by `OfficialResultsRankingParityTest` (node runs the
  module against the PHP implementation). Ranks follow what the desk shows, i.e. unsaved values too (they are
  marked).
- **Inline edits**: result (Finished = the shared time parser `official_results_time.js` with a live preview,
  Didn't finish, Did not start, No result) and table number (1..9999, empty = none).
  Enter saves, Escape cancels; while an editor is open the row order is frozen and that row is never re-rendered
  (typing is never wiped); focus is restored after every re-render.
- **Didn't finish** (2026-12-18, an organiser typed 43 meaning *missing* into the old "pieces placed" option and the
  league added 457 × 10 s): ONE option "Didn't finish" with a **Missing | Placed** switch beside it, like the live
  entry's (`assets/official_results_desk_unfinished.js` + `official_results_missing.js`): it **always opens on Missing**
  (review 2026-12-18 - her mistake was a remembered Placed; the remembered choice `msp.liveResults.prefs` `piecesMode`
  is the live entry's only), Placed only where the puzzle's piece count is not known. On Placed a count under half the
  pieces reads like a missing one: a warning line "43 placed = 5957 missing. Did you mean 43 missing?" with **Yes, 43
  missing** - it keeps the 43 and reads it as missing (no conversion, unlike the switch). A saved result opens converted into the mode
  (`shownCount()`: 457 placed of 500 opens as 43 in Missing); switching converts what was typed; the per-puzzle editor
  of pick rounds does the same per puzzle (placeholder "Missing of 500" / "Placed of 300"). The preview always says
  both - "43 missing → 457 placed of 500" -, a saved row, the save toast and "Replace a saved result?" "457 of 500
  pieces · 43 missing" (a pick round: of the chosen puzzles). A pick night adds "… placed in total" only for two or more
  unfinished puzzles. The old separate "Didn't finish (missing pieces)" option is gone. Saving is unchanged:
  `piecesPlaced`. The box for pieces missing from a *finished* puzzle ("Finished, but pieces were missing:") shows only
  where they cost a penalty - a standing's rule (`round.penalisedMissing`) or a league's `penaliseFinishedMissing`
  (`leaguePenalisedMissing`) - or when a value is saved (never uneditable).
- **A puzzle of 0 pieces** (2026-12-25: a round whose one puzzle had 0 pieces refused every count, checked against
  "≤ 0 − 1"): 0 in the catalogue means the piece count is **not known**, exactly like no count at all. Any positive
  number of pieces placed is taken, nothing is counted as missing and the result reads "1700 pcs", never "of 0" or a
  negative missing. Said at the sources, so every reader takes its existing "not known" path:
  `CompetitionRound::singlePuzzlePiecesCount()` (write path, online confirmation and review, advancing), the round
  state / sheet / online board statements (`GetRoundResultsOverview`, `GetParticipantsSheetState`, `GetOnlineBoardRows`:
  `MIN(pieces_count) > 0`), the sums of several puzzles (`GetStandingResults`, `GetLeagueStructure`,
  `GetUnofficialResultRounds`, `UnofficialResultRules::piecesOf()`: unknown when any puzzle is), a `pick` round's puzzles
  (`RoundPuzzleFormatView` sends `piecesCount: null`; `RoundEntryPuzzles` rule 5 has no upper limit for such a puzzle,
  `piecesCount()` / `roundPiecesBound()` / `unfinishedMaximum()` are null when one counted puzzle is not known - JS twin
  `official_results_puzzles.js`, `entryPieces()`), and the public pages (`GetPublishedRoundResults`, `PublishedRoundEntry::ownPiecesCount()`,
  `UnfinishedPiecesCount`). An online "pieces left" report on such a round cannot become pieces placed: it waits for a
  host. The personal add form's own rule (`UnfinishedResult`, 1 ≤ placed < the puzzle's pieces) is a separate feature
  and unchanged.
- **What it counts as in the league** (a league night, `leagueUnfinished` in the page's state - absent otherwise):
  "counts as 1:37:10 in the league" after the preview and under a saved unfinished result; on a night of several such
  leagues one line each, named. `LeagueUnfinishedTimes` asks the league's own code (`StandingCalculator::scoreOf()` +
  the scoring mode's `weekValue()`) for one and two pieces missing - only leagues whose mode adds up times
  (`LeagueValueFormat::Seconds`, not compared in the field) with a penalty per missing piece, on a round with a limit;
  the script extends that line to the count typed (`leagueTimes()`), `LeagueUnfinishedTimesTest` pins line = scoreOf
  for every registered mode. Said only when the pieces missing are known exactly (`entryPieces()`: the round's one
  puzzle, or a pick entry's full choice - the league's `LeaguePieces::ofEntry()`).
- **Unsaved changes** (`assets/official_results_pending_changes.js`, `PendingChanges`): one cell per entry field;
  `from` = the value the organiser saw when they started changing it, so a value somebody else saved meanwhile comes
  back as a conflict. For an inline editor that is the value shown when it **opened** (`openEditor()` - never the
  server's value at save time: a live update reaching a frozen row would otherwise become the `from` and be
  overwritten silently - browser verification BLOCKER, 2026-10-07). A value somebody else saved while the editor is
  open (a live update, or a conflict answer to the organiser's earlier value) is shown **next to the editor**: "Saved
  meanwhile by Eva: 1:20:00 · Keep mine / Take theirs" (`savedMeanwhile()`); Save/Enter does not go through until the
  organiser chose (the same value typed = nothing to decide); Keep mine saves over it knowingly
  (`keepMineInEditor()`), Take theirs closes the editor. A qualified tick sends the mark the organiser saw before
  the click, a helper the marks its diff showed, "Swap them" the number the refusal named. Pinned by
  `OfficialResultsDeskHelpersTest::testAnInlineEditorSendsWhatTheOrganiserSawWhenItOpened`. A cell is saved only when the server answered `applied`/`unchanged` for exactly that value.
  One request at a time, in order (max 500 changes); a value changed while the previous one is on its way follows
  it (chained `from`). Conflict = "Saved meanwhile by Eva: 1:20:00 · Keep mine / Take theirs" (+ "keep all mine /
  take all theirs" when there are several); refused = the reason + Try again / Discard.
- **Transport** (`official_results_api.js`): offline / 5xx = kept and retried (2, 5, 10, 20, 30 s; at once when the
  browser is back online), "N waiting - offline"; signed out (401 / redirect / a 2xx without JSON) = nothing is sent
  until the organiser signed in again (link opens the login in a new tab, "Try again"), "Sign in again"; 403 =
  "Not allowed - reload". Leaving the page with unsaved changes asks first (`beforeunload` + `turbo:before-visit`).
  The desk is not offline-first: unsaved changes live in the page only.
- **Live updates**: `official_results.entries` merges the entries (an older result never replaces a newer one -
  `enteredAt`), `official_results.refresh` fetches the state, `official_results.round` updates publication/table
  usage. The state is fetched again when the tab returns after 10 s, when the connection returns, and once a minute
  while the tab is shown - see "Live updates" below. When our own answer and a live update disagree about an entry
  we just saved, the desk asks the server once more.

- **`pick` rounds** (competition toolkit A4): the result cell opens the per-puzzle editor and a row shows the record's
  chips; the result and the record are saved as one group - see round-formats.md "Results desk, participants sheet and export of
  `pick` rounds". With nothing recorded yet it opens
  on the league's planned puzzle, marked "(planned)" (`../leagues/puzzle-plan.md`).
- **Phone width** (real events L1): the result column shows at 375 px without a sideways scroll - Country is hidden below
  `sm` (the flags float next to the entrant's name) and Entered below `md` (the line under the result); a record chip
  (`deskRecordChips()` of official_results_desk_puzzles.js: `own` + `title`) is a rounded rectangle whose label, ✓ split
  and own time wrap one under the other only when the column is narrow, the label cut at 7.5em below `md` with the
  whole text in the chip's title. Desktop shows the same one-line chips as before.
  A round with divisions (L5): the rank cell's "· REG 1" drops to a second line, so Result and Qualified show at 375 px.
- **`?entry=<ref>`** (competition toolkit v2 C5 - the participants sheet's "Edit on the results desk"): `team:<uuid>` /
  `participant_round:<uuid>` (`deskEntryFromQuery()` of official_results_desk_puzzles.js) opens that entry's result
  editor - the per-puzzle editor on a `pick` round - once the page's state is there, scrolled into view. An invalid or
  unknown ref, or a row hidden by a search the browser restored, is ignored.
- **Replacing a saved result** (live-results.md "Replacing a saved result"): `asksBeforeReplacing()` before the editor's Save
  and "Clear the per-puzzle record" - on a published round every time a saved result is replaced or cleared, before publishing only the first time on a round
  that was mostly filled when the desk opened. "Go back" leaves the editor open as typed; "Keep mine" over somebody else's
  value is the answer already.

### Qualification helpers - always the organiser's decision

They only **pre-select** for review (`assets/official_results_qualification.js`, pinned by
`OfficialResultsDeskHelpersTest`); "Apply" turns the reviewed selection into ordinary `qualified` changes (from →
to), so a mark another organiser changed meanwhile surfaces as a conflict.

- **Top N** by the computed rank; entries sharing the last qualifying place (taking the list past N) are proposed
  but highlighted with a checkbox each - the organiser decides.
- **Best of each country** (K per country, default 1) among entries with a ranked result (finished or pieces
  placed; never did not start / no result). A pair/team counts for each of its members' countries (`countries`).
  Ties at the K-th place are highlighted like Top N; entries without a country are listed apart, unticked.
- **Clear all**.
- "Keep the other current marks" (default off for Top N, on for the country rule - "best 50 plus the best of every
  country" is Top N, then the country helper). The dialog shows the diff: "Will mark 12, unmark 3 - 50 qualified
  afterwards", with the names behind each number.

### A puzzle nobody chose

Where a round leaves a choice (more puzzles than each entrant solves), a time or pieces without a puzzle says "No puzzle
chosen" in its row, "1 without a puzzle" in the counts, and the publish question names the entries. It never blocks publishing.

### Publish / unpublish

`official_results_publish` / `unpublish` behind a question that names the round and who has no result yet ("1 of 12 pairs has
no time yet: Interlock (table 12)", up to five, then "and 3 more") with "Enter times" and "Publish 11 of 12" - one short
question and one button when all are in. It says that linked players with a finished result get a notification - each once, also for a result added
after publishing (`official-results.md`); a republished round tells only who was not told yet - that the event is not
public yet when it is not (nobody is told until it is approved), and warns about this page's unsaved changes. The card shows the state and links the public
round page (when the round has an address).

A round whose secret puzzles still wait for a stopwatch start with "Reveal" after its time is over (round state
`stopwatchRevealMissed`, competition toolkit G3) shows "Still hidden: the stopwatch was never started with “Reveal”…"
under the card (a link to the round puzzles page), and the publish dialog offers "Also reveal the hidden puzzle(s) now"
(names + how far each comes out, **unticked**; revealed after the publish, only for the list shown) -
round-formats.md "Reveal at the stopwatch start".

### Export

On the desk: two buttons side by side, "Excel (XLSX)" and "CSV" (a button group labelled Export - since 2026-12-12; the
dropdown it replaced opened over the publication card's "Only organisers see these results").
`RoundResultsExporter`: one row per entry in ranking order - rank, table, entrant, members, country codes, result as
the pages show it ("1:23:45", "479 / 500 pcs", "Did not start"), time in seconds, pieces placed, qualified, entered
by, entered at (round's zone). Headers in the organiser's language. CSV = one UTF-8 file with a BOM (Excel), XLSX =
one sheet named in the organiser's language (`results_desk.export.sheet`, cleaned of the characters a sheet name may
not have), numbers typed. **Every cell through `SpreadsheetSafeValue`** (names are typed by people).
Deliberately not the data export's sectioned writer: one table is one file, not a ZIP. A `pick` round adds four columns per puzzle position (puzzle, finished
at, own time, pieces placed - a hidden puzzle by its label only); every other round's columns are pinned unchanged
(`PickRoundDeskAndExportTest`). Competition toolkit T6: a last column "Pieces missing (finished)" only when an entry of the round has
such a count (official-results.md "Finished with pieces missing"); the time editor of a one-result round has an optional
"pieces missing" input next to the time (sent as `missing_pieces`, grouped with a changed time), the row shows
"1:23:45 · 1 piece missing". A pair/team round's time editor (pick rounds too) has a quiet "Who played" row of three
radios - "Both played" chosen unless saved otherwise (official-results.md "Who played"; sent as `line_up` after the
result, grouped with a changed result); the row's note says "One was missing" / "With a substitute"; the export adds
"Who played" last only when an entry has a mark. A round that uses divisions adds "Division" (full name) and "Division rank" right after
"Rank" (`CompetitionDivisionsPagesTest`); every other round's columns stay as they were.

## Advance the qualified (`advance_qualified_controller.js`)

From the desk (this round preselected as the source) and from the overview. Choose the source round(s) - once one
is chosen, rounds of another category are disabled - and the target round(s) (same category, not a source), then the
distribution: **all into one round** (`single`, exactly one target), **spread evenly by results** (`balanced`,
serpentine by the advancement seed), **by the round they come from** (`by_source`, a target per source).

**Country rule** - "Also the best of each country" + how many per country: over ALL the chosen source rounds, by the
advancement seed (official-results.md, `bestOfEachCountry`). The plan marks whom the rule takes ("country rule" badge,
"N entries are taken by the country rule and will be marked qualified in their rounds") and folds the ranked entries
without a country away for the organiser to mark by hand; "Add" marks them qualified in their own round and advances
them in the same write. The per-round helper on the desk stays for one round's own rule.

**Unsaved marks**: the dialog asks the desk on the same page (event `official-results:unsaved-marks`) and warns while
qualified marks are not saved yet - the plan uses the saved marks only (if they land before "Add", the plan hash no
longer matches and the new plan is shown).

"Show the plan" = the dry run: who goes where (seed, entrant, from round + rank, result), skipped with the reason,
entries before → after per target. "Add N entries" applies with the plan's `planHash`; on 409 `plan_changed`
(somebody re-marked, corrected a result or changed a target meanwhile) nothing was added - the new plan is fetched
and shown with "Something changed meanwhile - review the plan again". A lost answer is safe to repeat: the server
re-plans, finds everybody in already, and answers 409 with the new (empty) plan.

**Seat them now** (in-person rounds that use table numbers): per target the round's state is fetched, and everybody
who qualified into it - the new entries and those skipped as "already in the round" (matched by their people) - get
the lowest free table numbers in seed order (fastest at table 1, or slowest), in one `official_results_assign_table_numbers`
write with `from` = no table (if somebody seated them meanwhile, nothing is written and the reason is shown). Whoever has
a number already keeps it. "Skip" closes; "Seating" opens the round's seating page for changes by
hand.

### Declared advancement steps (competition toolkit A8)

An organiser can declare the bracket once instead of choosing in the dialog every time:
`competition_advancement_steps_manage` (`/en/manage-event-advancement/{competitionId}`, behind
`COMPETITION_TOOLKIT_MANAGE`, linked from the toolkit hub's "Standings & bracket" card). A step
(`CompetitionAdvancementStep`) stores exactly what this dialog takes - source rounds, target rounds, distribution, the
by-source map, the country rule - plus **how many qualify**: top N of each source round, or top N of all source rounds
together (by the advancement seed), or empty = marked by hand. `AdvancementStepGraph` checks every write: one category
per step, sources and targets disjoint, the distribution fits the targets, a round is fed by one step only, no cycles;
the steps page shows the stages (longest path: groups 1, semifinals 2, final 3) and marks a step a later round change
broke. A deleted or moved round is pruned from the steps (a step left without sources or targets is removed; "spread
evenly" left with one target becomes "all into one round"); `DuplicateCompetition` copies the steps onto the copied
rounds (`copyAdvancementSteps()`).

**Qualification stays the organiser's decision** (Jan, PR #136) - a step is a preset, never a write path:

- The desk of a round that is a source of a (working) step shows a banner per step: "Step: Groups → Final · Top 8 of each
  round go to Final. Also the best of each country."
- **Mark top N** opens the existing Top N review dialog with N preset; "Apply" writes ordinary `qualified` changes of
  this round (from → to) through `RecordRoundResults`. Ties at the cut are proposed and highlighted with a checkbox
  each, exactly like Top N by hand - so the marks are exactly N when nobody shares the last place, and N + the tied
  entries (each one the organiser can untick) when somebody does. For "top N of all source rounds together" the dialog
  asks `official_results_advancement_step_preset` (`GET /{_locale}/official-results/advancement-steps/{stepId}/preset
  ?count=`, organisers only, read only): `AdvancementSeeding::topOverall()` over the **saved** results of every source
  round, the same order AdvanceQualified uses; ties at the cut = the same place, finished state and result relative to
  the round's winner. The desk proposes its own round's part of it (`overallForRound()`).
- **Advance** opens this dialog prefilled from the step (window event `advance-qualified:open-step`,
  `prefillFromStep()` in `official_results_qualification.js`: rounds the page does not know or of another category are
  left out, a distribution that no longer fits is left for the organiser). The dry run, plan hash and apply are
  unchanged.
- A round that feeds no step - and every event without steps - renders the desk byte-identically (the banner loop and
  the dialog's `data-action` emit nothing; checked by a before/after diff of the rendered desk and overview).

The steps page also draws the bracket of the working steps with every round's progress, and the public bracket page
shows it to everybody (competition toolkit A9, standings.md "Bracket").

Tests: `AdvancementStepGraphTest`, `AdvancementStepsTest` (handlers, refusals, prune on delete/move, duplicate, event
delete), `AdvancementStepsPagesTest` (voter, forms, hub card, desk banner/prefill payload, overall preset),
`AdvancementSeedingTest::testTopOverall*`, node: `OfficialResultsDeskHelpersTest` (`prefillFromStep`, `overallForRound`).

## Results overview (`results_overview_controller.js`)

The rounds in groups - Today, Still to finish, To come, Done (folded over 4) - as rows of the event frame
(`official_results/_overview_row.html.twig`, `EventRounds` + `LeagueNightsNow`, the rule of Overview and Rounds): day, name,
stopwatch counting down/running, start, entries, qualified (only when somebody is), tables only while the seating step is
recommended. Each row has one main action by phase - times missing = "Enter times", all in = "Check and publish",
public with a time missing (`incomplete`, for 14 days - `LeagueNightState::ASKS_FOR_MISSING_DAYS`) = "Enter times" again, an
empty final once somebody before it is marked = "Advance the qualified" (`data-overview-feeders`; never on a league night),
public = its page and the desk as quiet text - one of them on the page is solid; every other tool is in the row's ⋯ menu.
The page's ⋯ menu: Advance the qualified, **Name tags** (in-person events), **Referees**, Standings. `data-overview-when`
names the phases (`empty|open|partly|entered|incomplete|published`) a part shows in, so the main action follows the numbers while the
page is open. The counters follow every round's private topic on one stream (the page's token lists every round;
each update carries the round's progress). A refresh signal, the stream opening again, the tab coming back after 10 s
and every minute while it is shown fetch `official_results_competition_state` (`GET /{_locale}/official-results/
competitions/{competitionId}`, organisers only: every round's progress in one statement + a fresh token) and rewrite
every row - no page reload any more (it used to reload after a minute in the background because the subscription may
have lapsed).

## Live updates

Every page follows its rounds on a stream of its own with the subscriber token its state carries
(`OfficialResultsEvents`, official-results.md "Subscribing: a token per page, never the cookie") - not the
`mercureAuthorization` cookie, which every signed-in response rewrote with its own topics, so a reconnect silently lost
the round (review 2 M1). The desk, the seating page and the overview still fetch the state once a minute while shown
(2 statements + 1 for the rounds; the overview 1) as the last safety net, and every write carries the value the page
saw (`from`), so a stale page gets a conflict, never overwrites.

## Tests

`ResultsDeskControllerTest`, `ExportRoundResultsControllerTest`, `CompetitionResultsOverviewControllerTest`,
`RoundToolLinksTest` (hrefs compared with the router - independent of which branch owns `live_results` /
`round_seating`), `ManageCompetitionRoundsControllerTest` (tools + readiness per round; a past never-seated round and
a round without entries show none), node: `OfficialResultsRankingParityTest`, `OfficialResultsDeskHelpersTest`.
