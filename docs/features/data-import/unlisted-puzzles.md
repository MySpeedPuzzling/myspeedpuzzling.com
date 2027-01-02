# Unlisted puzzles (stage 7, the first slice)

> Since 2026-12-30 a player also adds one by hand, without a spreadsheet: "Added by hand" below - and types solves on it: "A solve by hand". On the pages the place is
> called **the puzzle database** in every language (never "catalogue"); this document keeps "catalogue" for the `puzzle` table.

A puzzle of a player's spreadsheet that is not in the catalogue is kept as the player's own **unlisted puzzle**, with
its results and whether they own or wish for it. Only they see it, and nothing of it counts in any statistic, chart,
streak, ranking, feed, XP or achievement **until it is paired with a catalogue puzzle** - then its results become
ordinary results through the import's own writer, never twice, and the pairing can be taken back for 30 days. Free
for everybody. The owner's decisions: the name is "Unlisted puzzles" (README Q7), unlisted results "should not be in
charts and rankings until paired" (Q2).

The add-result form is not touched: nothing here calls its messages or handlers, and nothing of it calls this.

| Piece | What it is |
|---|---|
| `unlisted_puzzle`, `unlisted_result`, `unlisted_ownership`, `unlisted_pairing` | The tables - all cascade with the player |
| `UnlistedRowWriter` (called by `ImportRowAdder`, `UndoImportRowHandler`) | A row of an "Add" whose puzzle is kept as unlisted, and its Undo |
| `GetUnlistedPuzzles` | THE reader - every statement bound to the owner |
| `UnlistedPuzzlePage` + `src/Controller/Unlisted/` | The owner's pages and their actions |
| `PairUnlistedPuzzle` → `ProcessUnlistedPairing` → `ApplyUnlistedPairingStep` (`UnlistedPairer`) | "It is this catalogue puzzle", in turns on `imports` |
| `ImportResultQuestions` | **The one way a result of a spreadsheet reaches the profile** - the questions and the writer, called by an "Add" and by a pairing alike |
| `UndoUnlistedPairing` | Undo of a pairing - the same worker, the other way |
| `RemoveUnlistedPuzzle`, `AnswerUnlistedSuggestion` | "Remove", "Not this one" |
| `AddUnlistedPuzzleToCatalogueController` (+ `UnlistedCatalogueProposalFormType`) | "Add to the catalogue": dispatches the add form's `AddPuzzle` and then `PairUnlistedPuzzle`, both unchanged |
| `OnlyAPuzzleController`, `NewOnlyAPuzzleController`, `OnlyAPuzzlePage`, `AddUnlistedPuzzle` | "Only a puzzle": one added by hand (below) |
| `UnlistedSolveController`, `DeleteUnlistedSolveController`, `AddUnlistedSolve`, `EditUnlistedSolve`, `DeleteUnlistedSolve` | A solve typed by hand on one ("A solve by hand") |
| `UnlistedPuzzlePictures` | THE way the private picture of one reaches its player |
| `ViewerUnlistedPuzzles` (Twig global `viewer_unlisted`) | Whether the menu shows "Unlisted puzzles" - remembered in the session |
| `SuggestUnlistedPuzzlePairings`, `myspeedpuzzling:pair-unlisted-puzzles` | The daily look at the grown catalogue |
| `UnlistedPuzzleMatcher` | The import's own pairing rules, asked for unlisted puzzles |
| `NotificationType::UnlistedPuzzlesFound` | "Some of your unlisted puzzles may be in the catalogue now" |

## The privacy rule, and what holds it

**Unlisted data lives in its own tables** (README D2). An unlisted puzzle is never a row of `puzzle`, an unlisted
result never a row of `puzzle_solving_time`, an owned / wish mark never a row of `collection_item` / `wish_list_item`.
So no reader that exists - 180 files read `puzzle`, 152 `puzzle_solving_time` - and none written later can show or
count one by accident: nothing has to remember a filter. The tables are tied to nothing of the catalogue either:
`paired_puzzle_id` / `suggested_puzzle_id` are plain ids, not foreign keys (a puzzle merged since is followed through
`puzzle_redirect` when the id is used).

What holds it:

- **`UnlistedDataCoverageTest`**: every file of `src/` whose code names the tables, their entities, their repository,
  their reader or one of the feature's services is listed with the reason it may (whose data it touches). No file of
  `src/Query` (but the one reader), `src/Api`, `src/Component`, `src/Twig` or `src/Results` may name them at all.
  Every statement of `GetUnlistedPuzzles` carries `player_id = :ownerPlayerId`; `UnlistedPuzzlePage` takes no player
  id - it resolves the signed-in player itself.
