# Participant import: upload → columns → preview → confirm

Status: **built (PR 2)** (2026-10-07) - see "As built" at the end for what differs from the plan below. Extends
[participants.md](participants.md) §Excel Import, which
documents the rules the import already follows (matching, round names, teams). Those rules stay; this adds CSV, a sheet
chooser, a column mapping step, a preview of exactly what will happen, and a second, opt-in mode in which **the file is
the truth**.

## Why

An organiser (~230 participants, rounds Solo / Pair / Team / Team Relay) keeps her registration in a spreadsheet with
many other columns (member numbers, addresses…) on several sheets. What went wrong for her:

1. **CSV was refused** ("CSV is not supported yet"). She has to export one sheet, so CSV is the natural format.
2. **The import never removes a round entry.** A person she took out of a round in her sheet stayed in it (two such
   entries on production). Nothing said what it had kept.
3. **Names written in two ways** became two participants: a straight `'` and a curly `’` apostrophe, and a corrected
   typo typed as a new row while the old spelling stayed on the site (she removed the old ones by hand).
4. **Different groups share a team name inside a round.** Two different 4-person teams are both called the same in the
   Team round, and so are two pairs in the Pair round. On production they are separate teams only because they already
   existed. Imported into an empty event, the same file puts **8 people into one team** and 4 into one pair (verified
   locally with a copy of the event).
5. **An older file brings removed people back.** Importing a file made before she removed somebody silently restored
   them (reported as "updated").
6. Every message arrived as a flash after the fact, one per row (an export imported into another event gives 230
   identical warnings).

## Decisions

