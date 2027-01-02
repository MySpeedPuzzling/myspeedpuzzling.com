# Multi-box: one box, several puzzles

Status: approved by Jan 2026-12-22 (design page: https://claude.ai/artifact/7khYfHLN5ZaTEAWfDFrVi4, private).
Built in parts; "As built" below says which exist.

A box in a shop can hold several puzzles: Ravensburger "Happy Days No6" is 4 x 500 pieces under one barcode, an advent
calendar 24 small ones. **A box of a few is the usual case, the calendar the rare one** - design for the small box first.
Each puzzle is solved and timed on its own, so each is a catalogue entry of its own; the box says they belong together.
Background and the merge that started it: `docs/features/wasgij-and-multipacks.md`. Wasgij is a separate topic.

## Decided (Jan, 2026-12-22)

1. The picture of the box lives on the box, never on its puzzles.
2. A moderator makes a box official, one tap per group. Players suggest.
3. One Multiscan scan adds the whole box; the player unticks what is missing.
4. A collection shows a complete box as one card with all its pictures.
5. The add form mentions a box only when something points to one.
6. Players read "box": "4 puzzles in this box", never "multi-box".

## Rules

- **A box is confirmed, never inferred from a barcode.** Production, 2026-12-22: 988 barcodes sit on more than one puzzle,
  and one brand prints a single code on 44 separate boxes.
- **"Separate boxes, same barcode" is an answer about a group of puzzles, not about the barcode** - another puzzle with
  the code is still undecided. A box confirmed later wins over the older answer; undoing the box brings the answer back.
- Two puzzles of one box with **different labels** ("Day 7", "Day 8") are never a duplicate; the **same label** twice
  probably is one.
- A puzzle can be in several boxes. A puzzle sold alone has no row anywhere, and the `puzzle` table has no new column.
- "All of them as one picture" (`whole_as_one`) is an entry of its own: never counted, never added together with the box.
- A collection holds puzzles, never a box.
- Undoing a box deletes the box only.

## Data

| Table | What |
|---|---|
| `puzzle_box` | name, its language and the other names ("part 7"), `ean` (`EanList`, only codes printed on the box), `puzzles_count` (how many are inside, may be more than we know), who confirmed it and when |
| `puzzle_box_item` | box, puzzle, position, `label`, `whole_as_one`; one row per box and puzzle |
| `puzzle_box_separation` + `_item` | the answer "separate boxes" and the puzzles it is about |
| `puzzle_box_suggestion` + `_voice` | a card for the moderators: the puzzles (JSON list, read through merges like a merge request), its answer, and who or what said so |
| `puzzle_box_change_request` | "Suggest a change" of a box ("part 8"): the names, the number, puzzles that belong in or do not, what the names and the number were, the answer and what went in |

The brand and brand code are not on the box - they are its puzzles', and a merged brand would leave a copy stale.
Every change goes into `puzzle_moderation_decision` with the whole box in `details` (`box_confirmed`, `box_edited`,
`box_split`, `box_deleted`, `boxes_separate`, `box_change_declined`). Karma counts it like the same work on a puzzle, for whoever suggested the box
first too (since 2026-12-28, `docs/features/karma.md` "Boxes").

## As built: part 1, boxes exist (2026-12-22)

- **Messages** `CreatePuzzleBox`, `EditPuzzleBox`, `SplitPuzzleBox`, `DeletePuzzleBox`, `ConfirmSeparatePuzzleBoxes`, all under
  one lock (`PuzzleBoxLock`) with the puzzles' rows locked against a merge (`PuzzleBoxContents::lockedPuzzles()`). The rules of
  a box are in `PuzzleBoxContents`; a refusal is `InvalidPuzzleBox` with the reason for the moderator. Without codes given,
  a new box takes those at least two of its puzzles share.
- **Merges**: a place moves to the surviving puzzle. When both puzzles are in the same box, the merged one's place is given up
  and written whole into the audit (`migrated.puzzleBoxItems.givenUp`), so "Revert merge" brings it back with its label and
  position (and its row id, so two merges in a row revert cleanly). The same for the "separate boxes" answers.
- **On the puzzle page**: `GetPuzzleBoxes::ofPuzzle()` (one statement for every puzzle, 0.01 ms without a box on 60,000
  puzzles) → `puzzle/_box_strip.html.twig` under the action buttons, `_puzzle-box.scss`.
  - Up to 6 puzzles are pictures, more are numbers (from the label, for bags its letter, else the place in the box). A green tick (number:
    green tile) = you solved it. A box of numbers says "23 puzzles", not "5 of 23" - a day nobody added yet shifts the
    count against the labels.
  - **Secret and unapproved puzzles are not shown and not counted** - "1 of 2" even when four are inside. A puzzle whose
    picture is still hidden is out as well, and shows no box itself: the box would tell what it is.
  - A tap replaces the page (`data-turbo-action="replace"`), so Back leads to where the player came from. The pictures are
    CSS backgrounds: the page's own picture stays the only one for search engines.
- Tests: `PuzzleBoxHandlersTest`, `PuzzleBoxStripTest`, `RevertPuzzleMergeRequestHandlerTest`, `PuzzleDetailQueryBudgetTest`.
  `PuzzleBoxSeeding` makes boxes for tests - never put one into the shared fixtures.

## As built: part 2, linking and moderators (2026-12-22)

- **One card per box** (`PuzzleBoxSuggestions`): what shares a puzzle with a waiting card joins it, two cards that turn out to
  be one box become one. Voices count people once. Nothing a moderator answered comes back: a player who suggests it again
  reads the answer (`PuzzleBoxAlreadyKnown`), the nightly job skips it; a new puzzle with the barcode is a new question.
- **Nightly job** `myspeedpuzzling:detect-puzzle-boxes` (`GetPuzzleBoxCandidates`, 0.27 s on production): puzzles of one brand
  with one barcode where a name ("2 of 4", "Day 7", "4-in-1") or the text on the box photo says there are more, or where
  every one of them has another barcode that none of the others has - sold alone and in the box, as the four of "Happy Days No6" (production
  2026-12-23: 21 barcodes, about a dozen boxes, nearly all Ravensburger 2 x 500). A shared barcode alone is no reason - about
  900 of those are separate boxes. It also closes cards with fewer than two puzzles left.
- **The card says only what holds now** (`PuzzleBoxEvidence`, 2026-12-29): the source of a card is stored, but barcodes, names and
  pictures change and cards are joined. So "Each has a barcode of its own", "The names say" and "The photo of the box says" are
  checked against the card's puzzles as they are; who suggested it and "Left out of another box" are history and stay.
- **The card is prepared** (`PuzzleBoxDrafter`): name, order, labels, how many are inside, which one is "all as one". It knows
  the bags of a big puzzle too ("Bag C", "Section A", "(bag B)", capitals A to J): I is the ninth where the others are letters
  and the first where they are I, II, III. When a
  puzzle of it is in a box already, the card adds the others to that box. Two or more pictures left out become a card of
  their own.
- **Players**: "Same box", third tab of "Suggest changes" - a lazy Turbo frame of its own (`SameBoxController`), so opening the
  modal costs nothing more. Puzzles with the same barcode first, then search or scan. Also reachable while other proposals
  lock the form. A moderator goes on to the card; its form targets `_top`.
- **What waits is said** (2026-12-29, `GetPuzzleBoxSuggestions::waitingWith()`): while a card with the puzzle waits, whoever or
  whatever suggested it, "Already suggested. A moderator will check it." stands instead of the help text (never who said it).
  The card's puzzles come first with the label "Suggested" and nothing to tick, so they do not count as picked; what is
  missing can be added and joins the card. With nothing ticked a player sends "It's the same in my box": the card's puzzles
  as their voice (the form's `shown[]`), so a card of the nightly job still moves up. Whoever said it reads "also by you" and
  has no button until something is ticked. A moderator who adds nothing goes on to the card. A card with a
  secret puzzle is not mentioned, a puzzle hidden until later (its picture alone too) is left out, and its own page says
  nothing. The add form and the scanner's tray do not look at waiting cards: their questions also save something else.
- **Report a duplicate**: only when both share a barcode, "Is it the same picture?" is asked with both puzzles beside each other
  (`puzzle/_two_puzzles`). "No" opens
  "Same box" with the other one ticked. The server asks, no script.
- **Moderators**: key menu → Boxes (list, card, next card after an answer; Not sure, presence and the queue number like the
  other queues). "The same puzzle twice" opens the merge review. The box editor (`/admin/puzzle-boxes/box/{id}`) saves, splits
  and undoes; it is reached from a puzzle's "Same box" tab.
- **Other reviews**: "Same box, different puzzles" on a new puzzle's look-alikes and on a merge request - it leads to the card and
  back, and closes the merge request with a friendly reason. A merge request for puzzles of one box carries a warning. A
  change request with a box's barcode names the box.
- **Told apart = no duplicate** (`GetPuzzleBoxAnswers`): puzzles of one box or of separate boxes are neither "very likely the same
  puzzle", nor "Same EAN exists", nor a catalogue signal. Names with different numbers ("Day 7", "Day 8") are told apart
  before anybody answers; two "Day 7" are not.
- A puzzle's history shows every box decision about it.
- **An answer is only about what the moderator saw**: the forms send every puzzle they showed; one that came meanwhile (on the
  card or in the box), or a box made meanwhile, shows the card again instead (`PuzzleBoxChangedMeanwhile`).
- **A merge request is closed only when the answer covers all of its puzzles** (`MergeRequestAnsweredByBox`, in the same
  transaction). "The same puzzle twice" goes to a waiting request that names the puzzles before it makes a new one.
- A moderator may ask again about what was answered - the way to correct a wrong "Separate boxes". A player may not, also after
  the box was undone; the catalogue's moderators decide that.
- **What whoever suggested it hears** (`PuzzleBoxSuggestions::tellWhoSuggested()`, `BoxSuggestionNews`, 2026-12-30), bell and push:
  everybody with a voice on the card, once, except the moderator who answers. For answers from then on only.
  - One box: approved, with the box as it is when the line is read. When the box does not hold every puzzle of the card: "approved with
    changes" and "Some of the puzzles come in this box, not all of them" - a voice does not say which puzzles it meant, and two cards
    may have been joined, so the words are about the box, never about "your puzzles". Whoever suggested puzzles that were left out is
    not a voice on the card of the left out ones, so its answer does not reach them.
  - Separate boxes and the same puzzle twice: a thank you and what was found, never "declined" - it was a question, and a good one.
    Nothing while a card with more puzzles still waits for the merge.
  - Whoever also reported the puzzles as duplicates hears one answer: that of the report, closed by the same tap or decided with
    the merge.
  - A card the nightly job closes is answered too, when its puzzles are all in one box by now, or in separate ones: the same lines. Fewer
    than two puzzles left: a quiet line, no push, as for a change that closed by itself. Two cards joined: nothing.
  - **Secret puzzles**: the box has its name and link only while its page opens (`GetPuzzleBoxes`), else the line names the first
    puzzle of the card that is not hidden (its picture alone counts too) and counts the others; none left to name: the sentence alone.
    An undone box and a merged puzzle are read the same way, so nothing is stored but the card itself.
  - Many answers in one evening: a line each in the bell and one push for all, as for suggested changes (mobile-apps/push-notifications.md
    "Decisions come together").
- "Not sure" holds in the box editor too: two puzzles of a card that is with the team never come into one box.
- A box with a puzzle a competition keeps secret by now waits for the reveal, for moderators as well.
- One day the catalogue has twice counts once (`PuzzleBoxPlace::countInside()`), and stands side by side on the card.
- A new puzzle "4 of 4" next to "1 of 4" of the same brand reads "Different numbers - one box?" and offers "Same box", also
  without a shared barcode.
- Tests: `PuzzleBoxSuggestionHandlersTest`, `PuzzleBoxSuggestionNewsTest`, `PuzzleBoxDrafterTest`, `PuzzleBoxPagesTest`.

## As built: part 3, scanning and adding (2026-12-23)

**What a scanned barcode means** is decided in one place, `GetScannedBarcodeMeaning` (at most two statements):

| The barcode | Add form | Multiscan |
|---|---|---|
| One confirmed box | "Which puzzle from the box is it?", pictures or numbers | the whole box, everything ticked |
| Separate boxes (a moderator said so) | the chooser as before | "Which one do you have?" |
| Both, or two boxes | each box and each single puzzle is a choice | the same |
| Nobody answered yet | the chooser as before | the chooser, plus "They are all in my box" |
| A puzzle's own barcode | that puzzle | that puzzle |

- **Multiscan**: a box is one row per puzzle with the same `boxId`, shown as one entry (`MultiscanEntry`). An unticked puzzle
  stays as `left_out`, so the camera reading the code again never puts it back; its own barcode ticks it. A puzzle
  scanned alone before moves into its box. A full tray takes a box whole or not at all, a box is *done* (and makes room)
  when nothing ticked in it is left to do. "All of them as one picture" is never added. "Not this one?" is about the whole
  box. A box taken apart meanwhile leaves its ticked puzzles as ordinary rows.
- **A puzzle of two boxes** in the tray is shown once: ticked in the first box it stays there and the second gets it when the
  first goes (`handOver()`); unticked in the first it comes in with the second. A puzzle that waits unticked is ticked in its
  box whatever way it is found (own barcode, link, choice) - never a second row (`untickedRowOf()`).
- **Taken out = not in my box**: while other rows of the code are there, the next read never brings it back, also after a
  reload; "Not this one?" is the way back. A whole box never joins a puzzle picked from the same code without asking.
- **A box held in front of the camera is scanned once** (`ContinuousReads`): the code counts again after 1.5 s out of the picture.
- **A shared code is never picked silently any more**, not even when the player has one of its puzzles: the others may be in the
  same box. The one they have is first and marked "In your library".
- "They are all in my box" adds all and sends `SuggestPuzzleBox`; the tray neither waits for the answer nor fails with it.
- **Add form**: one line, "It comes in the box ...", only for a new puzzle whose barcode is on another one or whose name says "4 x
  500" (`AddFormSameBox`, `ScannedBoxesForForm`). It is saved after the result and never blocks it. After saving, "More from this
  box?" opens the form with brand, pieces and barcode filled in (`?box_with=`). Switch: `BOXES_IN_ADD_FORM`.
- **A result on the wrong puzzle of the box** (2027-01-01, `Services\MoveResultToPuzzle`): a box stored as one puzzle collects the
  results of all its puzzles, and two first tries of one puzzle look like a mistake. The way out, for whoever saved the result:
  1. "First-try conflicts" on "Review your results" asks, folded, "Were they different puzzles from one box?", one button per own
     result. It opens the edit with the list of puzzles open (`/edit-time/{id}?context=first-try&move=1`). It is asked at every
     conflict: most such boxes are not known as boxes, and it serves a puzzle with two sides as well.
  2. "Add it first" under that list, for a puzzle we do not have: the add form for a collection (no time is asked for, the result has
     one, so the switch of the form is hidden), filled in from the other puzzle (`box_with`), with `move_result` and `return`.
  3. Back on the edit the new puzzle is chosen, and **nothing has moved until the player saves**. What was added waits an hour in the
     session, not in the address: the page is the very one the apps have below the form, so they go back to it. The edit opened from
     anywhere else starts with the result's own puzzle.
  The first-try question of a new result says the same in one sentence, and "Same box" of "Suggest changes" has "Add a missing
  puzzle". Not offered while the puzzle is secret for the player or `BOXES_IN_ADD_FORM` is off. "Only me" is not asked there: a
  result moves only to a puzzle of the database. Test: `MoveResultToPuzzleTest`.
- A new puzzle joins its box with the approval (`NewPuzzleJoinsItsBox`, a ticked box on the review).
- **The barcode of that line in the add form** counts however it came: scanned, through "Type it", or typed straight into "EAN code" (since 2027-01-01). A complete,
  valid number there is looked up after a pause or on leaving the field, once per number, and can only show the line: nothing typed
  changes, no puzzle is offered, a failed lookup says nothing, and it is no missed scan (`?quiet=1`).
- **The box page** `/en/box/{id}` (every puzzle, the player's times and progress; "Edit box" for moderators), linked from the strip; the puzzle search
  finds a box by its name - only what the box page shows: two or more approved puzzles without a secret.
- A barcode of separate boxes, or of two boxes, suggests nothing from the add form: it does not say which box it is.
- Tests: `GetScannedBarcodeMeaningTest`, `MultiscanBoxTest`, `AddFormSameBoxTest`, `AddFormBoxScriptTest`,
  `SearchPuzzleByEanControllerTest`.

## As built: part 4, collections (2026-12-23)

- **"What do you have? Just this puzzle / The whole box"** (`puzzle/_box_choice.html.twig`, `Services\WholeBox`) in the
  add-to-collection dialog and in the wishlist's, only for a puzzle that comes in a box with others. "Just this puzzle" is
  chosen, except from the box's page ("Add the box to my collection", no question there) and while the picked collection has
  this puzzle already but not its whole box - the dialog follows another pick (`puzzle_collection_form_controller.js`) until
  the player answers. The field is `box` (the box's id, empty = one puzzle); the server reads the box's puzzles itself.
- The whole box = `AddPuzzlesToCollection` / `AddPuzzlesToWishList` with what is missing: a puzzle already there is skipped and
  counted in the toast; the wishlist also skips owned ones. Never "all as one picture". Free for everybody. A box undone while
  the dialog was open adds the one puzzle.
- A collection that holds this puzzle stays on offer until it holds the whole box. When that is the collection the page shows,
  the page is drawn again in its place (`_refresh_in_place_stream.html.twig`): new cards, and the box's.
- **A full box is one card** (`GetPuzzleBoxes::fullAmong()`, one statement from two puzzles up; `collections/_box_card.html.twig`) on
  every collection page. Full = every puzzle of the box this viewer may see is in the list; a puzzle stands behind one card at
  most, the bigger box wins. Ticks and "2 of 4 solved" are the viewer's own, a guest sees none.
- **The puzzles' own cards stay in the page**, hidden by the class `collection-in-box`: filters, counts, selection, streams and
  menus know only them. Under a filter a box stays one card while every one of its puzzles passes, the ones that pass stand
  alone when only some do, and with none nothing of it is left (`collection_filter_controller.js` `syncBoxes()`, each box by
  itself: `is-apart`, since 2026-12-28; before, any filter took every box apart). The typed name of a box finds all of its
  puzzles; only a full box has its name on the page, a half one is found by its puzzles' own names. Sorted by difficulty (a box
  has none) they stand one by one, or behind "Show one by one"; other sorts place the box by its first puzzle, by name by its own name. A
  puzzle that leaves the page takes the box apart, a card drawn again by a stream goes back behind it.
- The box's checkbox ticks its puzzles, so move, copy, lend, remove take the whole box; "Select all" includes them, a
  Shift-click range goes by what is on the screen (a closed box = its puzzles).
- Tests: `Controller/Collections/WholeBoxTest`, `CollectionFilterScriptTest` (scenarios `box`, `boxFilters`).

## As built: part 5, the picture of the box (2026-12-23)

- **`puzzle_box.image`**, a file of its own (random name, `PuzzleBoxPictures`), never a reference to a puzzle's picture: puzzles
  keep theirs, `puzzle.image` is untouched. An earlier picture stays in the storage, the decision log names it.
  `GetStoredFileReferences` knows the column.
- **Moderators** pick it on the card and in the box editor (`admin/_puzzle_box_picture.html.twig`, `SubmittedBoxPicture`): a
  photo of a box one of the puzzles has (the pipeline's `artwork` kind `box_front` / `box_angled`, for the picture the
  puzzle has now), a new photo, or none. Ticked from the start only when the text on the photo says that several are inside
  (`box_text.multiPack`) - another box photo may be of a single puzzle's box. On production 58 of the 87 prepared cards
  have a box photo, 27 one with such a text (2026-12-23). It is saved after the box: a picture that fails never takes the answer
  with it (`ChangePuzzleBoxPicture`, one column, no lock of the boxes).
- **A photo proposed for one puzzle that shows the whole box**: "Use it for the box" on the change request gives the box a copy.
  The proposal stays and is decided as always.
- **Shown** on the box's page (opens big, also the preview when shared), on the collection card of 7 and more, as the small
  picture in the dialogs. A small box in a collection keeps its puzzles' pictures.
- **"We know 3 of the 4 puzzles in this box"** on the box's page, signed-in players with "Add a missing puzzle" (the add form
  prefilled by `box_with`). An unapproved puzzle is known; the same label twice is one puzzle, as `PuzzleBoxPlace::countInside()`
  counts. A merge of two puzzles of a complete box lowers its number, the revert raises it.
- **A split takes the picture away** (it showed both boxes); taking a puzzle out in the editor keeps it, the moderator sees it there.
- **While one puzzle of the box is hidden** (`hide_until` / `hide_image_until`) the box has no picture and nothing is said to be
  missing, for anybody; no picture is accepted either.
- Not built: cutting the puzzles' pictures out of one photo of the box.
- Tests: `Controller/PuzzleBoxPictureTest`.

## As built: part 6, a search by the name of a box (2026-12-28)

- The puzzle search found a box's puzzles by its name and did not say so. Now **each such row says it** in one quiet line under
  pieces and brand: the box sign, the box's name with the found words marked, a link to the box - also when the puzzle's own
  name matches. A puzzle in two such boxes names the first one.
- **The box itself stands above them** on the first page: the collection's card (`puzzle/_box_card.html.twig`) without the tick
  and "Show one by one". The whole name comes first, then a name that begins with the words, then the others, in each the newest.
  A phone shows one, a computer one row of three, "Show all 9 boxes" opens the others in place.
  "Total found" counts puzzles. With other filters only a box with a puzzle that passes them (`SearchPuzzle::passingAmong()`).
- `GetPuzzleBoxes::named()` asks exactly what the search asks (`PuzzleTextSearch::boxTest()`): from three letters on, never
  without words. So a puzzle that is secret, not approved or has a hidden picture is in no card and its row says nothing.
- **The site search** (2026-12-29) has one row per box above its puzzles: the photo of the box or the box sign, its name with the found
  words marked, "3 puzzles · 100 pieces each · Trefl" (the brand when it is one). Three boxes, up to 30 behind the "Puzzles" chip; the chip counts puzzles.
- Not here: the add form's picker has rows of its own; an event's puzzles share the row, without words.
- Times among 49,000 puzzles: 1 ms for 41 boxes, 1.4 ms with 2,000 boxes more, the filters 0.6 ms.
- Tests: `Component/PuzzleSearchBoxesTest`, `Controller/SiteSearch/SiteSearchBoxesTest`.

## As built: part 7, a box has names in other languages (2026-12-28)

- **Like a puzzle's, with the puzzle's own parts:** `alternative_names` and `name_language` on `puzzle_box` (both nullable),
  `PuzzleNames`, the editor `puzzle/_names_editor.html.twig`, "Also known as" (`puzzle/_other_names.html.twig`). `BoxNamesForm`
  puts the editor's one form field (`names`) on the moderators' card and box editor.
- **Who:** moderators, where a box is made or changed. A player suggests a name with
  "Suggest a change" ("part 8").
- **Where they show:** the name in the reader's language under the main one (box page, the box's card in a collection and in the
  search), all of them at the end of the box page, the page's title with the name in the page's language.
- **The search:** `name_key` holds every name folded, one per line, and each without its punctuation
  (`PuzzleSearchKeys::boxNames()`): "ukiyo e" and "ukiyoe" find "Ukiyo-E Quartet". A row found by another name says which
  ("Ukiyo-E Quartet · Japanische Holzschnitte"), the card says "Matched". A collection's search reads the same names
  (`PuzzleBoxView::searchNames()` in `data-search`).
- **Keys from before** have the main name only and still work. The nightly
  `myspeedpuzzling:rebuild-puzzle-search-keys --alert-on-drift` completes them without a warning; a wrong key of a box is
  repaired and warned about, like a puzzle's.
- **`alternativeNames: null` in a message = leave them, and the language, as they are** (a new puzzle that joins its box). The log
  keeps both with the rest of the box. A split leaves them with the old box: they are the names of the whole.
- Tests: `PuzzleBoxHandlersTest`, `PuzzleBoxPagesTest`, `Component/PuzzleSearchBoxesTest`, `CollectionFilterScriptTest`.

## As built: part 8, a player suggests a change of a box (2026-12-29)

Three steps: the write side, the moderators' list and form with the bell, the player's window.

- **What can be suggested**, any of it at once: the names (main name, its language, other names), the number of puzzles, a puzzle
  that belongs in (with its label), one that does not. **Not the brand** - a box has none, it shows that of its puzzles, so it is
  suggested at the puzzle - and not the picture, which comes with a suggestion for a puzzle inside.
- **A table of its own.** A card of `puzzle_box_suggestion` asks one thing and is joined with every other card that shares a
  puzzle; a `puzzle_change_request` belongs to exactly one puzzle. No foreign key to the box or its puzzles: the row outlives a
  box that was undone, and a puzzle merged meanwhile is read as the one that stayed (`PuzzleBoxChangeRequests::proposalsOf()`).
- **One rule for everything**, `PuzzleBoxProposal::leftFor(PuzzleBoxState)`: what of a suggestion is news to this box. It decides what
  is filed, what drops out while it waits, when it is closed, and what went in. The other names are a diff against what the
  player had in front of them, so a name added meanwhile stays.
- **Sending** (`SubmitPuzzleBoxChangeRequest`): what waits already is not filed again, from whoever it is
  (`PuzzleBoxChangeWaitsAlready` when that is all of it), also when a card "Is this one box?" holds the puzzle with one of this
  box; the names count as one part. Different things wait side by side, five per person and box (`TooManyWaitingPuzzleBoxChanges`),
  no limit for moderators. **Ask `PuzzleBoxChangeRequests::hasRoomFor()` before the window is offered**, so nobody fills it in for
  nothing.
- **Approving** (`ApprovePuzzleBoxChangeRequest`) is `EditPuzzleBox` with the suggestion's id in its log row. Decided as a whole, but
  the moderator may change a part or leave it out first; with nothing of it in the box it is refused before anything is saved.
  `went_in` keeps the values the box got and `withChanges`: whoever suggested it is told what went in, never that their words were
  taken as they wrote them. Declining needs a reason and has its own log row.
- **It closes by itself** in the transaction that leaves nothing to do: an edit, a split (it stays with the box that keeps the
  address), a merge = `already_applied`; the box undone = `box_gone`; taken back = `withdrawn`. The daily
  `myspeedpuzzling:close-outdated-puzzle-requests` checks them too, without a warning: after a reveal nobody else does.
  A suggestion a merge closed stays closed when that merge is reverted.
- **Secret puzzles:** one that is secret cannot be added (404, for its organisers 409), one inside the box that "does not belong" gets
  the answer of any puzzle that is not in the box. While the box or the suggestion holds a secret one, nobody decides it and
  nothing closes it. The number is never compared aloud then: "the box says 5 already" would tell there is one more.
- **The moderators** (`/admin/puzzle-boxes`) see the changes above the cards, one count for both. A change opens as "Edit box" with the
  suggestion filled in (`PuzzleBoxChangeReviews`, `/admin/puzzle-boxes/change/{id}`), marked by `puzzle_record_controller.js` like the
  review of a puzzle's change: Proposed, Your edit, Keeping current; a puzzle says Added, Removed, Stays out, Stays in. In a box of
  more than eight the changed puzzles come first, saved in the order of the box. "Save the box" is off while nothing of the
  suggestion goes in, and `ApprovePuzzleBoxChangeRequestHandler` refuses it whatever the browser sends. A suggested number changed to another one counts as
  gone in. An edit that has nothing to do with it is made in "Edit box".
- "Not sure", presence and "decided meanwhile" as for every item (`EscalationSubject::PuzzleBoxChange`). A box split after the
  suggestion was sent says so (`GetPuzzleBoxChanges::splitSince()`, read from the split's log row).
- **One rule for secret puzzles on the read side**, `GetPuzzleBoxChanges::sqlNoSecretPuzzle()`: the list, its count, the page (404) and
  "Also waiting for this box".
- **What the player hears** (`BoxChangeNews`): approved, approved with changes and what went in, declined and why - bell and push. Closed by
  itself: a quiet line, no push. Taken back or decided by oneself: nothing. Puzzles are counted, not named, one may be secret since.
- **The player's window** ("Suggest a change" on the box's page, where a moderator has "Edit box"; `SuggestBoxChangeController`): the names
  filled in, the number **always empty** (the stored one could tell of a hidden puzzle), the puzzles as tiles: untick = does not
  belong, search or scan = belongs in, with its number if the box says one. It knows only what the page shows (`GetPuzzleBoxes`); what
  is taken out = `shown[]` without `puzzles[]`. More than eight puzzles: the first six and "Show all 24"; what is unticked, added or
  waiting is always seen. The brand and a photo of the box are sent at a puzzle, two links lead there.
- **What waits stands under its part** (`WaitingBoxChanges`): what somebody else suggested, never who, and only while nothing is
  secret; one's own always, with "Take it back" - one that vanished would tell that a puzzle became secret, so that puzzle is
  "a puzzle" there. Five of one's own waiting: only their list, no form. After "Take it back" the tapped line itself says so and
  has the focus (`_taken_back_stream.html.twig`, a puzzle's window too): the site's message would lie over the buttons.
- **What was found is seen above the keyboard**: in a window the field goes to the top of what scrolls when less than half of
  the first result is in sight, and it is empty again after the last found puzzle (`same_box_controller.js`).
- Names changed by somebody while the window was open: the window comes back and says so. Leaving with something typed asks
  "Leave without sending?" (`_leave_question.html.twig` with its own words).
- Tests: `PuzzleBoxChangeRequestHandlersTest`, `Value/PuzzleBoxProposalTest`, `PuzzleBoxKarmaTest`, `Admin/PuzzleBoxChangeReviewTest`,
  `PuzzleReport/SuggestBoxChangeTest`.

## As built: part 9, a whole box is lent, borrowed and returned (2026-12-29)

- **The windows of lending and borrowing ask "Just this puzzle / The whole box"**, the collection's own question ("part 4"), only
  for a puzzle whose box has another one that can go. "Just this puzzle" is picked, today's way does not change.
- **A loan stays one row per puzzle.** The box goes through the batch messages (`LendPuzzlesToPlayer`, `BorrowPuzzlesFromPlayer`)
  with the puzzles that can go; the box itself is remembered nowhere. Each puzzle is returned or passed on alone as before.
- **What stays out is named with the reason**, in the window and in the message after it (`WholeBoxLending`, `BoxLoan`): lent out
  already, borrowed, and when lending also "not in your collection". More than five names are counted. The choice says how many go:
  "The whole box, 2 of 3 puzzles" (`puzzle_box.some`, with fixed spaces: the number never stands alone at the end of a line). A
  puzzle without a picture shows the outline piece, as on the box's page - in every window with this question.
- **The window's buttons stand in its foot**: with the question it is taller than a small phone. The controller asks for the boxes
  once and hands them to the form's component (`askedBoxLoans`).
- **Borrowing tells nothing of the owner.** The window knows the borrower's own things only. One puzzle that its owner has lent to
  somebody goes on from there and nobody is told; a box takes nothing from anybody, so it leaves the puzzle out and names it with one
  neutral reason, "cannot be borrowed right now" (`BoxLoan::UNAVAILABLE`), only after the owner was named. An owner without the puzzle, with a private profile or
  who blocks the borrower: saved and answered like for one puzzle, without a name.
- **Nothing is saved instead:** a box that was undone while the window was open, or whose puzzles are all away, answers 422 with a
  sentence. The one puzzle is never lent in its place.
- **The box's page** has "Lend the box" while one of its puzzles is at home (`can_lend`, from the statuses it reads anyway). The
  window opened there (`context=box`) has nothing to choose. Without a membership the button opens the members' window.
- **"Return all 3 from the box"** stands under "Return" while two or more puzzles of one box are lent by the same person to the same
  person (`UserPuzzleStatuses::$loansTogether`, read in the statement of the statuses). A typed name is the same person however it is
  written in capitals and spaces. Two people with parts of one box: each puzzle has the one line for who holds it, a single loan has
  none. While somebody else has other puzzles of the box (or they belong to somebody else), the line and the message after it name the
  person, "2 from the box returned by Zoe": "All 2 from the box returned to me" would read as if the whole box came back. With one
  person there is no name (`LoansTogether::$person`; in a long list the placeholder `LOAN_WITH`). `ReturnLoansOfBox` carries how many the button named: another number now = nothing is returned and the
  page says so. One transaction, all or none. It asks first only when one of the loans has a note (`docs/features/undo.md`).
- A puzzle in two boxes comes back with the bigger group.
- **After a whole box the page is drawn again** (`_refresh_in_place_stream.html.twig`): any of its cards may have changed. The
  reader stays at the same row, with as many rows as were shown ([long-lists.md](../../design-system/long-lists.md)).
- A secret puzzle is in no box shown, so it is neither named nor lent with it (`GetPuzzleBoxes`).
- Not here: passing on a whole box, offering one for sale.
- Tests: `Controller/LendWholeBoxTest`.

## Offering a whole box

Built in steps; nobody can offer a box yet. Here so far: the tables, whoever reads offers and whoever writes them (2026-12-29), the
marketplace, the seller's list, the windows and the requests (2026-12-30). Missing: chats, Home, history, ratings, exports and the
API say the first puzzle only; and the window that makes an offer.

- **One offer, one price, one sale.** An offer of a box is one row of `sell_swap_list_item` with the box's name (`box_name`, set =
  an offer of a box) and the number on the box (`box_puzzles_count`, may be more than we know). `puzzle_id` stays and is the box's
  first puzzle, the others are rows of `sell_swap_list_item_box_puzzle`. A sale is the same (`sold_swapped_item`,
  `sold_swapped_item_box_puzzle`). An offer of one puzzle has none of it.
- **Name and number are copies.** A box that is renamed, split or undone changes nothing on an offer: the seller listed what they
  listed. A request, what is offered in exchange and a chat copy both from the offer, because they outlive it.
- **"A puzzle is offered alone once" is a partial key** (`custom_sell_swap_list_item_one_single`, `WHERE box_name IS NULL`). Doctrine
  writes updates before deletes: with the key over all rows, a merge that drops a single offer and gives its puzzle to the box's
  offer would fail. Two offers of one player with the same puzzle, one of them a box's, are refused by the handlers, not by
  the database.
- **Merging X into Y** (`MergedPuzzlesInOffers`): a box's offer never goes. X in it becomes Y; both in one offer = one place, the
  first puzzle's or Y's own. Offered alone and in a box: the single offer goes, its askers are told as with any dropped duplicate.
  A chat about an offer that goes stays, about Y and no offer - not about the offer that stays: that may be another copy with another
  price, and the two people may have a chat about it already.
  Two boxes of one player that both hold Y now: both stay, the seller decides. Sales move the same way. `box_puzzles_count` stays,
  like everything the seller listed.
- **The revert** gives every place back under its old id (`givenUp` in the audit: offer or sale, puzzle, position), while the offer
  is still there. A single offer the merge dropped does not come back, as before.
- `IsPuzzleInUse` and `PuzzleMergeForeignKeyCoverageTest` know both tables. A deleted account takes its offers along, the sales
  stay with all their puzzles.
- Tests: `BoxOffersInPuzzleMergeTest`, `BoxOfferTablesTest` (seeding: `BoxOfferSeeding`).

### Who reads offers

- **"The offers of this puzzle" is `Value\OfferedPuzzle`**: `pairs()` = one row per offer and puzzle in it, `salePairs()` for sales. A box
  is found by each of its puzzles and counted once. The first puzzle never stands among the others too, or the offer counts twice;
  the database cannot guard that, whoever writes an offer does.
- **A filter of the marketplace is passed by one puzzle alone**: brand, pieces, difficulty, artist, words, "this puzzle" and "On my
  wishlist" together. The brand of one and the pieces of another would find a box with no such puzzle in it. 500 pieces finds
  a box with one 500 among 1000s.
- **Order**: by name = the box's name; easiest first = its easiest puzzle, hardest first = its hardest; by words = its best match.
- **The box's name** finds the offer through its puzzles (`PuzzleTextSearch::boxTest()`), so no column was needed. Two gaps we
  accept: a box renamed or undone later, and one with fewer than two public puzzles, are found by their puzzles only. On the
  seller's own list the copied name is searched too.
- **Offered alone and in a box**: "your offer of this puzzle" is the single one.
- **Prices for Google leave boxes out** (`marketplaceOffersByPuzzleId()`): the price of a box is not the price of one puzzle.
- **One hidden puzzle hides the whole offer** (`hide_until`), whichever place it has: the offer is its seller's alone, in every number
  too, and nobody can write about it (`SecretPuzzlesOnLists`, `GetSellSwapListItems::isItsSellersAlone()`).
- **A puzzle whose picture alone is hidden** counts as one we do not know: the offer stays, but no filter, word, wish or order
  finds it by that puzzle and its photos are not shown - for the seller neither, or the marketplace would tell them. An offer of
  that one puzzle stays as it was.
- Accepted: "Popular now" on `/puzzle` keeps its numbers for two hours, so an offer can count there that long after another puzzle
  of its box became secret - the count was made before that and names nothing.
- Opening a new chat about somebody else's offer costs one statement more: only the database knows all the puzzles of the box.
- Guards: `OfferReadersAreClassifiedTest` (every statement over offers and sales, and PHP that asks the first puzzle alone),
  `BoxOffersAreFoundTest`, `SecretPuzzleInBoxOfferTest` - **a new reader goes into the last two**.

### Who writes offers

- **`OfferBox` puts a box on the list as one offer.** Nothing sends the message yet; whoever does asks for the membership first, like
  the form for one puzzle. The offer holds what the box's page shows (`GetPuzzleBoxes::byId()`): never "all of them as one picture".
  Three known puzzles of four are an offer of a "box of 4".
- **A secret puzzle, or one with a secret picture, is exactly like one we do not know yet.** Nothing but the box's page is looked
  at, so the offer, the refusals and the number of statements are the same - for organisers, moderators and admins too. A refusal
  would tell the seller that a puzzle nobody may know of is in the box. An offer the seller has of that puzzle alone stays.
- **A box replaces the offers of its single puzzles.** They go like with "Remove" (`OffersLeaveList`): requests close, who asked is
  told, the chats stay. Refused before anything changes: a puzzle in a reserved offer (`PuzzleIsReserved` - it is promised to
  somebody) or in another box (`PuzzleIsOfferedInBox`). Both name the puzzle and the offer.
- **Adding one puzzle of an offered box is refused** (`PuzzleIsOfferedInBox`). Adding a puzzle that is on the list already changes that
  offer: over a box it would write the price of one puzzle.
- **One writer of a seller's offers at a time: `SellerOffersLock`.** The database does not see a puzzle in two boxes, or alone and in a
  box, so every handler that adds, changes or takes off offers takes the lock first and looks afterwards. Always in this order:
  the seller, the puzzles, the offers. The key is the owner of the offers, whoever acts. Two things follow:
  - **An offer the controller loaded may be gone or reserved after the wait**: read it with `getAsStoredNow()`. Two taps on "Sold" made two
    sales before.
  - **A merge and its revert lock the sellers before the puzzles.** They locked the puzzles alone; with a seller who holds their lock
    and waits for a puzzle, both would wait for each other. A seller who comes in between the two locks is not waited for: the
    moderator is told that something changed and tries again. A new offer holds its puzzles (`holdPuzzles()`) before it looks at the
    others, so a merge is over by then or begins after it.
  - Without the lock: publishing photos (it copies files meanwhile, a merge would wait for the object storage; the offer itself does
    not change), and a deleted account freeing what was reserved for it at other sellers (one statement, no offer comes or goes).
- **Every puzzle of a box leads to its offer**: "Remove" at a puzzle and the actions on ticked puzzles. "The offer of this puzzle" is
  the same as in the lists (alone, else the oldest box). Ticked puzzles of one box are one offer, done and counted once; "left
  out" counts puzzles that are in no offer (`OffersOfPuzzles`).
- **Sold: one sale, one price, one rating each.** At home every puzzle leaves by itself, by the rules for one puzzle, with a "Previously
  owned" entry each, all on the one sale. The dialog's answer is one for the box (`SaleAtHome::ofBox()`).
- **Photos** come from the copies of all its puzzles (`PuzzlesOfListingPhotos`), at most as many as for one puzzle. A puzzle whose
  picture became secret offers none; what was shown before stays on the offer until the reveal.
- Guards: `OfferWritersTakeTheLockTest` (**a new writer takes the lock or says there why not**), `SellerOffersLockTest`,
  `OfferBoxHandlerTest`, `BoxOfferActionsTest`.

### What an offer of a box shows

- **`GetOfferedBoxes::ofOffers()` → `OfferedBox`** is all a page may tell of a box: name, the puzzles that may be shown, the photo. Asked
  once per page, and only when an offer on it has a `box_name`. A puzzle that is hidden, or whose picture is, is not in it for
  anybody, the seller included.
- **The number said is the number of puzzles shown**, never `box_puzzles_count`; with one shown no number. "A box of 4" that lists
  three would tell that one is hidden. Nothing in the page's source may differ from a box we know only partly: rows carry the
  values of the shown puzzles alone, and others get the offer's id, not the first puzzle's (`BoxOfferPagesTest` compares the source).
- **The card**: the sign for several before the name, "4 puzzles", every number of pieces once, every brand, up to six names in two
  lines. Its picture is the box's photo, whole and in its own shape; else the first four puzzles; the sign when there are more
  than six. The photo only when nothing in the box is hidden and every offered puzzle is still in the box. No difficulty,
  no times: a box has none.
- **Filters on the seller's list** (`OfferRowValues`, `assets/list_rows.js`): a box passes when any of its puzzles does, and counts once
  per choice. Two filters at once can be passed by two different puzzles there; the marketplace asks for one puzzle that passes
  them all. Accepted: the browser knows each value of a row, not which belong together, and a seller's list is short.
- **Every Sell/Swap list says "7 offers"**, no longer "7 puzzles".
- **Windows** (Sold, Reserved, Edit): the box on top (`sell-swap/_offer_head.html.twig`). Sold asks about all its puzzles at once and says no
  number, because a hidden one leaves too. Its switch is about all of them: off, and nothing leaves home, no copy of a puzzle owned
  more often either. Without a last copy among them there is no switch, and one copy of each leaves. "Remove" names the box and posts the offer it was shown for; another offer
  that came meanwhile stays.
- **Answers**: on the seller's list, the marketplace and in a chat one card changes, as for one puzzle. Everywhere else other puzzles
  of the box can be on the page, so it is loaded again in place (`WholeBoxOfferAnswer`).
- **Refusals** in words: `RefusedOfferWords`. The window for one puzzle says so before the form, and above it when the box was offered
  meanwhile.
- **Requests**: a box is one line. The other side reads "Secret puzzle" as soon as any puzzle of it is kept secret from them, on the
  page, in the chat's first message and in the mail (`SecretListings`). When the offer is gone, the box's name is all that
  is left, and only its first puzzle can still hide it: which other puzzles were in it is not kept with a request. Accepted, the
  name was read before.

### Around an offer of a box

Every place that speaks of an offer names the box: the copied `box_name`, never its first puzzle, which can be the hidden one. What
is inside comes from `GetOfferedBoxes` (`ofOffers()`, `ofSales()`), asked once per page and only with a box on it.

- **Chats** (`Services\Messaging\OffersInChats`): list, requests, head of the chat, "New message", the site's lines ("reserved for you")
  on the page and live, the mail about unread messages, reports. Whoever may not see one of the puzzles reads "Secret puzzle",
  the seller reads the name. A line of the site is the same for both sides, so it is only words while any of the puzzles is not out
  (`GetOfferedBoxes::hidesOne()`) - also an approved one hidden by hand, as in a chat about one puzzle. That one hides neither
  the chat nor the box's name there: it is only left out of what is inside. When the offer is gone,
  the name is left, and only the first puzzle can still hide it - as in the requests, accepted.
- **Sales**: history, the window for a rating, ratings, the bell. A sale has no photo of the box, only its puzzles' pictures. The bell,
  its push and a rating say the name alone. "Previously owned" keeps one entry per puzzle, each with "£40 for the whole box Cats" as
  one fact, or four rows would read as four prices. The buyer gets no "Add to collection" under the line in the chat: it adds one
  puzzle.
- **Home**: name, "4 puzzles", every number of pieces. It leads to the offers of the first puzzle that may be shown.
- **"What will you bring?"** is searched by all the names, brands and pieces of the box. A picture its round keeps back is left out.
- **The player's download**: two last columns, `box_name` and `box_puzzles`; the puzzle's columns describe the first one that may be shown.
  **For the ai repository**: `puzzleIds`, no name.
- **Public API**: every field about a puzzle describes the first one that may be shown, `box` has the name and the shown ones. An
  offer without any is left out. Why not the box itself in those fields: a program that does not know `box` gets one real puzzle.
- Guards: `BoxOffersAroundTest` (every place with a hidden puzzle first and last), `SellSwapBoxOffersTest`, `OfferReadersAreClassifiedTest`.

## Checked after the release (2026-12-23)

- **Sandbox**, as a moderator: a box of four by hand with its photo, the prepared card of a 24-day calendar, eleven puzzles of
  one barcode answered "Separate boxes", a scan of each barcode, the whole box added to a collection.
- **Query plans** with 2,000 made-up boxes among 49,000 puzzles: a puzzle page's box 0.9 ms, 50 boxes at once 2.8 ms, puzzles
  always read by their primary key.
