# Data import - status (the living record)

Design: [README.md](README.md) · stages: [implementation-plan.md](implementation-plan.md) · reviews:
[reviews.md](reviews.md). **This file is the record of what is built, shipped and checked** - whoever continues the
work reads it first and updates it last.

Jan, 2026-11-14: the whole plan is built, verified, reviewed and delivered to production autonomously, stage by stage,
public from the first stage. The four real files (in Jan's `~/Downloads`, never in the repository - three spreadsheets and one export of the
app Puzzle Tracker) are tried on the
sandbox from the stage that can read them.

## Where we are

| Stage | What | State | Pull request | On production | Checked on production / sandbox |
|---|---|---|---|---|---|
| 0 | Plan reviewed (third review, of the revised plan) | done - reviews.md "Third review" | - | - | - |
| 1a | Custom fields on results | **live 2026-11-14** | #344 | yes (deploy green, migration ran, 0 new Sentry issues in the hour after) | sandbox, in Chrome as a made-up player: the add form without fields carries nothing of the feature; with a field the result is saved and the value shows on the result. Before the merge, on the branch: invalid value dropped and named, a refused submit keeps the values, no-time mode, collection mode hides the block, the values form in the modal |
| 1b | Custom fields on collection items, export, ratings | **live 2026-11-14** | #346 | yes (deploy green, migration ran) | sandbox, in Chrome: a rating and a note saved with a new result; the results export carries `custom` for every row. Before the merge, on the branch: the stars in the add form, the item's edit form (comment untouched), nothing of the values on the collection page |
| 3 | Import: queue, upload, reading | groundwork live 2026-11-14: the transport `imports` (#345) and its consumer on production (`imports-consumer`, lily D91) and on the sandbox; nothing is routed to it yet. **The reader merged** (#347, nothing calls it). **3a live** (#350: upload + pages, unlinked), **3b live 2026-11-15** (#351: reading + live progress); **3c live 2026-11-15** (#352: Google Sheets link). Stage 3 is complete | #345, #347, #350, #351, #352 | queue + consumer | consumer up and waiting on both |
| 4 | Columns and values | **4a value readers live 2026-11-14** (#348; nothing calls them yet). **4b-1 live 2026-11-15** (#353: recognise + parse, known exports); **4b-2 live 2026-11-15** (#354: the screen); **4c live 2026-11-15** (#357: remembered layouts). Stage 4 is complete | #348, #353, #354, #357 | yes | deploy green |
| 5 | Pairing and review | **5a live 2026-11-15** (#356: the data, the matcher, decisions; production plans checked); **5b live 2026-11-15** (#358: the screens). Stage 5 is complete | #356, #358 | yes | sandbox: tiers on the real catalogue for two sample files |
| 6a | The import's writer beside the add form's (handlers untouched) | **merged 2026-11-15, dormant** - nothing calls it | #355 | yes | parity test in CI |
| 6b | Add, never twice, Undo | **6b-1 live 2026-11-15** (#359: the engine, the switch, `/admin/imports` - no player button); **6b-2 live 2026-11-15** (#360: review, add, take back); **6b-3 + 6b-4 live** (#361, #362), **6d live** (#369: the people of a file) | #359-#362, #369 | yes | sandbox: two real files added to a made-up player (see the log) |
| 6c | Date precision | **live 2026-11-15** | #364 | yes | production pages after the deploy (see the log) |
| 7 | Unlisted puzzles | **live 2026-11-15** | #363 | yes | sandbox: kept, added, listed (see the log) |
| 2a-c | My data | **2a live 2026-11-15** (#365, read-only); **2b live 2026-11-15** (#367: edit a row); 2c (many at once) not started | #365, #367 | yes | sandbox: 1,466 results, 890 puzzles |
| 8 | Entry points and the guide | **live 2026-11-15** - the import is linked for everybody | #366 | yes (deploy green) | before the merge, on the branch at phone width: guide in 6 languages, welcome page, Getting started, add form intact, the flow's "How this step works" links; after: guide 200 on production, the sandbox flow carries the links |

## How every stage is built

1. **A brief** from the design: scope, files, what is out, the tests that prove it, the exit of the stage.
2. **Built in its own worktree** under `.claude/worktrees/` on a branch `data-import/<stage>` cut from `origin/main` -
   never in the shared checkout (other sessions work there). `vendor/`, `node_modules/` and `public/build/` come from
   the main checkout, mounted read-only.
3. **Gates in one container at a time** (`docker run --rm` on the compose network, the worktree at `/app`; the Docker
   VM is small): `composer run phpstan`, `composer run cs-fix`, `cache:warmup`, the tests the change touches with
   plain `phpunit` on a test database of its own named `speedpuzzling_<stage>_test`. The full suite runs in CI.
4. **Migrations are generated, never written:** a scratch database built from the committed migrations
   (`speedpuzzling_migcheck`), `doctrine:migrations:diff` against it, the file read line by line. Never a diff against
   the dev database (it drifts), never a `DROP` of anything not created by the stage. Custom indexes by hand, `custom_`
   prefix, mirrored in `tests/bootstrap.php`, registered in `docs/database-indexes.md`.
5. **Texts in all 6 locales** in the same pull request, key parity checked by script.
6. **A pull request**, CI green (3 test shards, phpstan, migrations-up-to-date).
7. **An independent code review** of the diff by an agent that did not write it, and the diff read by the
   orchestrator; a client-side path is not "done" until it ran in a real browser.
8. **Squash merge**, one stage at a time. Then: the deploy job, the site answers, Sentry `firstSeen:-1h` on
   production and sandbox, the new pages opened in Chrome on production (own account) and sandbox, the migration ran.
9. **This file is kept by the orchestrator only** - a stage's branch never edits it (three merge conflicts taught
   that); the feature's entry in `.claude/rules/features/<area>.md` (never root CLAUDE.md) and the docs it names, `docs/TODO.md` for loose ends.

Rules that never bend: **the add-result form is never put at risk** (Jan, 2026-11-14: "the most important part of
the whole app … we must never break it at any point") - no stage changes its messages or handlers, anything shown in
it is additive, fails open, has a switch, and is tried in a real browser on the branch before the merge; no real
player data in the repository (fixtures copy shapes with invented puzzles); nothing
committed with `git add -A`; one destructive command per call, never the dev database; production data is only read.

## Log

- 2026-12-28 - **A column a known export did not have before is asked about, and we are told** ([columns.md](columns.md)
  "Known exports"). Until now it was dropped without a word - `Location` was found only by looking by hand. An import
  that was read before keeps its stored columns.
- 2026-12-25 - **Puzzle Tracker's `Location` is read as "Where it is"**, like its `Storage Location`: real exports have
  either header with the same kind of values (rooms, shelves), and a header a known export does not list is dropped
  without a word. Imports set up before this keep their mapping.
- 2026-12-25 - **Puzzle Tracker's folders export is known in French too** (Sentry WEB-K3, the warning of 2026-12-20 did its
  job): `Dossier` was not read, so a "Liste d'attente" puzzle was left out without a word and "Terminé" puzzles became
  results that are not in the collection. The by-values net missed it because it did not know "Liste d'attente"; it does
  now. The French words of "In progress" and "Wish list" were not seen in a file yet - such a folder is asked about.
- 2026-12-21 - **Photos of a Puzzle Tracker import** ([photos.md](photos.md)): the player's own photos the file links to come
  to their results on one press, for imports read before this too.
- 2026-12-20 - **Puzzle Tracker's new export is known (folders), and imports read before can be read again.** The app
  changed its export in autumn 2026 ("Folder" instead of "Status", other headers, in the app's language): files were
  guessed at and "Completed" puzzles became "puzzles I own" without their results. Now: layout
  `puzzle_tracker_folders` (en / sv / hu, wrong encoding repaired), the question `undated_solves`, the status found by
  its values in any file, a warning when a Puzzle Tracker file is not recognised, brands without "Games / Puzzle Co.",
  fewer wrong similar names (columns.md "Known exports", pairing.md), and `myspeedpuzzling:reread-import` /
  "bring the same file again" (layouts.md "Read before we knew it"). The re-read uses the stored rows: until this day
  the participants' list prune (`ParticipantImportStash::prune()`, the same `tmp-imports/` folder) deleted every
  player's file after 24 hours instead of 30 days. `add-import-rows` and `undo-import-rows` act in a player's place
  after their yes.

- 2026-12-07 - **A Copies column sets the collection item's real number of copies.** With `collection_item.copies`
  (the home collection, D4) the ready-made field "Copies" overlapped it: `ImportField::Copies` takes the field's
  header words in six languages (picker group "Owning and lists"), `CopiesReader` reads 1-99 (`2`, `2x`, `x2`),
  anything else is the row's problem `copies_unreadable` (answerable on the row sheet) - on an owned / both row
  only; a result or a wish drops it. `ImportRowAdder` sets it on the item it creates through
  `CollectionItem::changeCopies()`; an item that was there keeps its number. `StandardCustomField::Copies` is no
  longer offered (kept for the 2 players who have it); a stored mapping or layout with it reads as the new field
  (`ImportField::ofStored()`). No data move: production had no collection item with a value of the field. Rows
  show "N copies" (parsed rows, "What will be added"). Not carried for a puzzle kept as unlisted (docs/TODO.md).

- 2026-12-03 - **"Skip" on a column card; the two-columns error names the other one and goes away when it no
  longer applies.** A player's report (CSV with two empty columns at its end): after a refused save the red "Another
  column is already this" stayed under both columns although she had switched them back to "Don't import", so it
  looked as if only one column could be "Don't import". The rule was right all along (any number of columns can be
  left out); the message was stale. Now: `data_import_columns_controller.js` clears a column's error (and the notice
  at the top with the last one) when its picker changes, the message says which column has the field ("“Time” is
  already this…"), each "Please check these" card has "Skip" that folds it to "Will not be imported" / "Import it",
  and an empty column on "Don't import" starts folded (`columns-screen.md` §6).
- 2026-11-16 - **first tester's feedback, all live** (#378-#381, #383-#388, hotfix `88785155c`). A real player's
  report on the sandbox (a header-less sheet, 72 rows) and what each walk in a browser turned up after it:
  - **#378** the row editor keeps where the player came from (`?return=`, a closed list of the import's pages), a
    save returns there with "Row N is saved" under the header; "No time - I didn't time this one" for a row and
    "Import all of them without a time (N)" for every group at once; "rows we could not read" answers in place.
  - **#379, #383** unlisted puzzles are linked from the menu, the overview and the guide; "Add to the catalogue"
    (the existing `AddPuzzle` + `PairUnlistedPuzzle`, ten new puzzles a day); rows kept just for the player are
    named on the imports home, after an Add and after an Undo (`data_import_undo.kept_rows_removed`).
  - **#380, #384, #388** Puzzles, People and "What will be added" answer in place (Turbo Streams, redirect
    fallback), one fixed line at the bottom with "Undo the last one"; Put back returns a row or a whole file in
    place; a double tap never answers twice. The first browser walk caught what tests and review missed:
    `form.action` shadowed by `<button name="action">` - the harness now reproduces it.
  - **#381, #387** a guessed sheet (no header row, a deciding column guessed from values only, kind unknown) is
    checked first and its puzzles wait for "Yes, this is right"; brand, time and name are guessed from values;
    `0:30:20.23` = `30:20.23` = `30:20,23` = 1,820 s (the fraction is dropped, as the add form does); the imports
    home counts what an Add would really add.
  - **#385** rows already on the profile are said plainly and leave "What will be added"; repeats have their own
    list; an import with nothing to add can be finished.
  - **#386** an older defect (#356): a remembered answer taken back left the puzzle in no pile, "still looking"
    for ever - it now goes back to the rules, is never ticked by them again, and stuck ones heal on the next run.
  - Hotfix: "Check and add" reloaded itself without end for an import with a failed sheet (from #381; no such
    import existed on production).
  Checked on the sandbox after every deploy (desktop width; 390 px only in a frame on the branch - **a real phone
  has not seen any of it**). Open: `docs/TODO.md` (an Undo for answers given to many puzzles at once, the photo of
  "Add to the catalogue" is a plain upload of at most 20 MB, the imports home statement is not measured on a large
  account, non-English texts are unread by native speakers).

- 2026-11-15 - **stage 8 live: the import is discoverable** (#366). Entry points (welcome page "Import your data
  from elsewhere", Getting started, user menu, FAQ, one static line outside the add form, footer) and the public
  guide `import_guide` in six languages ("How the import works": one small made-up spreadsheet followed through the
  five steps), linked from every step ("How this step works", with a return link). Walked before the merge on the
  branch at 390 px with three of the real files (the fourth correctly refused by the three-in-progress limit): no
  horizontal overflow, the add form's page keeps one form and the import line sits outside it, no untranslated key
  in any language. After the deploy: guide 200 on production in the localized addresses; on the sandbox the flow
  shows the guide links. My test imports of the sample files on the sandbox were undone (Undo everything: 248 and
  1,484 items; the two imports closed with "I'm done", the two without anything added discarded - the closed
  ones keep their file until the 30-day prune, visible to that made-up account only). Not done: illustrations / og:image of the guide (guided-flow slice 9), nothing on a
  real phone, non-English texts unread by native speakers.
- 2026-11-15 - **guided flow complete: slices 3, 6, 4 + 5 live** (#372, #373, #374). Slice 3 - puzzles in bulk:
  one answer for a pile (`data_import_pile_answer`), the picture grid for "Looks like a match" (exact pieces, brand
  agrees or absent, a single candidate, no earlier word of the player), a faster chooser. Slice 6 - a question is
  asked once per file: every waivable doubt of a row is collected in one pass (closes the "asked twice" item).
  Slices 4 + 5 - the Check step folded into one screen, and after the Add: what was added, with Undo per row /
  adding / import. Known limit: the bulk grid helps little when the file's brands differ from the catalogue's
  (about 100 of 156 puzzles in one sample file went one by one).
- 2026-11-15 - **the asset self-heal test no longer races its timer** (#375): `tests/asset-failure-harness.js`
  waits until the page is quiet instead of a fixed 20 ms; it had turned main red five times in two days.
- 2026-11-15 - **guided flow, slices 1 and 2 live** (#370, #371). Slice 1 - the spine: the step header on every
  import screen, "Where you are" (five steps, one status sentence each, ONE primary button, "or add what is ready
  now"), the vocabulary of guided-flow.md §8 in six languages, the first explanations in place; no query, message
  or route changed. Slice 2 - "Check and add" says every assumption per sheet (added as …, an example row, how
  dates and times were read), and "What will be added" (`…/add/list`): every row an Add would take, with
  "Don't import" per row / puzzle / sheet and "Put back" - tied to the queue by a test; a row is ready only when
  its sheet is not being read again (closes: "don't import this sheet" then Add at once). Walked at 390 px on the
  branch (slice 1) and on the sandbox with the ten-sheet workbook (both). Slice 3 (puzzles in bulk, #372) in its
  fix round: a match the player took off came back pre-ticked in the grid.

- 2026-11-15 - **stage 6d live** (#369): the people of a file. A `#code` becomes the player by itself (the add
  form's rule + never across a block, checked again at write time); a name is a guest unless the importing player
  says who it is (`…/import/{id}/people`; suggestions only among players they are connected to; a remembered
  name → player answer asks again in every import; the importer's own name is asked, never assumed). A sheet whose
  title says pair or team asks ("This sheet is called '500 piece Pairs' …", nothing preselected, one partner for
  the sheet or per row) - the pairs-as-solo defect is closed. Partners: one notification per importer and day,
  "These are not mine - take me off them" (they stay as a guest; that importer no longer resolves them), limits
  that an Undo does not reset (`data_import_daily_count`: 200 a day per partner from one importer, 500 from
  everybody, 20 partners an Add). Tried on the branch: the real training workbook's pairs sheet asks; an invented
  file's people page; a blocked code stays a guest silently. Jan's three testers get a message when the first
  guided-flow slice is live; the test imports of their files on the sandbox are to be taken back first.
- 2026-11-15 - building: guided flow slice 1 (the spine).

- 2026-11-15 - **stage 2b live** (#367): My data - edit a row. The row sheet (a result: time, day, first try,
  comment, own fields; a collection puzzle: comment, own fields, collection) and editing in place on the wide table
  (results where the player is the only registered member), through the edit form's messages and checks
  (`FirstTryFormCheck`, `SuspiciousTimeFormCheck`; a parity test runs the same cases through `EditTimeController`
  and through My data); the edit form's files untouched. Review: merge; fixed first - the three-way check moved
  under a per-result lock, the collection comment's 500 limit, raw label keys in the sheet, the clipped refusal
  note. On the sandbox: an impossible time typed in a cell is refused with a note and "Open the row"; the sheet's
  labels read hrs / min / sec. Loose: the note says "confirm it below" in a table that has no below.

- 2026-11-15 - **Jan on the experience** ("it is very complex it should have outstanding UX for everyone, even non
  tech person understand it"; "am i able to manually skip rows"; "add small font with info icon explaining
  ('unlisted' is great example) and/or prepare 'How import works' webpage ... with examples or screenshots"; the
  welcome page and the guide get "Import your data from elsewhere" as an item). Going through all four real files
  on the sandbox sheet by sheet: the column mappings are right; found - a sheet titled "500 piece Pairs" was
  imported as SOLO (fixed with stage 6d), three imports that added something locked a player out (#368, live: an
  import can be finished), the import's page is three equal buttons without an order, 400+ single puzzle
  decisions for a collector's file, no list of what will be added with untick.
  → **[guided-flow.md](guided-flow.md) is the design of record for the import's screens from now on**: five
  steps (File, Check, People, Puzzles, Add) with one primary button a screen, "Where you are" instead of the
  import's page, bulk decisions with their safety rules, "What will be added" with untick, the vocabulary
  (matching instead of pairing, …), explanations in place, the guide around one sample spreadsheet. Build plan: 9
  slices; slice 1 (the spine, UI only) starts when 6d is merged. **Stage 8 (#366) is held until 6d and the
  first slices are live.**
- 2026-11-15 - #368 live (finish an import); My data 2b (#367) in CI after its fix round.

- 2026-11-15 - **Jan's answers:** (1) the entry points (stage 8, #366) are merged only AFTER the people of a file
  are settled; (2) "code / id resolve to real person -> yes please, not sure about plain text names to avoid
  conflicts (we could ask user whether to map and find and all matches map to existing players ... during / after
  import)" - so a `#code` becomes the player by itself, a name is a guest unless the importing player says who it
  is (stage 6d, building: `data_import_person`, suggestions only among players the importer is connected to, the
  partner told once per batch, limits per partner; after the Add the existing guest-link consent flow); (3) the
  results export keeps naming a private teammate - "puzzled with him so you know it was him"; (4) the mail to the
  player with the empty photos was sent.
- 2026-11-15 - stage 8 (#366): reviewed (no template, route or query problem; the add form intact in a browser on
  the branch); the guide's copy is being made exact in six languages; HELD until 6d is live.

- 2026-11-15 - **stage 2a live** (#365): My data `/{_locale}/my-data` - the player's own results, puzzles and wish
  list as a table (≥ 992 px) or a compact list (phone), search, filters, sort, paging in SQL, own fields as
  columns, a column chooser remembered per player; read-only. Production plans before the merge: the results page
  13-18 ms for the heaviest accounts, 39 ms with search + year + first tries, the puzzles page 8 ms for the largest
  library. Review: merge; fixed first - a private teammate was named in clear (now masked as on the profile); the
  year filter, the chooser forgetting own-field choices, filters folded behind "Filters" on phones. On the sandbox
  with the imported history: 1,466 results and 890 puzzles, pages in 0.2-0.4 s. Loose: the results EXPORT still
  names a private teammate in clear (older behaviour, left alone - Jan's call).
- 2026-11-15 - building: stage 8 (entry points and the public guide - the step that makes the import
  discoverable) and 2b (editing one row of My data through the edit form's messages and checks).

- 2026-11-15 - **stage 7 live** (#363): unlisted puzzles in their own tables (`unlisted_puzzle`, `unlisted_result`,
  `unlisted_ownership`, `unlisted_pairing` - nothing unlisted is ever a row of `puzzle`, `puzzle_solving_time`,
  `collection_item` or the wish list; `UnlistedDataCoverageTest`), owner-only pages `/{_locale}/unlisted-puzzles`,
  "It is this catalogue puzzle" → the results become real results through `ImportResultQuestions` (the same
  questions as an Add - one code path, a parity test) and the writer, undoable for 30 days; the daily look
  `myspeedpuzzling:pair-unlisted-puzzles` only suggests (cron 03:49 on production and the sandbox, lily, pushed
  after the deploy); the daily guard counts what became public that day (`result_made_at`). On the sandbox: a
  not-found puzzle kept as unlisted → "Add 2" → "Rows kept with your unlisted puzzles: 2" → the list shows both,
  with "Only you see these". Pairing itself was not tried in a browser (tests only). Left for later: "add it
  anyway" for results a pairing keeps, notes/custom fields of unlisted rows, unlisted data in the export, an
  admin page for pairings, suggesting an unlisted puzzle for the catalogue.

- 2026-11-15 - **stage 6c live** (#364): `puzzle_solving_time.finished_at_precision` (NULL = an exact day, `month`,
  `year`; a metadata-only ADD), month and year rows are added by the import (anchored to the first day of the
  period), `result_date()` shows "March 2021" / "2021", such results are left out of day-based things (calendar,
  streaks, weekday statistics, recent windows, series edition by date); API v1 and the export gain `date_precision`.
  The review checked every changed statement and all 20 changed templates for exact-day results: no regression;
  one fix - the Insights batch's ordering was restored so `custom_pst_qualifying_first_attempt` stays an
  index-only scan ("first" = the anchor everywhere). After the deploy on production: recent activity, the Hub,
  the ladder, Players, a profile, a puzzle page and Events answer 200, the "… ago" labels count.
- 2026-11-15 - stage 7 (unlisted puzzles, #363): reviewed twice (privacy holds; the pairing now asks the engine's
  questions through one shared method `ImportResultQuestions`; the daily guard counts what became public that day),
  merging main (6c) before its merge. Stage 2a (My data, read-only) started.

- 2026-11-15 - **6b-3 and 6b-4 live** (#361, #362). One answer for a whole group of rows that were not added
  ("These times are right - add all N" with an honest summary first; "They are missing - add all N" / leave out;
  possible duplicates stay one by one), over 200 rows on the worker; then one Add of exactly those rows. In the
  moderators' queue an import's confirmed unusual results are ONE card (the player's typed pace beside the
  imported one; looks fine for all / mark all with one note / one by one) - the check stays, an import is not a way
  around time verification; a marked group tells the player once (no bell, one e-mail line). On the sandbox: "they
  are missing - add all 441" → 430 added, 11 kept by the first-try rule; "these times are right - add all 416" →
  136 added, 259 came back with the next question (the file says they are on MySpeedPuzzling). The moderators' card
  itself was not looked at in a browser (the sandbox player is no moderator).
- 2026-11-15 - loose ends of stage 6 are in docs/TODO.md "Data import - after the first real runs".

- 2026-11-15 - **stage 6b-2 live** (#360): "Review and add" - the review (counts, the first results as they will
  appear, unusual times, equal rows, already yours), "Add N to my profile", the live bar, the done page with every
  refusal code in a plain sentence, the added / not-added lists, Take back (row / this adding / everything), "who
  did you solve these with?" for pair/team rows without names. **A player who knows the address can now add an
  import for real; nothing links there yet.** Review: three engine changes of the fix round verified by the
  engine's reviewer (a waiver is bound to what was confirmed and fails closed; an undone row is clean and can be
  added again once; one shared SQL for "ready"). Counting: 128 ms at 50,000 rows.
  **On the sandbox with the real files, a made-up player:** Puzzle Tracker's export - 277 rows in ~30 s with the
  live bar: 246 added (215 results, 214 owned, 2 wish list), 31 held back (25 pair/team without names, 6 unusual
  times); the profile shows them, dated 2023-2025, not on top of the recent activity. The training workbook - 1,893
  rows in ~40 s: 918 added (242 results, 676 owned), 928 not added: 441 "the file says it is on MySpeedPuzzling and
  we did not find it", 416 unusual times (a fast puzzler's history against another profile's times), 71 twins of
  those. **That is too many single answers** → 6b-3 (one answer for a whole group) is being built.
- 2026-11-15 - Sentry: three issues of the rollouts' ordering resolved with a note (a cron row before its command,
  two cron runs before a migration). Nothing from the adding itself.
- 2026-11-15 - building: 6b-3 (group answers), 7 (unlisted puzzles), 6c (date precision).

- 2026-11-15 - **stage 6b-1 live, no buttons** (#359): the engine of Add - `AddImportRows` → a batch on `imports`
  (a row = its own transaction under the player's lock; turns; resumable), never twice in seven layers, Undo per
  row / batch / import (`UndoImportRows`; keeps results the player changed since), the pause switch
  (`data_import_settings`, read before every row), `/admin/imports` with a batch's rows and the admin's Undo, one
  notification + one e-mail a batch (`player.import_emails`), the sweeper `myspeedpuzzling:continue-import-batches`
  (cron every 5 min at :03 on production and the sandbox, lily 9749d72 - added after the deploy this time; both
  run exit 0). Review: no path found that writes a row twice or deletes what the import did not make; fixed before
  the merge - **partners named in a file are guests only** (a `#code` was resolved to a registered player: results
  on another player's profile without their doing - decided by the orchestrator for D12, told to Jan); a puzzle
  merge defeated Undo; "Undo everything" did not stop a running batch; imported results left out of Night Owl, the
  hour-of-day chart and "when you logged"; an unusual time is judged before a row is added and waits for "it is
  right"; the follow-up in chunks, XP awards on `imports`. Notes of a file stay private notes (not the public
  comment). Loose: XP awards on `imports` have no retries; an owned row always goes to the main collection.
- 2026-11-15 - 6b-2 (review, the button, progress, done, Undo) in its fix round. The first end-to-end run, on the
  branch against the real catalogue with a made-up player: Puzzle Tracker's export → review 162 results / 188 owned
  → one tap → ~20 s → 137 results (`spreadsheet_import`, 2023-2025, none in the future, no duplicate, no photo),
  142 collection items, one notification; 25 rows not added with reasons (14 pair/team without names, 11 unusual
  times); a second review: nothing ready; "Take back everything": 0 imported results, the collection as before,
  137 tombstones, rows waiting again.
- 2026-11-15 - two of the orchestrator's merge-and-watch commands hung for hours on a wait for the run's title;
  the merges and deploys themselves were fine (checked by revision on the server). Waits are bounded from now on.

- 2026-11-15 - **stage 5b live** (#358): the pairing screens - Puzzles summary (`…/import/{id}/puzzles`), the group
  lists (50 a page, the paired puzzle's picture and why, "Not this one", tick / "Tick all I see here"), the
  one-puzzle chooser with candidate cards and a search, "To fix" (one answer for every row of a value,
  `AnswerImportRows`), the row page. Review: merge, fixed first - a valueless group ("no name") offered one shared
  answer for all its rows (would have made one puzzle of unrelated rows); a failed pairing looked running while the
  player worked (`pairing_alive_at`); another piece count confirmed only in the browser (now `confirmedOtherPieces`
  on the server); a 50,000-row lookup built in the web request. Tried at 390 px on the branch against the real
  catalogue (41,328 puzzles copied into the orchestrator's own test database) and on the sandbox: summary, the
  "Probably" list (pictures, "Another brand: …" on 13 of 21 cards), one confirmation saved, "To fix" empty for the
  Puzzle Tracker export. Left out: "keep all not-found as unlisted" in one go, "one result or two?", brand
  shorthand answers; the page polls (no Mercure for pairing).

- 2026-11-15 - **stage 4c live** (#357): `import_layout` per player (signature of the header row, 50 a player),
  saved when a sheet is confirmed, applied to a later sheet of the same shape (whole match, or ≥ 80 % of the
  headers) and - in the background - to the unconfirmed sibling sheets of the same workbook; "Start over for this
  sheet", the saved-layouts page (rename, forget). Review blocker fixed before the merge: a layout carried the sheet's
  kind and solo/pair/team to same-header tabs ("Solo" / "Pairs" / "Teams", "Collection" / "Wishlist") - a layout now
  carries the columns; kind and solving type only when the sheet's own reading agrees; an answer only to a column the
  layout knew; a remembered column whose values do not fit is "please check". Tried on the branch and on the
  sandbox with the ten-sheet workbook: one sheet confirmed → a layout saved, two sibling sheets followed at once
  with the notice, the same file again asked nothing for that sheet.
- 2026-11-15 - building: 5b (the pairing screens), 6b-1 (the engine of Add: batches, never twice, Undo, the
  safety switch, `/admin/imports` - no player-facing buttons yet).

- 2026-11-15 - **stage 5a live** (#356): `data_import_puzzle` (one per distinct puzzle of an import),
  `import_puzzle_decision` (a player's remembered answers, "not this puzzle" included), `BuildImportPuzzles` after
  every parse, the exact rules as one statement, similar names in chunks of 100, "already yours" hints,
  `DecideImportPuzzles`, the merge handler moves both pointers. **Production plans decided the shape:** the exact
  statement through the trigram index took 8.5 ms a name there (20 s timeout at 3,000 puzzles; the dev copy said
  0.25 ms) - rebuilt as equality hash joins over the key lines split once: 588 ms for 5,000 puzzles on production.
  Similar names: 840 ms a chunk. Review: three false-"found" paths closed before the merge (a capped lookup faking
  uniqueness, a name without its brackets as strong as the full name, a taken-back pairing forgotten on a re-parse).
  On the sandbox's real catalogue: Puzzle Tracker's export 385 puzzles → 227 found / 21 probably / 88 to choose /
  49 not found; the training workbook 1,381 → 732 / 208 / 319 / 122. Whether "found" is the right puzzle is judged
  with the screens (5b). Loose: the import page does not follow the pairing live (a refresh link); hints rewritten
  on every run; a searched puzzle is not searched again when the catalogue grows; the 0.6 threshold unchecked.
- 2026-11-15 - main's CI was red for two runs by the orchestrator's own test fix (a real-clock read the
  `SystemClockCoverageTest` forbids) - fixed in 996a77e43; production was never affected.
- 2026-11-15 - building: 4c (remembered layouts), 5b (the pairing screens).

- 2026-11-15 - **stage 6a merged, dormant** (#355): `ImportedResultWriter` + `ImportedResultsFollowUp` beside the add
  form's handlers (those untouched - empty diff), held together by `ImportWritePathParityTest` (every column of
  `puzzle_solving_time` accounted for). Review before the merge: a row delivered twice could have written two
  results (now a fresh read under the lock, a compare-and-set link, a unique index on the link); "today" could be
  dated in the future (clamped); the daily duplicate job could auto-remove equal imported rows (never the certain
  tier for an imported row; rows 11 s apart); the first-try check assumed a signed-in viewer (`assessAsActor`, an
  optional viewer id on `GetFirstTryTimes` - the one change in code the form shares, default path unchanged, read by
  the orchestrator); XP through `AwardXpForSolvingTime` per result instead of a full rebuild that would have wiped
  settlements. `tracked_at` = noon + the row's position x 11 s (the column holds whole seconds).
- 2026-11-15 - **stage 4b-2 live** (#354): the Sheets and columns screen (`…/import/{id}/columns`, one page per
  sheet, the need-a-look list). Tried at 390 px with the real files on the branch: questions with the sheet's own
  examples, save → re-read → counts. Changed after that test: a question no longer blocks its sheet - only the rows it
  decides wait (the ten-sheet workbook: 3,584 rows ready at once instead of 2,059); readings over 99 hours are not
  offered. On the sandbox the earlier upload shows 3,227 ready / 39 need a look / 8 sheets left out. Not editable
  yet: "keep as my own field", another table or header row, the lookup sheet.
- 2026-11-15 - a test of 3b was flaky in a parallel run (the shared temp folder asserted empty while another
  worker read) - failed once on main after #354, fixed on main (7d88f523e). Two pull requests stalled silently on a
  `docs/TODO.md` conflict: stage branches no longer edit `docs/TODO.md` either - they report loose ends, the
  orchestrator writes them.

- 2026-11-15 - **stage 4b-1 live** (#353): the recognisers (regions, columns with certainty, sheet kind, rows that
  are not data, the puzzle-list lookup), known exports (Puzzle Tracker's CSV, our own results export), the mapping
  as data on the sheet with its questions, `ParseImportSheet` (typed values, problems, keys, equal rows linked),
  `ConfirmImportMapping` (no screen yet). Review: no blocker, nine fixes before the merge (date order guessed on a
  one-row majority; duplicate parse jobs; a repeated header in a known export blocked the import; unbounded reads).
  The real files on the branch, locally: Puzzle Tracker's CSV 458 of 460 rows understood, no question; the ten-sheet
  workbook 2,059 understood / 54 need a look / 4 sheets waiting for an answer; the training workbook 3,227 / 39, eight
  sheets "not puzzles", one sheet of 113 rows left out as unsure. Whether "understood" is understood *correctly* is
  judged with the screen (4b-2, building). Left: a row that is both a result and an owned puzzle carries one key
  (docs/TODO.md).

- 2026-11-15 - **stage 3c live** (#352): a Google Sheets link on "Bring the file" (link first): the worker fetches the
  xlsx export from docs.google.com and Google's `doc-…-sheets.googleusercontent.com` only, every redirect hop checked,
  the address pinned, 25 MB counted while streaming, a sign-in page never stored; failures told apart (not shared, no
  such sheet, too large, refused by Google, our side) with "Try again". Security review: merge, four small fixes done
  first. Tried on the branch and on the sandbox with Google's public example sheet (fetched, stored, read); on the
  branch also a Docs link (refused at the form) and an unknown id. Not tried: a sheet that is not shared.

- 2026-11-15 - **stage 3b live** (#351): `ReadImportFile` on `imports` (one streaming pass per sheet, rows in batches
  of 500, budget 60 s CPU / 300 s wall, the cap on distinct blank runs), same file again → the first import, live
  progress on the player's private topic with polling as the fallback, "Try again", the safety net
  `myspeedpuzzling:read-waiting-imports` (cron every 5 min at :02 on production and the sandbox, lily 9b05ae5).
  Measured through the whole handler at 512 MB: 50,000 x 20 in 11.4 s wall / 6.1 s CPU, +13.6 MiB. Review: no
  blocker; fixed before the merge - records worked on a stale import (a discard during a read could come back as
  failed), the safety net queued duplicates, the download had no time bound, the page polled forever. Left as is
  by Jan's earlier word (data in Sentry is wanted): a failed batch write carries its rows into the Sentry event.
  Tried in Chrome on the branch (three of the sample files: 20 sheets / 5,209 rows; 10 sheets; the CSV 460 rows; the
  same file twice; the 3-unfinished refusal) and on the sandbox (the 4.5 MB workbook read in under 6 s, the page
  moved to the sheet list by itself). Not seen: whether that was the live event or the 4 s poll.
- 2026-11-15 - **the test suite's memory**: ParaTest's main process built the test database in-process and kept
  ~210 MB of it; main stood at 523 of 512 MB on a cold runner. `tests/bootstrap.php` now builds it in a child process
  (cold peak 200 MB). Shipped with #351.
- 2026-11-15 - lily cron rows take effect when pushed, not with the app's deploy: the safety-net row ran once before
  the image had the command and once before the sandbox's migration (exit 1 / 7, 01:22 and 01:27 UTC). Next time the
  cron row follows the deploy.
- 2026-11-15 - building in parallel: 4b-1 (recognising columns, parsing rows - no screen) and 3c (Google Sheets link).

- 2026-11-14 - **stage 3a live** (#350): the three import tables, upload straight to storage (fallback form reuses
  the started import), Imports home / Bring the file / one import / Discard, daily prune (cron 03:44 on production and
  the sandbox, lily f0eea94 - installed with the next deploy). Review: no blocker, five fixes before the merge (a
  discarded file could be put back through the still-valid signed URL; the "3 unfinished imports" rule could be
  bypassed by parallel starts; the prune held a transaction across storage calls; a failed confirmation left a
  hidden import; the fallback cost two imports). Tried in Chrome on the branch (direct upload, fallback with the
  store blocked, discard) and on the sandbox (a real upload to the real bucket). NOT tried at phone width (the test
  browser would not resize). The pages are linked from nowhere yet. One shard failed on main after the merge on
  `AssetFailureScriptTest` (a timing test of the self-heal script, untouched) and passed on re-run.
- 2026-11-14 - stage 3b (reading with live progress; CPU-time budget, the blank-run cap, one pass per sheet - the
  plan's 2,000-rows slicing is dropped: a streamed sheet can not be resumed) is being built.

- 2026-11-14 - **the reader is merged** (#347) after four security fix rounds; the reviewer's last verdict: merge,
  no blocker (the processing-instruction bypass closed, 60,000 seeded documents of its own without a difference
  between the scanner's and the parser's view). Nothing calls it yet. Left for stage 3b (docs/TODO.md): the 60 s
  budget is wall-clock - on a loaded host the largest allowed file took 18-41 s, so the job's budget must be set with
  the consumer's real load in mind; 1.5 million distinct blank texts are stopped only by the clock.
- 2026-11-14 - stage 3 is split: 3a (tables, upload straight to storage, the imports pages, prune - building),
  3b (reading jobs + live progress), 3c (Google Sheets link).

- 2026-11-14 - **the empty-photo fix is live** (#349, deployed 20:42 UTC; Jan: merge it, he could not reproduce it
  either). A photo the phone hands over empty or unreadable is left out with a note, the result is saved. Checked on
  the sandbox in Chrome (an empty pick dropped with the note; a real photo uploaded and saved); no new Sentry issue.
  Not tried on a real phone. The one affected player gets a mail from Jan (draft in MSP Mailer).
- 2026-11-14 - Jan: form data in Sentry is fine and wanted (the fields' scrubber stays as shipped, nothing more is
  hidden); the mock-ups canvas is gone and not needed.
- 2026-11-14 - the reader (#347): third security review found a way to hide markup from the scanner inside a
  processing instruction; fourth fix round running (any `<?` after the declaration refused, one sequential tokenizer).

- 2026-11-14 - **stage 4a merged** (#348). Its review's blockers, fixed first: a slow hobbyist's `h:mm` column was
  resolved as `mm:ss` without asking; the keys depended on the catalogue's state and on a fold that changes; `Jan 23`
  became an exact day. Keys are now pure functions of the row, `1:<hash>`, one per created thing.
- 2026-11-14 - alert MspPhotoSavesFailing: NOT ours - one player's phone handing over a 0-byte photo, 65 minutes
  before the first deploy of the day. Fix on its own branch (#349, the add form's upload script): reviewed, tried in
  desktop Chrome; held for Jan's word on a real-phone test before the merge.
- 2026-11-14 - the reader (#347): second security review - memory and unmetered access closed, time not bounded on
  libxml 2.9.14 (three crafted XML shapes); second fix round running.

- 2026-11-14 - the reader (#347) is NOT merged: the security review found three ways a hostile file could exhaust
  the worker (parts opened that were never size-checked, no cap on a single text value / shared string / CSV
  line, unbounded work per sheet entry). Fix round: OpenSpout leaves the runtime (test-only, `require-dev`), one
  checked door to every zip entry, caps inside the streaming loops, server faults no longer reported as a damaged
  file. Sheet width is a sanity cap (1,000); a region is read through a window.
- 2026-11-14 - stage 4a (value readers: durations, dates, pieces, yes/no, headers in 6 languages, the keys) started
  on its own branch - pure logic, independent of the reader.

- 2026-11-14 - **stage 1b live** (#346). The independent review found that Sentry attaches a POST's body to every
  event - a player's own values would have gone with any warning during a submit (stage 1a included); fixed in the
  same pull request (`OwnFieldsSentryScrubber`). Own fields are `custom:own:<name>` in the export, ready-made ones
  `custom:<key>`. "Sold for" was taken out of the ready-made fields: marking a puzzle sold deletes the item and its
  values (TODO: carry them into the sold/swapped history).
- 2026-11-14 - the reader is being built on `data-import/3-reader` (OpenSpout added there; the dependency lookup
  needed GitHub access - done by the orchestrator, the lock changed by that one package).
- Sandbox, not ours: adding a result for a puzzle whose picture is not in the sandbox bucket logs
  `UnableToReadFile` (Sentry WEB-FQ, environment sandbox) - seen during the sandbox checks.

- 2026-11-14 - stage 3 groundwork: the import's own queue (#345) and consumer container (lily.srv D91, journal
  2026-11-14 16:33) are live on production and the sandbox, in that order.

- 2026-11-14 - **stage 1a live** (#344): independent review found no blocker and three should-fix items (the resend
  path of the add form, the privacy guard's reach, values lost when duplicate copies are removed) - fixed before the
  merge together with two findings of the browser test. Stage 1b started.


- 2026-11-14 - stage 1b built (`docs/features/custom-fields.md` "Collection items", `docs/features/data-export.md`
  "Own fields"). Settled while building: a collection item's values are a **private property** of the entity with one
  viewer-bound reader - never on a collection page, not for the owner either; the export names a ready-made field by
  its key (`custom:price_paid`) and an own field by its name (`custom:own:Shelf`), since the export's columns are
  English and fixed; a move into a collection that already holds the puzzle fills the staying item's gaps like the merge does.
  Found in the codebase: the collection item's edit form is a full page - it has no modal variant; marking a puzzle
  as sold/swapped removes it from the collections, so that item's values ("Sold for" included) go with it - the
  sold/swapped history keeps its own price.
- 2026-11-14 - review round of 1b (#346). **Found: the Sentry SDK attaches the request body to every event, so a
  warning during any POST with `my_fields[…]` sent the typed values - true for stage 1a in production too.** Closed by
  `OwnFieldsSentryScrubber` (body, frames) and `GenericObjectSerializer` (the two messages). Also: the export's label
  of an own field is `custom:own:<name>`; the guard scans templates and refuses wildcard reads of `collection_item`;
  the item's edit form reads failing open, checks first, saves the comment and then the fields; U+FFFE / U+FFFF are
  refused and left out of XML; "Sold for" is not offered until its value survives "mark as sold".
- 2026-11-14 - a fourth file (Puzzle Tracker's export): known exports as built-in layouts, the source's row id as
  identity, the wish list as a target, words with a meaning, ratings and four more ready-made fields.
- 2026-11-14 - Jan: the add form must never break - stage 1a saves fields after the result, stage 6a no longer
  touches the add form's handlers.
- 2026-11-14 - design written, reviewed twice, revised; third real file analysed; Jan decided every question
  (README "Decided by Jan"). Third review of the revised plan: 3 blockers and 11 major points, all folded into the
  design and the plan before any code.
- 2026-11-14 - stage 1a built (`docs/features/custom-fields.md`). Changed against the plan while building, by the
  owner's word: **the add-result form is never part of it** - the values do not travel inside `AddPuzzleSolvingTime` /
  `AddPuzzleTracking` (both untouched) but are saved after the result by a step that can not fail it, the fields are
  plain inputs beside the Symfony form, a value that can not be stored is left out and never a 422, kill switch
  `CUSTOM_FIELDS_IN_ADD_FORM`. Found in the codebase: a table named `custom_field` can not exist (Doctrine ignores
  `custom_*`) - it is `player_custom_field`; the values column is `custom_values` (`values` is a reserved word).
