# Official round results

The organiser's own record of a round: who finished in what time, who placed how many pieces, who did not start, who
qualified, and at which table everybody sat. Decided 2026-10-07 ("best of both worlds"), replacing PR #136's
`official_round_result` table and its claiming of results onto players' profiles. Scenarios it serves:

1. mass participant management before the event (the participants spreadsheet, a later PR, reuses this write path),
2. **fast result entry live during the event** - a referee's phone: find by table / name / name-tag QR, enter, confirm,
3. **who qualified between rounds** - a results desk: rank, mark qualified, advance them into the next round(s), seat them.

This document is the design of record **as built for the core** (data model, write path, guards, ranking, read
models, JSON API) and the public round page. The organiser pages (live entry, results desk, seating, name tags) build
on it - see their own documents below.

- Live result entry on a phone + name tags with QR: [live-results.md](live-results.md)
- Results desk, results overview, qualification helpers, advancing and "Seat them now": [results-desk.md](results-desk.md)

Vocabulary: a **round entry** is `CompetitionParticipantRound` (a person in a solo round) or `CompetitionTeam` (a
pair/team of a pair/team round). An **official result** is what the organiser recorded for a round entry. A **time** is
a player's own `PuzzleSolvingTime` - official results never create, change or delete times.

## Data model

Columns of `HasOfficialResult` (a trait on both round entry entities - an embeddable cannot hold the `entered by`
relation):

