# Live result entry and name tags

The referee's phone during a round, and the name tags that let it find people by camera. Built on the official results
core ([official-results.md](official-results.md): the round entries, `RecordRoundResults`, the JSON API, Mercure).
Decided 2026-10-07 (RESULTS-SPEC §4, §5): "focus on quick action, verify and click save".

## Routes

| Route | Path | Who | What |
|---|---|---|---|
| `live_results` | `GET /en/live-results/{roundId}` (localized, cs `/zadavani-vysledku/{roundId}`) | organisers and referees (`CompetitionResultsEntryVoter`) | the live entry page; `?entrant=<participantId>` opens that person's entry (theirs or their pair's/team's); `?table=<n>` opens the entry at that table, `?entry=<participant_round:id\|team:id>` that entry (the landings of the competition toolkit's table/entry QR codes - a malformed value is ignored, nobody there = "Nobody sits at table N in Group A" / "This entry is not in Group A"); `?notice=tag_unknown` says the scanned name tag is nobody of this event (any more). Every landing parameter is taken out of the URL once used |
| `live_results_event` | `GET /en/live-results/event/{competitionId}` (localized, cs `/zadavani-vysledku-udalosti/{competitionId}`) | organisers and referees | the link to hand the referees (the referees page shows it with a QR): 302 to the current round (`?auto=1`), or - when the event has no rounds - to the round list (organisers) / the event page (referees) |
| `live_results_scan` | `GET /{_locale}/live/{competitionId}/p/{participantId}` - **never change this path**: printed name tags carry it | anyone | the URL in a name tag's QR: organisers and referees → the person's current round with them open; a person removed from the event, unknown or of another event → the current round with `?notice=tag_unknown`; an event without rounds → the round list with a warning; everybody else → the event page (`CompetitionDetailUrl`), an unknown event → the events list |
| `competition_name_tags` | `GET /en/name-tags/{competitionId}` (localized, cs `/jmenovky-ucastniku/{competitionId}`) | organisers | standalone A4 print page; `?round=<roundId>`, `?sort=name|table`, `?waitlist=1` (offered only while somebody is on the waitlist) |
| `competition_referees` | `GET/POST /en/manage-event-referees/{competitionId}` (localized) | organisers (`CompetitionEditVoter`) | the referees page: list, add by player search, remove (`competition_referee_remove`, POST + CSRF), the link for referees with copy button and QR (`competition_referees_qr_code`, SVG, `private, max-age=86400`) |

All of them answer `Cache-Control: private, no-store` and `X-Robots-Tag: noindex, nofollow`. The participants
sheet's Tools menu has "Name tags" (in-person events only) next to its other tools (registration settings, check-in);
the round list links `live_results` (results desk stream). The name tags sheet shows one tag per row on a phone (the A4 sheet
of two 90 mm columns would widen the page).

**Current round** (`LiveResultsCurrentRound`): the round whose stopwatch runs (the latest started if several run -
parallel halls; a scheduled start counts from its moment, a countdown does not run yet), else the one started last
within 12 hours (a stopwatch start, or the schedule once it passed), else the next one, else the last one. The QR route applies it to the person's own rounds first. On the event link the
device's own pick wins while it is fresh (12 hours) and that round is not stopped (`preferredRound()`, localStorage
`msp.liveResults.round.<competitionId>`, written when the referee switches rounds).

## The page (mobile first, one thumb)

