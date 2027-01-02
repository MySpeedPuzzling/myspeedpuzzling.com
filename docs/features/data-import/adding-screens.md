# Data import: the "Add" screens (stage 6b-2)

What stage 6b-2 built of [the design](README.md) ("4. Add", "Audit and Undo"): the screens on which a player sees
what is ready, reviews it, adds it to their profile, follows the work, sees what came of it, and takes it back. The
engine is stage 6b-1's ([adding.md](adding.md)) - this stage is its UI and changes none of its rules. Two small
things were added beside it: the message that writes the player's words about rows (`ConfirmImportRows`) and the
read model of the screens (`GetImportAddScreen`).

**The add-result form is not touched.** Results are written only by the engine.

Phone first: one column, every target at least 44 px, no sideways scrolling. Everything works without JavaScript;
the only script is the live line.

- [Routes](#routes)
- [Ready to add](#ready-to-add) · [Review before adding](#review-before-adding) · [The words before adding](#the-words-before-adding)
- [The button](#the-button) · [Progress and done](#progress-and-done) · [The lists](#the-lists) · [Undo](#undo)
- [Imports home and Discard](#imports-home-and-discard)
- [The live line](#the-live-line) · [A sentence per reason](#a-sentence-per-reason)
- [Wording](#wording) · [Privacy and safety](#privacy-and-safety) · [Performance](#performance)
- [Where the README and the screens differ](#where-the-readme-and-the-screens-differ) · [Tests](#tests) · [Loose ends](#loose-ends)

**One answer for a whole group of rows that were not added** (stage 6b-3): [group-answers.md](group-answers.md).

## Routes

All under `/{_locale}/import/{importId}` (6 locales), signed in, `noindex`. Another player's import - or a batch, an
Undo or a row of another import - is a 404 on every one of them. Every POST checks the CSRF token `data_import` and
answers a redirect (never a 200, never a page).

| Route | | |
|---|---|---|
| `data_import_add` | `GET …/add` | the review before adding |
| `data_import_add_times` | `GET …/add/times` | the unusual times - a page of its own, loaded into a frame of the review |
| `data_import_add_confirm` | `POST …/add/confirm` | "It is right", "Leave out", "They are N results" / "It is one result" |
| `data_import_add_start` | `POST …/add` | "Add" → `AddImportRows` |
| `data_import_batch` | `GET …/batches/{batchId}` | one "Add": the live line, then what came of it |
| `data_import_batch_progress` | `GET …/batches/{batchId}/progress` | JSON for the live line |
| `data_import_added` | `GET …/added?batch=&page=` | the rows the import added |
| `data_import_not_added` | `GET …/not-added?batch=&page=` | the rows that could not be added, with the reason |
| `data_import_not_added_people` | `POST …/not-added/people` | one answer for all rows that say pair or team and name nobody |
| `data_import_undo` | `GET …/undo?row=` / `?batch=` / nothing | the step before an Undo: what is removed, what is kept |
| `data_import_undo_start` | `POST …/undo` | Undo → `UndoImportRows` |
| `data_import_undo_progress` | `GET …/undos/{undoId}?row=` | one Undo: the live line, then what happened |
| `data_import_undo_progress_json` | `GET …/undos/{undoId}/progress` | JSON for the live line |
| `data_import_forget_pairing` | `POST …/rows/{rowId}/forget-pairing` | forget how the row's puzzle was paired → `DecideImportPuzzles` |

Ways in: the "Adding to your profile" card on the import's own page and on the Puzzles summary, the line on the
"Sheets and columns" screen, the notification of a finished "Add" (the import's page), Imports home.

Code: `src/Controller/DataImport/{ImportAddReview,ImportAddTimes,ConfirmImportRows,StartImportAdd,ImportBatch,ImportBatchProgress,ImportAddedRows,ImportNotAddedRows,ImportUndoConfirm,StartImportUndo,ImportUndo,ImportUndoProgress,ForgetImportPairing}Controller.php`,
`src/Query/GetImportAddScreen.php`, `src/Results/ImportAddSummary.php`, `ImportAddRow.php`,
`src/Message/ConfirmImportRows.php` + handler, `DataImportRow::addAnyway()` / `countOnItsOwn()`,
`DataImportRowRepository::equalRowsOf()` / `cataloguePuzzleIdsOf()` / `sqlReadyRows()`, `SettleImportRowsPeopleController`,
`data_import_times_frame_controller.js`, templates `templates/data_import/add`, `add_times`, `batch`, `added_rows`,
`not_added_rows`, `undo_confirm`, `undo`, `_ready_card`, `_not_ready`, `_add_row`, `_adding_live`,
`assets/controllers/data_import_adding_controller.js`. No new styles: Bootstrap utilities only. No migration.

## Ready to add

`_ready_card.html.twig` - on the import's page and the Puzzles summary, inside the part of the page that follows the
pairing by itself (`<turbo-frame data-import-live>`), so it moves as puzzles are found and chosen. It replaced the
line "adding arrives soon" everywhere.

| State (`data-state`) | The card |
|---|---|
| `ready` | "Results: N · Puzzles you own: M · Wish list: K" and **Review and add** |
| `nothing` | "Nothing is ready to be added yet." |
| `adding` | "Rows of this import are being added…" and **See how far it is** (the running batch) |
| `paused` | The safety switch is on: said calmly ("…paused for a moment by our team… nothing is lost"), **no button**. The admins' reason is never shown |

Below: **Not ready yet**, each line with where it is settled, and "Added so far - results: … · See what was added".

| Not ready | Leads to |
|---|---|
| Rows whose puzzle waits for your choice | the Puzzles summary |
| Rows that need a look | To fix |
| Sheets whose columns are not set up yet | Sheets and columns |
| Rows that could not be added | the list of them |
| Rows of unlisted puzzles - "arrive with a later step, nothing is lost" | - (stage 7) |
| Results without an exact day - "arrive with a later step, nothing is lost" | - (stage 6c) |
| Results that wait for tomorrow (the daily guard of 2,000) | - |

**The numbers** are `GetImportAddScreen::summary()` - one statement that builds the ready set once and counts it in
one pass. "Ready" **is the engine's own definition**: `DataImportRowRepository::sqlReadyRows()`, the CTEs the "Add"
itself queues with - not a copy. What a ready row would make mirrors `ImportRowAdder`, **for showing only**:

- a new result = a ready row with a result that is not the same result as another row (one result unless the
  player says otherwise) and that the pairing did not find on the profile (its hint, counted as the Puzzles summary
  counts it: the result exists, on the very puzzle);
- a puzzle for the collection = not in the player's collection yet; a wish = not on the list, not owned, not solved;
  **several rows that own (or wish) the same puzzle make one item** - the first of them counts;
- a row that would make none of them is "already yours";
- **the daily guard is applied**: the numbers are what this "Add" takes; what waits for tomorrow is said apart.

The engine decides again, row by row, under the player's lock: a result typed after the pairing ran, a similar
result, a time that turns out unusual are found there and shown on the done page. The test compares the review's
numbers with what the real worker then adds.

## Review before adding

`GET …/add` (`add.html.twig`). Nothing is added by opening it; nothing starts by itself.

1. **This will be added to your profile**: Results / Puzzles you own / Wish-list puzzles, then - muted - the rows
   already yours and the rows that repeat another row; the daily guard when it bites ("Today: N. The remaining M are
   ready tomorrow"); a line per sheet ("Rows ready: N").
2. **The first results as they will appear** (5): the catalogue puzzle with its picture, time, day, solo / pair /
   team, the people, first try, unboxed. Under every sheet's line: what its results will be added as - solo, pair, team -
   and with whom ([people.md](people.md) "The review's line"); then the card "People in your file" (codes became
   players, names stay guests unless the player says who they are) with the link to `…/people`.
3. **Unusual times** - a frame (below).
4. **The same result on several rows** - "Rows: 3 - counted as one result." with **They are 3 results** (and back:
   **It is one result**). The first 20 groups.
5. **Already on your profile: N** - folded, the first 20 rows, nothing to do.
6. What an import does (results are public like typed ones; a player code in the file becomes that player, names
   stay guests unless the player says who they are; everything can be taken back) and
   what it does **not** do, in two lines: followers are not notified; results are dated by their day and do not show
   up as new activity.
7. **Not ready yet** - the card's lines again.
8. **The button**.

An import rows can not be added from (still being read, its content wiped) redirects to its own page.

### Unusual times

`ImportRowTimeCheck::unusualAmong()` asks the time verification about each row on its own (several statements a
row), so it is **not** part of the review page: the review holds
`<turbo-frame id="import-add-times" src="…/add/times" loading="lazy">` with a plain link inside for a browser
without a script; `…/add/times` is a full page that holds the same frame.

The frame's wrapper carries `data_import_times_frame_controller.js`: an answer that does not hold the frame (signed
out meanwhile, the import gone, an error page) becomes a full visit instead of a frame left as it is; a request that
fails outright leaves the plain link in place.

It checks the first **100** ready results that have a time and no "it is right" yet (`ROWS_CHECKED`), and lists the
unusual ones: the row, why ("Much faster than your other results suggest - we expected about 2:55:00" / "Much
slower…" / "Unusually fast / slow for this puzzle" when nothing was expected), **It is right**, **Leave out**, "Fix
the row" (the row sheet) - and **They are all right (N)** for all shown.

A time the check did not come to - beyond the first 100, or one that looks unusual only once earlier rows of the
same file are on the profile (a row is judged against the results that exist when its turn comes) - is refused by
the engine with `unusual_time` and waits in "Rows that could not be added" with the same answer: **It is right -
add it**. So nothing unusual is ever added without the player's word, whatever the page showed.

### Already on MySpeedPuzzling, asked before the Add (guided flow, slice 6)

`…/import/{id}/add/already-on` (`data_import_add_said`, `ImportAddSaidAlreadyController`, `add_said.html.twig`) - a
page of its own, loaded into a lazy frame of the review (`#already-on`), like the times. `ImportSaidAlreadyCheck`
shows the ready results the file marks "already on MySpeedPuzzling" to **the engine's own question** (adding.md "A
question is asked once") - at most 500 rows, a few statements each - and the block says:

- "Your file says these results are on MySpeedPuzzling already, and we did not find them: N" (beyond 500 marked
  rows: "Of the first 500 we looked at, we did not find: N"), with **"They are missing - add them"** /
  **"Don't import them"**: one group answer with `before_add` and the code `said_already_on_profile` - every marked
  ready row is shown to the engine on the worker (100 a turn), only a row it would send back takes the answer (the
  existing waiver with the row's fingerprint, or "not imported"); nothing is added - the player presses "Add";
- nothing to ask: the frame stays empty;
- with an answer that stands: "…: N. They are added - your answer for this file." and **Change**.

`ImportQuestionsOnceTest` compares the block's rows with the rows an "Add" without an answer then sends back for it.

### Answers that stand for the file

"Add them" for a whole group (after an "Add" or before it) stands for the rest of the file (adding.md). The screens
say so where the answer is given ("“Add them” holds for the rest of this file - also for rows you add later. You
can change it on “Check and add”.") and **show it before every "Add"**:

- the times frame: "Unusual times among the first 100 results: N. They are added as they are - your answer for
  this file." + **Change**; the unusual times are still listed with what was expected, "Don't import" and "Fix it" -
  the per-row "It is right" and the two file-wide buttons are gone while the answer stands;
- the "already on" frame, as above.

**Change** = `POST …/add/standing-answer` (`data_import_standing_answer_change`, CSRF, a redirect back to the
review's block): asked again from now on.

### Two questions on one row

- the card of the unusual times (`not_added_times.html.twig`) says up front how many of its rows also wait with
  "the file says it is on MySpeedPuzzling" (`GetImportAddScreen::notAddedByReason()['also']`) and asks it there:
  two radios, none preselected, required for "Yes, these are my times - add them" ("They are missing - add them
  too" / "Don't import those (N)"); "Don't import them" needs none. One form, one press;
- a row's own card in the list (`not_added_rows.html.twig`) says both sentences ("Also: … One answer covers
  both.") and its one button sends both codes (`anyway_also[]`, `ImportAddRow::$alsoWaitsWith`);
- a group answer that left rows waiting for the other question says so on its page ("Rows that wait for one more
  answer: N…" with the way to them).

## The words before adding

`POST …/add/confirm`, `action`:

| | Sends | Writes |
|---|---|---|
| `right` + `rows[]` | `ConfirmImportRows(addAnyway: [unusual_time])` | `data_import_row.answers.addAnyway` |
| `leave_out` + `rows[]` | `AnswerImportRows(leaveOut: true)` - the pairing screens' own message | the row is left out (it can be taken in again in "To fix") |
| `separate` / `one` + `group` | `ConfirmImportRows(equalGroupOf:, separate:)` | `add_as_separate` on every row that is the same result as the group's standing row |

Always a redirect back to the review (`#unusual-times` / `#equal-rows`) with what was saved said on it. The forms of
the times frame leave the frame (`data-turbo-frame="_top"`).

**`ConfirmImportRows`** (`importId, playerId, rowIds, addAnyway, equalGroupOf, separate`) - under the import's lock
(the one `AnswerImportRows` takes). Refused whole (404) only for what a page never sends: somebody else's import, an
import rows can not be added from, a row that is not the import's, a code outside the four a player may wave
through (`GetImportAddScreen::WAVABLE`). Otherwise **each row on its own** - it answers
`{confirmed, skipped}` and the page says "Confirmed: 12 · changed meanwhile, not confirmed: 1":

- a row that does not wait any more (an "Add" holds it, it made something) is passed over; "one result or three"
  touches only the equal rows that still wait (`equalRowsOf()`);
- **"add it anyway" is taken only for the question the row was really asked**: the reason it waits with
  (`failure`), or - before any "Add" - an unusual time the time verification itself finds unusual now. A made-up
  form can not wave `similar_result_exists` through on rows nobody asked it about;
- **the word is given for what the row says now**: it is stored with a fingerprint of the row's time, day, kind,
  people and paired puzzle and honoured only while that matches. Confirm 1:10:00, then change the time (or the
  mapping, or the puzzle): the next "Add" asks again.

It only writes the answer. Nothing is added by it - "Add" reads the answers (`ImportRowAdder`).

## The button

**Add N to my profile** - N is what **this tap** makes (results + collection puzzles + wishes, after the daily
guard): with more ready than today's guard allows it reads **"Add 2000 of 5000 now - the rest tomorrow"**. **No
button when the tap would make nothing** ("Already on your profile", below - it used to read "Go through these rows
(N)"). Below it: "Everything that is ready when you
press it is added" - the selection is resolved when the form arrives, not when the page was rendered. It is not shown while adding is paused, while an "Add" of the
import runs, or when nothing is ready.

`POST …/add` with `_token` and **`request_id`** - a UUIDv7 made when the page was rendered. The same form sent again
(a double tap, a resent form, the same page in a second tab) carries the same id and `AddImportRows` answers the
same batch: nothing is queued twice. PRG:

| Outcome | Answer |
|---|---|
| started / the same request | 302 to the batch's page |
| an "Add" of the player still runs | 302 to that batch's page, "…still running - one at a time" |
| paused | 302 back, "Adding is paused for a moment by our team. Nothing was started and nothing is lost…" |
| too many "Add"s in an hour, not addable, nothing ready, over today's limit | 302 back with the line that says so |

From the list of rows that could not be added the same route takes `rows[]` (the row's own form, its own
`request_id`) and optionally `anyway` = one of the four codes: the answer is written first (`ConfirmImportRows`),
then that row is added (`AddImportRows(rowIds:)`). A code that may not be waved through is ignored - the row is
only tried again.

## Already on your profile - said plainly, never offered to add

Rows of a file whose result (or puzzle) the player has already are "already yours": an "Add" takes them and makes
nothing of them (README "Never twice"). A tester's file of 20 such rows showed "Nothing is ready yet - step 2 first"
on the overview, all 20 with ticked boxes under "What will be added" beside "Nothing will be added", and a button
"Go through these rows (20)". Now, everywhere:

- **The status sentence** - "20 rows are already on your profile - they are not added twice." - is step 5's line
  on "Where you are" (`ImportFlow`, `data_import.flow.add.already_yours`) and the line of "Ready to add" on "Check
  and add". When that is all the file holds, step 5 is done: nothing is "ready", and nothing must be done "first".
- **"What will be added" lists only rows that add something** (and the rows not imported):
  `GetImportAddScreen::readyRows()` leaves the rows that are on the profile already out. They stand under the list
  in the folded **"On your profile already: N"** (`_on_profile_rows.html.twig`: the first 20 - the summary's own
  `knownIds`, read by `rowsByIds()`, so the heavy statement of the ready rows is not run again - then "And N
  more"; no tick boxes). The same partial, under the same number, is the review's fold. An "Add" still takes those
  rows with the others and settles them - the engine is untouched (`ImportAddListTest` compares list + fold with
  what an "Add" queues).
- **One number**: `ImportAddSummary::onProfileAlready()` is a count of its own (`on_profile`) with exactly the
  predicate of the rows the list leaves out - taken, not kept just for the player, **not a repeat of another row**,
  and nothing new. The status sentence, the two folds' titles, "See all N" and the list's "All" tab all come from
  it. (`alreadyYours - equalRows` was wrong: `equal_rows` also counts repeats that are kept just for the player.)
- **No "Add" when it would make nothing** (`ImportAddSummary::nothingLeftToAdd()`: rows are ready, none makes
  anything, nothing waits for tomorrow, no step holds rows back): "Nothing to add - everything in this file is
  already on your profile." **only when every taken row is on the profile** (`everythingIsOnProfile()`); else the
  neutral "Nothing to add right now." naming why - on your profile already: N · rows that repeat another row: N ·
  rows you chose not to import: N. Below it the way to finish - "I'm done with this import" when the import added
  something before, else "Discard this import". While a step still holds rows back, the footer leads to that step
  as before. The old "Go through these rows (N)" and its text are gone.
- **`…/add/already-on` opened by itself** lists them, unfolded (the review's frame of that address - "your file
  says these are on MySpeedPuzzling already" - is unchanged: the list is added only outside a frame request).

Not changed: the batch page of an "Add" that took new rows and already-yours rows together still counts the latter
under its fold (`docs/TODO.md`).

### After the browser walk of this change (2026-11-16)

- **Repeats are not "what will be added" either.** A row that repeats another row of the file is counted once, so
  it adds nothing of its own: it leaves the list like the rows on the profile, into a second folded list under it -
  **"Repeated rows (N) - counted once"**, no tick boxes (`repeats`, `repeatIds`). The rows an "Add" takes are
  exactly three sets, each one SQL count with its own predicate: `rows_that_add` (the list, "See all N", the "All"
  tab) + `on_profile` + `repeats`. `ImportAddListTest` checks list + both folds against what an "Add" queues.
  **Imports home's card says the same numbers** (since 2026-11-16): `GetImportAddScreen::addedByImports()` judges
  the ready rows of all open imports of the player in its ONE statement with the screens' own CTE (`sqlJudged()`
  given a condition on the imports instead of one id; the guard's running number and "the first row per puzzle"
  are counted per import) and the screens' own predicates (`ROW_ADDS`, `ROW_ON_PROFILE`, `ROW_REPEATS` - constants,
  so the two can not drift): "N rows ready to add" = `rows_that_add`; when that is 0 and rows are on the profile,
  "N rows are already on your profile - nothing to add" with a quiet **Open** to the import (never "ready to add",
  and the import gives its place back like any card that waits for nothing); when what is left only repeats other
  rows, "Nothing to add - N rows repeat other rows" with the same **Open**; rows over the daily guard are "N more
  can be added tomorrow" (for these two "nothing" sentences a row counts whether today's Add would take it or not).
- **A file that is on the profile already can be finished**: "I'm done with this import" is the primary of
  "Nothing to add…" and is offered on "Where you are" too (`ImportFlow::$canFinish`, `FinishImport` always took an
  import that added nothing) - with a sentence of its own ("Nothing is added from this file - what it holds is on
  your profile already…"). Discard stays where it was.
- **The sentence under "I'm done with this import" says what is true** (2026-11-16; `detail.html.twig` →
  `_finish_card.html.twig`, `nothing_added`): "what it holds is on your profile already" only when rows really are
  on the profile and nothing is left to add (`on_profile`); after an Undo of everything, when the rows are ready
  again, **"Nothing of this file is on your profile now - the rows are ready to add again."** (`undone`: nothing
  added now, an Undo really ran - `ImportAddSummary::$everUndone`, a `data_import_undo` record -, something to add) - "Check and add" stays the primary and "I'm done" the quiet
  second way; anything else a sentence without a reason. **No Discard is offered then, on purpose**: an import that
  ever queued a row is never deleted (adding.md "What is never deleted" - its rows are how nothing is added twice),
  so the page keeps "It stays in your list…" and says nothing about discarding.
- **Keep-only Adds, the rest**: the finished page drops "Statistics, XP and achievements follow…", "I'm done" on
  the overview says "What it kept stays just for you", and "What adding does" says what keeping does.
- **The link to Unlisted puzzles** on an import's overview only while THIS import has rows kept right now
  (`keptNow`: added, not undone) - not for rows that will be kept, not after "Undo everything", not because another
  import kept something.
- **"Check and add" in its other states**: everything added → "Everything of this file is added." with "See what
  was added" (no "Nothing is ready yet", no empty "What adding does"); nothing to add → the heading is "The rows of
  this file", no talk of the button, no "added as" examples; "Your rows are being read" (it said "A sheet is being
  read again" on a first read too); the "Not added this time" card is not shown while its only line would be a
  sheet that is being read; `…/add/already-on` opened by itself is titled "Already on your profile".
- **A row the player unticked is said on "Where you are"**: "1 row you chose not to import." in step 5.
- **The page's own reload never wins against the player** (`assets/data_import_reload_guard.js`,
  `ImportReloadGuardScriptTest`): once they are leaving - a link clicked, a Turbo visit or form, the window
  unloading - the poll on its way is aborted and nothing is loaded again (a click 10 ms after a poll began was
  answered by a reload of the page just left); under a form they touched, a "Refresh" link instead.

### Wording found on the sandbox with it (2026-11-16)

- **Rows that will be kept just for the player are said as that**: before an Add - and again after an "Undo
  everything", when they are ready once more - the overview says "Rows that **will be** kept just for you: 3 - only
  you will see them.", and the link "Puzzles kept just for you are on the page Unlisted puzzles" is shown only
  while the player has something kept there (it was shown for rows that were merely ready, beside an empty page).
- **"N results have no time"** counts the very results the lines above it count - the ready ones this Add takes
  (`counts` of `GetImportAddScreen::summary()`), never a row that is not ready ("7 results" / "8 have no time").
- **An Add that only keeps rows just for the player** says so: the button is "Keep 3 just for me" (not "Add 3 to
  my profile"), its running page is titled "Keeping them just for you" (`batch.onlyKeeps`: every row of the batch
  belongs to a puzzle kept just for the player), and the finish sentence under it says "What it kept stays just for
  you" instead of "…stays on your profile". The statistics sentence is on the done page of an Add with results
  only, as before. A mixed Add keeps its texts.
- **"Times are read as"** is one phrase: the reading nobody was asked about ("30:20.23" is minutes and seconds) is
  not listed beside the column's own (`ImportSheetReadings`).
- **No "Matching your puzzles…" on "Where you are" while every puzzle waits for the columns check**: the live line
  does not follow a pairing that has nothing to pair (`ImportDetailController`: sheets held and no puzzle yet).
- **"Check and add" follows by itself, with or without the live channel**: while rows are read or puzzles matched -
  and, while nothing is ready, for two minutes after the page was opened (a save whose reading has not begun) - the
  page asks the progress endpoint every 4 s and is loaded again when a sheet's or the matching's state changed
  (`_setup_live.html.twig` with `reload_page` + `watch`; the polling never needed Mercure, but the page did not
  carry the line when the reading was over and only the matching still ran). No statement more on the page: whether
  the matching still runs is what the first answer says. "Working" comes from `sheetsBeingRead` only - a sheet whose set-up
  failed is not being read, and must never make the page load itself again. The page is **not loaded again under
  the player's hands**: after they typed, ticked or chose something in a form of the page, or while they stand in a
  field, a small "Refresh" link is shown instead; and an answer that arrives after Turbo went on to another page
  does nothing (`reloadPage()`).

## Progress and done

`GET …/batches/{batchId}` (`batch.html.twig`).

**While it runs**: "Adding… 320 of 1240" with a bar (the live line, below), "You can leave this page - the work
goes on in the background", "We tell you in your notifications, and by e-mail, when it is done"; when the safety
switch is flipped meanwhile: "…paused for a moment… It goes on by itself - nothing is lost." When every row is
through and what is owed for the results is being done: "Finishing…".

**Done**:

- Rows added (Results · Puzzles you own · Wish list), Already yours, Could not be added;
- **what explains the numbers** - the rows that added nothing, by how they were the player's already: "Rows whose
  puzzle you already had - from another row of the file, or from before: 46", "Rows that repeat another row of the
  file - one result: N", "Results that were on your profile already: N", "…an earlier import of yours had added";
- **Why rows could not be added**: per reason code the number of rows and a plain sentence
  ([below](#a-sentence-per-reason)), and "Rows that could not be added" (the list);
- "Not taken this time": what the "Add" left where it was (`skipped`: unlisted, no exact day, over today's limit);
- **See them on my profile** · What was added · Review what else is ready;
- "Statistics, XP and achievements follow within a few minutes." (XP and achievements are queued per result when
  the batch ends; nobody's followers are told);
- **Take back** - "Take back this adding" / "Take back everything this import added".

A batch that an Undo stopped says so; one that was taken back says when.

A finished batch shows the numbers it stored when it ended; "why" counts the rows that carry the reason now (a row
settled since is gone from it).

## The lists

Fifty rows a page (`LIMIT 50 OFFSET` in SQL); the page number and a batch's id are all the address holds.

**What this import added** (`…/added`): the row (`_add_row.html.twig`), what it made (Result / In your collection
/ On your wish list), "See the result", **Take back** (the step before an Undo, for this row). A result an Undo
left because it was changed says so.

**Rows that could not be added** (`…/not-added`), grouped by reason: the row, the reason's sentence, and where it
helps:

| Reason | Offered |
|---|---|
| `unusual_time` | **It is right - add it** · Open this row |
| `similar_result_exists`, `somebody_elses_result`, `said_already_on_profile` | **Add it anyway** |
| `needs_exact_day`, `time_too_long`, `too_fast`, `comment_too_long`, `people_do_not_fit_type`, `empty_group`, `first_try_taken`, `not_ready` | Try again · Open this row (the row sheet) |
| `puzzle_not_available`, `puzzle_not_found`, `puzzle_not_revealed` | Try again · Choose the puzzle again (the chooser) |
| `equal_row_not_added`, `error` | Try again |
| `unlisted_not_yet` | - |

Every row's form has its own `request_id`.

**Beside a "similar result" / "somebody else's result" row** stands the result the question is about - time, day,
solo / pair / team - before "Add it anyway": the player's own result for the first, a pair/team result with the
row's very day and time for the second (nobody's name).

On "What will be added" every "Don't import" / "Put back" - a row, every row of one puzzle, and since 2026-11 the
whole sheet too - names the list's frame (`data-turbo-frame="import-add-list"`): the redirect is followed inside the
frame, the list and its bar are swapped and the page stays where it is. An answer that does not hold the frame (the
last sheet went and nothing can be added any more → "Where you are") becomes a full visit
(`data_import_times_frame_controller.js`). What the tap did is said **in the list's sticky bar** (inside the frame),
not above the list - a notice at the top moved every row under the finger. After the swap focus goes back to the same
row's control (or, when the row is gone, to that notice) - `data_import_times_frame_controller.js`.

**"Put back" never makes the row vanish.** A row that is put back is read again at once, but it is ready (an "Add"
takes it) only when its puzzle is matched again - `BuildImportPuzzles` on the worker, a moment later. The redirect
names the row (`?back=<row id>`); while that row waits, `ImportAddListController` reads it by its id and the list
shows it **in its place** as "coming back" (`data-import-coming-back`, no buttons), and the script asks for the
frame again every 1.5 s (12 times at most) until the row is ready: then it has its tick box again and "N will be
added" counts it - without a reload. A sheet (or the whole file) that is put back is "being read again"
(`data-import-reading-again`) and is asked for the same way. After the twelfth time nothing turns any more: the
row says "This is taking longer." with "Refresh". Focus stays on the row (or the notice, brought below the header)
all along. Only a waiting row of the import is ever shown by `back`.

The list's bar ("N will be added", the notice) is **fixed to the bottom of the window**; the frame keeps the bar's
real height free under the list (the script measures it; 10 rem without a script). A file without sheets has one sheet
without a name: "The rows of the whole file are not imported." / "Yes, don't import this file". After a sheet was
set to "not imported" the bar says so and offers **Put back** (`put_back_sheet`: the same one-tap change, back to
the kind the sheet had; its rows are read again). The answer's redirect **names the sheet in the list's address**
(`?left=<sheet id>&was=<kind>`), and the list renders the sentence and the offer from it on every render while that
sheet is left out - so the page's own re-check (it asks for the same address again while the file is "being read
again") keeps them; as a one-time notice they were gone with the first re-check, 1.6 s after they appeared. The
"being read again" notice stands in the bar too: above the list it moved the list under the finger when it came and
went. A folded question opened in the list ("Don't import any" → "Yes, don't import this file") is brought above the fixed
bar and its button focused (`toggle`, `data_import_times_frame_controller.js`). The list also **says its own address** (`data-import-frame-address` on the bar: filters, page, `left` / `was`) and
the script puts it in the address bar after every swap of the frame - the frame was fetched with `left`, the page's
address was not, so a reload dropped the offer. And the offer does not hang on the address: the sheet this visit
left out (and what it was) is kept in the session per import, so the list opened plainly still offers it while that
sheet is left out. A sheet of another import in `left` is a 404; a sheet that is not left out is not offered; "Put back" is
offered only with a `was` that is a kind this screen can put a sheet back as (results, owned, wish list) - without
one the bar says what was done, and the way back is step 2. A second tap on "Yes, don't import" that arrives after
the first answers "changed meanwhile" with the same address (what the sheet was is kept in the session for it).

### Who did you solve these with?

An export that marks pair / team by a tag and names nobody leaves dozens of rows with `people_do_not_fit_type`. On
top of the list, one card for all of them (up to 500, of the "Add" the list is about): **names** (commas; guests -
one name makes the rows pair results, more make them team results) → "Use for these rows and add them (14)", or
**"They were solo - add them (14)"**, or **"I'll add the names later - add them (14)"** (`later`,
2026-12-21): a pair gets the guest "Puzzle buddy", a team "Puzzle buddy 1" and "Puzzle buddy 2" (the word in the page's
language), changed later in My data → "Who solved these?". Only rows that name nobody
(`GetImportAddScreen::rowsWithoutPeople()`) - names that do not fit their row are never written over. For a player who
asked us, `myspeedpuzzling:answer-import-rows <importId> <rowIds…> --with "Name" --status result --type team` (or `--leave-out`) answers rows
without adding them; `add-import-rows` adds. `POST …/not-added/people` (`data_import_not_added_people`): the rows are worked
out by the server (never sent by the form), answered through the pairing screens' own message
(`AnswerImportRows`: `solved_with` - answerable since this stage, also on the row sheet - and `solving_type`), then
added by their ids (`AddImportRows`); the form's `request_id` makes a resent form answer the same batch.

## Undo

**No `confirm()` dialog.** Every "Take back" is a link to a step that says what happens, and the Undo is the POST
of the form on that step.

`GET …/undo` - `?row=<id>` (one row), `?batch=<id>` (one "Add"), nothing (everything the import added):

- **This is removed from your profile**: Results / Puzzles you own / Wish-list puzzles, "Wish-list puzzles that
  come back" (the ones the import removed because of the player's own "remove when solved / owned");
- **What stays**: "Results you changed since the import stay on your profile. You can remove them one by one
  afterwards." · "Puzzles you moved to another collection stay there." · "The rows are ready again afterwards and
  can be added again.";
- the button (`request_id`, `scope`, the row or the batch) and "Keep it as it is".

`POST …/undo` → `UndoImportRows` → 302 to `…/undos/{undoId}` (`?row=` for a single row - an id), or back with
"There is nothing to take back here." The same form sent again answers the same Undo. Undo is never paused, and
every running "Add" of the import is stopped first (the engine's rule).

`GET …/undos/{undoId}`: the live line ("Taking back… 3 of 40"), then: Results removed, Puzzles removed from your
collection / wish list, Wish-list puzzles that come back, **Results kept - you changed them since the import**,
puzzles kept (moved), "Rows ready again: N", and **Review and add**.

**"Remove it too" - asked only when it applies.** The engine knows whether a result was changed since
(`UndoImportRowHandler`); the screens do not guess. An Undo leaves such a result, marks its row
(`made.keptByUndo`) and counts it; its page then lists exactly those rows (the first 50), each with **Remove it
too** - a new Undo of that one row with `include_edited` (the only place that sends it; the engine takes it for
chosen rows only). So a single row's "Take back" asks the question only for a row that was edited, and a batch's or
an import's take-back offers it per result afterwards.

**Paired with the wrong puzzle?** Undo keeps the pairing's decision. After a single row's take-back the page
offers **Forget the pairing and choose again**: `DecideImportPuzzles` with `Undecided` for the row's puzzle - which
also forgets the remembered decision (it is remembered as "not this puzzle", so the next file does not repeat it) -
and the player lands in that puzzle's chooser. After a batch's or an import's take-back the page leads to the
Puzzles summary instead ("use 'Not this one' on the wrong ones").

**A taken-back row is as before its "Add"**: the engine's `undone()` clears the link to the result that is gone
(6a's compare-and-set expects "nothing, or a result that is gone" - nothing is the clean state), so the row sheet
takes it again: Undo → correct the time → "Add" again is one loop (tested).

The player's own Undo tells nobody anything (no notification, no e-mail - the engine's rule).

## Imports home and Discard

Imports home: each import that ever added says "Added so far - results: N · puzzles you own: M · wish list: K ·
date" ("Nothing of it is on your profile now" after everything was taken back) and "Adding now" while a batch runs.
One statement for all imports.

**Discard.** The engine never deletes an import that queued a row (adding.md "What is never deleted"). So the
import's page shows **"This import stays in your list"** instead of Discard: "It added rows to your profile, so it
is kept: that is how the same rows are never added twice and how you can take them back. Discarding it would not
remove anything from your profile - to remove what it added, take it back." with "Take back everything this import
added". A page that was open before the "Add" may still post Discard: nothing is discarded, the player lands on the
import's page with that line.

**Finishing.** Such an import does not hold one of the player's three places for ever: its page (and the page of a
finished "Add") offers **"I'm done with this import"**; a finished import is folded under "Finished (n)" on Imports
home, read-only except "Take back" and "Go on with this import" - upload.md "Finished".

## The live line

`_adding_live.html.twig` + `data_import_adding_controller.js` - the mechanism of the reading's and the set-up's
lines: `import_adding` messages on the player's own private Mercure topic (published by the worker after each row's
commit - `ImportProgress::publishAdding()`), and asking the JSON endpoint every 3 seconds when no message came
(more and more seldom when it does not answer, a notice after ten minutes). An Undo publishes nothing - its page
asks.

```json
{"id": "<batch or undo>", "running": true, "paused": false, "total": 1240, "done": 320}
```

Numbers and states only. When `running` turns false the page is loaded again and shows what came of it. Text is
written with `textContent`; the bar is a width. Without a script: a "Refresh the page" link.

## A sentence per reason

`data_import.reason.<code>` - all 6 locales; `ImportAddScreensTest` fails when a code of `ImportRowRefusal` or
`ImportedResultRefusal` has no sentence in a locale.

| Code | Sentence (English) |
|---|---|
| `puzzle_not_found` | The puzzle is not in the database any more. Choose the puzzle again. |
| `puzzle_not_revealed` | The puzzle is a competition puzzle that is not revealed yet. Try again after its reveal. |
| `empty_group` | The row names people, but nobody besides you. Open the row and check who you solved with. |
| `first_try_taken` | The row says first try, and you already have a first try on this puzzle. Open the row and change it. |
| `too_fast` | The time is faster than 100 pieces a minute per person, which MySpeedPuzzling does not take. Open the row and check the time. |
| `time_too_long` | The time is longer than MySpeedPuzzling takes (999:59:59). Open the row and check the time. |
| `comment_too_long` | The comment is longer than MySpeedPuzzling takes. Shorten it in your file, or map the column to private notes. |
| `not_ready` | The row was not ready any more when its turn came - its puzzle or something about the row changed meanwhile. |
| `unlisted_not_yet` | The puzzle is kept as an unlisted puzzle. Unlisted puzzles arrive with a later step - nothing is lost. |
| `needs_exact_day` | The result has no date. Open the row and give it a day, a month or a year. (Since stage 6c a month or a year is a date.) |
| `puzzle_not_available` | The puzzle can not be chosen any more. Choose the puzzle again. |
| `similar_result_exists` | Your profile already has a result of this puzzle that looks like this row - the same time on another day, or the same day with another time. If it is another solve, add it anyway. |
| `somebody_elses_result` | Somebody else already logged a pair or team result of this puzzle with this day and time. If you solved it together, ask them to link you instead - or add it anyway. |
| `said_already_on_profile` | Your file says this result is already on MySpeedPuzzling, and we did not find it. Add it anyway if it is missing. |
| `people_do_not_fit_type` | The row says pair or team and names nobody - or says solo and names people. Open the row and set who you solved with. |
| `unusual_time` | The time is unusual for you and this puzzle. If it is right, say so and it is added. |
| `equal_row_not_added` | It is the same result as another row of your file, and that row was not added. |
| `error` | Something went wrong on our side with this row. We know about it - you can try again. |
| `over_daily_limit` (skipped) | Over today's limit of results from spreadsheets - ready again tomorrow. |

## Wording

Plain and neutral, as on the screens before: "unusual", "needs a look", "could not be added", "take back" - never
"error", "invalid" or "suspicious" for a player's data. Counts are "Label: N" (`%number%`), so no sentence needs a
plural form in any of the six languages; the button is the one sentence with a number in it ("Add 7 to my profile",
worded per language so that it reads right for any number). The admins' reason for a pause is never shown.

## Privacy and safety

- Every statement of the screens names the signed-in player; ids from the URL count only together with it.
- A puzzle's name, a partner's name, a cell's value: the player's own text - rendered escaped by Twig (no `|raw`,
  no `innerHTML`), **never put into an address**: addresses hold ids, a page number and nothing else.
- A decided puzzle's picture respects `hide_image_until`.
- The payloads of the live line carry numbers and states - nothing of the file.
- "Add" and Undo are POST + CSRF + an idempotent request id; nothing is written by a GET.

## Performance

Statements on top of what every signed-in page loads, whatever the number of rows (pinned by
`ImportAddScreensTest::testTheScreensCostTheSameForThreeRowsAndForSixty`):

| Page | |
|---|---|
| the review | 4 - the import, the summary (the ready set built once: counts, rows per sheet, which rows are shown first), those rows, the equal rows |
| the times frame | bounded by 100 rows, several statements a row - why it is a request of its own |
| one "Add" | 2 - the import, the batch (+1: the reasons, when rows could not be added) |
| its progress | 1 - the batch's row and how many of its rows still wait (an index range on `(batch_id, state)` that shrinks as it goes; never an aggregate over the batch's rows). Asked every 3 s, every 10 s while adding is paused |
| a list | 3 - the import, its counts, a page of rows (+1 on "not added": the rows one answer would settle; +1 when a row has a result to show beside it) |
| the step before an Undo | 3 at most |
| one Undo | 2 (+1: the results it kept; +1: the row's pairing) |
| Imports home | +1 - what each import added |
| the import's page, the Puzzles summary | +1 each - the ready card's summary |

**Measured** (2026-11-15, the stage's test database, Postgres 16 in Docker on a laptop): an import of **50,000
rows** - all ready, 100 distinct puzzles, a mix of results / owned / both / wish rows, the daily guard biting -
`summary()` takes **128 ms** (median of 7; 145 ms with the review's parts). It was 243 ms with a window per kind and
the per-row look-ups. How it is built:

- the ready set is built **once** (the engine's CTEs), judged in one pass, counted by one aggregate with `FILTER`s;
- what the player already has (collection, wish list, solved puzzles, the pairing's hints) is read once each and
  asked through hashed sub-plans (`IN (SELECT …)` in the select list); the first row per puzzle comes from one sort
  (`WINDOW by_puzzle`);
- **no join between two derived sets**: the first rewrite joined `ready` to a "first owned row per puzzle" set and
  ran 176 ms - until the planner, guessing the sizes, chose a nested loop over 50,000 × 15,000 rows and the same
  statement ran for minutes. A plan must not hang on a guess;
- **no new index**: the rows are read by `import_id` (the existing `(import_id, state)` index; a sequential scan in
  the test database, which holds little else), and nothing else in the plan would use one.

Still to look at on production (not run there):

- the same statement next to rows that carry their cells (1-3 KB a row: `parsed` is read for every row with a
  result);
- **the equal rows** of the review group the import's waiting rows that point at another row;
- **the times frame**: up to 100 rows × the classifier's statements in one request.

## Where the README and the screens differ

| README | Built | Why |
|---|---|---|
| "Add all Found" on the Found list; "Add 1790 results and 359 collection puzzles" straight from the Puzzles step | one review page, reached from the card; one button for everything that is ready | one place that says what will happen before it does; adding rows of chosen puzzles only (`importPuzzleIds`) is the engine's and has no button yet |
| "Before the first Add, once: results appear on your profile…" | the lines stand on every review | no "seen" state to keep; it is two lines |
| Step 4 of "never twice": one question per puzzle before adding ("Your profile has 14 Sep… The same one?"), with yes / no / leave out, and the file's values offered as a change | after the "Add": the row waits under "could not be added" with **Add it anyway** | the engine refuses per row (adding.md); "yes, the same one" is leaving it there; offering the file's values as a change is My data's |
| "144 results are on two sheets - counted once" as a line of the summary | every group of equal rows is listed with its switch, whichever sheets they are on | one control for both cases |
| Unusual time: "correct it, say it is right, add without a time, leave out"; "one answer may cover all rows of the same shape" | It is right (one / all shown) · Leave out · Fix the row | "add without a time" is "No time - I didn't time this one" on the row sheet (pairing-screens.md "No time"); a shape-wide answer needs the shapes |
| The e-mail and the notification are not sent when the page showed the end (`seen_at`) | sent by the engine when the batch ends | 6b-1's call; no `seen_at` exists |
| A notification and an e-mail for a finished Undo | none for the player's own | the engine's rule |
| Undo "in My data" | on the import's own pages | My data is a later stage |
| "12 results were edited after the import - kept" as a list | the same, with "Remove it too" per result | the brief's "asked only when that row was edited since" |
| Imports home: "2105 of 4764 puzzles added · 310 waiting for you", **Continue**, **Undo** on the card | "Added so far - results · owned · wish list · date", "Adding now"; Undo on the import's page | the card links to the import, where the numbers and the buttons are |
| Discarding an import that added | not offered - the page says why and offers "Take back everything" | the engine keeps such an import |
| A free player's sheet name as a custom field, a member's choice of collection | not built | the engine adds to the system collection (adding.md) |
| "Forget that these puzzles were paired this way" after an Undo of rows | for a single row's take-back; a batch's / an import's leads to the Puzzles summary | forgetting hundreds of pairings with one tap would undo the player's own work; "Not this one" on the wrong ones does the same per puzzle |

## Tests

`tests/Controller/DataImport/ImportAddScreensTest.php` - the screens driven as a browser drives them, the worker's
turns taken by hand with the real handlers (`ImportAddingScenario`): the card on both pages with its counts, its
not-ready lines and their links; the review's numbers, sample (a name's markup shown as text, nothing of the file
in an address), equal rows, folded "already yours", the two lines - **and the batch the real processor then makes
has exactly those numbers**; the running batch's live line and JSON, the done page; a resent form → the same batch,
a second press → "one at a time"; the pause: no button on the card and the review, the POST refused calmly, nothing
queued; an unusual time listed with its reason (a workbook read by the real handlers), "It is right" → added and
stored as the add form's answer is, "Leave out" → not; one result or three, there and back, a foreign group → 404;
the done page's counts by reason with each sentence, the list with the way to settle each, "Add it anyway" → its
own batch (and the same press twice → the same one), a code that may not be waved never written; a sentence for
every refusal code in every language; Undo of a row / a batch / the import: the step before (no `confirm()`), the
same form twice → one Undo, the live line, the row ready again, the edited result kept and listed, "Remove it too"
only there, nothing left → no form; forgetting a pairing; every route a 404 for another player (and mixed-up ids),
every POST a 403 without its token; the statement budgets at 3 and at 60 rows, a list's pages; Imports home and the
import that is kept instead of discarded.

After the review of the stage: "It is right" said about 1:10:00, the time changed → asked again, answered where the
row waits, added; **Undo → correct on the row sheet → "Add" again** as one loop; a row passed over by "It is right"
is counted ("Confirmed: 1 · changed meanwhile, not confirmed: 1"); a made-up form can not wave a question through
that the row was never asked; the similar result beside its row; the done page's lines that explain rows which
added nothing; one answer for all rows that name nobody (guests / solo, a resent form → the same batch); the button
under the daily guard ("Add 3 of 5 now - the rest tomorrow") and the batch the engine then queues (3 rows).

The tests of the screens before were updated where the "arrives soon" line stood (`ImportColumnsScreenTest`,
`ImportPairingScreensTest`, `ImportReadingTest`, `ImportUploadTest`, `ImportGoogleSheetTest`) and where a pinned
budget gained the card's statement.

**Nothing was run in a browser by this stage's author** - the live line's script
(`data_import_adding_controller.js`: the Mercure messages, the asking, the reload at the end), the lazy frame of the
unusual times and how the pages look on a phone are to be tried on the branch with real files before the merge.

## Loose ends

- **Adding chosen puzzles only** (`AddImportRows::$importPuzzleIds`) has no button - "Add all Found" of the README.
- **The pre-check of times covers the first 100 results**; the rest is asked after the "Add" (never added without
  the word).
- **Results the profile has "similar"** are asked after the "Add", not before - with the result shown beside the row.
- **A word about a time that changed is asked again by the "Add"** (the row then waits under "could not be
  added"); the pre-check of times does not list a row that carries an older "it is right".
- "Who did you solve these with?" gives every row of the reason the same people; rows that need different people
  are answered on their row sheets.
- **"Leave out" needs a sheet whose rows are read for its current mapping** (the pairing screens' own rule): while
  a sheet is being read again the answer is "these rows changed meanwhile".
- The notification of a finished "Add" leads to the import's page, not to the batch.
- The import's status stays `setting_up` after an "Add" (`reviewing` / `done` are not used by anything yet).
- The summary statement was measured in the test database (128 ms at 50,000 rows), not on production.