| Column | Meaning |
|---|---|
| `result_seconds` int null | finished, total seconds (1..86399) |
| `result_pieces_placed` int null | did not finish: pieces placed when the time ran out (main's vocabulary, never "missing") |
| `result_did_not_start` bool | did not start |
| `result_entered_at`, `result_entered_by_id` (FK player, `SET NULL`) | last change of the result - also a clearing |
| `qualified_at` timestamp null | the organiser's qualified mark - always an explicit decision, never derived |
| `table_number` smallint null | the entry's table in this round (1..9999), unique within the round |

At most one of seconds / pieces placed / did not start; none = no result yet. `RoundEntryResult` is the one value
object for it (wire format below). In a pair/team round the team carries the result; the members' round entries keep
these columns empty.

- `competition_participant_round` has a unique `(participant_id, round_id)` (production 2026-10-07: 0 duplicates).
  Every writer (import applier - the import and the participants sheet, join, quick add, `AdvanceQualified`) creates
  a row only for a person not in the round yet.
- `competition_round.results_published_at` (public while set), `results_first_published_at` (the first publish - the
  desk says whether players were told before), `table_numbers_off` (the organiser said the round does not use table
  numbers).
- `notification.target_competition_round_id` (`CASCADE`) for `NotificationType::OfficialResultPublished`.
- `official_result_notice` (`OfficialResultNotice`: player + round unique, both `CASCADE`, `notified_at`) - "this player
  was told about this round", the whole never-twice guarantee of the notifications (below).
- Table numbers are unique per round **in the write path, under the participants lock** - not by an index, so a swap
  or a renumbering in one change set works.

## Finished with pieces missing (competition toolkit T6)

Jan (2026-11-17): "sometimes even the puzzle might have a missing piece from the factory so there will be 499 or 498
pieces ... we give penalty vs we count missing pieces". Two different things: (a) pieces **not placed** when the time ran
out = an unfinished result (`result_pieces_placed`, the judge's Missing/Placed counter of T1); (b) a **finished** puzzle
that still lacks pieces = this.

- **Column** `result_missing_pieces` smallint null (both entry tables, `HasOfficialResult`): 1..9999 and below the round's
  piece count when it has one puzzle; null = complete. Only next to a finished result: `recordResult()` drops it with any
  other result (didn't finish, did not start, cleared); a finished time corrected keeps it.
- **Write path - its own field**, `RecordRoundResults` change `field: "missing_pieces"`, `from`/`to` null or an integer,
  three-way like a table number. Decided over a key inside the result value (`{"seconds": 5025, "missingPieces": 1}`):
  a page loaded before this existed compares results by their seconds only and sends the value it got back as `from`, so
  its time correction would have passed the three-way check and wiped the count. As a field of its own, a device that
  never heard of it never touches it. Refusals `invalid_missing_pieces`, `missing_pieces_not_finished` (the entry is not
  finished at that point of the set - send the `result` first); referees may send it (`resultsOnly`). `result` +
  `missing_pieces` (or `puzzles` + `missing_pieces`) of one entry in one set are a group like `result` + `puzzles`
  (`group_refused`). A set without the field runs exactly the statements it did (`RecordRoundResultsStatementPinTest`).
- **Read side**: the entry JSON (`RoundResultEntry`, Mercure, referee view) carries `missingPieces` **only when set** -
  every other entry keeps its shape (`RoundResultsStateGoldenTest`); `PublishedRoundEntry::$missingPieces` (via
  `OfficialEntrantsView`), the participants sheet's place/team JSON likewise.
- **Pick rounds**: per entry, not per puzzle - the per-puzzle record (`result_puzzles`, the twin
  `official_results_puzzles.js`) is untouched; a factory gap is a fact of the entry's finished result.
- **Ranking**: unchanged - the round's order (desk, public round page, advancement) stays by time; the count is a note
  ("1:23:45 · 1 piece missing"). Where it costs time is the standings' choice (standings.md "Missing pieces and the
  penalty").
- **Surfaces**: judge card - on the confirm step after a finished time (typed or "Finished now") a "+ Pieces missing"
  link opens a small number field (closed by default; open and prefilled when the entry has a count), the confirm text
  and the entry rows read "1:23:45 · 1 piece missing", Save sends `result` then `missing_pieces` in one outbox group
  (`assets/official_results_finished_missing.js`, pure, harness-tested). Results desk - the time editor has an optional
  "pieces missing" input (time mode only), the row shows the note. Participants sheet - shown in the result cell, read
  only (recorded on the judge page or the desk; a time typed in the sheet keeps the count). Export - a last column
  "Pieces missing (finished)" only when some entry has one. Public round page - a note under the time.

## Who played (pairs and teams, 2026-12-18)

A league night asked for it (a pair where one person could not come, or a friend stood in): who played a pair's/team's
result is a fact of that result on the **event side** - never a league column on a competition table.

- **Column** `competition_team.result_line_up` varchar(20) null (`RoundEntryLineUp`: `one_missing`, `substitute`;
  null = everyone played, the default). Only next to a result somebody played (finished, or not finished in time):
  `CompetitionTeam::recordResult()` drops it with did not start or a cleared result (`lineUpKept()`), a corrected time
  keeps it. Who exactly was missing is not stored.
- **Write path - its own field**, `RecordRoundResults` change `field: "line_up"`, `from`/`to` null | `one_missing` |
  `substitute`, three-way; same reasoning as `missing_pieces`: a device that never heard of it never touches it.
  Refusals `line_up_not_team` (a person of a solo round), `line_up_no_result` (no played result at that point of the
  set - send the `result` first); referees may send it; `result` + `line_up` of one entry are a group (`group_refused`).
- **Read side**: entry JSON `lineUp` **only when set** (goldens unchanged), `PublishedRoundEntry::$lineUp` (via
  `OfficialEntrantsView`), the sheet's team JSON likewise; internal API `lineUp` "everyone" | "one_missing" |
  "substitute" on every pair/team entry (`PUT …/results`: left out = kept). Export: a last column "Who played" only
  when some entry has a mark (in the pair's words on a pair round).
- **Surfaces** (`assets/official_results_line_up.js`, pure, harness-tested; quiet - "Both played" is chosen, so the
  usual Save needs no tap): judge card - a three-way segmented choice on the confirm step of a pair/team with a played
  result, Save sends `result` then `line_up` in one outbox group (the card asks only along with a new or changed result -
  a mark alone is corrected on the desk or the sheet); results desk - the same three-part switch right after the
  time and before Save (also on `pick` rounds, after the puzzles; its label on its own row, full width and 44 px on a
  phone), the row's note "One was missing" under the result at every width; the judge card's recent entries say the
  mark too; participants sheet - a "Who played" column on pair/team rounds as wide as
  its longest choice in the language (a list of three - typing a part of one choice is enough, Delete = everyone
  played), the mobile cards say it after the result. The judge card's and the desk's switches use short words
  (`line_up.short.*`: "Both played / One missing / Substitute"), notes, previews and the sheet the full ones.
  **A league that does not count a substitute night** (`SubstituteNightsNotCounted`: the round state's and the desk
  page's `substituteNotCountedIn` = league names, absent otherwise): "With a substitute - not counted in Brookfield
  League (as a missed week)" in the desk's preview and row note and under the judge card's choice, the leagues named in
  one line when the night is in several (`lineUpWords()`).
  Words: pairs "Both played / One was missing / With a substitute", teams "Everyone played / Someone was missing /
  With a substitute" - different from the frozen "Partner missing" (a pair registered with one person).
- **Never offered to the missing person**: a marked result offers "Add to my profile" to nobody
  (`GetPublishedRoundResults::mayBeViewers()` - it does not say which of the people listed played, so whoever played
  adds their time themselves). The "official results are out" notification is unchanged (it adds nothing).
- **Leagues**: a mark of the result means the same as the Teams page's "Played with a substitute"; the league rule
  whether such a night counts is in docs/features/leagues/README.md "Who played".

## Ranking (computed, never stored)

`OfficialResultsRanking` is the one implementation (organiser tools and the public page): finished by seconds, then
unfinished by pieces placed (most first); equal results share a rank and the next rank skips ("1, 2, 2, 4"); did not
start and no result yet are unranked (`null`). Rows hidden from a viewer are dropped **after** ranking, never renumbered.

**Advancement seed** (`AdvancementSeeding`, reused by seating): rank within the own round first (every winner before
every second); the same rank across rounds (or a tie) ordered finished before unfinished, then by the result relative
to that round's winner (time ÷ winner's time; unfinished: pieces placed ÷ piece count); then the organiser's order of
the rounds, name, id. Entries without a ranked result last.

## One write path

Every write of round entries (results, marks, table numbers, advancing, taking out) takes
`CompetitionParticipantsLock::key($competitionId)` (`SerializedByLock`; the same key as the participant import and
registrations) - publishing and the table numbers usage switch change only the round row; all of them validate everything
before changing anything and check that every round/entry belongs to the competition the caller was authorised on
(`CompetitionEditVoter`; `RecordRoundResults` also `CompetitionResultsEntryVoter` for the event's referees, with
`resultsOnly` - live-results.md "Referees").

- **`RecordRoundResults`** (`competitionId`, `roundId`, `actingPlayerId`, list of `RoundResultChange`, `dryRun`) -
  results, table numbers, qualified marks and entrants typed in at the venue. Each change: `clientChangeId` (UUID, for
  idempotent replays), an existing entry (`participant_round:<id>` / `team:<id>`) **or** a new one (`clientEntryId` +
  kind + name + members; created with that id, never matched by name - but a participant of the event may be put in by
  id: a person's `participantId`, a member's `{participantId}`; they must be of this competition, not removed, not on
  the event's waitlist, and no entry of the round yet - in a pair/team round somebody in the round without a pair/team
  joins with their row; refused: `participant_not_found` / `participant_waitlisted` / `participant_already_in_round` /
  `duplicate_entry`), `field` (`result` |
  `table_number` | `qualified`), `from` (what the device last saw), `to`. Three-way per change against the working
  state of the round: current = `to` → `unchanged` (a replay); current = `from` → `applied`; otherwise `conflict`
  (current value + who/when returned). Invalid → `rejected` with a reason key (`official_results.reason.*`). Table
  numbers are checked after the whole set; a change making a number shared is refused and the set planned again. A new
  entry is created only when one of its changes goes through. Returns `RecordedRoundResults` (HandledStamp).
  **Change ids are kept** (`round_result_change_receipt`: id = `clientChangeId`, round, status, `received_at`) for
  every change that is applied or found `to` there already: a change sent again with a known id is answered
  `unchanged` with the current value and never applied again - so a replay whose answer got lost cannot bring back a
  value corrected since (A→B, corrected B→A, replay A→B would pass the three-way check alone). A known id of another
  round is refused. Refused and conflicting changes leave no receipt (the device sends a fix under a new id). Receipts
  go with their round and are pruned after 90 days by `myspeedpuzzling:prune-round-result-change-receipts` (cron, see
  `docs/TODO.md` - the same run prunes the participants sheet's change set receipts, `participant_sheet_change_receipt`,
  which are also the sheet's change trail: who sent each change set (`acting_player_id`, cleared with their account) and
  its groups as received (`changes`) - "who changed what" for 90 days, the raw material of the change log
  participants-spreadsheet.md D11 leaves for later); a phone replaying after that falls back to the three-way check. A request the server cannot read
  as a whole (no list, more than 500 changes, a change without an id or the same id twice) is a 400 `invalid_changes`
  with `reason` and the translated `message` - never the parser's developer text; a round that no longer exists is a
  JSON 404 `round_not_found`.
- **`AssignTableNumbers`** (`competitionId`, `roundId`, `[{entry, from, number|null}]`) - seating in one write,
  validated as a whole (entries of the round, listed once, 1..9999, no shared number afterwards) or refused entirely
  (`InvalidTableNumbers` with problems). `from` (required) is the number the device last saw: an entry whose number is
  neither `from` nor the new one any more was changed by another organiser meanwhile → `changed_meanwhile` (with the
  `current` number) and **nothing** of the write is applied - a renumbering is never half applied and never written over
  somebody else's numbers; the page fetches the round again and says so. Returns the refs whose number changed.
- **`ChangeRoundTableNumbersUsage`** (`off`) - "this round doesn't use table numbers" and back.
- **`PublishRoundResults` / `UnpublishRoundResults`** - `published_at`; the first publish also sets
  `first_published_at`. The publish endpoint may also reveal the round's secret puzzles the stopwatch start never
  revealed (`revealMissed` + `revealHash`, a second dispatch after the publish - competition toolkit G3,
  round-formats.md "Reveal at the stopwatch start"). **Every** publish records `OfficialRoundResultsPublished` (async) →
  `NotifyWhenOfficialRoundResultsPublished`: an in-app notification (no e-mail) to every player linked to an entry with a
  **finished** result (solo: the connected participant; pair/team: connected members) who was not told about the round
  yet. The same event is dispatched once per change set that records or corrects a finished result on a published round
  (`RecordRoundResultsHandler`, after the commit - a referee's phone syncing late, a did-not-finish corrected; a desk
  batch of 100 corrections is one run, which checks every entry anyway) and for the
  already published rounds when the event (`ApproveCompetitionHandler`) or its series (`ApproveCompetitionSeriesHandler`)
  is approved. The handler tells nobody while the results are off the page or the event is not publicly visible
  (`IsCompetitionPubliclyVisible` - the link would 404); the next publish or the approval runs it again. **Never twice**:
  each recipient's `official_result_notice` row is claimed with `INSERT .. ON CONFLICT DO NOTHING` in the notification's
  transaction (`OfficialResultNoticeRepository::claim()`), so a publish → unpublish → publish before the worker ran, a late
  result and an approval running at the same moment all meet on the unique index - one of them tells the player.
- **`AdvanceQualified`** (`sourceRoundIds[]`, `targetRoundIds[]`, `distribution` `single` | `balanced` | `by_source`,
  `targetBySource`, `bestOfEachCountry`, `dryRun`, `planHash`) - qualified entries of the sources into the targets, same
  category only. Solo: the person joins the target round; pair/team: a new team with the same people and name. Skipped:
  `already_in_target` (the person / that exact set of people is there), `member_already_in_target`,
  `member_already_planned` (a person in two qualified pairs/teams goes once, with the better-seeded one - never a
  unique-index failure, never two parallel rounds), `qualified_twice`. `balanced` = serpentine by seed (1→T1, 2→T2, 3→T2,
  4→T1, …). The dry run returns the exact plan + `planHash` (assignments, skips, target entries, distribution, the country
  rule); applying requires the hash and re-plans under the lock - any difference → `AdvancementPlanChanged` (409),
  nothing written. Advancing twice adds nobody; unmarking never removes. The people of a plan are loaded in one
  statement.
  **The country rule** (`bestOfEachCountry` 1..99, WJPC's "the best of every country advances whatever their time"):
  the plan also takes the best K ranked entries of every country **over all the source rounds**, by the advancement
  seed - a pair/team counts for each of its members' countries, entries already marked count too (a country whose best
  is in already gets nobody extra). Those not marked yet are flagged `byCountryRule` and listed in
  `markedByCountryRule`; applying the plan marks them qualified in their own round first (one confirmation, one
  transaction, one `planHash`), so the marks always say who advanced. Ranked entries without a country are listed
  (`withoutCountry`) for the organiser to mark by hand - never taken. Decided over a page-side pre-selection: the seed
  lives in PHP (`AdvancementSeeding`) and the plan is the review step organisers already confirm.
- **`TakeEntryOutOfRound`** (`competitionId`, `roundId`, `entry`) - "Take out of this round" on the results desk, for an
  entry put in by mistake (a wrong advance): a person's `CompetitionParticipantRound` goes (they stay in the event and its
  other rounds); a pair/team goes with its members' places in that round. Refused (`OfficialResultsProtected`
  `round_entry_has_result` / `team_has_result`) while the entry has a result or a qualified mark.

Qualified marks are written only through `RecordRoundResults` changes, so helper pre-selections (Top N, best of each
country) made in a page surface conflicts like any other change.

## Guards - official data never disappears as a side effect

`OfficialResultsGuard` answers who holds official data (a result or a qualified mark - own, or the pair's/team's).
Refusals throw `OfficialResultsProtected` (409, reason `official_results.guard.*`):

| Change | Rule |
|---|---|
| Delete a pair/team (participants sheet, `ApplyParticipantSheetChanges` op `deleteTeam`) | refused while it has a result or qualified mark (`team_has_result`) |
| Take a person out of a round (participants sheet, op `place` → `out`) | refused when their own entry holds data in that round, or their linked player - linked now or when the change set started - added an own time there (`has_result_in_round`, a text per cause); the whole group is refused, nothing of it is written |
| A member leaves a pair/team holding data (participants sheet, op `place` → out, without a pair/team, another pair/team) | allowed with the warning `team_result_line_up_changed` while the pair/team keeps at least one member taking part (not removed, not on the waitlist of a managed event); a group leaving it with nobody taking part is refused (`team_has_result`) |
| Remove a person from the event (participants sheet, op `remove`) | refused when they hold data anywhere in the event - their own, their pair's/team's, or their player's own time (`has_result_in_event`) |
| Import (planner `SiteSnapshot::hasAnyResult()` / `teamHasOfficialResult()`) | official results count like players' times (D11): people kept, entries kept, emptied pairs/teams with data kept (warning) |
| `LeaveCompetition`, switching identity in `JoinCompetition` | a self-joined row holding data is disconnected, not deleted |
| Change a round's category (`EditCompetitionRoundHandler`, also internal API PATCH) | refused while any entry has a result or a qualified mark (`countEntriesWithOfficialDataInRound()`) |
| Delete a round | internal API: 409 when it has player times **or official results / qualified marks**; web: a confirmation listing the official results, bound to the list (`confirmedOfficialResultsHash`, re-checked under the lock) |
| Delete an event (internal API `DELETE /internal-api/competitions/{id}`, `refuseWhenItHasResults`) | 409 when it has player times **or official results / qualified marks** (`countEntriesWithOfficialDataInCompetition()`); the web delete asks its own way |
| Take an entry out of its round (results desk, `TakeEntryOutOfRound`) | refused while it has a result or a qualified mark |
| Move a person between pairs/teams (participants sheet, op `place` `team:A` → `team:B`) | allowed; a warning that the result now belongs to the new line-up - the pair/team left behind keeps somebody taking part (row above) |

Every change in this table takes the event's `CompetitionParticipantsLock` like the result writes do (`SerializedByLock`,
competitionId resolved from the authorised entity and re-checked by the handler), and its guard reads the database under
it - so a result recorded at the same moment is either seen by the check or recorded after the change, never lost while
both sides report success. `SerializedByLockMessagesTest` fails for any handler touching participants, entries, teams or
rounds whose message does not take the lock (or carry a listed reason).

## Read models

- `GetRoundResultEntries::forRound()` / `byRefs()` - every entry of a round (organiser tooling: participant names as
  recorded, no blocklist; only people going to the event - `CompetitionParticipantGoing`: removed people and the
  waitlist of a managed event are no entries, a pair/team leaves such members out, and the write path treats them the
  same way), ranked and ordered (rank, did not start, no result; ties by table number, name), with
  members, countries, linked player, table, result, qualified, entered by/at. `RoundResultEntry::jsonSerialize()` is the
  JSON every endpoint and Mercure update uses.
- `GetRoundResultsOverview::forCompetition()` / `forRound()` - every round with stopwatch, publication, piece count of
  a single-puzzle round, `tableNumbersOff` and the counts (entries, with table number, with result, qualified - the
  going rule like the entries) - the seating readiness line "Tables: 180 / 200 assigned" - plus `peopleOnWaitlist`
  (people of the round on the waitlist: the desk and the seating page say "N people on the waitlist are in this round -
  give them a spot to include them", `official_results/_waitlist_note.html.twig`), and whether that line shows now (`showsTablesReadiness`, JSON
  `tablesReadiness`: THE rule, `SeatingReadiness`, see [seating.md](seating.md)). One statement.
- `GetOfficialResultRecipients` - the notification fan-out (players not told about the round yet).

## Public round page (as built)

A round whose results are published leads its public page (`event_round_results` / `edition_round_results`,
`RoundResultsPageBuilder`) with the organiser's ranking; everything else stays main's round page.

- **Not published - or published with nothing ranked: the page is exactly as before**, byte for byte, and runs the same
  statements. `EditionRoundDetail::$resultsPublished` rides on the rounds statement the page runs anyway
  (`GetEditionRounds`); every expression of `round_results.html.twig` that depends on official results sits inside an
  existing line or tag. Both layouts share `round_results/_puzzle_card.html.twig` and `round_results/_player_times.html.twig`.
- **Published** (`round_results/_official.html.twig`): the puzzle card(s), then **Official results**, the list of times since
  2026-12-24 ([list-of-times.md "Results of a round"](../list-of-times.md#results-of-a-round)) - rank (ties share
  it, the cup, silver and bronze), the entrant (the person, or the pair's/team's members with the name as a fact), the
  gaps, the result (`official_results/_result.html.twig`: "1:23:45", "479 of 500 pieces")
  and a **Q** label for a qualified entry with a legend. Did not start, no result yet and table numbers are the
  organiser's - never shown. Below it, folded in a `<details>` "Times added by puzzlers (N)", main's list of times with
  its note ("not the official placings"). The round's external results link turns into **Organiser's results** (the MSP
  table is the official result now). The meta description says "Official results of …"; the round has no JSON-LD.
- **Read model `GetPublishedRoundResults::forRound()`** (entries through `OfficialEntrantsView` since competition toolkit A5 - shared with the competitor pages and standings; pick rounds' chips and per-puzzle "Add to my profile": round-formats.md "Public round page of `pick` rounds"): entries with a ranked result (people removed from the event left
  out, like the organiser's tools), ranked with `OfficialResultsRanking` over all of them, then the rows hidden from the
  viewer (`HiddenPlayers`) dropped **without renumbering** - a solo row of a hidden player; a pair/team with a hidden
  linked member unless the viewer is a linked member too (main's group rule). Names are always the organiser's participant
  names; a linked player links to their profile (avatar, flag) only when the viewer may see them
  (`PrivateProfileAccess::sqlIsPrivate()`, the viewer themselves included) - a private player otherwise keeps just the
  organiser's name (`PublishedRoundEntrant`: `playerId` for display, `linkedPlayerId` / `linkedPlayerCode` never rendered).
  One statement (a pair/team round brings its members as JSON; it also says whether the viewer is linked to any entry
  of the round, and their name and country), plus one for the viewer's own times in the round when a row could offer
  "Add to my profile". Pinned: an unpublished page +0, a published one +1 (guest, or a viewer with no offer) / +2 (an
  offer) (`OfficialRoundResultsPageTest`). The meta description counts every ranked entry (`rankedCount`), whatever the
  viewer's blocks hide.
- **Add to my profile**: offered to the signed-in viewer on their own entry. When the organiser linked them to **no
  entry of the round at all** (did not start and no result yet count as entries): on an **unlinked person whose name is
  the viewer's** (`ParticipantNameKey` - case, accents, spaces and dashes do not matter - and no other country), on a
  **pair/team nobody is linked to with one member of the viewer's name** (the same rule), and on a **pair/team with no
  member names at all** (the organiser typed the team's name only, the Minnesota case - nothing tells whose it is, so
  every such viewer; with neither people nor a name - everybody was removed - it reads "(no name)" and is nobody's) - never on every unlinked row for every visitor (an imported WJPC group or pairs round is mostly
  unlinked). Such a viewer gets one line under the table
  instead, "Is your name here? Connect it to your profile" → the event's join flow (`join_competition`), when some name
  of the round is nobody's. Offered for a **finished** result, in a round with **exactly one puzzle** that the viewer
  sees revealed (not left out by the reveal rules, picture not hidden), until they have a time in the round
  (`competition_round_id` = the round, tracker or in the group). Then the own entry - or the unlinked entry with the
  viewer's time - says "On your profile". Derived on every read, nothing stored. The viewer's own
  result saved with "Don't show this result yet" (`hidden_result`, their own or a partner's with them in it) takes the
  offer's place as well: "Hidden for now", leading to their waiting results (`OfficialEntryProfileState::Waiting`) - one
  saved for the round whatever its time, one of no round only with the row's result. Read in the statement of the
  viewer's own times, told to them alone (`HiddenResultOnOfficialResultsTest`). Not at an online event before March 2027
  (docs/TODO.md). Organisers also get the round's tool
  links on a round page with published results (`official_results/_organiser_round_links.html.twig`) - never on an
  untouched round page, which runs exactly main's statements for every viewer (no permission check; pinned by
  `OfficialRoundResultsPageTest`).
  The link is `puzzle_add` with `?competition=<id>&official_entry=<participant_round|team>:<id>`;
  `OfficialEntryTimePrefill` re-runs the very same read model for the viewer and fills the form in (GET) only for an
  entry it offers - anything else is ignored silently: the puzzle, the time, the finished date (the round's start day in
  the round's zone), the competition, and for a pair/team the co-puzzlers (linked members by `#CODE`, the others as guest
  names; a linked member hidden from the viewer - a private player the round page shows them by the organiser's name
  only, or a player the viewer blocks (blocks are one-directional: a player who blocks the viewer is filled in as
  usual, the blocked side must never be able to tell) - comes as a guest under the organiser's participant name, never by
  code or id: browser verification of PR #136, `PuzzleAddOfficialEntryTest::testALinkedPartnerHiddenFromTheViewerIsFilledInAsAGuest`) and the pair's/team's name when the form may still set it (no puzzling team of these exact people yet, or an
  unnamed one - `PuzzlingTeam::nameIfUnnamed()`; with nobody filled in, the name comes along and the save decides). A
  pair/team result **never opens as a solo time**: `OfficialEntryTime` carries the round's category, the co-puzzler
  picker opens in Pair/Team mode without Solo (a "pair" recorded with more people opens as a team), and when the people
  are fewer than the category needs (pair 2, team 3, the viewer included) the form says "Add the person/people you
  puzzled with" - a team typed by name only, a linked viewer whose partner was not recorded. In a pair/team nobody is
  linked to, the member named like the viewer (`ParticipantNameKey`, one match) is left out; with two members of the
  viewer's name nobody is filled in (one of them is the viewer - both would make a pair of three) and the form asks
  "Which one of them are you?" with one link per name (`&official_member=<position>`, read back the same way). The
  entry travels on in the form (hidden `official_entry` + `official_member`) and **the save checks it again**: for a
  pair/team result of the form's competition and puzzle, the people sent must be the category's - a pair exactly two,
  a team three or more, the tracker included (`OfficialEntryTime::groupRefusal()`) - otherwise 422 with "Add the
  person/people you puzzled with" (or "A pair is two people") on the form, everything typed and the photos kept like
  any refused save. So an empty picker or a skipped "Which one are you?" never saves a pair/team result as a solo time.
  A form whose puzzle or competition was changed is no longer that entry. The save is an ordinary time: first try,
  duplicates, secret puzzles and privacy run as for any other. Since rounds of one category may share a puzzle (S2,
  `shared-puzzles-and-divisions.md`), the save names the entry's round (S3) - the time goes into this round, never
  into another round on the same puzzle.
- **The own offer first**: on a round's page, above the puzzles, whoever has an own result to add reads "Your official time:
  <puzzle>", the time and the button of their row (`round_results/_own_offer.html.twig`, `OwnOfficialTimes::onRoundPage()`;
  one card, a row per puzzle of a `pick` round). Why: each puzzle there has "Add my time", and on a round of ten puzzles
  those stood first - a connected player tapped the wrong one and typed a time the page already knew. Where a time of theirs
  may be the same solve, the row says so and has "Link it" first, by the rule of the list below: the add form stops only a
  time that is the same to the second. Only an entry linked to them, only while there is an offer; one statement, asked for
  nobody else. Everybody else's page and an online event's is byte for byte what it was (docs/TODO.md: online after February
  2027).
- **Your official times, all in one place** (`own_official_times`, `/en/your-official-times/{event}`, 2026-12-30): every
  published result of the event the organiser linked to the signed-in player and that is not on their profile yet, those to add
  first, then those to link, the waiting ones last, each by round, with today's "Add to my profile". Why: whoever is connected late (a claim slip handed out weeks after the first
  round) never got the bell of the earlier rounds and had to find each round's page.
  - `OwnOfficialTimes` is the one place: the card on the event and edition pages, the list and the landing ask it, so the
    number on the card is the number of rows whose first button is "Add". What a row offers is `OfficialEntryProfileStates`,
    the rule of the round page and of the pre-filled form.
  - Only **linked** entries. One that merely carries the player's name stays on the round's page: there they see the whole
    table and can judge.
  - A row whose puzzle has a result of theirs from the event's days, alone or with as many, linked to no event **may be the
    same solve** (people type it themselves, by their own stopwatch and so a few seconds off - the seconds decide nothing, of several the nearest is named):
    "Link it" (the Link my results page) stands first, "Add" is the white second button, and the card does not count it -
    "Link my results" does (`GetLinkableSolvingTimes::likelyOnPuzzles()` / `countLikelyFromEvent()`, one SQL condition).
  - Not listed, without a word that they exist: a round of several puzzles with one total time, a puzzle whose name or
    picture is secret, an unfinished result without a time limit, a result with somebody missing or a substitute.
  - No place is shown: a place needs every entry of the round, and reading them all for a handful of rows cost ten times the
    time (`OfficialEntrantsView::ofViewer()` reads the viewer's only). The row links to the round's results.
  - **After connecting** (`PageAfterConnecting`: the claim slip, "This is me", the join page after its marketplace step) the
    player lands on the list when it has something to add, else where that way always led.
  - Signed in only, the player is the session's; 404 for an event that is not public (a draft's own team too: nobody's time
    goes there) and an online one; `private, no-store`, `noindex`. The card costs a guest, somebody not connected and an
    event without published results no statement; a connected player up to four (own entries of the solo rounds, of the
    pair/team rounds, their times in those rounds, their results on those puzzles). `OwnOfficialTimesTest`.
- **Several at once** (the same page, `add_own_official_times`, 2026-12): with two times or more that raise no question the list
  begins with one form: a row per time, ticked from the start, and one button "Add these 9 times" above them (once more below more
  than five). Why: a weekly league leaves a player with a dozen results, and each cost a visit to the add form.
  - **Who has a tick** is one rule, `OfficialTimesSavedTogether`, asked by the page and again by the handler: a time of a single
    person that "Add to my profile" would save without the add form asking anything. No tick, only its own button, for: a pair or
    team, any result of the player on that puzzle (alone or with others, of any day, waiting to be shown too), an imported
    result nobody has claimed with the same time, a pace the form asks about (`SuspiciousTimeFormCheck`), two official times on one
    puzzle, a round whose day is not known (`round.day_known`: the day would be the question). Those rows stand under "One by
    one"; the page never says why.
  - **First try is off**: the site cannot know it, and a wrong one counts in the statistics. "1st try" per ticked row, one tick for
    all from three rows on.
  - **Each row is its own message** (`AddOfficialTimeToProfile`, sent one after the other by `SaveOfficialTimesTogether`, 20 at most):
    its own transaction and lock (player + puzzle), everything read again, and written by the add form's own message
    (`AddPuzzleSolvingTime` / `AddUnfinishedPuzzleSolvingTime`) with what the pre-filled form would hold. A refused row takes none of the
    others back. Never dispatch it inside another handler: the lock would be let go before the outer commit.
  - **The browser sends the result the player saw** (`OfficialTimeChoice`): corrected by the organiser meanwhile, it is not saved. A
    second tap waits for the lock, finds the time on the profile and counts it as added.
  - The answer is a redirect to the list; what was added is carried by the session and said once, above the rows. The list is a
    frame that brings those words into view when they are not (`autoscroll`, the lower button). The added rows stay where they stood as
    "On your profile", a refused one stands first under "One by one", "Show me" beside those words leads to it.
  - **Source `official_entry`** (`SolvingTimeSource`): news in the feed like any result, but no bell to followers for each (twenty at once);
    left out of Night Owl and the hours chart, because the moment of saving says nothing about the hour of the solve.
  - Without the script the button says "Add the chosen times" and the server takes the first 20. The ticks live in
    `sessionStorage` while the tab is open. `OfficialTimesSavedTogetherTest`, `OwnTimesTogetherScriptTest`.
- **Event and edition pages**: `CompetitionEvent::$hasPublishedOfficialResults` (an EXISTS in `GetCompetitionEvents::byId()`,
  the statement every competition page runs anyway) turns on the official counts in `CountCompetitionResults::forCompetition()`
  / `perRound()` - folded into their existing statements, so even an event with official results pays no extra
  statement. They drive `EventTitle::saysResults()` ("Results" in the title), the "Results by round" buttons, and the
  meta descriptions say "the official results round by round" instead of counting times. The sitemap lists a round page
  with published ranked results too. One SQL rule for all of them: `GetPublishedRoundResults::sqlShowsOfficialResults()`
  / `sqlRankedEntriesCount()`.
- **Guards**: `BlocklistCanaryTest` / `PrivateProfileCanaryTest` cover the published table (the queries pass
  `BlocklistQueryCoverageTest` / `PrivateProfileQueryCoverageTest` by using `HiddenPlayers` and `PrivateProfileAccess`).

## JSON API (organiser pages)

Routes under `/{_locale}/official-results/`, JSON in and out, `Cache-Control: private, no-store`, never a redirect
to the login page (401 `sign_in_required`), 403 `forbidden` without `COMPETITION_EDIT` (the round state and
`changes` ask `COMPETITION_RESULTS_ENTRY`, which the event's referees have too - their `table_number` / `qualified`
changes are refused with reason `results_only`, live-results.md "Referees"), writes need
`Content-Type: application/json` (415) and the stateless CSRF token `csrf_token('official_results')` in the
`X-CSRF-Token` header (403 `invalid_csrf_token`) - `OfficialResultsApi`. A round or an event that is unknown or was
deleted is a JSON 404 `{"error": "round_not_found" | "competition_not_found", "message": "…"}` on every route
(`OfficialResultsApiNotFoundSubscriber`, routes `official_results_*`), never Symfony's HTML 404: the client
(`official_results_api.js`) reads a 4xx without our JSON as "busy, retry later", and `isGone()` tells the pages the
round/event is gone - the results desk, the seating page, the live entry and the results overview then say so
("This round does not exist any more"), close their stream and stop their minute refresh and retries; the live entry's
unsent changes of that round are refused one by one (`round_not_found`).

| Method + path | Message | Answer |
|---|---|---|
| `GET rounds/{roundId}` | - | `serverNow`, `serverNowMs` (the live entry's clock offset - the state answer with the shortest round trip wins), `topic`, `competition`, `round`, `rounds`, `entries`, `mercure`; opt-in (competition toolkit C1, R §1.8): `?viewer=1` adds `viewer: {playerId, organiser}` (the live entry always asks - it renders no user data of its own), `?entries=0` leaves `entries` out (and its query), `?entriesKnown=<none|32 hex>` (judge-speed J2) adds `entriesHash` and - when it is the one given - answers `entriesUnchanged: true` instead of `entries` (judge-offline.md C1). Without them the answer is byte-identical to before (`RoundResultsStateGoldenTest`) |
| `GET rounds/{roundId}/event-people` (organisers and referees - the live entry's quick add) | - | `people`: the event's people going who are no entry of the round (`GetLiveResultsEventPeople`; a referee gets no #code of a player private to them) |
| `GET competitions/{competitionId}` (organisers only - the results overview) | - | `rounds` (every round's progress), `mercure` |
| `POST rounds/{roundId}/changes` | `RecordRoundResults` | `dryRun`, `outcomes`, `entries` (400 unreadable set; 409 `another_account` when the body's `expectedPlayerId` is not the session's player - nothing applied) |
| `POST rounds/{roundId}/publish` / `unpublish` | `PublishRoundResults` / `UnpublishRoundResults` | `round` |
| `POST rounds/{roundId}/table-numbers` | `AssignTableNumbers` | `changed`, `entries` (422 `problems`, `changed_meanwhile` with `current`; 400 without `from`) |
| `POST rounds/{roundId}/table-numbers-usage` | `ChangeRoundTableNumbersUsage` | `round` |
| `POST rounds/{roundId}/take-out` | `TakeEntryOutOfRound` | `removed`, `round` (409 `entry_protected`, 404 `entry_not_found`) |
| `POST competitions/{competitionId}/advance` | `AdvanceQualified` | the plan (409 `plan_changed`, 422 `reason`) |

Live updates: after the commit the controller publishes a **private** Mercure update on `/round-results/{roundId}`
(`OfficialResultsLiveUpdates`; a Mercure failure is a logged warning, never a failed write) - for the live entry's
changes and the competitors' propose/withdraw **after the answer is sent** (`AfterResponse` at kernel.terminate,
reliability hardening T4: a hub that does not answer no longer holds back "saved"): `official_results.entries`
(the changed entries + the round), `official_results.refresh` (more than 50 entries changed, or an entry taken out of
the round - fetch the state again),
`official_results.round` (publication / table numbers usage). The same updates go to the referees' topic
`/round-results/{roundId}/referees` with every private linked player withheld (live-results.md "Private players") -
one update for both topics when nothing is withheld, two otherwise.

### Time proposals (competition toolkit P1)

Only for a competition with `time_proposals` on (Competitor pages & QR card; design: `toolkit/B-qr-competitor-page.md`
§5-6 with `toolkit/R-review-and-plan.md` §1.2, §2.4). A competitor signed in on their own page taps Stop → a **pending**
`competition_time_proposal`, never official on its own.

- **Competitor endpoints** (`TimeProposalApi`: signed in, JSON, stateless CSRF `csrf_token('time_proposal')` in
  `X-CSRF-Token`, limiter `time_proposal` 10 per player and round in 10 min): `POST
  /{_locale}/competitor-proposals/rounds/{roundId}` `{proposalId (the phone's UUIDv7), entry, tappedAtMs, offsetMs?,
  rttMs?, stateHash?}` → `ProposeRoundTime`; `POST /{_locale}/competitor-proposals/{proposalId}/withdraw` →
  `WithdrawTimeProposal`. Answer `{status: proposed|withdrawn|known|refused, reason, message, proposal}`. Both take
  `CompetitionParticipantsLock`.
- **Who** (`TimeProposalOwnership`): the player linked to the solo entrant or a member of the pair/team, not removed,
  going, **linked before the round's first stopwatch start** (`linked_after_start` otherwise - the self-connect bypass).
  The first start is `competition_round.stopwatch_first_started_at` (`CompetitionRound::stopwatchOriginalStartAt()`):
  kept through pause/resume (a resume moves `stopwatch_started_at` forward by the pause), the scheduled moment for a
  scheduled start, cleared by a reset; NULL on rows from before P1F = the stored start. Re-picking your own participant
  (join, connect, import/sheet) keeps `connected_at`.
  A known `proposalId` is answered only to the same entry and sender (`invalid_proposal_id` otherwise, nothing leaks);
  it must be a UUIDv7 made within 24 h of the receipt.
- **When**: the tap moment (`tappedAtMs`, the phone's synced clock) must be a moment the stored stopwatch was running
  - a stopped round ran from its start up to the Stop, so a tap before the Stop received after it counts (`late`)
  (`not_running`, `times_up` after the limit, `clock_ahead` > 2 s after the receipt, `too_late` received > 30 min after
  the end - the limit, or the Stop when it came first); none once the entry has a result (`result_recorded`), one pending per entry (`already_proposed`; backed by
  `custom_time_proposal_pending_solo|team`). Seconds from the stored start for the tap and the receipt; > 5 s between
  them = `late`, another stopwatch state hash = `clockChanged`. **Timing verdict (reliability hardening T2,
  competitor-pages.md "Timing you can trust")**: the controller reads what the competitor page's heartbeats left in
  redis-state (`CompetitorHeartbeats`) and passes it in the message with the phone's `offsetSampleAgeMs`,
  `queuedOffline`, `attempts`, `sentAtMs`; `TimeProposalTiming::judge()` stores `timing_verdict` on_time / offline /
  suspicious, `last_heard_at_ms`, `clock_uncertain` (+ the phone's diagnostics). The recorded time is always the tap's
  (Jan) - `suspicious` / `clockUncertain` only make the judge's card warn; `late` is kept as data without any UI.
- **In `RecordRoundResults`**: a `result` change may carry `proposalId` → that proposal is confirmed with the written
  seconds (a non-finished result rejects it `not_finished`; no longer pending = the result stands, `not_pending`); a
  judge's "Not right" is `{"field": "proposal", "entry", "from": {"id"}, "to": {"status": "rejected", "reason":
  "not_finished|wrong_entry|other"}}` (applied = rejected now, unchanged = no longer pending, referees may send it);
  any other applied result on an entry with a pending proposal confirms it (same seconds) or supersedes it
  (`result_recorded`). Every applied result after that which is no longer a confirmed proposal's seconds - cleared (the
  judge's Undo) or changed to another value - takes the confirmation away: the proposal turns `superseded`
  (`result_cleared` / `result_changed`, `supersedeConfirmation()`; `decided_seconds` keeps what it was confirmed as),
  in the same transaction, pushed like any decision (toolkit H3). The resolver's one read therefore loads the round's
  pending **and confirmed** proposals. Outcomes then carry `proposal: {id, status}`. A replay touches nothing. With proposals off the
  resolver runs no statement (`RecordRoundResultsStatementPinTest`), a `proposal` change is `proposals_off`.
- A stopwatch **reset** supersedes the round's pending proposals (`stopwatch_reset`).
- **Puzzle choice** (competition toolkit v2 C2): on a `pick` round a proposal may carry the competitor's puzzle choice
  (`puzzle_choice`, `puzzles` with the tap or `POST /{_locale}/competitor-proposals/{proposalId}/puzzles` →
  `ChangeTimeProposalPuzzles`, answer status `chosen`) - competitor-pages.md "Puzzle choice with the proposal". The
  judges' `TimeProposalView` carries `puzzles: [roundPuzzleId, …]` only when there is one; the judge's Confirm still
  sends the `puzzles` change in the group (C10) - the server never copies the choice onto the entry.
- **Reads**: the round state carries `proposals` (pending + decided in the last 10 minutes, `TimeProposalView`) only
  while the competition has them on; team entries carry `lineupId` while competitor pages or a QR tag mode is set.
- **Live**: `official_results.proposals {roundId, proposals}` on both round topics (identical payload - the participant
  as the organiser recorded them, never a profile), after the commit, from the propose/withdraw/changes/reset
  controllers; more than 50 at once = `official_results.refresh`.
- Load (`tools/time-proposals-load/run.php`, real lock + Postgres, no HTTP): see the script's header for how to run it.

### Subscribing: a token per page, never the cookie

Every organiser page - live entry, results desk, seating, results overview - follows its rounds on a stream of its own
(`assets/official_results_events.js`, `OfficialResultsEvents`) authorised by a short-lived subscriber JWT it gets with
its state: `mercure: {url, topics, token, expiresAt, expiresIn}` (`OfficialResultsSubscription`). The token is minted
only after the voter let the request in (the round state and the live entry: `COMPETITION_RESULTS_ENTRY`, so referees
get their round's; desk, seating, overview and `GET competitions/{id}`: `COMPETITION_EDIT`), lists its topics one by
one (`/round-results/{id}` + the public `/round-stopwatch/{id}` for a round's page - a referee gets
`/round-results/{id}/referees` instead; every round's `/round-results/{id}` for the overview - never a URI template), may subscribe only, lasts an hour, and is signed with the hub key through
MercureBundle's token factory (`null` + a warning when none can be made: the page then lives on its state refreshes).
A token cannot be taken back: after a referee or a maintainer loses their rights, the page stops its stream at its next
state fetch (at most 60 s - the 403 suspends it), but a token copied out of the page stays valid until it expires (at
most 1 h) and receives the round's full entry updates until then.

Why not the subscriber cookie (`__Secure-mercure_access_token`, `mercureAuthorization` before the Mercure 1.0 hub): `MercureSubscribeCookieListener` rewrites it on **every** signed-in response
with that request's topics only (the chat topics), so any other request - another tab, a JSON call - dropped the round
topic from it, and the stream's next reconnect (a Wi-Fi drop, a sleeping laptop, the hub's write timeout every ~10 min)
silently stopped receiving private updates (review 2 M1). A token sent with the connection beats the cookie (checked on
Mercure 0.24.2 and again on 1.1.6, the hub dev and production run), so the cookie now carries the chat topics only - no official
results controller adds a topic to `MercureTopicCollector` any more, and the base layout's `mercure-hub` subscription
(unread counts, conversations) is untouched.

`OfficialResultsEvents`:
- reads the stream with `fetch()` and parses the server-sent events itself (`EventStreamParser`), because EventSource
  cannot send a header: the token goes as `Authorization: Bearer` - **never in the URL** (Traefik logs the request
  path with its query of slow 2xx answers, which every stream is, and Mercure 1.0 drops the `authorization` query
  parameter), with `credentials: 'omit'` and `Last-Event-ID` after a drop;
- reopens after the stream ended (the hub's write timeout), a network error or a 5xx after 1 s, 2 s, 5 s, 15 s, then
  every minute (never sooner than the hub's `retry:`; a stream that stayed open 30 s starts from 1 s again), and
  fetches the page's state once it is open again (catch-up - whatever was published meanwhile);
- treats a stream silent for 100 s as dead (the hub sends a heartbeat comment every 40 s; a phone woken from sleep, a
  Wi-Fi switch) and opens it again;
- on 401 (an ended or refused token - the hub closes a token's stream ~7 s before `exp` and refuses it after) and when a
  token has less than 15 minutes left, asks the page for its state again for a fresh token; an open stream is replaced
  by opening the new one first, then closing the old one (updates arriving on both are handed over once, by event id).
  The pages fetch their state every minute while shown anyway, so the renewal normally rides on that; a page in the
  background renews by itself;
- stops (`suspend()`) when a state answers signed out / no rights - a token is for whoever may still use the page - and
  resumes with the next state that answers (the banner's Retry, signing in again);
- hands every update over parsed; the pages filter by `type` / `roundId` as before. Turbo leaving the page closes it.

The pages keep their periodic state fetch (once a minute while shown, and when the tab comes back or the network
returns) as the last safety net. Dev: the hub runs on another port, so the browser sends a CORS preflight for
`authorization, last-event-id` - Mercure allows both for `cors_origins` (compose.yml); production is same-origin and
needs no hub change. Pinned by `tests/official-results-events-harness.mjs` (`OfficialResultsEventsScriptsTest`: parser,
backoff, catch-up, 401, renewal, silence, suspend, close), `OfficialResultsSubscriptionTest` (topics, `exp`, the
signature) and `LiveUpdatesSubscriptionTest` (who gets a token, the pages carry it, the cookie carries no round topic).

## Seating

Table numbers before each in-person round - the seating page (`round_seating`: type, swap, drag and renumber, clear,
"this round doesn't use table numbers"), auto-assign as a proposal first (earlier rounds through `AdvancementSeeding`,
MySpeedPuzzling times, a draw, by name), the printed lists and the readiness line: [seating.md](seating.md).

**Unfinished entries (2026-11-16, unfinished-results-plan.md step 4):** "Add to my profile" is offered for an entry that did
not finish within the time limit too - only in a round with a time limit (the only kind an unfinished result can be
recorded against); the form opens with "I didn't finish within the time limit" on and the pieces filled in
(`OfficialEntryTime::$piecesPlaced`). An unfinished result the viewer has in the round makes it "On your profile".

## Not built yet (follow-ups in docs/TODO.md)

Several puzzles per round, deriving table numbers
from the table layout tool, results from stopwatch-less timing devices.