- **`UnlistedPuzzlesPagesTest`**: another player and a guest get **404** for every address (the same answer as for an
  unlisted puzzle that does not exist - a guest is not sent to the sign-in page, which would say "there is something
  here"); the owner's profile, statistics, library, collections and unsolved list, the catalogue's search and the
  feed show none of the names to another player or a guest.
- **`UnlistedPuzzlesTest`**: adding unlisted rows moves no count of `puzzle`, `puzzle_solving_time`,
  `collection_item`, `wish_list_item`; no XP award, no notification but the batch's own.
- The pages are `noindex` (meta + `X-Robots-Tag`) and `Cache-Control: private, no-store`. No player id is in any
  address. What a file wrote never stands in an address (the search is a POST).
- Logs name ids only - never a name or a value of the file.

**The one way out is pairing** - the player's own tap, through `ImportedResultWriter`. Nothing else turns an unlisted
result into a public one: not the daily look (it only suggests), not a later import, not an admin.

## The tables

```
unlisted_puzzle     id, player_id, puzzle_key, name, brand_text, pieces_count, eans jsonb, brand_codes jsonb,
                    picture_url (text only - never fetched), picture_path + picture_thumbnail_path (the player's own
                    private picture), created_at, created_by_import_id (null = added by hand),
                    paired_puzzle_id, paired_at, suggested_puzzle_id, suggested_at, refused_suggestion_puzzle_id,
                    match_checked_at                                        unique (player_id, puzzle_key)
unlisted_result     id, unlisted_puzzle_id, player_id, seconds_to_solve (null = solved, no time),
                    solved_on (`2024-03-09` / `2024-03` / `2024` - as the row has it), date_precision,
                    puzzling_type, people jsonb (names, without the player themself - people.md), first_attempt (as the file said), comment,
                    ("without the box" has no column: it is read from the row, data_import_row.parsed)
                    import_row_id (unique; null = typed by hand), source_key, row_number, created_at,
                    said_already_on_profile, counted_on_its_own ("these are two"),
                    pairing_id, converted_solving_time_id, converted_at, converted_created, made jsonb, kept_reason
unlisted_ownership  id, unlisted_puzzle_id, player_id, kind (owned | wish_list), comment, collection_label,
                    copies (1 unless an owned row said more), import_row_id, created_at, pairing_id, converted_item_id, converted_at, converted_created,
                    made jsonb, kept_reason                                 unique (unlisted_puzzle_id, kind)
unlisted_pairing    id, request_id (unique), player_id, unlisted_puzzle_id (SET NULL - the record outlives the
                    puzzle), unlisted_puzzle_key (copied), puzzle_id, state
                    (running | finished | undoing | undone), started_at, finished_at, undo_requested_at, undone_at,
                    last_activity_at, daily_limit_reached_at, results_added, results_already_yours, results_kept, items_added,
                    items_already_yours, results_taken_back, results_kept_by_undo
```

Also `data_import_row.result_made_at`: when the result a row names was **made** - by an "Add" or by a pairing - written
with the link (`DataImportRowRepository::linkSolvingTime()`). It is what the daily guard counts.

`comment` is the column the player mapped to "Public comment": it is public only once the result is a real one.
Notes and the values of the player's own fields are **not** copied here (below, "Left for later").

Account deletion: every table cascades with the player (foreign keys) - `DeletePlayerHandler` needs no step of its
own (tested). There is no list of a player's data for an export to add them to; the export sections are left for
later.

## Adding

A row is **ready** also when its puzzle is decided as `unlisted` (`DataImportRowRepository::sqlReadyRows()` - the one
definition) - dated or not: nothing public is made of it, and what the file says of the date is kept as it says
it (a day, a month, a year, nothing). The row goes through the same batch and turn machinery as any other
(`AddImportRows` → `ProcessImportBatch` → `ApplyImportRow`); in `ImportRowAdder::add()` it is handed to
`UnlistedRowWriter::write()` instead of being refused `unlisted_not_yet` (the code stays for batches made before).

- One unlisted puzzle per player and `puzzle_key`; a later row of the same key that says more (a barcode, a brand, a
  picture link) updates it, never doubles it.
- **Never twice**: a row makes one result (`import_row_id` is unique); the same data in another import (the same
  source key) is "already yours" (`earlier_import`) - whether it is an unlisted result or became a real one since;
  a result the unlisted puzzle already has with the same day, time and solo/pair/team is "already yours" too (unless
  the player said "these are two"); equal rows of a file are one result (`equal_row`); one owned and one wish mark
  per unlisted puzzle (`owned`); a wish for a puzzle that is owned or has a result is nothing to wish for.
- Refused, as for a catalogue row: a comment longer than a result (500) or a collection item (500) takes - said now,
  not when the puzzle is paired.
- The row is `added` with `made = {"unlisted": {puzzleId, puzzleCreated, resultId, ownershipId}}` - ids only. It names
  no result (`solving_time_id` null, `result_made` false).
- **Nothing is owed for an unlisted result**: no event is recorded and nothing is queued - no XP, no statistics, no
  achievements, no follower notification, no feed entry, no duplicate case, no time verification (the pre-check is
  skipped: `idsOfTimedReady()` / `timedRows()` leave unlisted rows out). The batch's one notification and e-mail count
  the row as added.
- **Undo** (`UndoImportRowHandler` → `UnlistedRowWriter::takeBack()`): the row's unlisted result and mark are
  removed, and the unlisted puzzle with them when nothing hangs on it any more and it is not paired; the row waits
  again. **Not when its puzzle was paired since and the result or the mark is a real one now**: the whole row stays
  `added` (`made.keptByUndo`, counted with the results "changed since") - the pairing's own Undo comes first.
- **The daily guard** (2,000 results a day, README Q4) is about what becomes **public**: rows kept as unlisted are
  not counted - not while they are queued, not once they are added - and an "Add" takes them whatever is left of the
  day. What counts is counted when it becomes public: see "The daily guard" below.

The screens (6b-2) say it: the review and the ready card have a line "Rows kept as unlisted puzzles: N - only you see
them", they are not among "what will be added to your profile", and the done page links to the list.

## Added by hand ("Only a puzzle")

Jan's pick 2026-12-29 (lab `ponly` a): a puzzle without a time and without a collection. Free for everybody.

- **The way in** is the first line behind the ⋯ beside "Add..." (`puzzle_add/_more_menu.html.twig`), above the other ways of
  adding (stopwatch, scan several, a spreadsheet, an event) - each with the icon and name it has where it lives. The add
  form itself, its handlers and scripts are untouched. "Unlisted puzzles" has the button "Add a puzzle".
- **First the search** (`/{_locale}/only-a-puzzle`): the import's own search, a POST answered 422 - what is typed may be the
  name of a private puzzle, so it never stands in an address; it goes on to the form in the session. A tap on a found
  puzzle opens its page, which has everything (time, collection, wish list). Ten are shown, the rest folds away, so that "add
  it as new" below them is near.
- **Back from a found puzzle, its offer or the form shows the same search again**, on the web and in the apps: the word, the list, the
  opened rest and the place. The page says the word in `data-kept-rows`, and only Back's own request hands it over, in the header
  `X-Kept-Rows` (`kept_rows.js`, `RequestedKeptRows::searchOf()`). A page opened anew starts empty.
- **Then "Who can see it?"** (`/{_locale}/only-a-puzzle/new`, `?who=me` for the rare one, anything else is Everybody).
  **"Everybody" stands first and is chosen** (Jan, 30 December): "Only me" is a rare case, so nobody else pays for it with a
  tap - only the button "Add a puzzle" on "Unlisted puzzles" opens it with "Only me". The line under the photo says who will see it. Two forms, only the chosen one is shown and sent;
  `only_a_puzzle_controller.js` takes the typed name, brand and pieces and the photo along to the other one.
  - **Only me** → `AddUnlistedPuzzle`: an `unlisted_puzzle` without an import, only the name is needed. No `AddPuzzle`, no
    brand is made. `puzzle_key` is unique per player: the same puzzle again leads to the one that is there (and gives it
    its picture when it had none). It takes the player's import lock like every other write here.
  - **Everybody** → the add form's `AddPuzzle`, unchanged: public at once, a moderator checks it. Just before it, the
    exact pairing rules look once more ("Is it one of these?") with the brand, pieces and barcode; sent again, it is added.
  - No daily limit; a limiter (`only_a_puzzle`, 120 an hour) stops a script.
- **"Offer a puzzle"** (the third line behind the same ⋯, for members): the same two pages with `?for=offer` and their own heading. A tap on a
  found puzzle opens the form of its offer (`sellswap_add`, unchanged); one that is not there is added for Everybody first and
  its offer comes right after, with a line that says the puzzle is in. Back leads to the search then, "Cancel" to the puzzle. Nothing asks who can see it, and `who=me` is not heard: a private puzzle cannot be offered.
- **Its picture**: one, optional, stored like the photos of a player's copy (`CopyPhotoStorage`, `private/copies/<player>/`,
  re-encoded without its metadata), shown through a presigned address (15 min) on pages answered `private, no-store`. The
  files go with the puzzle ("Remove") and with the account. `GetStoredFileReferences` knows both columns: without it the daily
  prune would delete every picture after a day.
