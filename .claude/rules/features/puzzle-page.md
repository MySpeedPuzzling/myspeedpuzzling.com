---
paths:
  - "templates/puzzle_detail.html.twig"
  - "src/Controller/PuzzleDetailController.php"
  - "assets/styles/_puzzle-page-head.scss"
  - "docs/features/puzzle-page.md"
  - "src/Component/PuzzleStatusToggles.php"
  - "templates/components/PuzzleStatusToggles.html.twig"
  - "src/Controller/Collections/*AtOnceController.php"
  - "src/Value/BareCollectionItem.php"
  - "assets/controllers/puzzle_toggles_controller.js"
  - "assets/controllers/puzzle_kind_switch_controller.js"
  - "templates/components/PuzzleTimes.html.twig"
  - "src/Controller/PuzzleTimesRowsController.php"
  - "src/Services/PuzzleTimesList.php"
  - "src/Value/PuzzleTimesFilter.php"
  - "templates/times/_puzzle_*.twig"
  - "assets/controllers/times_board_controller.js"
  - "assets/styles/_puzzle-me.scss"
  - "templates/puzzle/_improvement_hint.html.twig"
  - "templates/puzzle/_barcode_ask.html.twig"
  - "templates/puzzle-report/_same_puzzle_card.html.twig"
  - "assets/controllers/same_puzzle_controller.js"
  - "src/Query/JustAddedPuzzle.php"
  - "src/Services/SamePuzzle/**"
  - "templates/puzzle/_card*.html.twig"
  - "templates/puzzle/card.html.twig"
  - "assets/styles/_puzzle-card.scss"
  - "src/Controller/PuzzleCardController.php"
  - "src/Query/GetPuzzleCard*.php"
  - "src/Value/PuzzleCard*.php"
  - "docs/features/puzzle-card.md"
  - "src/Entity/PuzzlePicture.php"
  - "src/Repository/PuzzlePictureRepository.php"
  - "src/Query/GetPuzzlePictures.php"
  - "src/Services/PuzzlePictures/**"
  - "src/Value/BoxPictureChange.php"
  - "src/MessageHandler/UseEarlierPictureAsBoxPictureHandler.php"
  - "templates/admin/_puzzle_record_box_picture.html.twig"
  - "templates/puzzle/_box_picture.html.twig"
  - "docs/features/puzzle-pictures.md"
---

# The puzzle page's top

Design of record: `docs/features/puzzle-page.md` - read it first, update both.

- **One centred column on every width**: box in its own light → Share → name → one line of facts → marks → buttons in one row
  → chips (`_puzzle-page-head.scss`); from 992 px it is the 340 px column left of the rankings.
