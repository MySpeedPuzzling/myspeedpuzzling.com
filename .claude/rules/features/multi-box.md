---
paths:
  - "src/**/*PuzzleBox*"
  - "src/Services/PuzzleBoxes/**"
  - "templates/puzzle/_box_strip.html.twig"
  - "assets/styles/_puzzle-box.scss"
  - "assets/controllers/same_box_controller.js"
  - "src/Controller/PuzzleReport/SameBox*"
  - "src/Controller/PuzzleReport/*BoxChange*"
  - "src/Services/PuzzleBoxes/WaitingBoxChanges.php"
  - "templates/puzzle-report/*box_change*"
  - "templates/puzzle-report/*same_box*"
  - "templates/admin/puzzle_box*"
  - "src/**/*BoxPuzzle*"
  - "tests/**/*PuzzleBox*"
  - "tests/**/BoxOffer*"
  - "src/Value/OfferedPuzzle.php"
  - "docs/features/multi-box/**"
  - "templates/puzzle_box*"
  - "templates/puzzle_box/**"
  - "templates/multiscan/_box_entry.html.twig"
  - "src/**/*ScannedBox*"
  - "src/**/*ScannedBarcodeMeaning*"
  - "src/**/*SameBox*"
  - "src/Services/MoveResultToPuzzle.php"
  - "tests/Controller/MoveResultToPuzzleTest.php"
  - "src/Results/MultiscanEntry.php"
  - "tests/**/MultiscanBoxTest.php"
  - "src/**/*WholeBox*"
  - "templates/collections/_box_card.html.twig"
  - "templates/puzzle/_box_card.html.twig"
  - "tests/Component/PuzzleSearchBoxesTest.php"
  - "tests/**/WholeBoxTest.php"
  - "src/Services/AddFormBags.php"
  - "src/Services/BagQuestionFeature.php"
  - "src/Controller/BagQuestionController.php"
  - "src/Results/*Bag*.php"
  - "src/Value/PuzzleBagName.php"
  - "src/Services/ResultPhotos/PhotoForNewBag.php"
  - "src/Query/GetWholeOfBag.php"
  - "templates/bag_question/**"
  - "assets/controllers/bag_question_controller.js"
  - "assets/picked_bag.js"
  - "assets/bring_into_sight.js"
  - "assets/styles/_bag-question.scss"
  - "tests/**/*BagQuestion*"
  - "tests/**/PuzzleBagNameTest.php"
  - "tests/bag-question-harness.mjs"
  - "docs/features/bag-question.md"
---

# Multi-box: one box, several puzzles

Design of record, Jan's six decisions and "As built": `docs/features/multi-box/README.md`.

- A box is **confirmed by a moderator, never inferred from a shared barcode**; "separate boxes" is an answer about a group of
  puzzles (`puzzle_box_separation`), not about the code. A box confirmed later wins over it.
- Change boxes only through the messages (`CreatePuzzleBox`, `EditPuzzleBox`, `SplitPuzzleBox`, `DeletePuzzleBox`,
  `ConfirmSeparatePuzzleBoxes`) - they lock and log. Rules in `PuzzleBoxContents`. **The log is what karma counts**
  (`docs/features/karma.md` "Boxes"): a new answer writes its row through `PuzzleBoxDecisionLog`, one row a press.
- **Anything that shows a box shows only puzzles that are not secret and are approved, and counts only those** - a total that
  includes a hidden one tells that it exists. A puzzle with a hidden picture shows no box and is in no box shown. `GetPuzzleBoxes` is the pattern.
  One exception: an unapproved puzzle is not shown, but counts as known in "We know 3 of the 4" (else people add it again).
- **A result on the wrong puzzle of a box** is moved by its edit, and every way there goes through `Services\MoveResultToPuzzle`
  (`?move=1` opens the list of puzzles; `addMissingUrl()` = the add form and back with the new puzzle chosen). Never a second way.
- `whole_as_one` ("all of them as one picture") is never counted among the puzzles inside.
- Two labels in one box = two puzzles, never a duplicate. A merge of two puzzles of one box keeps the given-up place in the
  audit for the revert.