- **A puzzle that holds no result**: "Match" and "Add to the puzzle database" work all the same - a matched one leaves the list,
  Undo brings it back. An import taken back never deletes a puzzle added by hand, or one that got a picture
  (`UnlistedPuzzle::staysWithoutItsImport()`).
- **"Add to the puzzle database" offers the picture as the photo of the box**, shown beside a tick that is never set for the player
  ("Use my picture as this photo - Everybody will see it then."). Only the tick makes it public, as a file of its own. Photo or
  tick, never both: picking one takes the other away (`photo_or_own_controller.js`); sent with both (no scripts), the form
  asks which one. The photo field is the shared drop area, a refused form gets its photo back (`FormPhotoStash`).
- **Matched**: the picture waits with the 30 days of the Undo, then `ForgetPicturesOfMatchedPuzzles` (daily, in
  `myspeedpuzzling:prune-copy-photos`) deletes it, unless something unlisted keeps the puzzle on the list.
- The data export holds neither the unlisted puzzles nor this picture, as it holds no photo of a copy (only their number).

### In a collection

A puzzle only its player sees can be put into one of their own collections by hand (`AddUnlistedPuzzle::$place`, asked for by the
add form, below). It is **a mark, never a `collection_item`**:
`unlisted_ownership` of the kind `in_collection`, `collection_id` (null = the main collection), no `import_row_id`.

- **One private puzzle is in one collection.** Saved again for another one it moves; `UnlistedPuzzleAdded::$movedFrom` names the
  one it left, so that the player is told and it does not seem to have vanished there.
- **The box on the collection's page** (`UnlistedPuzzlesInCollection`, `unlisted_puzzles/_in_collection.html.twig`): "Unlisted
  puzzles (4)", "Only you see them.", the latest two and "Show 2 more", which opens the rest right there (three are all shown; more than
  fifty have a link to the whole list, which does not say which collection one is in). Only the owner's own page has it, and only its first part.
  It is beside the list, never in it: not in the number, filters, ticks, `data.json`, rows, print, export or an API. No
  statement for a player without unlisted puzzles (`ViewerUnlistedPuzzles`); a page with a box answers `private, no-store`.
  `UnlistedInACollectionCanaryTest` asks as a guest, a stranger, a chosen person, a club's team and the owner.
- **An imported "I own it" is in no box**: it names no collection of the site.
- **A deleted collection takes the mark along, the puzzle stays on "Unlisted puzzles"** - the question before it says so where
  the collection holds one.
- **Matched**, it becomes an item of that collection with its comment; an Undo takes it out again unless the player moved it. A
  collection of puzzles that are not at home (a wish list, To do ...) takes no wish away and finishes no waiting item
  (`OwnedCollectionItem`). A collection that belongs to an organization by then gets nothing: the player's main one does.

### On the add form

"Add as a new puzzle" looks like putting one's own puzzle into one's own collection or results, while it goes into the public
puzzle database. So in every mode one quiet line under its name asks **"Who can see this puzzle?"**, "Everybody" chosen, "Only me"
beside it (`puzzle_add/_who_sees.html.twig`, `Services\AddFormWhoSees`, `who_sees_puzzle_controller.js`).

- **Everybody pays nothing for the rare case** (Jan): no star, no refusal without an answer, and no field appears, disappears or
  moves with the answer. The words of both answers share one place. The line under the photo says who will see it, in every mode.
- **Only the exact value `puzzle_for=me` is "Only me".** No answer, another one or a page from before = Everybody, as always. An
  existing puzzle has nothing to answer: the value sent along with it means nothing.
- **"Only me" never becomes public by itself.** It leaves `PuzzleAddController` before `AddPuzzle`, saved or refused (422,
  everything typed and the photo kept): with the time of a stopwatch, with the switch off, and when the same form was saved for
  everybody before (Back).
- **What it needs:** a name and a brand (the picker asks for the brand first). At pieces and photo "optional" stands for the star
  (`PuzzleAddFormType` option `only_for_me`). A brand from the list is kept as its name, none is ever made.
- **In Speed and Relax** it saves the puzzle with its solve (`AddFormWhoSees::saveSolved()`: `AddUnlistedPuzzle` put nowhere, then
  `AddUnlistedSolve`, "A solve by hand" below) and the puzzle's own page opens. Speed still needs a time, Relax has none. The people of
  the picker are kept as the names it showed, nobody is told. The same solve again, or a puzzle matched before, is refused on the
  form with words, and the second names the puzzle to choose: nothing typed is lost.