Its own lean layout (`templates/live_results/_layout.html.twig`, competition toolkit C2): no site header, footer,
flashes, banners, modals or Turbo - its own Encore entry `live_entry`; every link is a plain page load. A sticky bar with
back, **the round's name as the page's heading** (the round picker lies transparent over it; its options say the day at the venue -
the round's `timezone`, not the device's - results and "Published"; a switch loads the other round's page) and the **sync pill**; below it the round's line "Tue 1 Dec ·
21 of 21 entered · Published" (counted on the device, unsent results too) and the stopwatch
("Running 0:47:12") and "Tables: 18 / 20" (in-person rounds that use table numbers). **The page carries no data of the
round, its event or its reader** (C1): it says "Loading the round…" and fills itself from one fetch of
`official_results_round_state?viewer=1`.

Lean layout and bundle budget, the data-free page and its parameters, the offline copy (`live_results_shell`, the
`msp_live_player` cookie), the native apps' Turbo bootstrap, snapshots and drafts, the service worker's part and the
QR tag kinds: [judge-offline.md](judge-offline.md) (toolkit C1-C8).

1. **Find** - one input "Table, name or #code" with a 123/ABC switch (numeric pad by default when the round uses
   table numbers, remembered per device - iOS's number pad has no Enter, the big first row is the tap target) and
   Scan. Client-side (`searchEntries()`): an exact table number first (`12` + Enter opens table 12), then tables
   starting with it, then names; names, pair/team names, members' names and player names accent-insensitive, every
   word as a word start; `#code` = the linked player's code (members' too). Enter opens the exact table, else the only
   match. **A unique table opens without Enter** (competition toolkit C7, `uniqueTable()`): digits that are the table
   number of exactly one entry while no other table number starts with them open it at once (tables 1-20: `3` opens,
   `1` waits for `1x`, `12` opens) - a per-phone preference (`autoOpenTable` in localStorage `msp.liveResults.prefs`, on by default, a
   switch in the unsent-results sheet on rounds with tables). With table numbers off (or online) only names. Empty input = **"Still to enter (N)"** - the entries without a
   result, tap to enter (`todo()` with no ranges: table order, then name; up to 40 entries all of them, a bigger round 30,
   10 once results are in, and "Show all N"); a round nobody is in says so, with a link to the participants sheet for
   organisers - then **Recent entries** (`recentEntries()`, left out while there are none but entries are listed):
   results by `enteredAt` from any device plus this device's unsent ones, newest first, one row per entry, each with its
   sync state (✓ saved / clock = not sent / ⚠ needs you). The "recommended: give every entry a table number" hint
   shows while not everybody is seated and the round's seating step holds (`tablesReadiness`, the one rule of
   [seating.md](seating.md#the-seating-step-one-rule) - a round under way or over never nags), with the seating link.
   **My tables** (judge-speed J3, `assets/live_entry_my_tables.js`, rounds with table numbers only): the sheet's field
   "My tables" (`1-20, 41-45`; en dash, commas, semicolons, spaces; 1-9999, ≤ 20 ranges, inline error) is stored **per
   phone and per event** (`myTables` in the preferences, newest 5 events). Once set, Find's empty state shows a chip
   "My tables 1-20, 41-45" (tap = on/off, the text kept; Edit opens the sheet at the field), **"To do at my tables
   (N)"** (my tables' entries with no result shown - the server's or this device's waiting value - in table order,
   ≤ 30 rows; after a Save the next table is on top; at time's up the cards open in Didn't finish), Recent of my tables
   only + "+ N at other tables" (the other-table rows of the usual 15; a tap shows them all until a card opens).
   **"Proposals waiting" and "Puzzle missing" never hide anything** (their counts are every entry's; the list shows
   mine first, then "Other tables"). Typed search, the unique-table open, scans and landings ignore the filter; an
   entry without a table number is never mine. No server part (organiser-assigned ranges: v3).
2. **Entry card** - table, name, members/#code, "Saved: 1:23:45 · Eva · 10:42" (or "Not sent yet: …"), problems of
   this entry (conflict, refused, failing) with their actions. While the round's stopwatch counts down to a scheduled
   start the status line says "Starts in 0:00:09" and there is no Finished now. While it runs **Finished now** comes
   first and gets the focus (no keyboard over it): elapsed = server-synced now − `startedAt`, frozen at the tap. The
   page trusts the stopwatch it knows only while live updates flow or within 10 s of a state fetch; otherwise the tap
   fetches the state first (a stop or pause meanwhile never over-counts - a stopped stopwatch says "type the time";
   a failed fetch keeps what is known). Then
   the time field (`inputmode="numeric"`, the shared `parseResultTime()`, the parsed value always shown under it,
   "longer than the 90 min limit" as a note), **Didn't finish** → counted as **Missing** or **Placed** (reliability
   hardening T1, round-formats.md "Missing pieces and time's up": "missing 37 → placed 963 of 1000", 1..pieces−1;
   saved as `piecesPlaced`), **Did not start**, **Clear**. Once the round's time is up an entry without a result opens
   straight in Didn't finish with the focus in the count - a default only, "Back to the time" is one tap.