- Players read "box", never "multi-box". A small box shows pictures, 7 and more numbers.
- Tests make boxes with `PuzzleBoxSeeding`, never in the shared fixtures (their puzzles carry budgets and canaries).
- **Suggestions** go through `SuggestPuzzleBox` (one card per connected group, `PuzzleBoxSuggestions`), answers through
  `ConfirmPuzzleBoxSuggestion`, `AnswerPuzzleBoxesSeparate`, `AnswerPuzzlesAreTheSame`. An answered group never comes back
  for players and the nightly job; a moderator may ask again (`asModerator`). Whatever answers or closes a card calls
  `PuzzleBoxSuggestions::tellWhoSuggested()` (bell + joined push; joining two cards does not). What the line names is read from
  the card when it is shown (`BoxSuggestionNews`), never stored: a puzzle may be secret by then.
- **A suggested change of a box** (`PuzzleBoxChangeRequest`, README "part 8") is compared with a box only through
  `PuzzleBoxProposal::leftFor()`. Whatever changes a box or its places calls `PuzzleBoxChangeRequests::afterBoxChange()`. Never show
  a player the stored number (`original.puzzlesCount`) or decide one while a puzzle is secret (`assertNothingSecret()`); every read of
  the waiting ones goes through `GetPuzzleBoxChanges`. Its review is `puzzle_box_change.html.twig`; which part "goes in" is decided
  twice, in `PuzzleBoxProposal::wentIn()` and in `puzzle_record_controller.js` `goesIn()` - change both. The player's window is
  `SuggestBoxChangeController`; what waits is worded only by `WaitingBoxChanges`, which hides what became secret.
- **An answer is only about what was on the page**: the forms send `shown[]`, a puzzle or box that came meanwhile =
  `PuzzleBoxChangedMeanwhile`. A merge request is closed only when the answer covers all of its puzzles
  (`MergeRequestAnsweredByBox`). A box is never filled with two puzzles of a card that is with the team.
- Ids from a request (`puzzles[]`) are filtered with `hiddenFromPlayerAmong(…, alsoWhileImageHidden: true)` - it returns
  ids as **keys**.
- **A new check for duplicates asks `GetPuzzleBoxAnswers`** (`sqlToldApart()`) and
  `PuzzleBoxDrafter::numberedApart()` first - puzzles told apart are never offered for merging.
- Tiles to tick are `puzzle-report/_same_box_tile.html.twig` + `same_box_controller.js`, for players and moderators alike.
- **A waiting card is said, not asked again** (`GetPuzzleBoxSuggestions::waitingWith()`, "Same box" tab only): its puzzles come
  first with "Suggested" and no checkbox, never who said it, and none that is hidden until later - its picture alone too.
- **What a scanned barcode means is asked in one place**, `GetScannedBarcodeMeaning` (table in the README "part 3"): one box = all
  of it; separate, mixed or undecided = ask, never pick silently. "All as one picture" never comes in with a box.
- **Multiscan**: a box = one row per puzzle with one `boxId`; an unticked one stays as `left_out`. Whoever removes, replaces or counts
  rows goes through `entryKeys()` / `finishedEntries()` / `makeRoomFor()`, so a box is never left half; whoever adds a puzzle asks `untickedRowOf()` first.
- **Add form**: everything about a box is saved after the result, through `AddFormSameBox`, and fails quietly; switch
  `BOXES_IN_ADD_FORM`. The handlers and `PuzzleAddFormType` know nothing of boxes.
- **Collections**: a box is never an item - `WholeBox` adds its missing puzzles through the batch messages. A full box is one extra
  card (`collections/_box_card.html.twig`) and **every puzzle keeps its own card** behind it (class `collection-in-box`, never
  `style.display`, which the filters own): whatever counts, filters or selects on a collection page asks the puzzles' cards.
  Each box decides for itself (`syncBoxes()`, `is-apart`): one card only while all of its puzzles pass the filters.
- **Lending, borrowing, returning** (README "part 9"): a loan is always of one puzzle, the box is remembered nowhere. `WholeBoxLending`
  says which puzzles go and names the others (`BoxLoan::$leftOut`); a box that cannot go is refused, never one puzzle instead.
  Of the person it is borrowed from nothing is told that one puzzle does not tell: `BoxLoan::UNAVAILABLE`, never a reason or a name.
  "Return all 3 from the box" = `UserPuzzleStatuses::$loansTogether`, the same two people only, all or none;
  it names the person only while other puzzles of the box are with somebody else (`LoansTogether::$person`).