- **The box picture on the picture's corner** (`puzzle/_box_picture`): "Pictures beside the main one" below.
- **Turbo streams replace the whole content of `.puzzle-pills-<id>`** and the switches `.puzzle-toggles-<id>`
  (`puzzle/_status_toggles_stream`, in the four `_stream` templates): nothing else may stand in them (the offers and "Pending
  Proposal" stood in such a place once and were gone after the first wishlist click). `_badges` + `#puzzle-badges-<id>` are the lists'.
- **The four switches** (`PuzzleStatusToggles`, `puzzle_toggles_controller.js`; signed-in, never on a secret puzzle): wishlist and
  collection at one tap with Undo. **Never at one tap what an Undo could not bring back** - `BareCollectionItem` (SQL + PHP: no
  comment, copies, own values, photos, added by the player; one open item, no offer, no loan): a new thing an item can hold goes in
  there. What an add does on its own (wish removed, awaited lists finished) is read before it and undone by
  `UndoPuzzleAddedToCollection` - a new side effect of an add needs its way back. "Remove" in ⋯ and in the lists follows the same rule,
  and its question names what goes (`ItemContents`, `RemovalWords`; `docs/features/undo.md`). The solve count is read once (page → XP + switch).
- **One Solo · Pair · Team switch** for the prediction and the times, in `PuzzleTimes` (`insights/estimates.md` "One switch"):
  the card is handed over at mount, stands in `#puzzle-estimate` (`data-live-ignore`) and is never built by a re-render; the
  switch changes it as a form into its frame. Never a second switch on the card.
- **My card first** (Jan, 2026-12-26; doc "My card first"): prediction, my best, my times in one card (`.puzzle-me`), then
  `.puzzle-more` (chips and what they open), then `.puzzle-everybody`. The card's three parts keep **one order in the markup**
  (my best, `#puzzle-estimate`, my times), the look sorts them by class: a part that moves in the markup loses the prediction at
  the next re-render - and so does a card whose id comes and goes: `#puzzle-me` in every render, `#my-times` inside. Below 992 px `display: contents` + `order` sort the page: a new block goes into one of these boxes.
- **My place** (`$myPlace`, `$everybodyCount`) is counted before the filters over the people of the list; `$myRank` is the
  place in what is shown. Nothing outside `#puzzle-estimate` may read `estimateCard` (null on every re-render): what is needed
  later is a LiveProp set in `startWithTheCard()`, and only for a member (`$ownBestOutlook`).
- **What is free stands before a lock**: without a membership and a time of their own everybody's numbers (a few times: the list) lead.
  Their switch is there only where a pair or a team has a result (`hasSwitch()`), and only-pairs puzzles open on Pair (first render only).
- **One line says what the puzzle misses** (`_improvement_hint`; `puzzles-needing-improvement.md` "Puzzle page hint"): one thing at a
  time, signed-in only, nothing while a suggestion waits; a scan is written at once, a typed number is a suggestion; a barcode another puzzle has asks
  "Is it the same puzzle?" (`_same_puzzle_card`, never a hidden puzzle). "Yes" = a short window to a moderator (`_same_puzzle_window`), or, for a puzzle
  the player added at most 48 h ago with only their own things on it, both joined at once: `JustAddedPuzzle`, a list of what is allowed. **A new column that
  names a puzzle goes into its `ATTACHED`** (`JustAddedPuzzleCoverageTest`), `ANYTHING` when in doubt. "Pending proposal": players in the Details, moderators in the head.
- **One to four times: only the list** (`hasFewTimes()`, `hasNumbers()` for what a filter leaves); a test that needs a chart, numbers or filters seeds a fifth.
- **"Used at" in the Details**: `GetPuzzleSummary`'s lines, then the names of tags with no public event (`tag.competition is
  null`). Never "every tag without a line": an event that keeps the puzzle secret has none on purpose.
- Links on the page are dark and underlined; a trait is `puzzle_trait` (grey `_progress`), its figure stays beside its words.
- The light behind the box is a CSS background, never a second `<img>` (catalogue.md "A puzzle page's Google preview").
- The difficulty word is for members only; XP without it for everybody else. A free player's lock is the prediction card's.
- A chip opens a panel or leads to a page; a gallery never stands on the page itself. No statement for the head alone
  (`PuzzleDetailQueryBudgetTest`), a guest's page is the same for every guest.
- The rest of the page: leaderboard and chart `results.md` / `docs/features/puzzle-leaderboard-chart.md`, prediction
  `insights.md`, tips and questions `home-feed.md`, boxes `multi-box.md`.

# The puzzle's card

`puzzle_card` (`docs/features/puzzle-card.md`, read it first): the puzzle in one frame, `puzzle-card`, the brother of the player's
card. A tap opens it in other people's libraries, the lists of results, on Home and on the pages of the doc's table "Where it opens"
(`puzzle_card()`, `players_card_controller.js`).

- **`PuzzleCardBox` decides what "Your box" says**, the template only writes it down; every new case gets a row in
  `PuzzleCardBoxTest`. A time that counts leads before one that waits; an average is never called theirs; no slower next try.
  The range the row shows stands on the card too, under every time (a second line of the viewer's that waits goes before it).
- **The list says where the box stands and how high it is** (`PuzzleCardShape`, no statement of its own); `PuzzleCardLines` is the
  one rule for the height. A change of the box changes both, and a part's height also in `_card_waiting.html.twig`.
- **A new list that opens it**: `puzzle_card(…)` on the picture and the name with the VIEWER's lines, never the owner's, and
  `puzzle/_card_waiting_template.html.twig` once on the page, also when the rows come later (frame, stream). The lines: what the page
  has loaded, else a column (`PuzzleCardLines::sqlListed()`) where its statements are counted, else `puzzle_card_lines(ids)` once per list.
  Is a line one result: picture and name = the card, the rest = the result's window (`result_id` of the compact row; the doc's "One tap, one
  meaning"). `PuzzleLinksOpenTheCardTest` goes through all templates: a link to a puzzle's page opens the card or is listed there with its
  reason. The list goes into `PuzzleCardOnListsTest` or `PuzzleCardWhereAPuzzleIsMentionedTest`. A new kind of row goes into `ROW` / `ROW_NAME` of the script. In a window: the page. Never write `data-opens-puzzle-card` by hand (`data-puzzle-card` is
  something else, on the pages of online competitions).
- **The two switches have their own class** `.puzzle-card-switches-<id>`, drawn anew by `_status_toggles_stream` from the statuses
  alone. Never `.puzzle-toggles-<id>` in the card: that stream puts the page's four switches there.
- A picture kept secret: grey place without an address, and no prediction, so no lock and one line. A puzzle kept secret: the whole
  card is a 404 for everybody but the organisers.
- Nobody has solved it: a box only for an estimate or an own solve, no lock; the sentence in place of the numbers says it.

## Pictures beside the main one (`docs/features/puzzle-pictures.md`)

- `puzzle.image` is the main picture everywhere. `puzzle_picture` holds the photo of the box (one per puzzle) and up to four
  further ones, shown nowhere yet.
- **Read for a page through `GetPuzzlePictures` alone**: nothing while `hide_until` / `hide_image_until` is in the future, for
  organisers too. `PuzzlePicturesReadInOnePlaceTest` lists who may name the table; a new surface joins `UnboxedRoundTest`.
- On the puzzle's page as a CSS background: one `<img>` of the puzzle stays the preview candidate, no extra statement. On the puzzle's
  card only as the second large picture; the card looks the same, one picture alone keeps its markup.
- Without its own box picture a puzzle in exactly one box shows that box's (`SharedBoxPicture`), never a copy.
- A box picture is replaced **in its row** (`replaceWith()`): Doctrine inserts before it deletes, the one-box index would break.
- **A suggested picture has four answers** (`PictureAnswer`): fixed order = keys 1-4, no coral. An answer is a pair of main and
  box choice; the log's `details.image` keeps its three old words, `tools/puzzle-vision` refuses any other.
- **Players suggest a picture of the box** in "Suggest a change" (`proposed_image_place` = `box`, `ProposedPicturePlace`): always a
  request of its own, so both photos at once are two requests, two cards, two waiting places. No field and a refusal while the
  puzzle is hidden. Whoever reads `proposed_image` reads the place too (the doc lists every reader); the internal API never
  makes it the main picture.
- **"This picture is wrong"** (`wrong_box_picture`, a request of its own): approved always means taken away and only the very
  picture meant; every change of the box picture calls `OutdatedPuzzleRequests::afterRecordChange()`, which closes it. The path
  in the column is compared, never shown.
- **A merge can keep another main picture as the box picture** (`keptAsBoxPuzzleId`, `MergedPuzzlePictures`): never ticked by
  itself, it takes the place before the boxes of the merged puzzles; the revert reads `puzzlePictures.keptAsBox` of the audit.
- Without a main picture a photo of the box becomes the main one (`PuzzleRecordValues::withBoxPhotoAsOnlyPicture()`).
- Not in `PuzzleRecordVersion`: the form sends which one it showed (`BoxPictureChange::$shown`).
- File names are random, files of replaced ones stay (the history and merges name them).

## The times in steps (`docs/features/puzzle-leaderboard-chart.md` "Update 2026-12-30")

- Behind `PUZZLE_TIMES_IN_STEPS` a tap brings its new rows only (`PuzzleTimesRowsController`, Turbo Stream). Page and address read the
  list through `PuzzleTimesList`; a new filter goes into `PuzzleTimesFilter` (its `listKey()` and `params()`), a row's look into
  `times/_puzzle_row.html.twig`.
- Rows a tap brought are not the Live component's: they stay inside `data-times-board-box`, which `times_board_controller.js` empties
  before the component draws. New ids in the box end with `PuzzleTimes::getListMark()`.