3. **Confirm** - on the same entry card (competition toolkit C7): the inputs give way to the result in large type, what it
   replaces ("Replacing a saved result" below) and Save (focused - Enter saves; the time and pieces fields'
   `enterkeyhint="done"` goes here) with Change under it. Save ignores a tap that started within 350 ms of the step
   showing up (`confirmTapAllowed()`, the tap's `pointerdown`): a double tap on Finished now never saves a value nobody
   saw. Same value as saved = "Nothing changed", no write. With a finished time the step offers "+ Pieces missing" (competition
   toolkit T6, official-results.md "Finished with pieces missing"): one tap opens a small count field (open and prefilled
   when the entry has a count), the value reads "1:23:45 · 1 piece missing", Enter in the field saves; Save sends
   `result` then `missing_pieces` as one outbox group. Closed = the stored count stays. A pair/team with a played result
   also gets "Who played" - a three-way segmented choice, "Both played" pressed unless saved otherwise, so the usual Save
   needs no tap (official-results.md "Who played"; `line_up` after the result in the same group). Taps with the stopwatch running: table (unique) → Finished
   now → Save = 4 (`1`,`2` + 2 taps); table → typed time → Save = 10.
4. **Saved** - the change goes into the outbox, a toast "Saved: Puzzle Sharks · 1:23:45" with **Undo** (a waiting
   change is just dropped; a sent one gets the opposite change; then the entry opens again), back to Find with the
   input empty and focused.
   **Pick rounds** (competition toolkit C10, `assets/live_entry_puzzles.js` - round JSON `puzzleFormat`, entry
   `puzzles`, round-formats.md "Per-puzzle results of `pick` rounds"): the card shows a chip per round puzzle between the name and
   the time - its label always, the name and picture only once the puzzle is out (`hidden: false`; a name that came for
   a hidden slot anyway is not shown, a lock instead). The known choice (the server's, this device's waiting or refused
   one) is preselected, else the league's planned puzzle, said as "(planned)" in the question (`../leagues/puzzle-plan.md`). An entry with a planned puzzle
   shows one line - the letter, the full name and "Change" (all the puzzles, folded again after a choice) - also over a saved
   result (then the puzzle saved); on the confirm step the line stands above the time. Nothing planned = all the puzzles. One of N: a tap picks (again: none - but with a planned puzzle a tap on the chosen one keeps it and folds the line); K of N: taps in solving order (order badges), tap again
   removes, a tap when K are chosen replaces the last. Save sends the result **and** the record that fits it as one
   outbox group (`enqueueGroup()`, A rule 7 - never split): finished = all K done (the desk's earlier splits kept when
   they still fit); Didn't finish = a row per chosen puzzle, finished or not (by default only the last chosen is not;
   a tap switches - several may be not finished, T1), a count per one not finished, the others count in full, the
   result is the sum (`total()` of `official_results_puzzles.js`; nothing chosen: K × the
   biggest − 1, `unfinishedMaximum()`); Did not start = no record. A finished result without all K chosen is saved
   alone (the confirm step warns, Save stays enabled). "Save puzzle choice" records the choice alone (at the table, or
   later), fitted to the result shown. Find shows **"Puzzle missing (N)"** (entries with a time or pieces and no
   record) as a filter in place of the recent list. Undo takes back every change of the Save; a refused group shows
   both changes with the server's reasons (`puzzles_mismatch`, `group_refused`, …), Fix reopens with them. Taps:
   table → chip → Finished now → Save. **Finished now per puzzle** (K ≥ 2, real events W5 - round-formats.md "Judge split
   times"): a row per puzzle on the card; a tap records that puzzle's split at the tap (the record alone, Undo), the
   K-th tap opens the confirm step with the result - Save sends both with the last split = the time.
5. **Quick add** - "Not on the list? Add an entrant": a name (solo round) or a pair/team name + members, optional table
   (refused on the device when another entry has it). While typing, "Already on the list?" shows the round's matching
   entries, and below them the **event's people who are no entry of this round** (`GetLiveResultsEventPeople`, asked
   for by the page when quick add first opens - `official_results_event_people`: another group, a forgotten import row, the individual rounds' people in a pairs round - people going
   to the event only: somebody of the waitlist who turns up gets a spot in the participants sheet's People tab first). Picking one of
   them puts that participant into the round (solo: `newEntry.participantId`; a pair/team: the member field gets them,
   `members[].participantId`) - never a second person of the same name, so their link, country and notifications stay.
   The entrant is a `newEntry` with a device-made id: created on the server by its first saved change (the table
   number, else the result), never matched by name.

Views over Find get a history entry of their own (`pushState` - the page has no Turbo),
so the phone's back button returns to Find instead of leaving. Lists and texts are re-rendered; inputs never are.

## Replacing a saved result

An organiser once typed a whole night's times into an earlier, published night: 20 public results overwritten, each with
one small line of warning. So nothing saved is replaced without being named first - on the live entry, the results desk
([results-desk.md](results-desk.md)) and the participants sheet ([participants-spreadsheet.md](participants-spreadsheet.md)).
One module decides and words it, `assets/official_results_replace.js` (pure; `tests/results-replace-harness.mjs`), one native
`<dialog>` asks, `assets/replace_results_dialog.js`; texts `results_replace.*` (`official_results/_replace_texts.html.twig`).
The server is never asked (the round state has `resultsPublished` and every entry), so it works offline; `RecordRoundResults`
and its three-way `from` are unchanged.

- **What counts** (`replacedEntries()`): a saved result, puzzle record or missing count that gets another value or none. A
  record only completed (one more puzzle, finished now) is no replacement; a table number or a qualified mark is none.
- **Every replacement** (`renderReplacing()`): the confirm step shows "Saved now 1:24:00 · A → New 1:25:10 · B" with who saved
  the old one and when (the day too unless today), from the very fields the Save sends (`saveOf()`), and an orange button
  "Replace 1:24:00" / "Remove 1:24:00". A value arriving meanwhile changes the box and restarts the 350 ms guard.
- **The round-level question** (`mayReplace()`, `saveQuestion()`) comes first when the round's results are published, or
  most entries had a result when the page opened - once per page session, and once more when the round is published since.
  It names the round, its results, that they are public and old → new; "Go back" has the focus (Escape and the phone's
  Back are the same). It guards all four ways to write: Save, Confirm on a time proposal, "Save puzzles" and a split.
  If the saved value changed while it was open, "Replace" goes back to the confirm step instead of saving.
- **"Enter into <round> instead"** (`otherRound()`): an unpublished round of the same category with no or few results that
  is under way or starts within 12 hours (running stopwatch first, else the latest; a tie = no offer), online only. A
  typed time (or pieces) goes along for two minutes in the tab (`assets/live_entry_replace.js`) and is filled in, never
  saved, on the card of the same people; Finished now, a puzzle choice and a proposal never travel.
- **A correction of what this device saved moments ago** (the same value, ≤ 10 minutes, this tab, or still unsent) asks
  nothing beyond the Replace button - never judged by "entered by", which is the same organiser last week too.
- **The count** "3 published results replaced" stays in the header after the question was answered; Undo takes one off.

## Referees

At an in-person event volunteers enter results on their phones. They do not need - and must not get - the organisers'
rights (edit or delete the event, participants, registration, rounds, seating, qualification, publishing), so a
competition has **referees** (`CompetitionReferee`: competition, player, added by, added at; unique per competition +
player; an edition is a competition - series owners and maintainers stay full organisers of every edition).

- **Who may enter results** - `CompetitionResultsEntryVoter::COMPETITION_RESULTS_ENTRY` (subject = competition id):
  admins, everybody with `COMPETITION_EDIT`, and the competition's referees. `GetCompetitionPermissions` loads the
  referee rows in the same one statement per request as the organiser rights (`canEnterResults()`), so a referee
  check costs no query of its own.
- **What a referee may do**: open `live_results` / `live_results_event` / `live_results_scan` (a name-tag QR opens the
  live entry like for an organiser), read the round state (`official_results_round_state`) and send result changes
  (`official_results_record`). `RecordRoundResultsController` sets `RecordRoundResults::$resultsOnly` for a caller
  without `COMPETITION_EDIT`, and the handler refuses every `table_number` / `qualified` change of that set one by one
  (`rejected`, reason `results_only`, translated) while the results in the same set go through. Quick add works with a
  result (the new entrant is created by the result change; a table number sent with it is refused). Everything else -
  results desk, export, seating, publish/unpublish, table numbers, advancing, the overview, rounds, stopwatch control,
  participants, registration, check-in, name tags, the event edit page, the referees page - stays `COMPETITION_EDIT`.
- **The page for a referee** hides what they cannot use (the state's `viewer.organiser` is false - the markup is the same
  for everybody, the server refuses a referee's table numbers whatever the page shows): no back link to the round list, no results desk / seating
  links, no "give every entry a table number" hint, no table field in quick add (and its note promises the first
  result only, not a table number - like an organiser's on a round without tables).
- **Private players** (browser verification of PR #136): a referee never gets the #code, profile name or id of a
  linked player who is private to them - PrivateProfileAccess decides, so one who lets the referee see them (allow
  list) stays visible. `RefereeEntriesView` masks the round's entries (`RoundResultEntry::forReferee()`, flagged
  `playerWithheld`) in `official_results_round_state` and the answers to the referee's own
  saves; the quick add's event people (`GetLiveResultsEventPeople`, `withPrivateCodes: false`) lose the code the same
  way. The referee's live updates come on a topic of their own, `/round-results/{roundId}/referees`
  (`OfficialResultsSubscription::forRound($roundId, organiser: false)`): an update has no viewer, so it withholds
  every private player, and the live entry keeps what its own state showed of them (`keepWithheldPlayers()` in
  `official_results_live.js`). Organisers see every code as recorded. `RefereePrivatePlayersTest`.
- **Referees page** (`competition_referees`, linked from the event's tab "More" and from the
  ⋯ menu of its Results page): the referees with who added them and
  when, "Add referees" (the maintainers' player picker, `player_search_autocomplete`, up to 10 at once;
  `AddCompetitionReferee` answers `added` / `already_referee` / `organiser` (an organiser is never stored - they can
  enter results anyway) / `unknown_player` / `limit_reached` (200 per competition), shown as flashes), Remove
  (`RemoveCompetitionReferee`, CSRF; an expired form gets the page again with 422 and removes nothing; results the
  referee entered keep "entered by"), and the **link for referees** - the absolute `live_results_event` URL in the
  page's language with a copy button and its QR (`NameTagQrCode`), to send or to scan from the organiser's screen.
  Referees need a MySpeedPuzzling account and sign in with it. `noindex`, `private, no-store`.
  **Activity** column (judge-speed J1, `GetCompetitionReferees::withActivity()` - the same statement plus one aggregate
  CTE, the page stays at 13 statements, pinned in `CompetitionRefereesPageTest`; the wizard's Extras step keeps
  `ofCompetition()`): "23 results · last 10:42 (Group A)" - the results of the event's entries and teams whose last
  change was theirs (`result_entered_by_id`), the last change in that round's zone (`RoundTimezone::resolve()`), with
  the day ("16 Nov 10:42") when it was not today there; "No results yet" when they changed none. A result changed later
  by somebody else counts for them; a cleared one counts nothing but moves "last". Below 768 px the column folds into
  the player cell. Per-save counts would need a player on `round_result_change_receipt` (v3).
- **"You referee"** (2026-12-17, `events/_refereed.html.twig`): the first card of "Manage events", also for somebody who organises
  nothing - the account menu shows the entry then. Published events of others until the day after their last one
  (`RefereedCompetitions`, drafts and rejected events never), on its day one row per round of today with "Enter times"; never
  a link to an organiser's page.
- A referee's account deletion removes the row (FK cascade); the organiser who added them going leaves `added_by` empty.

## Time proposals (competition toolkit C9, `assets/live_entry_proposals.js`)

Only while the competition has time proposals on (the round state's `proposals`, the Mercure message
`official_results.proposals` - kept by id; a decided proposal never turns pending again; a state answer drops what it no
longer lists unless it came after the state was read). Server side: `official-results.md` "Time proposals".

- **Entry card**: a panel above Finished now - "Proposed 0:49:00", from their phone at the tap's time of day, by the
  participant as the organiser recorded them (pair/team cards only - a solo card's name is the proposer already,
  `proposerName()`), "tapped 3 min ago". **The value is always the tap's seconds** (Jan: never the receipt; no "late"
  badge - also for proposals from before T2). Only evidence is shown (reliability hardening T2, `timing.verdict`,
  `proposalNotes()` / `proposalAlternative()`): suspicious → "Check this time" in warning colour with both times and
  when the phone was online, Confirm still the tapped time, a second button "Use received 0:49:52"; the phone's clock
  in doubt → a note. The waiting list's rows say "Check this time" on a suspicious tap; "stopwatch changed" and
  "linked recently" hints. One big **Confirm** (focused, the
  card is its confirm view - the 350 ms guard of C7 applies; "Replace with" in warning colour when another result is
  saved; "Matches the saved time" and no button when equal), **Change** (the time field prefilled; its Save confirms the
  proposal with the judge's value - also after a reload, the draft keeps it), **Not right** (reason: not finished / wrong
  person or table / other). A proposal decided elsewhere, withdrawn or superseded while the card is open changes in place.
- **Find**: "Proposals waiting (N)" (pending, not decided on this device, oldest receipt first); a row **opens the card**
  - nothing is confirmed from the list.
- **The competitor's puzzle choice** (competition toolkit v2 C3; server: competitor-pages.md "Puzzle choice with the
  proposal"): a pending proposal of a pick round may carry `puzzles` (round puzzle ids, solving order). Opening the
  card pre-selects them (`choiceAfterProposal()` / `choiceWithProposal()`: nothing recorded, or a record that is the
  start of the phone's → the phone's, known puzzles only, at most K; another record stays - the judge's wins) with
  "Chosen on their phone - check" over the chips. While untouched a push re-applies it (the competitor changed it, or
  it was decided/withdrawn → back to the record) - never once the judge tapped a chip or a split, typed pieces, is on
  the confirm step or a draft was restored. A choice that differs from the phone's shows "Their phone says: B → A".
  **Nothing is saved by the pre-select**: Confirm (one tap when K are known - `confirmFields()` unchanged) or Save sends
  it with the result. The waiting rows add the labels ("3 min · B → A"). Harness: `tests/live-results-harness.mjs`.
- **Outbox**: a confirmation is the `result` change with `proposalId` (pick rounds: with `puzzles` in one group, and the
  puzzle choice is required first); a rejection is `field: "proposal"` (`from: {id}`, never chained, no Undo once sent).
  Offline both wait like any change; the outcome's `proposal: {id, status}` updates the page at once (`not_pending` /
  `unknown` fetch the state).
- **Undoing a confirmation** (the result's Undo, or clearing it later) clears the result and the server takes the
  confirmation away in the same transaction: the proposal turns `superseded` (`result_cleared`; changing the result to
  another value afterwards: `result_changed`) - the card says "Confirmation undone - the result was cleared", the
  competitor gets the Stop button back while the round runs and may propose again (toolkit H3). An outcome
  `superseded` for a proposal this page shows as confirmed fetches the state.

## Reliability (`assets/official_results_outbox.js`)

- **Outbox in IndexedDB** (`msp-official-results` / `outbox`), one record per change: `userId`, `roundId`, `seq`,
  `entryRef`, `newEntry`, `field`, `from`, `to`, `state`, `attempts`, `nextAttemptAt`. Stored **before** the network is
  asked (every store operation runs through one queue); a store that refuses (private mode, full) keeps the change in
  memory, still sends it and shows "this browser cannot keep unsent results". Another account's changes on the device
  are never sent ("N results entered under another account wait on this device").
- **From** = what the device believes the server holds: its own earlier waiting change's value, the other device's
  value of a conflict being overwritten, else the server value **the judge's card showed** (reliability F2, D7):
  `shownFromOf()` takes the open entry's `result`, `puzzles` and `missing_pieces` when the card opens and again when
  its confirm step opens (the note names what Save replaces), and `withShownFrom()` puts them on the Save's changes -
  never the value a live update merged in at Save, which would let the Save silently overwrite another judge. The draft
  keeps them (`shownFrom`), so a restored card or confirm step starts from what it showed before the reload. A live
  update of the open entry while its confirm step is open (`savedMeanwhile()`: a shown field has another server value
  and no own change of it waits on the device) re-renders the note ("Saved meanwhile by Michael (6:35 PM): 1:00:47 -
  Save replaces it"), turns Save into a warning "Replace 1:00:47" and restarts its 350 ms tap guard - the next tap is a
  deliberate one over the value the card now shows, which becomes its `from`; the same value saved meanwhile reads
  "This is the saved result already". Without a live update the server's three-way check answers a conflict (the usual
  Keep mine / Take theirs). On the entry step another judge's value shows on the card's line and a Save from there meets
  it as a conflict; this judge's own earlier Save arriving only moves the snapshot along. The results desk's inline
  editor does the same with what it showed at open (`openEditor()`), the result's pieces-missing count included.
- **Sending**: per round, in saving order, batches of ≤ 100 (the server chains changes of one field in a set). A change
  waits only behind earlier changes of the same entry's field; other entries go on. **Groups** (competition toolkit C7,
  `enqueueGroup()` - one Save of several fields of an entry, e.g. a K-of-N round's `puzzles` + `result`): one `groupId`
  on the device only (not on the wire), stored in one IndexedDB transaction, sent only as a whole - a group that does
  not fit the batch waits for the next request, isolating a failing set takes a group as one unit, one held member holds
  the group; "Keep mine" sends the group again as a new group, "Take theirs" and Undo take the whole group. Every change of every round of the
  signed-in organiser is sent from any live entry page (a round switch loses nothing).
- **Answers**: applied/unchanged → gone; conflict → kept with the other value and who/when ("Keep mine" = all my changes
  of that field sent again as one, from their value; "Take theirs" = mine dropped); refused → kept with the server's
  translated reason, or the generic translated "could not be read" - never a key or a developer text ("Fix" opens the
  entry with the value, "Discard"); a new save of that field replaces a refused/conflicting one. The server keeps the id
  of every change it took (`RoundResultChangeReceipt`): a replay whose answer got lost is `unchanged` even after
  somebody corrected the value meanwhile.
- **Failures** - only our endpoint's JSON is a verdict (`officialResultsRequest()` kinds):
  - signed out (401, any redirect, a 200 that is not JSON) → stop, keep everything, "Sign in again" banner with a
    sign-in link in a new tab and Retry (also retried when the window gets the focus back). Banners sit above the find
    view; while a card (entry / confirm) or quick add is open they render below it, so one showing up never moves Save
    under a finger (F1, D6);
  - **another account** (reliability hardening F1, D1): every set names its player (`expectedPlayerId` = the items'
    `userId`); a session that is somebody else's by now (another player signed in on the same browser) answers 409
    `another_account` and applies nothing - the outbox stops as for signed out. After signed out / another account
    nothing is sent again - not by Retry, not per item - until a fresh state named the outbox's player
    (`Outbox.viewerIs()`); a state of another player on a live page stops the outbox and reloads the page as theirs
    (as goLive() does - the changes stay on the device, "N results entered under another account …", and go when their
    player signs in again; where the outbox is in memory only the page stays and says so). A request without the field
    (an older page) is not checked;
  - 403 `invalid_csrf_token` → stop, "This page is out of date - reload it" with Reload;
  - 403 `forbidden` (no rights for that round's event, e.g. yesterday's event the referee is no maintainer of any more)
    → **only that round's changes** are set apart (`state: forbidden`), every other round goes on; a banner counts them
    with "Show" (the list: Retry, and Discard with a confirmation, "Discard them" for all); the page's own round
    forbidden (its state fetch too) shows "This account may not enter results of this event";
  - 404 `round_not_found` (the round was deleted) → that round's waiting changes are refused with the reason;
  - offline/timeout (15 s) → retry after 1, 2, 4 … 30 s; the `online` event or any state answered (an offline copy
    going live included) cuts that pause short (`connectionBack()`, competition toolkit C7) - changes set apart for
    rights, refusals, conflicts, a busy server's or a server error's own pause stay as they are;
  - busy: 408 / 425 / 429 and every 4xx that is not our JSON (a rate limiter's or CrowdSec's HTML page, a proxy) → no
    verdict on any change: everything pauses for the `Retry-After` the answer asks (at most 15 min - Retry sends at
    once), else 5 s, 15 s … 2 min; nothing is refused, no batch is split;
  - 5xx → the batch is split up, a change failing alone pauses 5 s, 15 s … 2 min on its own (at least its
    `Retry-After`; after 3 attempts shown as "the server keeps failing"); a whole set the server cannot read is split
    up and the unreadable change refused alone.
  - A waiting change of a round of **another event** (not in this page's round list) can be discarded with a
    confirmation.
- **Two tabs**: one sends at a time (Web Locks `ifAvailable`, a localStorage lease where they are missing); every tab
  reads the shared store and a BroadcastChannel tells the others to re-read. Two senders at once would do no harm -
  replays answer `unchanged`.
- **Leaving**: `beforeunload` warns while anything is unsent; a link out of the tool asks first in the page's words
  (`linkNavigation()` in `live_entry_page.js`: another live entry page is fine - it sends them; a new tab, `#` or a
  modifier click is no leaving), and a leave answered there or a round switch is not asked again by `beforeunload`.
- **Sync pill**, always visible: "All saved" / "Saving…" / "3 waiting" / "3 waiting - offline" / "2 need you"
  (conflicts, refusals, changes without rights) / "Sign in again" / "No permission" / "Reload the page"; tap → the list
  of what is not saved yet with the actions above.
- A reload without a connection opens the page's offline copy (service worker, toolkit C6 -
  [judge-offline.md](judge-offline.md)) on a device that had the page open online once; the native apps cannot (no
  worker - the sheet says so).

## Live updates

The page follows the round's private `/round-results/{roundId}` (a referee: `/round-results/{roundId}/referees`, see
"Private players" above) and the public `/round-stopwatch/{roundId}` on one stream of its own, authorised by the
subscriber token its state carries (`mercure`, minted after the voter - a referee gets their round's too) and kept by `OfficialResultsEvents` (`assets/official_results_events.js`, shared with the desk,
seating and the overview - official-results.md "Subscribing: a token per page, never the cookie"): reopened with
backoff after a drop, an error or the hub's write timeout (then the state is fetched again - catch-up), renewed with
the state before the token ends, stopped while the state answers signed out / no rights (until Retry). The Mercure
cookie is no longer involved - other responses can not take the round away from the page any more.
Entries updates are merged by ref (own saves arrive twice, harmlessly); `refresh` refetches; the stopwatch payload
updates the clock; the state is also fetched every 60 s while visible and when the tab comes back. "Finished now"
trusts the stopwatch only while the stream is live (open and not silent) or the state was fetched in the last 10 s.
The clock offset is NTP-style (midpoint of the state request), measured on the monotonic clock
(`performance.timeOrigin + performance.now()`, `monotonicNow()`): a change of the phone's wall clock while the page is
open moves neither "Finished now" nor the countdown (F1, D2). A sleep (`performance.now()` stands still on most phones)
or a clock change is seen when the wall and the monotonic clock disagree by > 2 s about the time that passed: after the
page was hidden the estimate moves on by the difference (a sleep), while visible it stays (a clock change); the samples
are dropped, a sample taken across it is left out and the state is fetched for a fresh one. Snapshots keep the offset
against the wall clock (the next page load's monotonic clock starts from it).

## Scanning (`assets/official_results_scan.js`)

Lazy, separate from the EAN scanner (`barcode_scanner_controller.js` unchanged): `BarcodeDetector` with `qr_code` where
the browser reads QR, else the same zbar-wasm + polyfill scripts from the same URLs (loaded once per page whoever asks
first). Full-screen camera, ~10 reads a second, vibration on a read. `parseNameTagUrl()` reads the ids from any
`http(s)://…/{locale}/live/{competitionId}/p/{participantId}`; another event's tag or any other code → "This QR code
is not a name tag of this event"; a person not in the selected round → "… not in Group A" + "Open their round" (the
scan URL). The native apps' scanner bridge reads EAN only, so the apps use the web camera here.
Since toolkit C8 the scanner reads every competition tag (`parseCompetitionTagUrl()`: person, line-up, table, entry -
`parseNameTagUrl()` is its wrapper) and resolves it on the phone, offline across the event's snapshots too:
[judge-offline.md](judge-offline.md) "QR kinds in the judge page".

**Continuous scanning with a warm camera** (judge-speed J4, `assets/live_entry_scan_session.js`): scan → the card →
Save → the scanner is back over Find at once with the Saved toast (Undo) on top of it (toast `z-index` 1095, above the
overlays; at the top under the scanner's head while it shows, never over its footer buttons) and the same camera - no new `getUserMedia`, so no second permission question while the page is open. Only an
entry opened by a scan, only its own Save (Save, Confirm / Use received, the puzzle choice, "Nothing changed") and only
with the phone's preference "After Save, scan the next tag" on (default on; the switch in the sheet, on every round).
Back, Escape, Undo and typed tables behave as before; a not-found or foreign tag closes the scanner with its notice.
The tag just saved is ignored while it stays in view - until no frame showed it for 1.5 s ("Saved - point at the next
tag"); any other tag acts at once; a code acts once per scan; a frame with two tags that would act acts on neither
(the next frame with one does - never a guess). The ignore ends once any code acted and when the page is hidden; the
back/forward cache's `pageshow` restarts an open scanner. The camera is parked (tracks live, no decoding) while a
card is open and released 90 s after the last read acted on (also with the scanner open), when the page is hidden,
left or frozen, and when the browser ends the track (one automatic retry with the scanner open, then "Try again"). The
Scan button shows a green dot while the camera is warm ("Scan - camera ready"). The scanner's footer: "Try again" (only
after a failure) and "Type a table instead". Building blocks in `official_results_scan.js`: `openQrCamera()` /
`cameraOf()`, `qrReader()` (one detector per page: BarcodeDetector `qr_code`, else the self-hosted zbar polyfill),
`detectLoop()`. Proven by `tests/live-entry-scan-harness.mjs` (`LiveEntryScanScriptsTest`) and chaos
`s14_continuous_scanning`; real phones: [judge-device-checklist.md](judge-device-checklist.md) steps 6a-6d.

## Name tags (`competition_name_tags`)

A4, 2 × 5 tags of 90 × 55 mm with dashed cut lines; each: event (and round), name (smaller from 25 characters), flag
(`build/images/<country>.svg`), #CODE of a linked player **with a public profile** (a badge is worn in public - a
private player's code is never printed, whoever prints), the table of the person's **first** round by schedule (a
pair's/team's number in a pair/team round; none when that round has none or does not use table numbers - the page says
to print again after re-seating), and a QR (`NameTagQrCode`: bacon/bacon-qr-code SVG inline, error correction M,
~9 KB each - no request per tag) of the absolute `live_results_scan` URL in the page's language. Everybody going
(`CompetitionParticipantGoing`: not removed, not waitlisted - the waitlist too when the organiser ticks "Also the N
people on the waitlist") by name, or one round's people with that round's numbers; sorted by name or table (no table
last). `GetCompetitionNameTags`: one statement.

The competition toolkit's tag kinds (people / line-ups / tables / entries), layouts (tags / table tents) and where each
scan leads: `competitor-pages.md` "QR modes and tag routes" and "Printing".

Drawing a QR costs ~15 ms (the ~110-character URL is a version 7 code), so each SVG is cached per URL in the
`name_tag_qr_cache` pool for 90 days: 200 tags shown again render in ~0.1 s instead of ~4 s (pinned by a test). The URL
keeps the route's shape - printed tags keep working and the in-page scanner checks the event's id in it.

## Tests

`tests/Controller/LiveResults/` (page access, state, entrant, the event's people for quick add, the live updates token,
event link, QR route for organisers / others / foreign / unknown / removed / an event without rounds, name tags content,
private codes, the waitlist, 200 tags with cached codes, round filter, sort; the participants sheet's Tools entry is
pinned by `tests/Controller/ParticipantsSheet/ParticipantsSheetPageTest.php`),
`tests/Controller/Referees/` (who may enter results, a referee's result / refused table and qualified changes / quick
add, every organiser-only page and endpoint refused to a referee, event link and QR route for a referee, the referees
page: access, add, organiser/duplicate notes, 422, remove, CSRF, series maintainers), `tests/MessageHandler/
CompetitionRefereeHandlersTest.php`, `tests/Query/GetCompetitionPermissionsTest.php` (`canEnterResults()`),
`tests/Services/LiveResults/LiveResultsCurrentRoundTest.php`, `tests/LiveResultsScriptsTest.php` running
`tests/live-results-harness.mjs` under node (the outbox state machine with a fake server and clock: stored before sent,
order, batches, conflicts, refusals, auth, a 403 for one event while another goes on, a stale page, a busy server with
and without Retry-After, a deleted round, offline backoff, server-error isolation, two tabs, lease fallback, foreign
account, broken store; the JSON client's classification of answers; search; shown values; recent list; result texts;
time parser; QR URL parsing; round preference; pick rounds: chips and the hidden-name defence, taps, preselect,
the grouped save never split, the unfinished total, Undo of a sent group, refusals, "Puzzle missing"); the live updates stream: `tests/OfficialResultsEventsScriptsTest.php`
and `tests/Controller/OfficialResults/LiveUpdatesSubscriptionTest.php` (official-results.md).

## Follow-ups

- The live updates stream is not covered by an automated browser test (the dev hub runs on another host); the module
  is pinned under node, and was run against the dev hub (Mercure 0.24.2) with tokens from `OfficialResultsSubscription`:
  private + public updates on one token, nothing without it, 401 → fresh token → reopened, the hub's close before `exp`.
- Table numbers are not edited on the live entry (only given to a quick-added entrant) - that is the seating page's job.
- The native apps could get a QR mode in their scanner bridge.
- Quick add has no country field (the name tag and "best of each country" need one - set it in the participants sheet).