- **Offering a whole box** (README "Offering a whole box"; everything but what makes one): one `sell_swap_list_item`
  with `box_name` set (`isOfWholeBox()`), its other puzzles in `sell_swap_list_item_box_puzzle`; a sale alike. The unique key
  (player, puzzle) holds for single offers only. **"Is this puzzle offered" is `Value\OfferedPuzzle`**, never `puzzle_id` alone; one
  puzzle passes all filters together; one hidden puzzle makes the whole offer its seller's alone
  (`OfferReadersAreClassifiedTest`, `BoxOffersAreFoundTest`, `SecretPuzzleInBoxOfferTest`).
  **Whoever writes offers takes `SellerOffersLock` first** (seller, then puzzles, then offers; `OfferWritersTakeTheLockTest`), reads with
  `getAsStoredNow()` after it and takes offers off through `OffersLeaveList`. A secret puzzle is like an unknown one: `OfferBox` looks at
  nothing but `GetPuzzleBoxes::byId()`. **A page shows a box only through `GetOfferedBoxes`** (`OfferedBox`, README "What an offer of a box
  shows"): `saidCount()`, never `box_puzzles_count`, and no id or value of a hidden puzzle in the source (`BoxOfferPagesTest`).
  In chats `OffersInChats` says who may read the name; sales `GetOfferedBoxes::ofSales()` (README "Around an offer of a box", `BoxOffersAroundTest`).
- **The puzzle search**: `GetPuzzleBoxes::named()` = the boxes the search finds puzzles by - keep it and
  `PuzzleTextSearch::boxTest()` alike. The line of a row, the cards above the first page (README "part 6").
- **Names in other languages** use the puzzle's parts (`PuzzleNames`, `_names_editor`, `_other_names`; README "part 7"). The name
  changes only through `PuzzleBox::changeNames()`, which writes `name_key` too; `alternativeNames: null` in a message = leave them.
- **The picture of a box** (`puzzle_box.image`) is its own file and changes only through `ChangePuzzleBoxPicture`; a puzzle's
  picture is never touched by it. It shows every puzzle inside, so with one of them hidden the box has no picture and no
  "We know 3 of the 4" - both come from `GetPuzzleBoxes`, never from the row. Say `inside` only together with `missing`.

## "What did you solve?" - a puzzle that comes in bags

The result form (add and edit) asks it from 6,000 pieces; design of record `docs/features/bag-question.md`, on for everybody, switch `BAG_QUESTION` as the way back.

- **A bag is an ordinary puzzle** in the box of the whole. `AddFormBags` puts it into the request before the Symfony form is built, so
  `PuzzleAddFormType`, the checks and the handlers know nothing of bags. Never add a bag case to a handler.
- **"One bag" is never saved as the whole**, also with the switch off; no answer = the whole, as it always was.
- **The server decides again whether a puzzle is asked about** (`BagQuestions`): without it a sent form could add a "bag" to any puzzle.
- **How many bags there are is said only when their pieces add up to the whole** (`BagQuestion::inside()` is null until then).
- A secret bag, or one with a hidden picture, is not among the tiles and is refused by its id too.
- Edit time sends the id of the new bag (`bag_puzzle_id`): sent twice, it is added once. It is user input: under the id of any other
  puzzle the bag gets a fresh one (`IsIdFreeForNewBag`).
- **One question in the form, never two**: the card's moves into the list when "Change" opens it (`otherPlaceAsking()`).
- After a choice the question is brought into sight once, if it is not (`assets/bring_into_sight.js`); a list that merely arrives says
  `chosen: false` in `ppm:piecesCountUpdated` and moves nothing. Whoever touches the page after the choice is left alone.
- A new bag is public: `AddFormBags` drops "Only me" (`puzzle_for`), which belongs to a typed new puzzle.
- A new bag needs a photo. The star on the photo's label and the line that everybody sees it (`data-bag-photo`) come and go together in
  `markPhoto()`. The form has two places for the question, and the empty one must not touch them.
- A script of the form that judges pieces or the puzzle asks `picked_bag.js`, not the form's puzzle field.