- **What a solve has no room for** (event, unboxed, team name, more photos, own fields, "didn't finish", "don't show this result
  yet") goes pale and `inert` like the artists. What was typed stays and is there again, unchanged, with
  "Everybody", also after a refused save. So it is sent along; it means nothing, and a mistake in it stops nothing
  (`leaveOutWhatHasNoRoom()`). The puzzle keeps its one picture, the photo of the box. While an existing puzzle is chosen nothing is pale.
- **The save form of a stopwatch** asks in "Puzzle to Collection" only: a stopwatch is finished with a puzzle of the database. In the
  other modes a notice stands in the question's place, with both ways out. A refused save says it there and nowhere else; the page
  opens at it (`AddFormWhoSeesState::$refused`, `autofocus`: without JavaScript too).
- **Under the barcode** it says that the puzzle can be found with it later: the daily look suggests the puzzle of the database that
  has the same barcode and pieces, its own page also offers one when the pieces are not known.
- **Artists, other names and the name's language** have no place on an unlisted puzzle: `inert` and pale, what was typed stays and
  is there again with "Everybody".
- Saved, the player is told its name and where it is, and where it was when it moved. The form sent again with another name (Back) adds
  a second puzzle, nothing is overwritten; the box then says once that the first one is still there, with a link: mostly it is the
  one with the typing mistake. One they matched before is put nowhere: its own page opens.
- Switch `ONLY_ME_IN_ADD_FORM` (`docs/features/feature_flags.md`). `AddFormWhoSeesTest`, `AddFormWhoSeesScriptTest`.

## A solve by hand

The player types a solve on a puzzle only they see: "Add a solve" on its page (`unlisted_puzzle_add_solve`), **with a time or
relaxed without one**. So a puzzle and its solve can be private or public, each with or without a time.

- **A small form of its own** (`UnlistedSolveFormType`, `unlisted_puzzles/solve.html.twig`), never the add-result form: time, day,
  who with, first try, comment - what an unlisted result holds. Event, unboxed, team name, photos, own fields, "didn't finish" and
  "don't show this result yet" have no room in it and do not stand there. Everything may stay empty; a new one starts with today.
- **Back loses nothing of a new one**: every field (time, day, who with, first try, comment) waits on the device for a day, until the
  solve is saved (`kept-words`). `fresh` tells the script what an untouched field holds (0, today): that is not kept, and only such a
  field is filled again. Time and day go together: the day is kept as it stands as soon as anything else is filled in
  (`withTheRest`), so a time typed before midnight does not come back beside the next day. Known limit: a date emptied on purpose
  is today again after Back.
- **The form says at once** that only they see the solve and that it counts nowhere until the puzzle is matched.
- **"Who with?" takes names, separated by commas.** They are guests: nobody is told, and a code typed there is only a name
  (`ImportRowAdder::people()` takes the `#` away), also after the match. Pair or team comes from how many they are.
- **What is written**: one `unlisted_result` without `import_row_id`, `source_key` `hand:<id>`, `date_precision` `day` or null.
  Under the player's import lock, never while a match or its Undo is at work, no new one on a matched puzzle. No event, no notification.
- **Twice is once**: the id travels in the form. The same day, time and number of people from another form is refused with words, since
  matching could make only one result of the two. Back and another solve in the same form is a new one, nothing is overwritten.
- **Edit and Delete stand at solves typed by hand only** (⋯). What a file said stays as the file said it, and a real result is
  changed on its own page. Anything else is a 404, like somebody else's.
- **Matched**, it goes the way of every unlisted result (`UnlistedPairer`, below) without a row: the same questions through the same
  code. Two solves of this puzzle on one day with different times are not asked about each other - the player typed both; a similar
  result that is on the profile is still asked about. **The same solve on the profile is that result**, whoever made it, a file's row
  too: it is joined, and an Undo only lets go of it. The result's `created_via` is `spreadsheet_import`, as for the others: its hour is
  not known, and it is no news for the feed. "My data" says "Typed in": no row of a file made it (`GetMyDataResults::SOURCE`).
- **Without a date it stays unlisted**, says so, and can get its date there; "Try to add the rest again" takes it then.
- An import's Undo leaves the puzzle when a typed solve is on it; "Remove" takes all of it. A file that says the same solve later is "already yours".

## The pages

Owner only, all 6 locales, mobile first, and everything works without JavaScript.

- **`/{_locale}/unlisted-puzzles`** (`unlisted_puzzles`): the list, 50 a page, the suggested ones first, then by
  name - name, brand as written, pieces, results, owned / wished; two sentences on top say what an unlisted puzzle
  is and what can be done with it; **each row that is not matched yet has the two actions** "Match" (its page, at
  `#match`) and "Add to the catalogue" (the form, in the site's modal) - and the plain line "Only you see these. They do
  not count in statistics, charts or rankings until you match them with a puzzle from the database." On the list: an unlisted
  puzzle that is not paired, or a paired one something unlisted is still left on. **Two statements** whatever the
  size (tested with 1 and with 61 puzzles).
- **`/{_locale}/unlisted-puzzles/{id}`** (`unlisted_puzzle`): what the file said, its results (time, day as the file
  has it, solo/pair/team, people, first try, unboxed, comment), its marks, the file it came from, its pairings with what came
  of them, and:
  - **"It is this catalogue puzzle"**: MySpeedPuzzling's suggestion (if any) with "Not this one"; "Is it one of
    these?" - what the import's exact rules find for the key, else the catalogue puzzles with a similar name
    (`UnlistedPuzzleMatcher::candidatesOf()`); and the import's own search (`GetImportPuzzleScreen::search()`), a POST
    answered 422 (`unlisted_puzzle_search`). Every one is the shared compact
    row with one button "It is this one" under it (`unlisted_puzzles/_it_is_this_one.html.twig`).
  - **"Remove"** - two steps, like the import's "Take back": a link to `/{_locale}/unlisted-puzzles/{id}/remove`,
    which says what would go for good (so many unlisted results, so many marks; what is a real result by now
    stays), then a POST with its CSRF token. The puzzle goes with its unlisted results and marks; nothing on the
    profile is touched; reading the same file again does not bring it back (its rows keep saying "added").
  - **"Add to the catalogue"** - a link to the form's own page (below).

## Where it is linked from

"Where does 'Keep just for me' go?" (the first tester, 2026-11): Imports home, the done page of an "Add", My data
and the notification - and since then also

- **the import's overview** (`data_import/detail.html.twig` includes `unlisted_puzzles/_import_link.html.twig`): one
  line when this import will keep rows as unlisted (`add.unlisted > 0`) or the player has unlisted puzzles;
- **the public guide** (`#unlisted`): where they are found later and what can be done there - the words for
  everybody, the link only for a signed-in reader (a guest gets 404 on the page);
- **the user menu**, only for a player who has at least one (`viewer_unlisted.hasAny`).

The menu is on every page and nearly nobody has unlisted puzzles, so `ViewerUnlistedPuzzles` remembers the answer
in the player's session, like `ViewerResultFields`: "none" for 2 minutes, "some" for 10 - one small statement
(`GetUnlistedPuzzles::has()`) per 2 minutes of use for a player without any, never one per page; the pinned page
budgets count a second request and did not move. The list page tells the service what it just read
(`remember()`), so the item is right there at once. **A remembered "none" is not believed on the import's own pages
and on the unlisted pages** (routes `data_import…` / `unlisted_…`; one statement there for a player without any):
the worker that makes the first unlisted puzzle has no session to tell, and the overview of the import that made
them shows the line - and the menu the item - at once. "Has some" also means a match young enough to be taken back.

**Matched ones stay reachable**: a puzzle everything of which was matched leaves the list, but its page holds the
match's Undo for 30 days - so the list ends with a folded "Matched in the last 30 days (N)" with a link to each
(read by the summary's own statement: the list still costs two).

**The import's Undo and a matched puzzle**: the page that asks first names the rows kept just for the player and
says that what was matched since stays; on the Undo's page such a row carries no "Remove it too" (it could do
nothing) but the reason and a link to the unlisted puzzle, where the match's Undo is
(`GetImportAddScreen::keptJustForYouOfRows()` - the row's own record, never the unlisted tables).

## On the import's own screens

Rows kept just for the player are something the import added, although nothing of them is on the profile:

- **Imports home**: `GetImportAddScreen::addedByImports()` counts them (`keptJustForYou` - added rows whose record
  says `unlisted` and that made nothing on the profile), and the card names them ("3 rows are kept just for you.",
  next to what was added to the profile when there is both) and leads to what was added, where the Undo is - never
  "Nothing of it is on your profile now" with only "Open".
- **The page after an "Add"** that only kept rows is headed "Kept just for you" and says "N rows are kept just for
  you - nothing went onto your public profile" with the link to the list - never "Nothing new was added".
- **The page of an Undo** lists "Kept just for you, removed: N" (`data_import_undo.kept_rows_removed`, counted by
  `UndoImportRowHandler` - an undone row keeps no record of what it was), and leaves "Results removed 0" out
  beside it.

## Add to the catalogue

`/{_locale}/unlisted-puzzles/{id}/add-to-catalogue` (`unlisted_puzzle_add_to_catalogue`, GET + POST, owner only -
404 for anybody else and for a guest). For an unlisted puzzle that is not matched and has nothing at work
(`can_choose`); otherwise it redirects to the puzzle's page.

**One source of truth for "a player proposes a new puzzle": the add form's own message.** The controller dispatches
`AddPuzzle` unchanged - as the scanner's quick-add does - and then `PairUnlistedPuzzle` unchanged. Nothing of the
add-result form (controllers, form types, messages, handlers) is touched, and there is no schema change.

- **The form** (`UnlistedCatalogueProposalFormType`, plain inputs, no JavaScript): name, brand, pieces (10 - 99,999,
  the add form's range), **a photo of the box - required, `PuzzleBoxPhoto`, the rule of every place a new puzzle is
  made**, and optionally a barcode and a brand code by the catalogue's one rule for codes (`EanList`,
  `BrandCodeList`). Filled from what the file said: the brand as **the catalogue's own name of it** when the file's
  brand is one of ours (`UnlistedPuzzleMatcher` → it is that brand), else as written; of the file's barcodes only
  those the catalogue would take.
- **Before anything is created** the form shows the catalogue puzzles it may already be - MySpeedPuzzling's
  suggestion and what `UnlistedPuzzleMatcher::candidatesOf()` finds (the import's exact rules, else the same brand
  and pieces with a similar name; never a hidden or secret puzzle) - each with a button "It is this one" that is the
  unlisted page's own matching (`unlisted_puzzle_pair`).
- **The brand** goes through `ManufacturerResolver` inside `AddPuzzleHandler`: a typed name that is a brand we have
  (ignoring case and spacing, approved or not) is that brand; only otherwise a new, unapproved brand - exactly what
  the add form allows.
- **The puzzle** is `approved = false`, added by the player, with the photo stored by `AddPuzzleHandler` - in the
  moderators' approvals queue like any puzzle a player adds, with everything that follows from there.
- **The results and marks move by the pairing** "It is this one" starts: the same worker, the same questions
  (`ImportResultQuestions`), the same daily guard, the same record (`unlisted_pairing`) and **the same Undo, 30
  days**. `GetImportPuzzleCandidates::choosable()` lets a player choose a puzzle waiting for approval that they
  added themselves. An Undo makes the results unlisted again; the catalogue puzzle stays in the queue, like any
  puzzle a player added. **The import's own Undo** behaves as after any pairing: rows whose results are real ones
  now stay `added` until the pairing is undone (tested).
- **What becomes public**: results on a puzzle waiting for approval are ordinary results - on the profile, counted
  like any other; the puzzle itself is out of the catalogue's search and lists until approved. The form says so in
  one sentence before anything is sent.
- **Never twice**: the form carries `new_puzzle_id` and `request_id`; sent again `AddPuzzle` creates nothing and the
  pairing answers the same - the answer is the same success.
- **No puzzle without its match**: the two messages are two transactions, so everything that would refuse the match
  is asked **before** `AddPuzzle` - a match at work (`can_choose`), the safety switch, the rate limit of "Add"
  (looked at with `consume(0)`, never used up twice: `PairUnlistedPuzzleHandler` takes the one token). Should the
  match be refused all the same, the form says "The puzzle is in the catalogue; we could not move your results yet -
  try again in a minute", the controller remembers that puzzle for this unlisted puzzle in the session, and the
  form leads with it.
- **The player's own puzzle leads** (`catalogueProposal()`'s `own_puzzle`): a catalogue puzzle they added that still
  waits for approval and that is this unlisted puzzle's - the one of a match they took back (the pairing's record),
  the remembered one, or one of theirs with exactly this name and pieces - is shown first with "It is this one"
  (no photo, no second puzzle), the form folded under it. The form then carries **that puzzle's id**: sent, it
  corrects that puzzle (`AddPuzzleHandler`, while nothing uses it) and matches onto it - Undo and "Add to the
  catalogue" again never makes a duplicate (tested).
- A tampered `new_puzzle_id`: somebody else's puzzle gets a fresh id before anything is dispatched; one the handler
  refuses (`PuzzleIdTaken` - a secret puzzle of the player's own) is a refused form with a fresh id, logged at
  `info`.
- **A list that went stale**: asked for inside the modal for a puzzle that is matched or at work by now, the answer
  is a small frame body with one sentence and a link to the puzzle's page (a redirect would empty the frame); as a
  page it redirects.
- **The photo** is a plain file input: the add form's background upload could not be reused without changing it
  (`submit_prevention_controller.js` is built around that form's markup, and "a photo that can not be left out" is
  its field name `puzzlePhoto`). So the size is smaller here - `UnlistedCatalogueProposalFormType::MAX_PHOTO_BYTES`
  (20 MB; the add form's 60 MB assumes its shrinking) - and a request above PHP's `post_max_size`, which arrives
  without any field, is answered with the form and "The photo is too large", not with the token check's 403.
- **The day's ten used up**: the message stands **instead of the form** (modal and page), with "Match" still
  offered - never a form that is refused after it was filled.
- **Limits**: at most `UnlistedPuzzlePage::MAX_CATALOGUE_ADDITIONS_PER_DAY` (10) new puzzles per player in 24 hours,
  counted over every way a player adds a puzzle (`CountPuzzlesAddedByPlayer` - there was no limiter for added
  puzzles to reuse; the add form itself is not limited by it); nothing is created while the import's safety switch
  is on (pairing would refuse afterwards); the pairing's own rate limit (`data_import_add`) applies.
- **In place**: opened from the list the form is the site's modal (`Turbo-Frame: modal-frame`; every form in it
  names its action). Its buttons stand in the window's foot, always in view (`_add_to_catalogue_end.html.twig`; hidden
  while the form is folded away under the puzzle the player added before). It is as high as its content; with that fold it is
  tall from the start on a phone (`data-modal-sheet`), so the tapped line stays under the finger. A success asked for as a Turbo Stream closes the modal and replaces the row
  (`#unlisted-puzzle-{id}`) with "Added to the catalogue - waiting for approval" and a link to the puzzle. Without
  JavaScript, and from the puzzle's own page, the same address is a page of its own that redirects to the unlisted
  puzzle's page. A refused form is a 422 both ways (the photo has to be picked again - a plain file input).
- A failed store of the photo (`AddPuzzleHandler` throws) is caught: nothing was created, the form says "try
  again", the exception is logged as an error.

## Pairing ("It is this catalogue puzzle")

1. **`PairUnlistedPuzzle`** (request id, unlisted puzzle, player, catalogue puzzle) - serialized with the player's
   "Add"s, one transaction, every check before anything is written: the unlisted puzzle is the player's (else "not
   found") → the same request id answers the same pairing → the import's safety switch (`paused`) → no pairing or
   Undo of it at work (all read under the player's import lock, below) → **the catalogue puzzle is one the player
   may choose**
   (`GetImportPuzzleCandidates::choosable()`: never hidden or secret, never waiting for approval unless they added
   it - whatever the form sent) → it was not paired with another catalogue puzzle whose results are still there →
   the rate limit of "Add" (`data_import_add`) → something unlisted is left. Then the pairing is recorded, the
   unlisted results and marks are handed to it, the puzzle is marked paired and **the player's remembered decision
   for the key says this catalogue puzzle** (their next file pairs directly). Nothing is converted in the request.
2. **`ProcessUnlistedPairing`** on `imports`, outside a transaction, at most 50 subjects or 8 seconds a turn, then it
   queues itself again. Each result and each mark is one `ApplyUnlistedPairingStep` - its own transaction, under the
   player's import lock (`ImportWriteLock`), the results first. Everything is driven by the subjects' state, so a
   second delivery or a restart converts nothing twice. A step that throws is rolled back and its subject marked
   (`error`); the pairing goes on. The safety switch is asked before every step of a pairing; the sweeper
   (`myspeedpuzzling:continue-import-batches`) queues a pairing that stands still again.
3. **A result** (`UnlistedPairer::convertResult()`):
   - the catalogue puzzle may still be chosen and written to (`puzzle_not_available`, `puzzle_not_revealed`) - **a
     puzzle merged between the tap and the step is its survivor** (`puzzle_redirect`);
   - **a result that knows only its month or year becomes a result of that precision** (6c, `date-precision.md`:
     the first day of the period + `finished_at_precision`); only a result **without any date** stays unlisted
     (`needs_exact_day` - the code kept its name). The results that know their day are converted first, so "Sept
     2021" is the result its day of the same file made, never a second one - what an "Add" does by adding the finer
     row first;
   - then **`ImportResultQuestions::ask()` - the very method an "Add" calls for a row** (`ImportRowAdder::resultOf()`),
     not a copy of it, with what the unlisted result kept of its row: the row's own result or the same data from
     another import exists → it is that result; the player has exactly this result on the profile, not spoken for →
     it is that one, and the row speaks for it from now on; people that do not fit the kind
     (`people_do_not_fit_type`); somebody else's pair/team result of that day and time (`somebody_elses_result`); a
     similar result on the profile (`similar_result_exists`); a time the time verification finds unusual
     (`unusual_time`); the file says the result is on MySpeedPuzzling and none was found
     (`said_already_on_profile`); then `ImportedResultWriter::write()` - guests only, the first-try assessment, the
     too-fast and too-long limits, the wish list's "remove when solved", `created_via = spreadsheet_import` - and
     with it "these are two" told to the duplicate job (`ResultDuplicatePrevention` `saved_anyway`) for a result the
     player counted on its own. **A refusal keeps the result unlisted, with the reason shown.** Nothing is waved
     through on the unlisted page - whatever would be a question to the player publishes nothing.
   `ImportResultQuestionsParityTest` runs the same cases through an "Add" and through a pairing and compares what
   came of them.
4. **A mark** (`convertOwnership()`): owned → an item of the system collection with the row's comment and number of
   copies (`unlisted_ownership.copies`, from a Copies column - since 2026-12-07) unless one is there (never touched),
   honouring the wish list's "remove when added to my collection" (written down for Undo); wish → a wish list item
   unless the puzzle is on the list, owned or solved.
5. **The end** (`finish()`): what is owed for the results the pairing made - `ImportedResultsFollowUp`, as a batch
   owes it (the puzzle's statistics, `AwardXpForSolvingTime` per result on `imports`, achievements once, the
   prediction backfill) - and the pairing's numbers. No notification: the player pressed the button and the page
   says what came of it.

### The lock

"It is this catalogue puzzle", its Undo, "Remove", every step of the worker and every row of an "Add" take **the
player's import lock** (`ImportWriteLock`, until their transaction ends) before they read anything: a "Remove" in
one tab and a pairing in another take turns, each sees what the other committed, and neither ends in a foreign-key
error.

### The daily guard

What a pairing makes public counts like what an "Add" makes public: at most
`DataImportLimits::MAX_RESULTS_ADDED_PER_DAY` results a day and player (UTC).
`DataImportRowRepository::countResultsAddedOrQueuedSince()` counts the rows whose result was **made** today
(`data_import_daily_count`, raised when the result is made - whenever the row itself was added) or is queued for
the profile; **a result that was undone since still counts** (stage 6d: the count is what was made that day, so
making public and taking back can not churn - people.md "Limits"), a row kept as unlisted never. Before a pairing converts a result it asks, under the lock, what is left
of the day: nothing left → the result is left as it is (no reason on it), the pairing is marked
(`daily_limit_reached_at`) and **stays at work** - the page says "Today's limit … is reached. The rest is added
tomorrow, by itself" - and the sweeper (`myspeedpuzzling:continue-import-batches`, every 5 minutes) goes on with it
once the day has turned. Marks are not held: only results use the day up.

A paired puzzle with something still unlisted on it stays on the list ("Still unlisted here: N", each with its
reason) and offers "Try to add the rest again" - a new pairing with the same catalogue puzzle. Rows a later "Add"
keeps as unlisted for the same key hang on the same unlisted puzzle and wait there the same way.

### Undo of a pairing

`UndoUnlistedPairing` - the player's own, a finished pairing not older than 30 days (`UnlistedPairing::UNDO_DAYS`),
never held by the safety switch. Its button asks first and says how many results and puzzles the pairing added. The same
worker, the other way, exactly what the pairing recorded:

- a result it made is deleted through `PuzzleSolvingTimeRepository::delete(…, ImportUndo)` (graveyard, tombstones,
  statistics by the delete's event, `CompensateXpForDeletedSolve`, achievements) - **unless it was changed since**
  (time, day, people, puzzle - a merge is not a change): then it stays on the profile and is counted
  (`edited_since`);
- a result that was the player's already is only let go of;
- the collection / wish list item it created is removed (kept when moved to another collection since), a wish list
  item it removed comes back;
- the results and marks are unlisted again; when nothing of the puzzle is real any more it is unpaired and the
  remembered decision says "unlisted" again;
- **the catalogue puzzle is "not this puzzle" for the daily look** (`refused_suggestion_puzzle_id`): it is not
  suggested - and the player not told - again. Pairing by hand stays open.

The pairing's record stays for good (who, when, which catalogue puzzle, what came of it, when it was taken back) -
**also when the unlisted puzzle is removed afterwards**: `unlisted_pairing.unlisted_puzzle_id` is set to null by the
database, the puzzle's key is copied on the record, and the results that were public for a while are whole in
`solving_time_graveyard`. It goes with the player's account only.
After 30 days the results are ordinary results the player deletes like any other.

## When the catalogue grows

`myspeedpuzzling:pair-unlisted-puzzles` (daily; `--limit`, default 5,000 puzzles a run) dispatches
`SuggestUnlistedPuzzlePairings`: for the unlisted puzzles that are not paired - the longest not asked first, each at
most once in 20 hours - the import's **exact** rules are asked again (`UnlistedPuzzleMatcher::exact()`, a player's
puzzles in one lookup; the player's results on the profile are not looked at). Only "found" - one catalogue puzzle
by a rule strong enough to be ticked for a player - counts, and even that **converts nothing**: pairing makes
results public, and that takes the player's tap. The unlisted puzzle is marked "We think it is this catalogue
puzzle" and its player is told **once per run**, in the app, whatever the number (`UnlistedPuzzlesFound`, no target,
no e-mail); the same suggestion is never told twice. "Not this one" - here, or "not this puzzle" on a pairing screen
of an import - is never suggested again.

Cron (lily): `17 5 * * * … php bin/console myspeedpuzzling:pair-unlisted-puzzles`.

## Where the README / plan and the code disagree

| README / plan | Built | Why |
|---|---|---|
| Tables `unlisted_solving_time`, `unlisted_collection_item` | `unlisted_result`, `unlisted_ownership` | The stage's brief names them; an owned / wish mark is not a collection item (no collection, no custom values) |
| `unlisted_puzzle.manufacturer_id`, `resolved_puzzle_id` as a foreign key the merge handler moves (`PuzzleMergeForeignKeyCoverageTest`) | Brand as text only; `paired_puzzle_id` / `suggested_puzzle_id` plain ids, followed through `puzzle_redirect` | The tables are tied to nothing of the catalogue; `ApprovePuzzleMergeRequestHandler` is not touched |
| "No picture" | `picture_url` kept as text | The brief; never fetched |
| `custom_values` on the unlisted tables | Not stored | Left for later - see below |
| A pairing is "one batch in the log" (`data_change_batch`) | `unlisted_pairing` + what it made on the results and marks themselves | 6b-1 built no change log; Undo is exact and bounded by the subject, as for rows |
| One locked message that moves everything | The request records, the worker converts in turns | The brief; no message works longer than a few seconds |
| Pairing "moves" results - a question (similar result, unusual time) is asked | The same questions by the same code (`ImportResultQuestions`); such a result stays unlisted with the reason; nothing is waved through | A choice that affects what becomes public publishes less; the answers need a screen |
| Undo of a pairing: no limit named | 30 days, the player's own | The brief |
| A weekly job `match-unlisted-puzzles` that tells "3 of your unlisted puzzles are in the catalogue now" | Daily `pair-unlisted-puzzles`; the notification names no number | The brief; a number would need a target column in the notifications' UNION - the list page says it |
| A 404 for somebody else, a sign-in redirect for a guest (as the import's pages) | 404 for both | The brief |
| Owner-only blocks on the profile's results and the collection pages, the banner line (`HintType::UnlistedPuzzles`), the totals line, export sections, "These are the same", "Fine as it is", edit | Not built | Left for later |
| "Add to the catalogue" as a proposal of its own | The add form's `AddPuzzle` + the unlisted page's pairing, both unchanged | One source of truth for a player's new puzzle; the move, its questions and its Undo already exist |
| `UnlistedPuzzleCoverageTest`, `UnlistedPuzzleCanaryTest` | `UnlistedDataCoverageTest`; the canary is part of `UnlistedPuzzlesPagesTest` | One guard file per the brief |

## Left for later

- Pictures fetched from the file's links; changing a result that a file said; "Only me" in Speed and Relax of the add form and
  the stopwatch on a private puzzle (`docs/TODO.md`);
  changing the picture or the name of one added by hand; joining two spellings ("These are the same"); "Fine as it is"; the
  owner-only blocks on the profile and the collection pages, the banner line and the totals line.
- An undated result **of a file** can not be given a date on the unlisted page: it stays unlisted when its puzzle is paired
  (one typed by hand can).
- **Answers to the pairing's questions**: a result kept for `similar_result_exists`, `somebody_elses_result`,
  `unusual_time`, `first_try_taken` has no "add it anyway" on the unlisted page yet.
- **The player's own fields and notes** of an unlisted row are not stored with the unlisted result and are not
  written when it is paired (they are still on the import's row while its content is kept). Its number of copies
  is kept (`unlisted_ownership.copies`, 2026-12-07).
- **Export**: no sections `unlisted_puzzles` / `unlisted_results` / `unlisted_collection_items` in the library export.
- **Admins**: no page for pairings and no admin Undo; a pairing is on `unlisted_pairing`, what it made by
  `unlisted_result.pairing_id` / `converted_solving_time_id`, a deleted result whole in `solving_time_graveyard`.
- A pairing that waits for tomorrow can not be undone or removed before it is through.
- After an Undo of a pairing only the remembered decision goes back to "unlisted"; a `data_import_puzzle` of an
  import that was decided as the catalogue puzzle through that remembered decision keeps its decision.
- The import's "what this import added" list shows a row kept as unlisted without a badge of its own.
- **Add to the catalogue**: no adding of several at once; the photo is a plain file input (no background upload, no
  shrinking in the browser as on the add form - a big photo on a slow connection holds a request); a 422 loses the
  picked photo; other names / languages of the box are not asked.
- Progress of a pairing is a "Refresh the page" button, not the live line of an "Add".
- The cron row for `myspeedpuzzling:pair-unlisted-puzzles` on lily.

## The tests

Added by hand: `tests/MessageHandler/DataImport/AddUnlistedPuzzleHandlerTest`, `tests/Controller/OnlyAPuzzle/OnlyAPuzzlePagesTest`.

A solve by hand: `tests/MessageHandler/DataImport/UnlistedSolveByHandTest`, `tests/Controller/Unlisted/UnlistedSolvePagesTest`, the third way in
`ImportResultQuestionsParityTest`, `tests/Services/Sentry/UnlistedSolveSentryTest`.

`tests/MessageHandler/DataImport/UnlistedPuzzlesTest` (adding: results with and without a time, a pair, a month-only
day, owned, wish, both - the unlisted tables only; the same data again and equal rows; Undo; pairing: new results
once, the result the player had, a similar one and an undated one kept, month and year results paired with their precision, the mark, the remembered decision, a
resent request, the rest again, the import's Undo after a pairing, Undo of the pairing; a result changed since; who
may pair and with what; paused; Remove; the daily look; the daily guard and "the rest tomorrow"; a puzzle merged
between the tap and the step; the lock of pairing, Undo and Remove; an undone pairing is not suggested again and its
record outlives the puzzle; account deletion), `tests/Services/DataImport/ImportResultQuestionsParityTest` (the
same cases through an "Add" and through a pairing), `tests/Controller/Unlisted/
UnlistedPuzzlesPagesTest` (owner only, the canary, the list's statements, the flow from the page, every language),
`tests/UnlistedDataCoverageTest`, `tests/Controller/Unlisted/AddUnlistedPuzzleToCatalogueTest` (the two actions on
a row, the form filled from the file, the photo required, 422 / 403, the modal's Turbo Stream and the page's
redirect, the puzzle waiting for approval in the queue with the right brand, a new brand, the moved results, the
form sent again, the likely catalogue puzzle → matching, the daily ten, the safety switch, the import's Undo
afterwards, owner only, the menu / overview / guide links and their cost, every language).