| # | Decision |
|---|----------|
| D1 | **Formats:** `.xlsx` (every sheet), `.csv`, `.tsv`, `.txt`. CSV: delimiter detected among `,` `;` TAB by a field count that stays the same over the first 20 records (not by counting characters - `;` files often hold `Solo, Pair` in a cell), an Excel `sep=;` first line honoured and skipped, quoted fields (RFC 4180), lone `\r` line ends. Encoding: BOM first (UTF-8, UTF-16LE/BE - Excel's "Unicode text" is UTF-16 + TAB), then valid UTF-8, then Windows-1250 when the bytes look Central European (0x8A 0x8D 0x8E 0x9A 0x9D 0x9E 0xE8 0xEC 0xF8 …), otherwise Windows-1252. The preview has **Encoding** and **Separator** selects ("Automatic" first) to override. `.xls` / `.ods` are not added (TODO). |
| D2 | **Nothing is written before the organiser confirms.** The upload is kept in object storage (D9), the page shows columns + preview, and only "Confirm" writes. |
| D3 | **Sheet chooser** for an `.xlsx` with more than one non-empty sheet. Hidden sheets are listed with "(hidden)" and never preselected. Switching sheets resets the mapping. **Header row** = the first row with at least 2 non-empty cells (title rows above it are skipped). Merged cells take the top-left value in every cell of the range (a team name merged over 4 rows). Formulas give their cached value, never a recalculation. At most 5,000 rows × 100 columns are read (as built: 40 columns, plus size limits - see "As built"). |
| D4 | **Column mapping.** Every column is shown with its header and up to 3 sample values, plus a select: *Ignore* / Name / First name / Last name / Country / Rounds (list) / Round (one) / Team (every pair/team round of the row) / Team in round *X* (one option per pair/team round) / MySpeedPuzzling player id / Participant id / External id / Status. Known headers are detected (D5), anything else defaults to *Ignore*: extra columns are not an error (the preview lists them as "Not imported"). Each field except *Team in round X* (one per round) can be mapped once; a second column for the same field is an error shown next to the select. |
| D5 | **Header detection** (case-, space-, `_`/`-`-insensitive): everything the importer reads today plus a few aliases (full name, first/last name, surname, country code, rounds, division(s), team, `team: <round>`, `<round> team`, msp id). More aliases (localized headers) → `docs/TODO.md`. An event with divisions reads `division(s)` as the entries' Division instead (shared-puzzles-and-divisions.md "As built: D3 + D4"). |
| D6 | **First + Last name** mapped → name = `first + ' ' + last`. Name **or** First+Last is required; without it the preview shows only "Choose the column with the participants' names". |
| D7 | **Two modes, chosen explicitly on the preview (Jan, 2026-10-07):** **Update only** (default, today's behaviour: add new people, update existing ones, nothing is removed) and **Full sync – the file is the truth** (additionally removes what is on the site but not in the file: participants, their round entries, and pairs/teams the import empties). The preview always lists exactly what full sync would remove (people, round entries, team changes, pairs/teams per round): in *Update only* as "On the site but not in the file – kept", in *Full sync* as "Will be removed". Confirming a sync that removes anything needs a checkbox; when it removes more than 25 % of the active participants (and at least 10), the organiser types the number of people removed instead. |
| D7b | **Full sync is refused (radio disabled with the reason, and refused again on confirm) when the plan cannot vouch for every row:** a row without a name, a row skipped as ambiguous, an unknown round name in a mapped rounds column (as built since 2026-12-23: one the organiser did not point at a round of the event - "As built: round names the event does not have"), rounds of the event whose names differ only in case, more than 3 `participant_id`s of another event, or no row matching any existing participant while the event has active participants (a wrong Name column or the wrong file). |
| D8 | **Confirm re-checks.** Fingerprint = sha256 of (the mapped rows, the mode, the **event state version**). The state version is one query hashing, in id order, the event's participants (id, name, country, external id, player, deleted, source), round entries (id, participant, round, team), teams (id, round, name) and rounds (id, name, category). The handler computes it again inside its transaction and under a per-event lock; a different fingerprint → nothing is written, back to the preview with "Something changed on the site since the preview – please check it again." Results are not in the hash (they arrive all day on event day); the handler re-runs the results guard (D11) for every planned removal and treats a new result like a stale preview. One message, one handler, one transaction. A second click on Confirm after a successful import answers "Already imported" (the stash records `appliedAt`). |
| D9 | **Temporary storage = object storage**, not local `/tmp`: blue-green deploys run two containers and FrankenPHP workers are long-lived, so the confirm may hit another container. Same pattern as `PhotoStash`: `ParticipantImportStash` keeps `tmp-imports/<competitionId>/<token>` (the file), `<token>.json` (original name, format, uploader player id, stored at, applied at) and the parsed sheet as JSON per sheet/encoding/separator, so mapping changes do not download and parse the xlsx again. The token is 32 random hex chars in the URL; every request checks `CompetitionEditVoter` and that the token belongs to this event (any maintainer of the event may use it). At most 3 stashed imports per event (oldest dropped). Max 5 MB. The file holds personal data (addresses…): kept at most 24 hours, removed after a successful confirm, by "Start over" and by the existing prune cron (`myspeedpuzzling:prune-photo-stash` prunes `tmp-imports/` too). The preview sends `Referrer-Policy: same-origin`. |
| D10 | **Removal = the existing soft delete**, never a hard delete; a removed person can be restored in the participants sheet (People tab, "Removed" filter). A **self-joined** participant is first made the organiser's (`markAsImported()`), then soft-deleted: otherwise the row would be the player's own "I left" record, which the import never matches and "I'm going" silently restores. A round entry the file no longer lists is deleted (as the edit form does). A pair/team the import **empties** (at least one active member before, none after) is deleted the PR #244 way (members incl. hidden removed ones unassigned first, same transaction). Teams that were already empty (created in advance) are never removed. |
| D11 | **Guards on removal.** Never removed, listed under "Kept – has results": a participant whose linked player has a result in a round of this event, and a round entry whose player has a result in that round. Nothing else references `competition_participant` (only `competition_participant_round`; table spots reference players). |
| D12 | **Self-joined participants** not in the file are listed in their own group: "Joined on MySpeedPuzzling by themselves – you may not have them in your sheet". |
| D13 | **Removed participants matched by the file are restored** (today's rule, now explicit): action "Restore (removed on <date>)", with the round entries and teams that come back with them. In sync, those entries are compared with the file like everybody else's. A removed *self-joined* row is never matched (today's rule) → "New" (as built: the row is skipped with a message - see "As built"). Round entries of removed participants are otherwise out of scope (never listed, never removed). |
| D14 | **Sync scope follows the mapping, never guesses.** Round entries are only removed when a Rounds/Round column is mapped; an **empty** rounds cell keeps the person's rounds (grouped warning). Teams are only synced in a round that has its own *Team in round X* column; the generic Team column only adds teams (today's rule). Field values are never cleared by empty cells, in both modes. |
| D15 | **Team changes in full sync** (rounds with their own team column): the file names another team → the person moves (to the one team of that name; none → a new team; two or more of that name → not guessed, stays, warning); an empty cell while in a **named** team → unassigned (listed); an empty cell while in an **unnamed** team → stays (a file cannot name an unnamed team, and the export writes an empty cell for it). In *Update only* nobody is moved (today's "team kept" message). |
| D16 | **Team identity = round + team name** (case-insensitive, whitespace collapsed). (a) A person already in a team whose name equals the file's keeps exactly that team, even when two teams of the round share the name. (b) A new member for a name two or more teams of the round share is not guessed: unassigned + warning. (c) More people under one name than the round's teams usually have (pair: > 2; team: > the most common team size of that round – from the file, falling back to the site's teams, at least 2) → warning "8 people are in "<name>" in Team – teams in this round usually have 4. If these are different teams, give them different names in the file". Applying still puts them into one team: the organiser saw the warning and chose to confirm. Removed participants never count for sizes. |
| D17 | **Names probably of the same person** (warnings, never merged by themselves): a *name key* folds case, whitespace, diacritics, `’ ‘ ʼ ´ \`` → `'` and `‐ – —` → `-`. (a) Two rows of the file with the same key and a different spelling → warning. (b) A row that matches nobody by its exact name but exactly one active participant by key (as built: one who was on the site before the import, never an earlier row of the file) (same rules as today's name match) is **matched** to them, name updated to the file's spelling, shown as a change. (c) A new row and a participant on the site but not in the file whose keys are 1–2 edits apart (keys ≥ 6 characters) → warning "Robin Sampler (new, row 12) looks like Robin Sampel, who is on the site but not in the file". |
| D18 | **Messages stay per row** in the plan (each with its kind and row number - today's texts, so the console command prints what it printed); the preview groups them per kind (rows listed, first 10 + "…"). Unknown columns are not a warning on the preview (they are visibly "Not imported"); the console command keeps reporting them. |
| D19 | **Plain controllers, not a Live Component.** Upload = POST → 303 to the preview. Mapping, sheet, encoding, separator and mode = a GET form inside a `<turbo-frame data-turbo-action="advance">` (state in the URL, back button works, scroll kept). Confirm = a separate POST form carrying the previewed state in hidden fields → 303 to the participants sheet with the summary, or 303 back to the preview when stale. No POST answers 200 (CLAUDE.md Turbo rule). |
| D20 | **The console command and the round trip keep working.** `myspeedpuzzling:import-competition-participants <id> <file>` plans with the detected mapping in *Update only* and applies – same code path. An export imported back unchanged changes nothing in either mode (tests). The web flow now goes through the message bus (today's controller called the importer directly). |

## Design

### Pieces

Values (`src/Value`): `ParticipantImportMode`, `ParticipantImportField`, `ParticipantImportRound`, `ParticipantSheet`,
`ColumnMapping` (detect / fromQuery / toQuery / errors / **toRows(ParticipantSheet): ParticipantImportRows**),
`ParticipantImportRowData` (one mapped row: row number, name, country, external id, player id, participant id, status,
rounds cells - null when not mapped - generic team, team per round - key present = mapped), `ParticipantImportRows`
(rows + unmapped headers + `hash()`), `ParticipantFileFormat`, `ParticipantFileOptions` (encoding, separator),
`StashedParticipantImport`, `ParticipantImportRowAction`. Results (`src/Results`): `ParticipantImportPlan`,
`ParticipantImportRow`, `ParticipantImportRemovals`, `ParticipantImportResult` (existing, gains `restored`, `removed…`).

Services (`src/Services/ParticipantImport`):
- `ParticipantFileReader` – `sheets(path, format): list<{name, hidden, rows}>`, `read(path, format, sheet, options): ParticipantSheet`.
- `ParticipantImportStash` – file + meta + cached sheet JSON (D9), `markApplied()`, `prune()`, `ResetInterface`.
- `ParticipantImportPlanner` – `rounds(competitionId)`, `plan(competitionId, ParticipantImportRows, mode): ParticipantImportPlan`
  (read only, deterministic; holds today's matching rules, moved from `CompetitionParticipantImporter`).
- `ParticipantImportApplier` – executes the plan's operations through entities, persist only (handlers only).
- Query `GetParticipantImportStateVersion` (D8).

Message `ApplyParticipantImport(competitionId, ParticipantImportRows, mode, expectedFingerprint)` (SerializedByLock per
event) + handler: plan → compare fingerprint (throw `ParticipantImportPreviewStale` before any change) → re-check results
for removals → apply → result. The controller marks the stash applied and discards it after a successful dispatch, so the
handler never touches object storage. `CompetitionParticipantImporter::import()` stays as the façade for the console
command.

### Pages
- Upload (existing route `import_competition_participants`, POST): validates, stashes, 303 → preview.
- `participant_import_preview` GET `/en/import-event-participants/{competitionId}/{token}`: file + sheet chooser +
  encoding/separator, mapping table, mode cards, summary, grouped warnings, rows (unchanged collapsed), "on the site but
  not in the file", confirm form. `noindex`, `Cache-Control: private, no-store`, `Referrer-Policy: same-origin`.
- The button says what it does ("Add 40, change 3"; full sync that removes people is a red "Import and remove 14
  people"); several sheets are a select in the form, no links, so the mode stays; in "Update only" the list of who is
  not in the file is folded.
- `participant_import_confirm` POST `…/confirm`, `participant_import_discard` POST `…/discard`.

## Tests
- Reader: delimiters (incl. `;` with commas in cells), `sep=`, quotes, BOM, UTF-16, Windows-1250 and -1252, merged
  cells, header row below a title, hidden and empty sheets, formulas, junk files.
- ColumnMapping: detection, aliases, duplicates, First+Last, query round trip, toRows.
- Planner (synthetic data reproducing every point of "Why"): both modes, removal lists, self-joined group, kept with
  results, restore with entries, apostrophe variant matched, typo pair warned, shared team names, 8 under one name,
  D7b blockers, D14/D15 scope, export → no operations in both modes, fingerprint stable.
- Handler: applies exactly the plan, stale → nothing written, sync removes people (soft, self-joined made the
  organiser's), entries, emptied teams; results guard.
- Existing `CompetitionParticipantImporterTest` stays green (façade). Functional: the whole web flow.

## Out of scope / TODO
Moved to [`docs/TODO.md`](../../TODO.md) §"Participant import".

## As built (PR 2, after review round 1)

Where the code differs from the decisions above, or adds what they left open:

- **Fingerprint** (D8) = sha256 of the mapped rows, the mode, the event state version, a hash of everybody the plan
  keeps because of results (full sync's kept people and round entries, and `status = deleted` rows of people with
  results - in both modes), and the file's `msp_player_id`s that exist. The state version is read **before** the
  event's data (a change committed between the reads makes the confirm stale instead of applying a plan nobody saw)
  and includes the rounds' `starts_at`.
- **Applier** loads every entity the plan references before the first change; anything gone meanwhile (an edit
  outside the import's lock) is `ParticipantImportPreviewStale`, never a 500 or half a plan.
- **Large removal** (D7): the typed number travels in `ApplyParticipantImport::$confirmedRemovedCount` and the handler
  refuses (`ParticipantImportNotApplicable`) when it is not the number of people removed - not only the form.
- **Sync blockers** (D7b) as listed there; a row skipped because its player left by themselves (below) is not one.
- **Links are never taken over** (D13 refined): a row matched by `participant_id` keeps the participant's connected
  player when the file has another one, never takes an external id another participant of the event has (otherwise
  the file corrects the external id, as before), and a player connected to another *active* participant of the event
  is never connected again - each reported on the row.
- **`status = deleted`** never removes somebody with results in the event (row message; like D11 for full sync).
- **A removed self-joined participant** (the player's own "I left" record) is still never matched, and a row standing
  for them (their `participant_id`, their `msp_player_id`, or their name key) is now **skipped** with a message instead
  of creating a second record of them (D13 said "New").
- **Name key** (D17 b) matches only participants on the site before the import: two rows of the file written
  differently stay two people (warned by D17 a), exact-name rows still add up.
- **Team size rule** (D16 c): a pair is oversized above 2; a team above the most common size of the round's teams in
  the file (else of the site's teams; on a tie the smaller size; at least 2). Pairs/teams of one person are warned too.
- **Rows** carry `roundsRestored` (the entries a restored participant comes back with) and `teamsBefore` (the team
  before the import where the import gives or changes one - shown "Old → New").
- **Mapping in the URL** carries `headers` (a short hash of the sheet's headers): a mapping is only applied to the
  columns it was made for; another encoding/separator/sheet detects anew.
- **Default sheet** (D3): the first visible sheet with a name column (as `ColumnMapping::detect()` finds Name or
  First + Last name), else the visible sheet with the most rows.
- **File limits** (D3): at most 40 columns; an `.xlsx` unpacking to more than 50 MB (or one part to more than 20 MB) is
  refused before it is opened, and a sheet stops at 100,000 cells - "too large", never a 500. At most 5,000 merged
  ranges are taken into account.
- **Windows-1250 vs -1252** (D1): a byte counts by its neighbours - č ň ř (è ò ø in 1252) are Central European next to
  a vowel and Western between consonants, ě inside a word, Š Ť Ł ą … only next to a letter (£15 is a price). 1250
  needs at least one such letter and more evidence than Western-only letters (À Ñ å ê …).
- **Summary flash** counts from the handler's `ParticipantImportResult`; after full sync it also names the round
  entries and pairs/teams removed. Messages counted with `%count%` never start with `Word:` (Symfony's plural selector
  takes that for a label and drops it).

## As built: team rows (Ticket Tailor-style team tickets, 2026-11-18)

A registration export with **one row per team ticket** imports through the same preview → confirm, the same plan and
the same applier - no second write path. Files without member columns are planned, hashed and fingerprinted exactly as
before.

- **Mapping** (`ColumnMapping`): member columns `player N name`, `player N`, `member N`, `team member N`, `name N`,
  `participant #N`, `puzzler N`, `competitor N` (N = 1-12, case, `_`/`-` and gaps do not matter, the first column of a
  number wins) are the repeated field `MemberName`. Detected member columns drop Name / First / Last name and the
  per-person columns (e-mail, player, #code, participant id, external id, status) from the detection; mapped by hand next to
  members they are a mapping error (`team_tickets.mapping.*`) - a team row has several people. `member N msp` /
  `member N email` are **not** built (no per-member reference yet; matching is by name + the row's country). An e-mail column of a team ticket
  is the buyer's (Ticket Tailor's `Buyer email`): it is never copied to the members - they are imported without an
  e-mail (the sheet's e-mail column stays empty for them).
- **Ticket type** (`TicketType`): detected (`ticket type`, `ticket`, `ticket name`, `ticket tier`) only next to member
  columns - a file of people keeps such a column ignored unless mapped by hand. Next to it a `division(s)` header of an
  event without divisions is no longer read as Rounds (a registration form's division question). The preview lists
  every distinct ticket type with a select: a round or "Do not import"; until chosen the round is guessed - a round whose
  name is in the ticket type (longest wins), else the one round of the kind it names (team/group, pair/duo, solo). The
  choices live only in the URL / confirm form (`tickets[t<12 hex>]=<round id|skip>`, `ColumnMapping::ticketKey()`), are
  part of every row (so of the fingerprint), and a round of another event is dropped. A ticket type nobody chose and
  nothing could guess is an **error of the plan** (`ParticipantImportPlan::$errors`, `BuiltPlan::$errors`) - nothing
  is imported (the console importer refuses it too). A row of a file of people with a ticket column follows the same
  choices.
- **Expansion** (`ColumnMapping::toRows()`): a team row gives one `ParticipantImportRowData` per filled member cell
  (an empty cell is nobody), with the row's country, rounds, team cell, division and ticket; planned as row
  `fileRow * 100 + member` (`MEMBER_ROW_FACTOR`), with `teamRow` / `member` carried. A row with no member but other
  values stays as one nameless row (reported "missing name"). Every message, warning and blocker names the file's row
  (`PlanBuilder::relabel()`, `fileRows()`), the preview groups by `ParticipantImportRow::fileRow()`.
- **Planner** (`PlanBuilder::planTeamRows()`, before any matching): a team row's team = its Team cell, else
  `Team of <first member>` (only in its pair/team rounds); its rounds = the round columns + the ticket's round. Members
  vs the round's size (2 for pairs, `team_size` for teams; no size = no check): **more** keeps the whole row out
  (`team_tickets.plan.too_many_members`, every person Skipped), **fewer** is a warning on its first person. **One person
  (by the name key) in two team rows of one round** keeps both rows out (`person_in_two_teams` on each). A skipped
  ticket type keeps its rows out (`ticket_skipped`). Any row kept out blocks full sync (`plan.blocker.rows_not_imported`)
  - it would take those people off the event. Then the people are planned as rows of their own: matched by name
  (+ country, name key) exactly as today, rows of one person add up, a re-import changes nothing.
- **Divisions** (DV): the row's Division cell is on every member row, so the pair/team entry gets it (members agree by
  construction); a solo ticket's goes to the person's entry.
- **Preview**: a team row is one block - a header row (`tr[data-team-row]`: file row, team, rounds, people count) and
  its people below (`data-team-member-of`, "Member N", their own New / Update / Unchanged badge and lines); a block is
  folded with the unchanged rows only when none of its people changes (`ParticipantImportPreview::rowTables()`).
  "Ticket types" section under the columns.
- Tests: `tests/Value/ColumnMappingTeamRowsTest.php`, `tests/Services/ParticipantImport/ParticipantImportTeamRowsTest.php`
  (the hand-off's made-up Ticket Tailor CSV `fixtures/ticket-tailor-team-tickets.csv`),
  `tests/CompetitionToolkit/Divisions/DivisionsOnTeamRowsTest.php`, `ParticipantImportFlowTest::testTeamRowsAreOneBlockAndTicketTypesAreChosenOnThePreview`.

## As built: ticketing roster (leagues package ROSTER, 2026-12)

A ticketing tool's exports - a tickets export or an orders export, plus the questionnaire answers - can be uploaded
together (up to 3 files) instead of a participant list. The whole design is `docs/features/leagues/roster-import.md`;
what changed in this import:

- **Upload.** `ExcelImportFormData::$file` is a list (1-3 files, `ExcelImportFormType` `multiple`, a single file is
  wrapped). Several files, or one file that is a tickets or orders export beyond doubt
  (`RosterExportFormat::recognisedAlone()`: `Ticket/Add-on` + `Buyer Name`, or `Order Place By` + `Order Status`), go
  through the roster join
  (`RosterUpload` → `RosterJoin`) **in the request**: only the joined table is stashed (`ParticipantImportStash::keepRoster()`:
  the synthetic CSV + `<token>.roster.json` with the files read and the join's notes) - never an export with its phone,
  address or payment columns. Any other single file takes the old path unchanged. `ParticipantFileReader::read()` takes
  `maxColumns` (the roster reads up to 150 columns - exports are wide).
- **The synthetic table** (`RosterTable::HEADERS`: `Member 1`, `Member 2`, `Team`, `Ticket type`, `External id`, `Email`)
  maps as team tickets with **`captainCarriesTicket`**: the ticket (order number, `<order>-2`, … for further tickets of
  one order) and the e-mail go to member 1 only. Every other file maps exactly as before (the per-person columns stay
  refused next to member columns).
- **Several rounds per ticket type.** `tickets[tKEY]` may be a comma list (`ColumnMapping::TICKET_ROUNDS_SEPARATOR`) or,
  from the roster's checkboxes, an array; one id of another event drops the whole choice. A row carries the first round
  in `ticketRound` and every round in `ticketRounds` **only for two or more** - so every existing file's rows hash as
  before (`ParticipantImportRowsFingerprintTest` pins three hashes). `PlanBuilder` reads `ticketRoundIds()`.
- **A division per ticket type.** `ticketDivisions[tKEY]` = one of the event's divisions; a row's Division cell still
  wins. The orders export has no title: the roster's tickets are then one ticket type "All tickets", so rounds and
  division are chosen for every team at once (fix single teams on the participants sheet).
- **Late partners (Q23, settled).** In update mode a new member whose team name matches exactly one team of the round
  joins it - a re-upload with a partner column fills a captain-only pair. A pair renamed on the site is not guessed: the
  captain's row says `team_kept` and the partner's row is skipped with `add_partner_on_sheet` ("add them to %team% on
  the participants sheet") - never a pair of one person. Only a roster's rows do this
  (`ParticipantImportRows::$captainCarriesTicket`, not hashed).
- **Preview.** A roster's card lists the files read (`league_roster/_files.html.twig`, shared with the league preview),
  what is read and never read, the captain-only count and the join's notes; the ticket cell is a checkbox list of the
  rounds (a box that scrolls from the sixth on) + a division select. Under the ticket type stands its answer: the rounds by name,
  "Do not import", or "Choose a round…".
- **Every choice draws the frame again, and it keeps its place** (`keep_place_controller.js`, `keep_place.js`): the control just
  changed stays where it was on the screen, the boxes with `data-keep-scroll` and the focus come back. Without it a tick moved
  the page by hundreds of pixels, because Chrome's scroll anchoring held on to a line that was gone (`overflow-anchor: none`).
- Tests: `RosterJoinTest`, `RosterStashTest`, `ColumnMappingRosterTest`, `RosterEventImportTest`,
  `RosterEventImportFlowTest`, `ParticipantImportRowsFingerprintTest`.

## As built: round names the event does not have (2026-12-23)

Why: a file whose Rounds column said "Solo 1" / "Pairs 1" for an event with the rounds "Solo" and "Pairs" was imported
as 14 people **in no round** - the preview only had a grey warning ("does not exist in this event … not assigned") and
the button still said "Add 14". Everything on the day (ready counts, pairs, substitutes) hangs on the rounds.

- **A choice per name, like the ticket types.** Every distinct round name of the file the event has no round of (by
  `PlanBuilder::roundKey()`: case and repeated spaces do not matter) is listed on the preview under "Rounds in your
  file" with a select: the event's rounds, and "Don't enter anyone into a round for this" (`RoundNameChoices::NONE`).
  The choices live only in the URL / confirm form (`roundNames[r<12 hex>]=<round id|none>`, `RoundNameChoices::keyOf()`),
  are validated on every request (`RoundNameChoices::fromInput()`: a round of another event or anything else is dropped)
  and again in `PlanBuilder::roundOfName()` (only `roundsById` of this event).
- **Preselected only beyond doubt** (`RoundNameChoices::guess()`, shown with "Chosen because the names match"): the name
  differs from exactly one round's name only by a trailing number on one side ("Solo 1" → "Solo", "Final Round 1" →
  "Final Round", "Solo" → "Solo 1"; never "Heat 2" → "Heat 1"; case and spaces never matter). Counted over **all** the
  event's rounds: two rounds of that base name = no guess ("Solo" for "Solo 1" + "Solo 2"), and the one candidate is
  refused when the file also names it exactly (`PlanBuilder::guessUnknownRoundNames()` reads the whole file first:
  "Solo" next to "Solo 1" rows is never "Solo 1"); a round two names would both land in is guessed for neither.
  **Never by the kind of round alone** (review 2026-12-23: "Individual qualifier" is not "the event's only solo round",
  "Solo Semifinal" is not "Solo Final"), and never the ticket types' "name contained in" rule.
- **A team column of such a name** (`Team: Pairs 1` / `Team name: Pairs 1`, the colon forms only - "<x> team" is too
  common a header) is detected as `team_in_round:<RoundNameChoices::keyOf()>` and is the team column of the round chosen
  (or guessed) for that name (`PlanBuilder::$teamColumnRounds`; a round's own column wins; "nobody" = no team). The
  column's select offers "Team in “Pairs 1” (your file's round)" for every such name (`fileRoundTeamOptions()`). So a
  mapped "Pairs 1" brings its pairs along instead of people without their partner.
- **No choice = an error of the plan** (`unknown_round_choose`, `ParticipantImportPlan::$errors`): Add is disabled, a
  posted confirm is refused (`canBeApplied()`, also in `ApplyParticipantImportHandler`). The old `unknown_round` warning
  is gone from the preview. Chosen round = the person is entered as if the file had named it (team cells apply);
  `NONE` = no entry for it and **full sync stays blocked** (D7b - the person's rounds are not known).
- **Fingerprint.** `ParticipantImportRows::$roundChoices` is not part of `hash()` (`ParticipantImportRowsFingerprintTest`
  unchanged); the planner adds what every unknown name resolves to (chosen or guessed) to the fingerprint, only for a
  file that has any - so the first preview (guess, no choice in the URL) and its confirm (the guess posted back by
  `ParticipantImportPlan::roundNamesQuery()`) hash alike.
- **The line above the button counts per round** (`ParticipantImportPlan::$roundSummary`, `ParticipantImportRoundSummary`, from the
  plan's new round entries): "Into rounds: Solo: 14 people · Pairs: 5 pairs" (`+ 2 without a pair` when some have none). The
  button only says how many rounds ("Add 14 · 2 rounds"), so it stays short with long round names; a file with a rounds
  column that enters nobody into any round says "· nobody into a round" on it.
- **Console command** (`CompetitionParticipantImporter`, also the sandbox demo): it cannot ask, so a name without a
  guess enters nobody as before and is reported with the old `unknown_round` warning (one per name); a guessed name is
  taken and said (`unknown_round_guessed` warning) - new behaviour, before it entered nobody; its `Team: <name>` column
  is read with it (before: "column skipped").
- Tests: `tests/Value/RoundNameChoicesTest.php` (guesses, foreign ids), `ParticipantImportPlannerTest::testARoundNameTheEventHasNoRoundOfNeedsAChoice`,
  `ParticipantImportFlowTest::testRoundNamesTheEventHasNoRoundOfAreChosenOnThePreview`, `CompetitionParticipantImporterTest::testUnknownRoundsAndColumnsAreReported`.
